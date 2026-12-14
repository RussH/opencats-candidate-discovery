<?php
/** Candidate Discovery maintenance entry point. */
if (PHP_SAPI !== 'cli')
{
    http_response_code(404);
    exit;
}
chdir(dirname(__DIR__));
require_once './config.php';
require_once './constants.php';
require_once './lib/DatabaseConnection.php';
require_once './lib/DatabaseSearch.php';
require_once './lib/CandidateMatchSettings.php';
require_once './lib/CandidateMatchProfile.php';

function candidateMatchQuery($db, $sql)
{
    if ($db->query($sql, true) === false)
    {
        throw new RuntimeException('Candidate Discovery database operation failed. Check the schema and grants.');
    }
}

function candidateMatchRows($db, $sql)
{
    candidateMatchQuery($db, $sql);
    return $db->getAllAssoc();
}

function candidateMatchStartWorker($script, &$pipes)
{
    $python = getenv('CANDIDATE_MATCH_PYTHON') ?: 'python3';
    $process = proc_open(array($python, '-I', $script, CandidateMatchSettings::vocabularyPath()),
        array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => STDERR), $pipes);
    if (!is_resource($process))
    {
        throw new RuntimeException('Could not start the local Python CV worker.');
    }
    stream_set_blocking($pipes[0], false);
    stream_set_blocking($pipes[1], false);
    return $process;
}

function candidateMatchCloseWorker($process, $pipes)
{
    fclose($pipes[0]);
    fclose($pipes[1]);
    $deadline = microtime(true) + 5;
    do
    {
        $status = proc_get_status($process);
        if (!$status['running'])
        {
            $exit = proc_close($process);
            return $status['exitcode'] >= 0 ? $status['exitcode'] : $exit;
        }
        usleep(20000);
    }
    while (microtime(true) < $deadline);

    proc_terminate($process, 9);
    proc_close($process);
    fwrite(STDERR, "The local Python CV worker did not exit after its input closed.\n");
    return 124;
}

function candidateMatchWaitForPipe($pipe, $write, $deadline)
{
    $remaining = $deadline - microtime(true);
    $readable = $write ? null : array($pipe);
    $writable = $write ? array($pipe) : null;
    $except = null;
    if ($remaining <= 0 ||
        stream_select($readable, $writable, $except, (int) $remaining,
            (int) (($remaining - (int) $remaining) * 1000000)) !== 1)
    {
        throw new RuntimeException('The local Python CV worker did not respond before its deadline.');
    }
}

function candidateMatchWorkerRequest($pipes, $data)
{
    $request = json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE);
    if ($request === false)
    {
        throw new RuntimeException('CV text could not be encoded for the local extractor.');
    }
    $request .= "\n";
    $deadline = microtime(true) + 20;
    for ($offset = 0, $size = strlen($request); $offset < $size; $offset += $written)
    {
        candidateMatchWaitForPipe($pipes[0], true, $deadline);
        $written = fwrite($pipes[0], substr($request, $offset, 65536));
        if ($written === false || ($written === 0 && feof($pipes[0])))
        {
            throw new RuntimeException('Could not send input to the local Python CV worker.');
        }
    }
    $line = '';
    do
    {
        candidateMatchWaitForPipe($pipes[1], false, $deadline);
        $chunk = fread($pipes[1], 65536);
        if ($chunk === false || ($chunk === '' && feof($pipes[1])))
        {
            throw new RuntimeException('The local Python CV worker stopped before returning a result.');
        }
        $line .= $chunk;
        if (strlen($line) > 4 * 1024 * 1024)
        {
            throw new RuntimeException('The CV extractor exceeded its response size limit.');
        }
    }
    while ($chunk === '' || substr($chunk, -1) !== "\n");
    $data = json_decode($line, true);
    if (!is_array($data))
    {
        throw new RuntimeException('The local CV extractor did not return a valid result.');
    }
    return $data;
}

function candidateMatchEnrich($db)
{
    // Lock per database, including manual invocations outside the scheduler.
    $lock = 'cats_discovery_' . substr(hash('sha256', DATABASE_NAME), 0, 40);
    $row = $db->getAssoc('SELECT GET_LOCK(' . $db->makeQueryString($lock) . ', 0) AS acquired');
    if ((int) ($row['acquired'] ?? 0) !== 1)
    {
        throw new RuntimeException('Candidate Discovery enrichment is already running.');
    }
    $process = null;
    $workerExit = 0;
    $seen = $changed = $last = 0;
    try
    {
        $script = __DIR__ . '/candidate_match_extract.py';
        $scriptHash = @hash_file('sha256', $script);
        $vocabularyHash = @hash_file('sha256', CandidateMatchSettings::vocabularyPath());
        if ($scriptHash === false || $vocabularyHash === false)
        {
            throw new RuntimeException('Could not read the extractor or terminology dictionary.');
        }
        $version = $scriptHash . $vocabularyHash . ':'
            . (defined('CANDIDATE_DISCOVERY_EXTRACTION_REVISION') ? CANDIDATE_DISCOVERY_EXTRACTION_REVISION : '');
        $process = candidateMatchStartWorker($script, $pipes);

        do
        {
            $candidates = candidateMatchRows($db, 'SELECT c.candidate_id, p.fingerprint FROM candidate c
                LEFT JOIN candidate_match_profile p ON p.candidate_id=c.candidate_id
                WHERE c.candidate_id>' . $last . ' AND COALESCE(c.is_admin_hidden,0)=0
                ORDER BY c.candidate_id LIMIT 250');
            if (!$candidates)
            {
                break;
            }
            $selected = array();
            $ids = implode(',', array_map('intval', array_column($candidates, 'candidate_id')));
            foreach (candidateMatchRows($db, 'SELECT a.attachment_id AS id, a.data_item_id,
                SHA2(a.text,256) AS text_hash FROM attachment a
                WHERE a.data_item_type=' . DATA_ITEM_CANDIDATE . ' AND a.resume=1 AND COALESCE(a.profile_image,0)=0
                    AND COALESCE(a.content_type,\'\')<>\'catsbackup\' AND a.data_item_id IN (' . $ids . ') AND LENGTH(TRIM(a.text))>0
                ORDER BY a.data_item_id,a.date_created DESC,a.attachment_id DESC') as $row)
            {
                $owner = (int) $row['data_item_id'];
                $selected[$owner] ??= array();
                if (count($selected[$owner]) < 2)
                {
                    $selected[$owner][$row['text_hash']] ??= (int) $row['id'];
                }
            }
            foreach ($candidates as $candidate)
            {
                ++$seen;
                $last = (int) $candidate['candidate_id'];
                $documents = $selected[$last] ?? array();
                if (!$documents)
                {
                    if ($candidate['fingerprint'] !== null)
                    {
                        candidateMatchQuery($db, 'DELETE FROM candidate_match_profile WHERE candidate_id=' . $last);
                    }
                    continue;
                }
                $fingerprint = hash('sha256', $version . json_encode($documents));
                if ($candidate['fingerprint'] === $fingerprint)
                {
                    continue;
                }
                $payload = array('documents' => array());
                foreach (candidateMatchRows($db, 'SELECT a.attachment_id AS id, a.text, SHA2(a.text,256) AS text_hash
                    FROM attachment a WHERE a.data_item_id=' . $last . ' AND a.data_item_type=' . DATA_ITEM_CANDIDATE . '
                    AND a.resume=1 AND COALESCE(a.profile_image,0)=0 AND COALESCE(a.content_type,\'\')<>\'catsbackup\' AND a.attachment_id IN (' . implode(',', $documents) . ')
                    ORDER BY a.date_created DESC,a.attachment_id DESC') as $row)
                {
                    if (($documents[$row['text_hash']] ?? null) === (int) $row['id'])
                    {
                        $decoded = DatabaseSearch::fulltextDecode($row['text']);
                        $payload['documents'][] = array('id' => (int) $row['id'], 'text' => $decoded);
                    }
                }
                if (count($payload['documents']) !== count($documents))
                {
                    // A concurrent upload or deletion changed the source. A later pass will pick it up.
                    continue;
                }
                $profile = candidateMatchWorkerRequest($pipes, $payload);
                try
                {
                    candidateMatchSave($db, $last, $fingerprint, $documents, $profile);
                    ++$changed;
                }
                catch (mysqli_sql_exception $error)
                {
                    if ($error->getCode() !== 1452)
                    {
                        throw $error;
                    }
                    // The candidate or source attachment was deleted before the insert.
                }
            }
        }
        while (count($candidates) === 250);
        candidateMatchQuery($db, 'DELETE p FROM candidate_match_profile p INNER JOIN candidate c USING (candidate_id)
            LEFT JOIN attachment a ON a.attachment_id=p.primary_attachment_id
            LEFT JOIN attachment b ON b.attachment_id=p.secondary_attachment_id
            WHERE c.is_admin_hidden=1 OR a.data_item_type<>' . DATA_ITEM_CANDIDATE
            . ' OR a.data_item_id<>c.candidate_id OR a.resume<>1 OR COALESCE(a.profile_image,0)<>0
            OR COALESCE(a.content_type,\'\')=\'catsbackup\' OR NOT (UNHEX(SHA2(a.text,256)) <=> p.primary_text_hash)
            OR (p.secondary_attachment_id IS NOT NULL AND (b.data_item_type<>' . DATA_ITEM_CANDIDATE
            . ' OR b.data_item_id<>c.candidate_id OR b.resume<>1 OR COALESCE(b.profile_image,0)<>0
                OR COALESCE(b.content_type,\'\')=\'catsbackup\' OR NOT (UNHEX(SHA2(b.text,256)) <=> p.secondary_text_hash)))');
    }
    finally
    {
        if (is_resource($process))
        {
            $workerExit = candidateMatchCloseWorker($process, $pipes);
        }
        $db->releaseAdvisoryLock($lock);
    }
    if ($workerExit !== 0)
    {
        throw new RuntimeException('The local CV extractor exited unsuccessfully.');
    }
    printf("Candidate enrichment checked %d visible profiles and refreshed %d.\n", $seen, $changed);
}

function candidateMatchSave($db, $id, $fingerprint, $documents, $profile)
{
    $attachmentIDs = array_values($documents);
    $hashes = array_keys($documents);
    $columns = array('candidate_id', 'fingerprint', 'primary_attachment_id', 'primary_text_hash',
        'secondary_attachment_id', 'secondary_text_hash');
    $values = array($id, $db->makeQueryString($fingerprint), $attachmentIDs[0], 'UNHEX(' . $db->makeQueryString($hashes[0]) . ')',
        $attachmentIDs[1] ?? 'NULL', isset($hashes[1]) ? 'UNHEX(' . $db->makeQueryString($hashes[1]) . ')' : 'NULL');
    foreach (array('recent_title', 'previous_titles', 'skills', 'qualifications', 'sectors', 'employment', 'cv_text', 'evidence') as $field)
    {
        $value = $profile[$field] ?? null;
        if ($field === 'evidence' && is_array($value))
        {
            $value = json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE);
        }
        if (!is_string($value))
        {
            throw new RuntimeException('The extractor returned an invalid candidate profile.');
        }
        $columns[] = $field;
        $values[] = $db->makeQueryString($value);
    }
    $updates = array();
    foreach (array_slice($columns, 1) as $column)
    {
        $updates[] = $column . '=VALUES(' . $column . ')';
    }
    candidateMatchQuery($db, 'INSERT INTO candidate_match_profile (' . implode(',', $columns)
        . ',refreshed_at) VALUES (' . implode(',', $values) . ',NOW()) ON DUPLICATE KEY UPDATE '
        . implode(',', $updates) . ',refreshed_at=NOW()');
}

function candidateMatchXML($db, $generation)
{
    $fields = array_keys(CandidateMatchSettings::fieldWeights());
    $attrs = array('index_generation' => 'bigint', 'profile_fingerprint' => 'string');
    echo "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<sphinx:docset xmlns:sphinx=\"http://sphinxsearch.com/\">\n<sphinx:schema>\n";
    foreach ($fields as $field)
    {
        echo '<sphinx:field name="', $field, "\"/>\n";
    }
    foreach ($attrs as $name => $type)
    {
        echo '<sphinx:attr name="', $name, '" type="', $type, "\"/>\n";
    }
    echo "</sphinx:schema>\n";

    candidateMatchQuery($db, 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    candidateMatchQuery($db, 'START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');
    $last = $count = 0;
    try
    {
        $sought = CandidateMatchProfile::extraFieldSQL($db, 'CANDIDATE_DISCOVERY_TITLE_FIELD', DATA_ITEM_CANDIDATE, 'c.candidate_id', ', ');
        $education = CandidateMatchProfile::extraFieldSQL($db, 'CANDIDATE_DISCOVERY_EDUCATION_FIELD', DATA_ITEM_CANDIDATE, 'c.candidate_id', ', ');
        do
        {
            $rows = candidateMatchRows($db, 'SELECT c.candidate_id, c.key_skills AS structured_skills, '
                . $sought . ' AS sought_title, ' . $education . ' AS structured_qualifications,
                p.recent_title, p.previous_titles, p.skills, p.qualifications, p.sectors, p.employment, p.cv_text,
                p.fingerprint AS profile_fingerprint FROM candidate c' . CandidateMatchProfile::joinSQL()
                . ' WHERE c.candidate_id>' . $last . ' AND COALESCE(c.is_admin_hidden,0)=0 ORDER BY c.candidate_id LIMIT 250');
            foreach ($rows as $row)
            {
                $last = (int) $row['candidate_id'];
                ++$count;
                $row['index_generation'] = $generation;
                echo '<sphinx:document id="', $last, '">';
                foreach (array_merge($fields, array_keys($attrs)) as $key)
                {
                    $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', (string) $row[$key]);
                    echo '<', $key, '>', htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_DISALLOWED | ENT_XML1, 'UTF-8'),
                        '</', $key, '>';
                }
                echo "</sphinx:document>\n";
            }
        }
        while (count($rows) === 250);
    }
    finally
    {
        candidateMatchQuery($db, 'ROLLBACK');
    }
    echo "</sphinx:docset>\n";
    fwrite(STDERR, "Candidate XML documents: $count\n");
}

function candidateMatchRecover($db, $id)
{
    require_once './lib/DocumentToText.php';
    $eligible = " AND a.data_item_type=" . DATA_ITEM_CANDIDATE . " AND a.resume=1
        AND COALESCE(a.profile_image,0)=0 AND COALESCE(a.content_type,'')<>'catsbackup'
        AND COALESCE(c.is_admin_hidden,0)=0 AND COALESCE(LENGTH(TRIM(a.text)),0)=0";
    $join = ' FROM attachment a INNER JOIN candidate c ON c.candidate_id=a.data_item_id';
    $condition = ' WHERE a.attachment_id=' . $id . $eligible;
    $rows = candidateMatchRows($db, 'SELECT a.data_item_id, a.directory_name, a.stored_filename, a.date_modified, a.md5_sum'
        . $join . $condition);
    $document = $rows[0] ?? null;
    if (!$document)
    {
        throw new RuntimeException('Recovery requires an assigned CV without extracted text on a visible candidate.');
    }
    $root = realpath('./attachments');
    $path = $root === false ? false : realpath($root . '/' . $document['directory_name'] . '/' . $document['stored_filename']);
    if ($path === false || !str_starts_with($path, $root . DIRECTORY_SEPARATOR) || !is_file($path) ||
        !is_readable($path) || filesize($path) > 16 * 1024 * 1024)
    {
        throw new RuntimeException('The source file is missing, outside the attachment tree, or above the 16 MiB recovery limit.');
    }
    $converter = new DocumentToText();
    if (!$converter->convert($path, $converter->getDocumentType($path)) ||
        trim($converter->getString()) === '' || !mb_check_encoding($converter->getString(), 'UTF-8'))
    {
        throw new RuntimeException('Native document conversion did not return usable UTF-8 text.');
    }
    $text = DatabaseSearch::fulltextEncode($converter->getString());
    if (strlen($text) > 65535)
    {
        throw new RuntimeException('Recovered text is too long for the native attachment text field.');
    }
    $q = $db->makeQueryString($text);
    candidateMatchQuery($db, 'UPDATE attachment a INNER JOIN candidate c ON c.candidate_id=a.data_item_id
        SET a.text=' . $q . ', a.md5_sum_text=' . $db->makeQueryString(md5($text)) . ', a.date_modified=NOW()'
        . $condition . ' AND a.data_item_id=' . (int) $document['data_item_id']
        . ' AND a.date_modified <=> ' . $db->makeQueryString($document['date_modified'])
        . ' AND a.directory_name=' . $db->makeQueryString($document['directory_name'])
        . ' AND a.stored_filename=' . $db->makeQueryString($document['stored_filename'])
        . ' AND a.md5_sum=' . $db->makeQueryString($document['md5_sum']));
    if ($db->getAffectedRows() !== 1)
    {
        throw new RuntimeException('The attachment changed during recovery. No text was written.');
    }
    fwrite(STDOUT, "Recovered native text for one CV. Run the next scheduled Candidate Discovery update.\n");
}

function candidateMatchHealth($expected, $generation)
{
    require_once './lib/CandidateSphinx.php';
    ini_set('default_socket_timeout', '4');
    $client = CandidateSphinx::client(3);
    $client->SetLimits(0, 1);
    $result = @$client->Query('', SPHINX_CANDIDATE_INDEX);
    if ($result === false || !empty($result['warning']) || (int) $result['total_found'] !== $expected ||
        ($expected > 0 && (string) ($result['matches'][0]['attrs']['index_generation'] ?? '') !== $generation))
    {
        throw new RuntimeException('Sphinx is not serving the expected Candidate Discovery generation and count.');
    }
    printf("Sphinx serves %d candidate documents from generation %s.\n", $expected, $generation);
}

try
{
    $action = $argv[1] ?? '';
    if ($action === 'health' && isset($argv[2], $argv[3]) && ctype_digit($argv[2]) && ctype_digit($argv[3]))
    {
        candidateMatchHealth((int) $argv[2], $argv[3]);
    }
    elseif ($action === 'recover' && isset($argv[2]) && ctype_digit($argv[2]) && (int) $argv[2] > 0)
    {
        candidateMatchRecover(DatabaseConnection::getInstance(), (int) $argv[2]);
    }
    elseif ($action === 'enrich' || ($action === 'xml' && isset($argv[2]) && ctype_digit($argv[2])))
    {
        $db = DatabaseConnection::getInstance();
        if ($action === 'enrich')
        {
            candidateMatchEnrich($db);
        }
        else
        {
            candidateMatchXML($db, $argv[2]);
        }
    }
    else
    {
        throw new RuntimeException('Usage: php scripts/candidate_match_index.php enrich|recover ATTACHMENT_ID|xml GENERATION|health COUNT GENERATION');
    }
}
catch (Throwable $error)
{
    // Driver errors can quote CV values and SQL. Keep those out of maintenance logs.
    $message = $error instanceof mysqli_sql_exception ? 'MariaDB operation failed (' . $error->getCode() . ').' : $error->getMessage();
    fwrite(STDERR, "Candidate Discovery: $message\n");
    exit(1);
}

<?php
require_once __DIR__ . '/CandidateMatchSettings.php';

require_once LEGACY_ROOT . '/vendor/autoload.php';

class CandidateSphinx
{
    private $client;
    private $index;

    public function __construct()
    {
        if (!defined('SPHINX_CANDIDATE_ENABLED') || !SPHINX_CANDIDATE_ENABLED)
        {
            throw new RuntimeException('Candidate matching is disabled in the application settings.');
        }
        $this->client = self::client(3);
        $this->client->SetMaxQueryTime(3500);
        $this->index = SPHINX_CANDIDATE_INDEX;
        $this->client->SetRankingMode(SPH_RANK_PROXIMITY_BM25);
        $this->client->SetFieldWeights(CandidateMatchSettings::fieldWeights());
        $this->client->SetSortMode(SPH_SORT_EXTENDED, '@weight DESC, @id ASC');
    }

    public static function client($seconds)
    {
        $client = new SphinxClient();
        $client->SetConnectTimeout($seconds);
        $client->SetServer(SPHINX_HOST, SPHINX_PORT);
        $client->SetArrayResult(true);
        $client->SetMatchMode(SPH_MATCH_EXTENDED2);
        return $client;
    }

    public function weightedMatches($terms, $fields, $population)
    {
        if (!$terms)
        {
            return array();
        }
        $phrases = array();
        foreach (array_unique($terms) as $term)
        {
            if ($term !== '')
            {
                $phrases[] = '"' . $this->client->EscapeString($term) . '"';
            }
        }
        if (!$phrases)
        {
            return array();
        }
        $query = '@(' . implode(',', $fields) . ') (' . implode(' | ', $phrases) . ')';
        $matches = array();
        $max = max(1000, (int) $population);
        $offset = 0;
        $topWeight = 1;
        $generation = null;
        $expectedTotal = null;
        $deadline = microtime(true) + 12;
        do
        {
            if (microtime(true) >= $deadline)
            {
                throw new RuntimeException('Candidate search timed out. Narrow the search criteria.');
            }
            $limit = min(CandidateMatchSettings::SPHINX_PAGE_SIZE, $max - $offset);
            $this->client->SetLimits($offset, $limit, $max);
            $socketTimeout = ini_get('default_socket_timeout');
            ini_set('default_socket_timeout', '5');
            try
            {
                $response = @$this->client->Query($query, $this->index);
            }
            finally
            {
                ini_set('default_socket_timeout', $socketTimeout);
            }
            if ($response === false || !empty($response['warning']))
            {
                throw new RuntimeException('The candidate search index could not complete the query. Please try again or contact your administrator.');
            }
            $total = (int) $response['total_found'];
            if ($total > $max)
            {
                $max = $total;
                continue;
            }
            if ($expectedTotal !== null && $expectedTotal !== $total)
            {
                throw new RuntimeException('The candidate index changed during the search. Please retry.');
            }
            $expectedTotal = $total;
            $page = isset($response['matches']) ? $response['matches'] : array();
            if (!$page && $offset < $total)
            {
                throw new RuntimeException('The candidate index returned an incomplete result. Please retry the search.');
            }
            foreach ($page as $match)
            {
                $weight = (float) $match['weight'];
                if ($offset === 0)
                {
                    $topWeight = max(1, $weight);
                }
                $id = (int) $match['id'];
                if ($id > 0)
                {
                    if (isset($matches[$id]))
                    {
                        throw new RuntimeException('The candidate index changed during the search. Please retry.');
                    }
                    $attributes = $match['attrs'];
                    $generation ??= (string) $attributes['index_generation'];
                    if ($generation !== (string) $attributes['index_generation'])
                    {
                        throw new RuntimeException('The candidate index changed during the search. Please retry.');
                    }
                    $matches[$id] = array(
                        'weight' => 0.65 * min(1, $weight / $topWeight) + 0.35 / sqrt(1 + $offset / 20),
                        'fingerprint' => (string) $attributes['profile_fingerprint'],
                        'generation' => $generation
                    );
                }
                ++$offset;
            }
            if (count($page) < $limit && $offset < $total)
            {
                throw new RuntimeException('The candidate index returned an incomplete result. Please retry the search.');
            }
        }
        while ($offset < $total);
        return $matches;
    }
}

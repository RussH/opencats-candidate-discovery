<?php
require_once __DIR__ . '/CandidateMatchCriteria.php';
require_once __DIR__ . '/CandidateQualificationEvidence.php';
require_once __DIR__ . '/CandidateSphinx.php';
require_once __DIR__ . '/CandidateMatchProfile.php';
require_once __DIR__ . '/CandidateAuthorization.php';

/** Job Order discovery. Sphinx retrieves candidates and MariaDB checks current eligibility. */
class CandidateMatcher
{
    private $db;
    private $jobID;
    private $criteria;
    private $requirements;
    private $desired;
    private $titles;
    private $titleTerms;
    private $relatedTitles;
    private $searchPhrases;
    private $origin;
    private $radius;
    private $notice = '';
    private $needsQualifications = false;
    private $today;

    public function __construct($jobID)
    {
        $this->db = DatabaseConnection::getInstance();
        $this->jobID = (int) $jobID;
    }

    public function defaults($job, $input)
    {
        $this->query('SELECT company.zip AS company_zip, company.country AS company_country, '
            . CandidateMatchProfile::extraFieldSQL($this->db, 'CANDIDATE_DISCOVERY_SECTOR_FIELD', DATA_ITEM_JOBORDER, 'j.joborder_id', ', ')
            . ' AS sector FROM joborder j LEFT JOIN company ON company.company_id=j.company_id WHERE j.joborder_id=' . $this->jobID);
        return CandidateMatchCriteria::fromJob($job, $this->db->getAssoc(), $input);
    }

    public function search($criteria, $page)
    {
        $criteria += array('freshness' => 'any', 'sort' => 'relevance');
        $this->criteria = $criteria;
        if ($criteria['mode'] === 'strict' && !empty($criteria['requirementReview']) && empty($criteria['reviewed']))
        {
            throw new InvalidArgumentException('Review the excerpts above before using Strict. Edit the required criteria or confirm that you have reviewed them.');
        }
        $this->origin = $this->radius = null;
        $this->notice = '';
        $this->today = date('Y-m-d');
        $this->locate();

        $this->requirements = $this->makeTerms(CandidateMatchCriteria::choiceTerms($criteria['required'], 15));
        $this->desired = $this->makeTerms(CandidateMatchCriteria::choiceTerms($criteria['desirable'], 15));
        $this->needsQualifications = in_array('qualifications', array_column($this->requirements + $this->desired, 'kind'), true);
        $title = CandidateMatchCriteria::searchTerm($criteria['title']);
        $this->titleTerms = CandidateMatchCriteria::titleWords($title);
        $this->titles = $this->titleTerms ? array($title) : array();
        $roles = CandidateMatchCriteria::roleKeys($title);
        foreach ($roles as $role)
        {
            $this->titles = array_merge($this->titles, CandidateMatchCriteria::variants('roles', $role));
        }
        $this->titles = array_unique(array_map(array('CandidateMatchCriteria', 'normalize'), $this->titles));

        $strategies = $this->strategies($roles);
        if (!$strategies && !$this->origin && $criteria['freshness'] === 'any' && $criteria['sort'] !== 'contact')
        {
            return array('rows' => array(), 'total' => 0, 'page' => 1, 'pages' => 1,
                'notice' => $this->notice ?: 'Enter a job title, skills, keywords or a postcode to start your search.',
                'radiusApplied' => false, 'originResolved' => false, 'directCount' => 0);
        }

        $hits = array();
        if ($strategies)
        {
            $this->query('SELECT COUNT(*) AS population FROM candidate');
            $population = $this->db->getAssoc();
            $index = new CandidateSphinx();
            $generation = null;
            foreach ($strategies as $name => $strategy)
            {
                foreach ($index->weightedMatches($strategy[0], $strategy[1], $population['population']) as $id => $hit)
                {
                    $generation ??= $hit['generation'];
                    if ($generation !== $hit['generation'])
                    {
                        throw new RuntimeException('The candidate index changed during the search. Please retry.');
                    }
                    $hits[$id]['fingerprint'] = $hit['fingerprint'];
                    $hits[$id]['weights'][$name] = $hit['weight'];
                }
            }
        }
        $scores = array();
        $batches = $strategies ? array_chunk(array_keys($hits), CandidateMatchSettings::HIT_BATCH) : array(null);
        foreach ($batches as $ids)
        {
            foreach ($this->eligibleRows($ids, false) as $row)
            {
                $id = (int) $row['candidate_id'];
                $match = $this->score($row, isset($hits[$id]) ? $hits[$id] : array(), false);
                if ($match !== null)
                {
                    $scores[$id] = array(
                        'score' => $match['score'], 'distance' => $row['distance_miles'],
                        'tier' => $match['tier'], 'required' => $match['requiredCount'],
                        'role' => $match['rolePriority'], 'precision' => $match['exactScore']
                    );
                }
            }
        }

        $history = new CandidateContactHistory($this->db);
        $contactDates = $history->confirmedDates(array_keys($scores), $this->today);
        $directCount = 0;
        foreach ($scores as $id => $score)
        {
            $days = isset($contactDates[$id]) ? (int) $contactDates[$id]['contact_days'] : null;
            if ($criteria['freshness'] !== 'any' && CandidateContactHistory::freshness($days) !== $criteria['freshness'])
            {
                unset($scores[$id]);
                continue;
            }
            $scores[$id]['last_contact'] = isset($contactDates[$id]) ? $contactDates[$id]['last_contact'] : '';
            $scores[$id]['secondary'] = $score['precision']
                + CandidateContactHistory::freshnessBonus($days, CandidateMatchSettings::FRESHNESS_WEIGHT);
            $directCount += (int) ($score['tier'] === 3);
        }

        $total = count($scores);
        $pages = max(1, (int) ceil($total / CandidateMatchSettings::PAGE_SIZE));
        $page = min($pages, max(1, (int) $page));
        $ids = array_keys($scores);
        $sort = $criteria['sort'];
        $preferDistance = $this->radius !== null || empty($criteria['postcodeSource']) || $criteria['postcodeSource'] !== 'company';
        $primary = $distances = array();
        $primaryOrder = $sort === 'contact' ? SORT_DESC : SORT_ASC;
        foreach ($scores as $score)
        {
            $distance = $score['distance'] === null ? INF : (float) $score['distance'];
            $distances[] = $preferDistance ? $distance : 0;
            $primary[] = $sort === 'contact' ? $score['last_contact'] : ($sort === 'distance' ? $distance : 0);
        }
        $tiers = array_column($scores, 'tier');
        $required = array_column($scores, 'required');
        $roles = array_column($scores, 'role');
        $points = array_column($scores, 'score');
        $tieBreak = array_column($scores, 'secondary');
        array_multisort($primary, $primaryOrder, $tiers, SORT_DESC, $required, SORT_DESC, $roles, SORT_DESC,
            $points, SORT_DESC, $tieBreak, SORT_DESC, $distances, SORT_ASC, $ids, SORT_ASC);

        $pageIDs = array_slice($ids, ($page - 1) * CandidateMatchSettings::PAGE_SIZE, CandidateMatchSettings::PAGE_SIZE);
        $rows = array();
        if ($pageIDs)
        {
            $contacts = $history->summarize($pageIDs, $this->today);
            foreach ($this->eligibleRows($pageIDs, true) as $row)
            {
                $id = (int) $row['candidate_id'];
                $match = $this->score($row, isset($hits[$id]) ? $hits[$id] : array(), true);
                if ($match !== null)
                {
                    $rows[$id] = array_merge($row, $match);
                    $rows[$id]['contact_history'] = isset($contacts[$id]) ? $contacts[$id] : array();
                }
            }
        }
        $ordered = array();
        foreach ($pageIDs as $id)
        {
            if (isset($rows[$id]))
            {
                $ordered[] = $rows[$id];
            }
        }
        return array('rows' => $ordered, 'total' => $total, 'page' => $page, 'pages' => $pages,
            'notice' => $this->notice, 'radiusApplied' => $this->radius !== null,
            'originResolved' => $this->origin !== null, 'directCount' => $directCount);
    }

    private function locate()
    {
        if (!defined('POSTCODE_SEARCH_ENABLED') || !POSTCODE_SEARCH_ENABLED)
        {
            return;
        }
        $postcode = $this->criteria['postcode'];
        $hasRadius = $this->criteria['radius'] !== '';
        if ($postcode === '' && !$hasRadius)
        {
            return;
        }
        if ($hasRadius)
        {
            $this->radius = PostcodeCoordinates::radiusMiles($this->criteria['radius'], $this->criteria['unit']);
        }
        try
        {
            $this->origin = PostcodeCoordinates::resolve($this->db, $postcode, $this->criteria['country']);
        }
        catch (RuntimeException | InvalidArgumentException $error)
        {
            if ($hasRadius && isset($this->criteria['radiusExplicit']))
            {
                throw new InvalidArgumentException($error->getMessage() . ' Clear the radius to search all locations.', 0, $error);
            }
            $this->radius = null;
            $this->notice = $error->getMessage() . ' Results cover all locations.';
        }
    }

    private function makeTerms($terms)
    {
        $groups = array('qualifications', 'skills');
        $result = array();
        foreach ($terms as $term)
        {
            // For explicit refinements, canonicalise an alias only when the full input is that alias.
            $kind = preg_match('/\b(?:licen[cs]e|qualification|certificate|certification|certified|'
                . 'diploma|accreditation|ticket|credential)\b|\bcard$/', $term) ? 'qualifications' : 'skills';
            $variants = array($term);
            $classified = false;
            foreach ($groups as $group)
            {
                foreach (CandidateMatchCriteria::known($group, $term) as $canonical)
                {
                    $aliases = array_map(array('CandidateMatchCriteria', 'normalize'), CandidateMatchCriteria::variants($group, $canonical));
                    if (in_array($term, $aliases, true))
                    {
                        $term = $canonical;
                        $kind = $group;
                        $variants = $aliases;
                        $classified = true;
                        break 2;
                    }
                }
            }
            $result[$term] = array('kind' => $kind, 'variants' => $variants, 'classified' => $classified);
        }
        return $result;
    }

    private function strategies($roles)
    {
        $vocabulary = CandidateMatchSettings::vocabulary();
        $roleFields = array('recent_title', 'sought_title', 'previous_titles', 'employment');
        $result = array();
        $this->relatedTitles = array();
        if ($this->titles)
        {
            $result['title'] = array($this->titles, $roleFields);
            $related = array();
            foreach ($roles as $role)
            {
                if (isset($vocabulary['related'][$role]))
                {
                    foreach ($vocabulary['related'][$role] as $alternative)
                    {
                        $related = array_merge($related, CandidateMatchCriteria::variants('roles', $alternative));
                    }
                }
            }
            if ($related)
            {
                $this->relatedTitles = array_unique(array_diff(
                    array_map(array('CandidateMatchCriteria', 'normalize'), $related), $this->titles));
                $result['related'] = array($this->relatedTitles, $roleFields);
            }
        }
        $terms = array('skills' => array(), 'qualifications' => array());
        $uncatalogued = array();
        foreach ($this->requirements + $this->desired as $item)
        {
            $terms[$item['kind']] = array_merge($terms[$item['kind']], $item['variants']);
            if (!$item['classified'])
            {
                $uncatalogued = array_merge($uncatalogued, $item['variants']);
            }
        }
        if ($terms['skills'])
        {
            $result['skills'] = array($terms['skills'], array('structured_skills', 'skills', 'employment'));
        }
        if ($terms['qualifications'])
        {
            $result['qualifications'] = array($terms['qualifications'],
                array('qualifications', 'structured_qualifications', 'structured_skills'));
        }

        $sector = CandidateMatchCriteria::searchTerm($this->criteria['sector']);
        if ($sector !== '')
        {
            $terms = CandidateMatchCriteria::choiceTerms($this->criteria['sector'], 4);
            foreach (CandidateMatchCriteria::known('sectors', $sector) as $industry)
            {
                $terms = array_merge($terms, CandidateMatchCriteria::variants('sectors', $industry));
            }
            $result['sector'] = array($terms, array('sectors', 'employment'));
        }

        $keywords = CandidateMatchCriteria::choiceTerms($this->criteria['keywords'], 8);
        // Prefer meaningful phrases for known roles. Keep word-level recall for unfamiliar titles.
        $text = array_merge($keywords, $uncatalogued, $roles ? $this->titles : $this->titleTerms);
        $this->searchPhrases = array_unique(array_merge($this->titles, $text, array_keys($this->requirements + $this->desired)));
        if ($text)
        {
            $result['text'] = array(array_unique($text), array('cv_text', 'employment', 'sought_title', 'recent_title', 'previous_titles', 'structured_skills'));
        }
        return $result;
    }

    private function eligibleRows($ids, $details)
    {
        $distance = $this->origin ? PostcodeCoordinates::distanceSQL($this->origin) : 'NULL';
        $criteria = $this->criteria;
        $where = ' WHERE COALESCE(c.is_admin_hidden,0)=0';
        if (is_array($ids))
        {
            $where .= ' AND c.candidate_id IN (' . implode(',', array_map('intval', $ids)) . ')';
        }
        if ($criteria['status'] !== 'any')
        {
            $where .= ' AND COALESCE(c.is_active,1)=' . ($criteria['status'] === 'active' ? '1' : '0');
        }
        $validDate = "c.date_available > '1900-01-01'";
        if ($criteria['availability'] === 'now')
        {
            $where .= ' AND ' . $validDate . ' AND c.date_available < CURDATE() + INTERVAL 1 DAY';
        }
        elseif ($criteria['availability'] === 'future')
        {
            $where .= ' AND ' . $validDate . ' AND c.date_available >= CURDATE() + INTERVAL 1 DAY';
        }
        elseif ($criteria['availability'] === 'unknown')
        {
            $where .= ' AND (c.date_available IS NULL OR NOT (' . $validDate . '))';
        }
        if ($this->radius !== null)
        {
            $where .= ' AND ' . $distance . ' <= ' . sprintf('%.6F', $this->radius);
        }

        $select = 'SELECT c.candidate_id, c.is_admin_hidden AS isAdminHidden, c.key_skills,
            COALESCE(c.is_active,1) AS is_active, p.recent_title, p.previous_titles, p.skills,
            p.fingerprint AS cv_profile, '
            . CandidateMatchProfile::extraFieldSQL($this->db, 'CANDIDATE_DISCOVERY_TITLE_FIELD', DATA_ITEM_CANDIDATE, 'c.candidate_id', ', ')
            . ' AS sought_title, '
            . CandidateMatchProfile::extraFieldSQL($this->db, 'CANDIDATE_DISCOVERY_EDUCATION_FIELD', DATA_ITEM_CANDIDATE, 'c.candidate_id', ', ')
            . ' AS education, ' . $distance . ' AS distance_miles';
        if ($this->needsQualifications || $details)
        {
            $select .= ', p.evidence';
        }
        if ($details)
        {
            $select .= ', c.first_name, c.last_name, c.city, c.state,
                CASE WHEN ' . $validDate . ' THEN c.date_available END AS date_available, p.cv_text, '
                . CandidateMatchProfile::extraFieldSQL($this->db, 'CANDIDATE_DISCOVERY_AVAILABILITY_FIELD', DATA_ITEM_CANDIDATE, 'c.candidate_id', ', ')
                . " AS availability_text,
                (SELECT a.attachment_id FROM attachment a WHERE a.data_item_id=c.candidate_id
                    AND a.data_item_type=" . DATA_ITEM_CANDIDATE . " AND a.resume=1
                    AND COALESCE(a.profile_image,0)=0 AND COALESCE(a.content_type,'')<>'catsbackup'
                    ORDER BY (COALESCE(LENGTH(TRIM(a.text)),0)>0) DESC, a.date_created DESC, a.attachment_id DESC LIMIT 1) AS resume_id,
                (SELECT COALESCE(s.short_description, 'In pipeline') FROM candidate_joborder j
                    LEFT JOIN candidate_joborder_status s ON s.candidate_joborder_status_id=j.status
                    WHERE j.joborder_id=" . $this->jobID . ' AND j.candidate_id=c.candidate_id
                    ORDER BY j.candidate_joborder_id DESC LIMIT 1) AS pipeline_status';
        }
        $sql = $select . ' FROM candidate c' . CandidateMatchProfile::joinSQL();
        if ($this->origin)
        {
            $sql .= PostcodeCoordinates::joinSQL($this->db, 'c', $this->origin['country']);
        }
        $sql .= $where;
        $this->query($sql);
        return array_filter($this->db->getAllAssoc(), array('CandidateAuthorization', 'canAccessCandidateRecord'));
    }

    private function score($row, $hits, $details)
    {
        $hadHit = (bool) $hits;
        $stale = $hadHit && $hits['fingerprint'] !== (string) $row['cv_profile'];
        $hits = $stale ? array() : ($hits['weights'] ?? array());
        $weights = CandidateMatchSettings::signalWeights();
        $points = 0.0;
        $evidence = $missing = array();
        $profileEvidence = isset($row['evidence']) ? json_decode($row['evidence'], true) : null;
        $claims = isset($profileEvidence['qualification_claims']) && is_array($profileEvidence['qualification_claims'])
            ? $profileEvidence['qualification_claims'] : array();
        $roleKind = '';
        $related = '';
        if ($stale || ($hits && !$row['cv_profile']) || isset($hits['related']))
        {
            $profileText = CandidateMatchCriteria::normalize($row['sought_title'] . ' ' . $row['key_skills'] . ' ' . $row['education']);
            $related = $this->matchNormalized($profileText, $this->relatedTitles);
            if (($stale || !$row['cv_profile']) && $related === '' &&
                $this->matchNormalized($profileText, $this->searchPhrases) === '')
            {
                // A stale CV-only Sphinx hit is insufficient when its profile is no longer eligible.
                return null;
            }
        }
        foreach (array('recent_title' => 'recent', 'previous_titles' => 'history', 'sought_title' => 'sought') as $field => $kind)
        {
            $matchedTitle = $this->matchAny($row[$field], $this->titles);
            if ($matchedTitle !== '')
            {
                $points += $weights[$kind];
                $roleKind = $kind;
                $labels = array('recent' => 'Recent CV role', 'sought' => 'Position sought on profile', 'history' => 'Previous CV role');
                $role = $this->displayRole($row, $field, $details ? $profileEvidence : null);
                $evidence[] = $labels[$kind] . ' · ' . $role;
                break;
            }
        }
        if ($roleKind === '' && isset($hits['related']))
        {
            $evidence[] = $related !== '' ? 'Related role · ' . $related : 'Related occupational terms in CV roles';
        }

        $sources = array();
        $sources['structured'] = CandidateMatchCriteria::normalize($row['key_skills']);
        $sources['education'] = CandidateMatchCriteria::normalize($row['education']);
        $sources['skills'] = CandidateMatchCriteria::normalize($row['skills']);
        $confirmed = 0;
        $desirablePoints = 0;
        $genericDesirable = CandidateMatchSettings::genericDesirableTerms();
        foreach ($this->requirements + $this->desired as $term => $item)
        {
            $reported = $this->matchNormalized($sources['structured'], $item['variants']);
            $education = false;
            if ($item['kind'] === 'qualifications')
            {
                $education = $this->matchNormalized($sources['education'], $item['variants']);
                $profileState = $reported ? CandidateQualificationEvidence::fromProfile($row['key_skills'], $item['variants'], $this->today) : '';
                $educationState = $education ? CandidateQualificationEvidence::fromProfile($row['education'], $item['variants'], $this->today) : '';
                $cvState = CandidateQualificationEvidence::fromCV($claims, $term, $this->today);
                $blocked = in_array('unconfirmed', array($profileState, $educationState, $cvState), true);
                $reported = !$blocked && $profileState === 'stated';
                $education = !$blocked && $educationState === 'stated';
                $inCV = !$blocked && $cvState === 'stated';
            }
            else
            {
                $inCV = $this->matchNormalized($sources['skills'], $item['variants']);
            }
            if ($reported || $inCV || $education)
            {
                $required = isset($this->requirements[$term]);
                ++$confirmed;
                $credit = $reported || $education ? $weights['structuredSkill'] : $weights['cvSkill'];
                if ($required)
                {
                    $points += $credit + $weights['req'];
                }
                else
                {
                    $desirablePoints += in_array($term, $genericDesirable, true)
                        ? min($credit, $weights['genericDesirable']) : $credit;
                }
                $source = $education ? 'Profile education' : ($reported ? 'Profile key skills'
                    : ($item['kind'] === 'qualifications' ? 'CV qualification claim' : 'CV skills evidence'));
                $evidence[] = $source . ' · ' . $term;
            }
            elseif (isset($this->requirements[$term]))
            {
                $missing[] = $term;
            }
        }
        $experienced = $roleKind === 'recent' || $roleKind === 'history';
        if ($this->criteria['mode'] === 'strict' && ($missing || (!$this->requirements && $this->titles && !$experienced)))
        {
            return null;
        }
        $points += min($desirablePoints, $weights['desirableCap']);
        $roleHint = 0.0;
        if ($roleKind === '')
        {
            $roleHint = max(isset($hits['title']) ? $hits['title'] * $weights['title'] : 0,
                isset($hits['related']) ? $hits['related'] * $weights['related'] : 0);
            $points += $roleHint;
        }
        if (isset($hits['sector']))
        {
            $points += $hits['sector'] * $weights['sector'];
            $evidence[] = 'Industry terms match';
        }
        // Indexed repetitions widen recall. Award wording credit only when stronger evidence is absent.
        if ($roleKind === '' && $roleHint <= 0 && !$confirmed &&
            (isset($hits['text']) || isset($hits['skills']) || isset($hits['qualifications'])))
        {
            $points += max(isset($hits['text']) ? $hits['text'] * $weights['text'] : 0,
                max(isset($hits['skills']) ? $hits['skills'] : 0, isset($hits['qualifications']) ? $hits['qualifications'] : 0) * $weights['hint']);
            $phrases = array();
            if (!empty($row['cv_text']))
            {
                $cvText = CandidateMatchCriteria::normalize($row['cv_text']);
                foreach ($this->searchPhrases as $phrase)
                {
                    if (CandidateMatchCriteria::contains($cvText, $phrase))
                    {
                        $phrases[] = $phrase;
                    }
                }
            }
            $evidence[] = $phrases ? 'CV wording · ' . implode(', ', array_slice($phrases, 0, 4))
                : 'Keyword or phrase match in indexed text';
        }
        if ($row['distance_miles'] !== null &&
            ($this->radius !== null || empty($this->criteria['postcodeSource']) || $this->criteria['postcodeSource'] !== 'company'))
        {
            $distance = (float) $row['distance_miles'];
            $points += $weights['distance'] / (1 + ($distance / (float) ($this->radius ?: CandidateMatchSettings::DEFAULT_RADIUS)));
        }
        $exactScore = 100 * (1 - exp(-$points / 55));
        $score = (int) round($exactScore);
        if ($score < (int) $this->criteria['minimum'])
        {
            return null;
        }
        if ($missing)
        {
            $tier = 0;
            $label = 'Requirements unconfirmed';
        }
        elseif ($experienced)
        {
            $tier = 3;
            $label = 'Direct match';
        }
        elseif ($roleKind === 'sought' || isset($hits['related']))
        {
            $tier = 2;
            $label = $roleKind === 'sought' ? 'Position sought matches' : 'Related experience';
        }
        else
        {
            $tier = 1;
            $label = $confirmed ? 'Skills match' : ($hits ? 'Review evidence'
                : ($row['distance_miles'] !== null ? 'Geographic match' : 'Profile match'));
        }
        $roleOrder = array('recent' => 3, 'history' => 2, 'sought' => 1, '' => 0);
        return array(
            'score' => $score, 'exactScore' => $exactScore, 'label' => $label, 'tier' => $tier,
            'requiredCount' => count($this->requirements) - count($missing), 'rolePriority' => $roleOrder[$roleKind],
            'evidence_labels' => $evidence, 'unconfirmed' => $missing
        );
    }

    private function displayRole($row, $field, $profileEvidence)
    {
        if ($field !== 'sought_title' && isset($profileEvidence['titles']) && is_array($profileEvidence['titles']))
        {
            foreach ($profileEvidence['titles'] as $title)
            {
                if ($this->matchAny($title['label'], $this->titles) !== '' &&
                    ($field !== 'recent_title' || $title['label'] === $row['recent_title']))
                {
                    return CandidateMatchCriteria::clean($title['label'], 95)
                        . ($title['dates'] ? ' (' . implode('–', $title['dates']) . ')' : '');
                }
            }
        }
        return CandidateMatchCriteria::clean($row[$field], 110);
    }

    private function matchAny($value, $terms)
    {
        return $this->matchNormalized(CandidateMatchCriteria::normalize($value), $terms);
    }

    private function matchNormalized($text, $terms)
    {
        foreach ($terms as $term)
        {
            if (CandidateMatchCriteria::contains($text, $term))
            {
                return $term;
            }
        }
        return '';
    }

    private function query($sql)
    {
        if ($this->db->query($sql, true) === false)
        {
            throw new RuntimeException('The candidate search could not read its database data. Check the discovery schema and try again.');
        }
    }
}

<?php
require_once __DIR__ . '/CandidateMatchSettings.php';
require_once __DIR__ . '/PostcodeCoordinates.php';
require_once __DIR__ . '/CandidateContactHistory.php';

class CandidateMatchCriteria
{
    public static function fromJob($job, $extra, $input)
    {
        $description = html_entity_decode(strip_tags(preg_replace('/<(?:br\b[^>]*|\/(?:p|li|div|h[1-6]))>/i', "\n",
            ($job['description'] ?? ''))), ENT_QUOTES, 'UTF-8');
        $required = $desired = $reviewRequirements = array();
        $section = '';
        foreach (preg_split('/[\r\n.;]+/', $description) as $line)
        {
            if (preg_match('/^\s*(essential(?: requirements| criteria| qualifications| skills)?|(?:minimum |mandatory )?requirements|'
                . 'mandatory(?: qualifications| skills)?|required (?:qualifications|skills)|'
                . 'desirable(?: requirements| criteria| qualifications| skills)?|preferred(?: qualifications| skills)?|'
                . 'nice to have|(?:job )?(?:duties|responsibilities)|benefits|about (?:us|the role)|contact)\s*(?::\s*(.*)|$)/i', $line, $heading))
            {
                $section = preg_match('/^(?:essential|mandatory|minimum|requirements|required)/i', $heading[1]) ? 'required' : 'other';
                $line = isset($heading[2]) ? $heading[2] : '';
            }
            $found = self::requirementTerms($line);
            $mandatory = ($section === 'required' ||
                preg_match('/\b(?:must have|must hold|we require|required|essential|mandatory)\b/i', $line)) &&
                !preg_match('/\b(?:not|without|required if|preferred|desirable|beneficial|optional)\b/i', $line);
            if (!$found)
            {
                if ($mandatory && self::normalize($line) !== '')
                {
                    $reviewRequirements[trim($line)] = 'No recognised skill or qualification in this wording';
                }
                continue;
            }
            if ($mandatory && preg_match('/\bor\b/i', $line))
            {
                foreach (preg_split('/\bor\b/i', $line) as $alternative)
                {
                    if (count($found) !== 1 || self::requirementTerms($alternative) !== $found)
                    {
                        $mandatory = false;
                        $reviewRequirements[trim($line)] = 'Check which alternatives satisfy this requirement';
                        break;
                    }
                }
            }
            if ($mandatory)
            {
                $required = array_merge($required, $found);
            }
            else
            {
                $desired = array_merge($desired, $found);
            }
        }
        $required = array_slice(array_values(array_unique($required)), 0, 10);
        $desired = array_slice(array_values(array_diff(array_unique($desired), $required)), 0, 12);

        $country = PostcodeCoordinates::country($job['country'] ?? '') ?: PostcodeCoordinates::defaultCountry();
        $unit = defined('POSTCODE_SEARCH_UNIT') && POSTCODE_SEARCH_UNIT === 'km' ? 'km' : 'mi';
        $postcode = '';
        $postcodeSource = '';
        if (defined('POSTCODE_SEARCH_ENABLED') && POSTCODE_SEARCH_ENABLED)
        {
            if ($country === 'GB')
            {
                $postcode = self::postcodeIn($job['title'] . ' ' . ($job['city'] ?? ''));
                $postcodeSource = $postcode ? 'job' : '';
                if (!$postcode)
                {
                    foreach (preg_split('/[\r\n;]+|(?<=[.!?])\s+/', $description) as $line)
                    {
                        if (preg_match('/^\s*[\x{2022}-]?\s*(?:worksite|(?:job |work )?location|site address|place of work)\b/iu', $line)
                            && ($postcode = self::postcodeIn($line)))
                        {
                            $postcodeSource = 'description';
                            break;
                        }
                    }
                }
            }
            if (!$postcode)
            {
                $country = PostcodeCoordinates::country($extra['company_country'] ?? '') ?: $country;
                $postcode = PostcodeCoordinates::normalize($extra['company_zip'] ?? '', $country);
                $postcodeSource = $postcode ? 'company' : '';
            }
        }

        $sectors = self::known('sectors', $description);
        $defaults = array(
            'title' => self::clean($job['title'], 160),
            'required' => implode(', ', $required),
            'desirable' => implode(', ', $desired),
            'keywords' => '',
            'sector' => self::clean(!empty($extra['sector']) ? $extra['sector'] : implode(', ', array_slice($sectors, 0, 2)), 100),
            'postcode' => $postcode ? PostcodeCoordinates::displayPostcode($postcode, $country) : '',
            'country' => $country,
            'unit' => $unit,
            'radius' => $postcode && $postcodeSource !== 'company'
                ? ($unit === 'km' ? (string) round(CandidateMatchSettings::DEFAULT_RADIUS * PostcodeCoordinates::KM_PER_MILE, 3)
                    : CandidateMatchSettings::DEFAULT_RADIUS) : '',
            'status' => 'active',
            'availability' => 'any',
            'freshness' => 'any',
            'sort' => 'relevance',
            'mode' => 'broad',
            'minimum' => '0',
            'reviewed' => '0'
        );
        $limits = array('title' => 160, 'required' => 500, 'desirable' => 500, 'keywords' => 240,
            'sector' => 100, 'postcode' => 24, 'country' => 8, 'unit' => 4, 'radius' => 12, 'status' => 12, 'availability' => 12,
            'freshness' => 12, 'sort' => 12, 'mode' => 10, 'minimum' => 3, 'reviewed' => 1);
        foreach ($limits as $key => $limit)
        {
            if (isset($input[$key]) && is_string($input[$key]))
            {
                $defaults[$key] = self::clean($input[$key], $limit);
            }
        }
        $defaults['country'] = PostcodeCoordinates::country($defaults['country']);
        $defaults['unit'] = $defaults['unit'] === 'km' ? 'km' : 'mi';
        $enteredPostcode = PostcodeCoordinates::normalize($defaults['postcode'], $defaults['country']);
        $defaults['postcodeSource'] = !$enteredPostcode ? '' : ($enteredPostcode === $postcode && $defaults['country'] === $country ? $postcodeSource : 'entered');
        $defaults['requirementReview'] = $defaults['required'] === implode(', ', $required) ? $reviewRequirements : array();
        $defaults['status'] = in_array($defaults['status'], array('active', 'inactive', 'any'), true) ? $defaults['status'] : 'active';
        $defaults['availability'] = in_array($defaults['availability'], array('now', 'future', 'unknown', 'any'), true)
            ? $defaults['availability'] : 'any';
        $defaults['freshness'] = array_key_exists($defaults['freshness'], CandidateContactHistory::freshnessOptions())
            ? $defaults['freshness'] : 'any';
        $defaults['sort'] = in_array($defaults['sort'], array('relevance', 'distance', 'contact'), true)
            ? $defaults['sort'] : 'relevance';
        $defaults['mode'] = $defaults['mode'] === 'strict' ? 'strict' : 'broad';
        $defaults['minimum'] = (string) min(100, max(0, (int) $defaults['minimum']));
        $defaults['reviewed'] = $defaults['reviewed'] === '1' ? '1' : '0';
        return $defaults;
    }

    private static function requirementTerms($line)
    {
        $qualifications = self::known('qualifications', $line);
        $skillsText = self::normalize($line);
        foreach ($qualifications as $qualification)
        {
            foreach (self::variants('qualifications', $qualification) as $alias)
            {
                $skillsText = preg_replace('~(?<![\pL\pN])' . preg_quote(self::normalize($alias), '~') . '(?![\pL\pN])~u', ' ', $skillsText);
            }
        }
        return array_values(array_unique(array_merge($qualifications, self::known('skills', $skillsText))));
    }

    private static function postcodeIn($text)
    {
        if (preg_match_all('/\b(?:[A-Z]{1,2}[0-9][A-Z0-9]?\s*[0-9][A-Z]{2}|GIR\s*0AA)\b/i', $text, $matches))
        {
            foreach ($matches[0] as $raw)
            {
                $postcode = PostcodeCoordinates::normalize($raw, 'GB');
                if ($postcode)
                {
                    return $postcode;
                }
            }
        }
        return false;
    }

    public static function normalize($value)
    {
        $value = mb_strtolower((string) $value, 'UTF-8');
        return trim(preg_replace('/[^\pL\pN+#&]+/u', ' ', $value) ?? '');
    }

    public static function contains($text, $term)
    {
        return $term !== '' && strpos(' ' . $text . ' ', ' ' . $term . ' ') !== false;
    }

    public static function clean($value, $limit)
    {
        $value = html_entity_decode(strip_tags((string) $value), ENT_QUOTES, 'UTF-8');
        return trim(mb_substr(preg_replace('/[[:cntrl:]]/', ' ', $value), 0, $limit, 'UTF-8'));
    }

    public static function known($group, $text)
    {
        static $normalised = array();
        if (!isset($normalised[$group]))
        {
            $vocabulary = CandidateMatchSettings::vocabulary();
            foreach ($vocabulary[$group] as $canonical => $aliases)
            {
                $normalised[$group][$canonical] = array_map(array(__CLASS__, 'normalize'), array_merge(array($canonical), $aliases));
            }
        }
        $text = self::normalize($text);
        $terms = array();
        foreach ($normalised[$group] as $canonical => $aliases)
        {
            foreach ($aliases as $alias)
            {
                if (self::contains($text, $alias))
                {
                    $terms[] = $canonical;
                    break;
                }
            }
        }
        return $terms;
    }

    public static function variants($group, $term)
    {
        $vocabulary = CandidateMatchSettings::vocabulary();
        return isset($vocabulary[$group][$term]) ? array_merge(array($term), $vocabulary[$group][$term]) : array($term);
    }

    public static function roleKeys($title)
    {
        $best = array();
        $length = 0;
        foreach (self::known('roles', $title) as $role)
        {
            foreach (self::variants('roles', $role) as $variant)
            {
                $variant = self::normalize($variant);
                $size = mb_strlen($variant, 'UTF-8');
                if ($size >= $length && self::contains($title, $variant))
                {
                    $best = $size > $length ? array($role) : array_merge($best, array($role));
                    $length = $size;
                }
            }
        }
        return array_values(array_unique($best));
    }

    public static function choiceTerms($value, $limit)
    {
        $terms = array();
        foreach (preg_split('/[,;\r\n]+/', $value) as $part)
        {
            $part = self::searchTerm($part);
            if ($part !== '')
            {
                $terms[] = $part;
            }
        }
        return array_slice(array_values(array_unique($terms)), 0, $limit);
    }

    /** Only occupational text is eligible as a ranking signal. */
    public static function searchTerm($value)
    {
        $value = self::normalize(self::clean($value, 130));
        if (preg_match('/\b(?:date of birth|national insurance|ethnicity|religion|gender|marital status|sexual orientation|'
            . 'nationality|citizenship|female|male|disabled|disability|pregnan\w*|sex|race|age|aged|dob|christian|muslim|'
            . 'jewish|hindu|sikh|buddhist|asthma|diabetes|autis\w*|adhd|gay|lesbian|transgender)\b/u', $value))
        {
            return '';
        }
        return preg_match('/^\d+$/', $value) ? '' : $value;
    }

    public static function titleWords($value)
    {
        $stop = array('a', 'an', 'and', 'the', 'for', 'with', 'in', 'to', 'or', 'of', 'at', 'work', 'role', 'job',
            'temporary', 'permanent', 'full', 'part', 'time', 'contract', 'staff', 'new', 'immediate',
            'required', 'urgent', 'vacancy', 'position', 'experienced', 'senior', 'junior',
            'various', 'general', 'talent', 'pool', 'tba', 'tbc', 'unknown');
        $words = array();
        foreach (explode(' ', self::searchTerm($value)) as $word)
        {
            if (strlen($word) >= 3 && !ctype_digit($word) && !in_array($word, $stop, true))
            {
                $words[] = $word;
            }
        }
        return array_slice(array_values(array_unique($words)), 0, 7);
    }
}

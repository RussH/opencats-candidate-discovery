<?php
require_once __DIR__ . '/CandidateMatchCriteria.php';

/** Interpret qualification claims without treating a keyword mention as a credential. */
class CandidateQualificationEvidence
{
    public static function fromProfile($text, $variants, $today)
    {
        $rules = CandidateMatchSettings::vocabulary()['qualification_rules'];
        $clauses = preg_split('~' . $rules['clauses'] . '|,\s*|\R~iu', (string) $text);
        if (!$clauses)
        {
            return '';
        }
        $stated = '';
        foreach ($clauses as $index => $clause)
        {
            $next = isset($clauses[$index + 1]) ? $clauses[$index + 1] : '';
            $followUp = preg_match('~' . $rules['follow_up'] . '~iu', $next) ? $next : '';
            if (!self::mentions($clause, $variants))
            {
                continue;
            }
            if ($followUp !== '' && !self::mentions($followUp, $variants) &&
                CandidateMatchCriteria::known('qualifications', $followUp))
            {
                $followUp = '';
            }
            $claim = $clause . ' ' . $followUp;
            if (preg_match('~' . $rules['negative'] . '~iu', $claim))
            {
                return 'unconfirmed';
            }
            $validUntil = '';
            if (preg_match('~' . $rules['expiry'] . '~iu', $claim, $marker, PREG_OFFSET_CAPTURE))
            {
                $dateText = substr($claim, $marker[0][1] + strlen($marker[0][0]));
                $validUntil = self::expiryDate($dateText);
                if ($validUntil === '' || $validUntil < $today)
                {
                    return 'unconfirmed';
                }
            }
            if ($validUntil !== '' || preg_match('~' . $rules['positive'] . '~iu', $clause))
            {
                $stated = 'stated';
            }
        }
        return $stated;
    }

    public static function fromCV($claims, $term, $today)
    {
        if (!isset($claims[$term]['status']))
        {
            return '';
        }
        $claim = $claims[$term];
        if ($claim['status'] !== 'stated' || (isset($claim['valid_until']) && $claim['valid_until'] < $today))
        {
            return 'unconfirmed';
        }
        return 'stated';
    }

    private static function mentions($clause, $variants)
    {
        $text = CandidateMatchCriteria::normalize($clause);
        foreach ($variants as $variant)
        {
            if (CandidateMatchCriteria::contains($text, $variant))
            {
                return true;
            }
        }
        return false;
    }

    private static function expiryDate($text)
    {
        if (!preg_match('~\b(?:20\d{2}-\d{1,2}-\d{1,2}|\d{1,2}[/-]\d{1,2}[/-]20\d{2}|'
            . '\d{1,2}\s+[A-Za-z]{3,9}\s+20\d{2}|[A-Za-z]{3,9}\s+20\d{2}|\d{1,2}/20\d{2})\b~', $text, $match))
        {
            return '';
        }
        foreach (array('Y-n-j', 'j/n/Y', 'j-n-Y', 'j M Y', 'j F Y', 'M Y', 'F Y', 'n/Y') as $format)
        {
            $date = DateTimeImmutable::createFromFormat('!' . $format, $match[0]);
            $errors = DateTimeImmutable::getLastErrors();
            if ($date && (!$errors || (!$errors['error_count'] && !$errors['warning_count'])))
            {
                return strpos($format, 'j') === false ? $date->modify('last day of this month')->format('Y-m-d') : $date->format('Y-m-d');
            }
        }
        return '';
    }
}

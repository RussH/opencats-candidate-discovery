<?php

/** Recruiter-facing ranking defaults and supported terminology. */
class CandidateMatchSettings
{
    const DEFAULT_RADIUS = '30';
    const PAGE_SIZE = 25;
    const HIT_BATCH = 500;
    const SPHINX_PAGE_SIZE = 10000;
    // Contact can break a relevance tie. Set to zero to disable that preference.
    const FRESHNESS_WEIGHT = 1.0;

    public static function vocabularyPath()
    {
        return defined('CANDIDATE_DISCOVERY_DICTIONARY') ? CANDIDATE_DISCOVERY_DICTIONARY
            : __DIR__ . '/candidate-match-terms.json';
    }

    public static function vocabulary()
    {
        static $vocabulary;
        if (!isset($vocabulary))
        {
            $vocabulary = json_decode(file_get_contents(self::vocabularyPath()), true);
            if (!is_array($vocabulary))
            {
                throw new RuntimeException('The candidate matching terminology file is invalid.');
            }
        }
        return $vocabulary;
    }

    public static function fieldWeights()
    {
        return array(
            'recent_title' => 18, 'sought_title' => 15, 'previous_titles' => 10,
            'structured_skills' => 14, 'skills' => 9, 'structured_qualifications' => 12, 'qualifications' => 11,
            'employment' => 6, 'sectors' => 5, 'cv_text' => 2
        );
    }

    public static function signalWeights()
    {
        return array('title' => 12, 'related' => 14, 'hint' => 3, 'sector' => 7, 'text' => 8,
            'distance' => 5, 'sought' => 22, 'recent' => 49, 'history' => 35,
            'structuredSkill' => 8, 'cvSkill' => 5, 'req' => 3, 'genericDesirable' => 3,
            'desirableCap' => 16);
    }

    public static function genericDesirableTerms()
    {
        return array('excel', 'microsoft office', 'data entry', 'customer service', 'manual handling', 'health and safety');
    }
}

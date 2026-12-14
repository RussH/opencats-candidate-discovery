<?php
require_once __DIR__ . '/ActivityEntries.php';

/** Candidate activity dates from the native activity log. */
class CandidateContactHistory
{
    // These types record a communication channel or event, with no reliable outcome.
    private static $unclassified = array(
        ACTIVITY_EMAIL => 'Email',
        ACTIVITY_MEETING => 'Meeting',
        ACTIVITY_CALL_MISSED => 'Missed call'
    );

    private $db;

    public function __construct($db)
    {
        $this->db = $db;
    }

    public static function freshnessOptions()
    {
        return array(
            'any' => 'Any contact age',
            '30' => 'Within 30 days',
            '90' => '31–90 days',
            '180' => '91–180 days',
            '365' => '181–365 days',
            'historic' => 'Over 365 days',
            'unknown' => 'Unknown or never contacted'
        );
    }

    public static function freshness($days)
    {
        if ($days === null)
        {
            return 'unknown';
        }
        foreach (array(30, 90, 180, 365) as $upper)
        {
            if ($days <= $upper)
            {
                return (string) $upper;
            }
        }
        return 'historic';
    }

    public static function freshnessBonus($days, $weight)
    {
        $band = self::freshness($days);
        $fractions = array('30' => 1, '90' => 0.75, '180' => 0.5, '365' => 0.25);
        return isset($fractions[$band]) ? $weight * $fractions[$band] : 0.0;
    }

    public function confirmedDates($candidateIDs, $today)
    {
        $dates = array();
        $today = $this->db->makeQueryString($today);
        foreach (array_chunk($candidateIDs, 10000) as $batch)
        {
            $sql = 'SELECT a.data_item_id AS candidate_id, MAX(a.date_occurred) AS last_contact,
                DATEDIFF(' . $today . ', MAX(a.date_occurred)) AS contact_days'
                . $this->where($batch) . ' AND a.type=' . ACTIVITY_CALL_TALKED
                . ' GROUP BY a.data_item_id';
            foreach ($this->rows($sql) as $row)
            {
                $dates[(int) $row['candidate_id']] = $row;
            }
        }
        return $dates;
    }

    public function summarize($candidateIDs, $today)
    {
        $history = array();
        $today = $this->db->makeQueryString($today);
        $outcomeUnknown = implode(',', array_keys(self::$unclassified));
        $lastContact = 'MAX(CASE WHEN a.type=' . ACTIVITY_CALL_TALKED . ' THEN a.date_occurred END)';
        foreach (array_chunk($candidateIDs, 1000) as $batch)
        {
            $sql = 'SELECT a.data_item_id AS candidate_id,
                MAX(a.date_occurred) AS last_activity,
                ' . $lastContact . ' AS last_contact,
                DATEDIFF(' . $today . ', ' . $lastContact . ') AS contact_days,
                MAX(CASE WHEN a.type IN (' . ACTIVITY_CALL . ',' . ACTIVITY_CALL_LVM . ')' . ' THEN a.date_occurred END) AS last_attempt,
                MAX(CASE WHEN a.type IN (' . $outcomeUnknown . ')
                    THEN CONCAT(a.date_occurred, LPAD(a.activity_id, 10, 0), LPAD(a.type, 3, 0)) END) AS unclassified_event'
                . $this->where($batch) . ' GROUP BY a.data_item_id';
            foreach ($this->rows($sql) as $row)
            {
                $event = $row['unclassified_event'];
                $history[(int) $row['candidate_id']] = array(
                    'last_activity' => $row['last_activity'],
                    'last_contact' => $row['last_contact'],
                    'contact_days' => $row['contact_days'] === null ? null : (int) $row['contact_days'],
                    'last_attempt' => $row['last_attempt'],
                    'last_unclassified' => $event === null ? null : substr($event, 0, 19),
                    'unclassified_type' => $event === null ? null : self::$unclassified[(int) substr($event, -3)]
                );
            }
        }
        return $history;
    }

    private function where($candidateIDs)
    {
        return ' FROM activity a WHERE a.data_item_type=' . DATA_ITEM_CANDIDATE
            . ' AND a.data_item_id IN (' . implode(',', array_map('intval', $candidateIDs)) . ')'
            . ' AND a.date_occurred > \'1900-01-01\' AND a.date_occurred <= NOW()';
    }

    private function rows($sql)
    {
        if ($this->db->query($sql, true) === false)
        {
            throw new RuntimeException('The candidate search could not read the activity log. Please try again.');
        }
        return $this->db->getAllAssoc();
    }
}

<?php

/** Shared database projection for indexing and current evidence checks. */
class CandidateMatchProfile
{
    public static function extraFieldSQL($db, $setting, $itemType, $idColumn, $separator)
    {
        $field = defined($setting) ? constant($setting) : '';
        if ($field === '')
        {
            return "''";
        }
        return '(SELECT GROUP_CONCAT(DISTINCT NULLIF(TRIM(e.value), \'\') ORDER BY e.extra_field_id DESC SEPARATOR '
            . $db->makeQueryString($separator) . ') FROM extra_field e WHERE e.data_item_id=' . $idColumn
            . ' AND e.data_item_type=' . (int) $itemType . ' AND e.field_name=' . $db->makeQueryString($field) . ')';
    }

    public static function joinSQL()
    {
        $attachment = 'SELECT 1 FROM attachment a WHERE a.data_item_id=c.candidate_id'
            . ' AND a.data_item_type=' . DATA_ITEM_CANDIDATE . ' AND a.resume=1'
            . ' AND COALESCE(a.profile_image,0)=0 AND COALESCE(a.content_type,\'\')<>\'catsbackup\' AND ';
        return ' LEFT JOIN candidate_match_profile p ON p.candidate_id=c.candidate_id'
            . ' AND EXISTS (' . $attachment . 'a.attachment_id=p.primary_attachment_id'
            . ' AND UNHEX(SHA2(a.text,256))=p.primary_text_hash)'
            . ' AND (p.secondary_attachment_id IS NULL OR EXISTS (' . $attachment
            . 'a.attachment_id=p.secondary_attachment_id AND UNHEX(SHA2(a.text,256))=p.secondary_text_hash))'
            . ' AND NOT EXISTS (SELECT 1 FROM attachment a'
            . ' INNER JOIN attachment latest ON latest.attachment_id=p.primary_attachment_id'
            . ' WHERE a.data_item_id=c.candidate_id AND a.data_item_type=' . DATA_ITEM_CANDIDATE
            . ' AND a.resume=1 AND COALESCE(a.profile_image,0)=0 AND COALESCE(a.content_type,\'\')<>\'catsbackup\' AND LENGTH(TRIM(a.text))>0'
            . ' AND (a.date_created>latest.date_created OR (a.date_created=latest.date_created'
            . ' AND a.attachment_id>latest.attachment_id)) AND UNHEX(SHA2(a.text,256))<>p.primary_text_hash)';
    }
}

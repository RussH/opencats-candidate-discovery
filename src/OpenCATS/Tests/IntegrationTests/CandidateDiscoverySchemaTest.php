<?php

namespace OpenCATS\Tests\IntegrationTests;

final class CandidateDiscoverySchemaTest extends DatabaseTestCase
{
    public function testFreshInstallAndRevision396ProvideTheSameTables(): void
    {
        global $mySQLConnection;

        $before = $this->tableDefinitions($mySQLConnection);
        mysqli_query($mySQLConnection, 'DROP TABLE candidate_match_profile, postcode_coordinates');
        require_once LEGACY_ROOT . '/modules/install/Schema.php';
        $migrations = \CATSSchema::get();
        foreach (explode(';', $migrations[396]) as $sql)
        {
            if (trim($sql) !== '')
            {
                self::assertTrue(mysqli_query($mySQLConnection, $sql));
            }
        }
        self::assertSame($before, $this->tableDefinitions($mySQLConnection));

        mysqli_query($mySQLConnection, "INSERT INTO candidate (candidate_id, first_name) VALUES (900001, 'Synthetic')");
        mysqli_query($mySQLConnection, "INSERT INTO attachment (attachment_id, data_item_type, data_item_id, resume, text)
            VALUES (900001, 100, 900001, 1, 'Holds a forklift licence')");
        mysqli_query($mySQLConnection, "INSERT INTO candidate_match_profile
            (candidate_id, fingerprint, primary_attachment_id, primary_text_hash, previous_titles, skills,
            qualifications, sectors, employment, cv_text, evidence, refreshed_at)
            VALUES (900001, REPEAT('a',64), 900001, UNHEX(SHA2('Holds a forklift licence',256)), '', '', '', '', '', '', '{}', NOW())");
        require_once LEGACY_ROOT . '/constants.php';
        require_once LEGACY_ROOT . '/lib/CandidateMatchProfile.php';
        $sql = 'SELECT p.candidate_id FROM candidate c' . \CandidateMatchProfile::joinSQL() . ' WHERE c.candidate_id=900001';
        self::assertEquals(900001, mysqli_query($mySQLConnection, $sql)->fetch_row()[0]);

        mysqli_query($mySQLConnection, "UPDATE attachment SET text='Replacement' WHERE attachment_id=900001");
        self::assertNull(mysqli_query($mySQLConnection, $sql)->fetch_row()[0]);

        mysqli_query($mySQLConnection, 'DELETE FROM attachment WHERE attachment_id=900001');
        self::assertEquals(0, mysqli_query($mySQLConnection, 'SELECT COUNT(*) FROM candidate_match_profile')->fetch_row()[0]);
    }

    private function tableDefinitions(\mysqli $db): array
    {
        return array(
            mysqli_query($db, 'SHOW CREATE TABLE candidate_match_profile')->fetch_row()[1],
            mysqli_query($db, 'SHOW CREATE TABLE postcode_coordinates')->fetch_row()[1]
        );
    }
}

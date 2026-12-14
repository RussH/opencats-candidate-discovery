<?php

namespace OpenCATS\Tests\UnitTests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once LEGACY_ROOT . '/lib/CandidateQualificationEvidence.php';

final class CandidateDiscoveryTest extends TestCase
{
    public function testSuggestedRequirementsAndReview(): void
    {
        $criteria = \CandidateMatchCriteria::fromJob(
            array('title' => 'Warehouse Operative', 'city' => '', 'description' =>
                '<h2>Essential skills</h2><p>Forklift licence</p><p>Excel or SAP</p><p>Uncatalogued machinery skill</p>'
                . '<p>Desirable: manual handling</p>'),
            array(),
            array('mode' => 'strict')
        );

        self::assertSame('forklift licence', $criteria['required']);
        self::assertStringContainsString('manual handling', $criteria['desirable']);
        self::assertArrayHasKey('Excel or SAP', $criteria['requirementReview']);
        self::assertArrayHasKey('Uncatalogued machinery skill', $criteria['requirementReview']);
    }

    public static function claims(): array
    {
        return array(
            'affirmative' => array('Holds a forklift licence', 'stated'),
            'negated' => array('Does not hold a forklift licence', 'unconfirmed'),
            'expired' => array('Forklift licence expires 2020-10-01', 'unconfirmed'),
            'incomplete' => array('Working towards a forklift licence', 'unconfirmed'),
            'mention' => array('Discussed forklift licence with the trainer', ''),
            'third party' => array('Managed team with a forklift licence', 'unconfirmed'),
            'unparseable date' => array('Forklift licence expires next month', 'unconfirmed')
        );
    }

    #[DataProvider('claims')]
    public function testQualificationEvidence(string $text, string $expected): void
    {
        self::assertSame($expected, \CandidateQualificationEvidence::fromProfile(
            $text, array('forklift licence'), '2026-12-14'
        ));
    }

    public function testPostcodeCountryAndUnits(): void
    {
        self::assertSame('SW1A1AA', \PostcodeCoordinates::normalize('sw1a 1aa', 'GB'));
        self::assertSame('SW1A 1AA', \PostcodeCoordinates::displayPostcode('SW1A1AA', 'GB'));
        self::assertSame('', \PostcodeCoordinates::normalize('90210', 'GB'));
        self::assertSame('90210', \PostcodeCoordinates::normalize('90210', 'US'));
        self::assertSame('H2Y1C6', \PostcodeCoordinates::normalize('H2Y 1C6', 'CA'));
        self::assertEqualsWithDelta(10.0, \PostcodeCoordinates::radiusMiles('16.093', 'km'), 0.001);
    }

    public function testRejectsInvalidRadius(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        \PostcodeCoordinates::radiusMiles('500 OR 1=1', 'mi');
    }
}

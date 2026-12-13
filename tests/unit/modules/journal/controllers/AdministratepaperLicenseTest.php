<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use AdministratepaperController;
use Episciences_Acl;
use Episciences_Paper;
use Episciences_Review;
use PHPUnit\Framework\Attributes\DataProvider;
use unit\library\Episciences\Security\SecurityLogCaptureTrait;
use unit\modules\ControllerTestCase;
use unit\modules\support\DispatchResult;

require_once dirname(__DIR__, 3) . '/library/Episciences/Security/SecurityLogCaptureTrait.php';

/**
 * License of a paper changed by the journal staff (getlicenselistform, savespdxlicense):
 * the licenses allowed by the journal, the current license of the paper, papers of the current journal only.
 */
final class AdministratepaperLicenseTest extends ControllerTestCase
{
    use SecurityLogCaptureTrait;

    private const int DOCID = 12;
    private const int OTHER_RVID = 9999;
    private const string NOT_ALLOWED = "Échec de l'enregistrement de la licence : cette licence n'est pas autorisée par la revue.";

    #[\Override]
    public static function setUpBeforeClass(): void
    {
        self::loadController('journal', 'AdministratepaperController');
    }

    #[\Override]
    protected function setUp(): void
    {
        $this->db->recordPreparedStatements();
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
    }

    /**
     * A paper of the journal $rvid, which allows CC-BY-4.0 only
     *
     * @param string|null $savedCode SPDX code saved for the paper
     * @param string|null $repositoryLicense license URL read from the repository
     */
    private function givenPaper(?string $savedCode = null, ?string $repositoryLicense = null, int $rvid = RVID): void
    {
        $this->givenJournal([Episciences_Review::SETTING_LICENSES_ALLOWED => json_encode(['CC-BY-4.0'], JSON_THROW_ON_ERROR)]);
        $this->db->respondTo('/FROM `' . T_LICENSE . '`/', [['code' => 'CC-BY-2.0'], ['code' => 'CC-BY-4.0'], ['code' => 'MIT']]);
        $this->db->respondTo('/FROM `' . T_PAPER_LICENSE_CODE . '`/', $savedCode === null ? [] : [['code' => $savedCode]]);
        $this->db->respondTo('/FROM `' . T_PAPER_LICENCES . '`/', $repositoryLicense === null ? [] : [[
            'id' => 3,
            'docid' => self::DOCID,
            'licence' => $repositoryLicense,
            'source_id' => 1,
        ]]);
        $this->db->respondTo('/FROM `PAPERS`/', [[
            'DOCID' => self::DOCID,
            'PAPERID' => self::DOCID,
            'RVID' => $rvid,
            'VID' => 0,
            'SID' => 0,
            'UID' => 99,
            'STATUS' => Episciences_Paper::STATUS_ACCEPTED,
            'VERSION' => 1,
            'IDENTIFIER' => '0123.45678',
            'REPOID' => 2,
            'FLAG' => 'submitted',
            'WHEN' => '2026-01-01 00:00:00',
            'SUBMISSION_DATE' => '2026-01-01 00:00:00',
            'MODIFICATION_DATE' => '2026-01-01 00:00:00',
        ]]);
    }

    private function saveLicense(string $license): DispatchResult
    {
        return $this->dispatch(
            AdministratepaperController::class,
            'savespdxlicense',
            $this->xhrPostRequest(['docid' => (string)self::DOCID, 'license' => $license], true)
        );
    }

    /**
     * @return list<string> statements writing the license code of the paper
     */
    private function licenseCodeWrites(): array
    {
        $writes = array_filter(
            array_column($this->db->queries(), 'sql'),
            static fn(string $sql): bool => str_starts_with(ltrim($sql), 'INSERT') && str_contains($sql, T_PAPER_LICENSE_CODE)
        );

        return array_values($writes);
    }

    private function assertNothingWritten(): void
    {
        self::assertSame([], $this->db->inserts());
        self::assertSame([], $this->db->updates());
        self::assertSame([], $this->db->deletes());
        self::assertSame([], $this->licenseCodeWrites());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function currentLicenseSpellings(): iterable
    {
        yield 'as saved' => ['CC-BY-2.0'];
        yield 'in lower case' => ['cc-by-2.0'];
    }

    /**
     * The current license is offered by the form even when the journal no longer allows it
     */
    #[DataProvider('currentLicenseSpellings')]
    public function testCurrentLicenseSavedAgainIsAlreadySet(string $license): void
    {
        $this->givenPaper('CC-BY-2.0');

        $result = $this->saveLicense($license);

        self::assertSame(['warning' => 'La licence actuelle est déjà définie.'], $result->json());
        $this->assertNothingWritten();
    }

    public function testLicenseNotAllowedByTheJournalIsRefused(): void
    {
        $this->givenPaper();

        $result = $this->saveLicense('MIT');

        self::assertSame(['error' => self::NOT_ALLOWED], $result->json());
        $this->assertNothingWritten();
    }

    public function testRepositoryLicenseOfThePaperIsAcceptedInAnyCase(): void
    {
        $this->givenPaper(null, 'https://creativecommons.org/licenses/by/2.0/');

        $result = $this->saveLicense('cc-by-2.0');

        $answer = $result->json();
        self::assertIsArray($answer);
        self::assertArrayNotHasKey('error', $answer);
        self::assertArrayHasKey('href', $answer);
        self::assertCount(1, $this->licenseCodeWrites(), 'the license code of the paper is saved');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function licenseActions(): iterable
    {
        yield 'license form' => ['getlicenselistform'];
        yield 'license saving' => ['savespdxlicense'];
    }

    #[DataProvider('licenseActions')]
    public function testPaperOfAnotherJournalIsNotFound(string $action): void
    {
        $this->givenPaper('CC-BY-2.0', null, self::OTHER_RVID);

        $result = $this->dispatch(
            AdministratepaperController::class,
            $action,
            $this->xhrPostRequest(['docid' => (string)self::DOCID, 'license' => 'CC-BY-4.0'], true)
        );

        self::assertSame(404, $result->statusCode());
        self::assertFalse(isset($result->view->licenseCode), 'the license of the paper is not read');
        $this->assertNothingWritten();
    }
}

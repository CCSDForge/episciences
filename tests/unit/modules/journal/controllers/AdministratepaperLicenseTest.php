<?php

declare(strict_types=1);

namespace unit\modules\journal\controllers;

use AdministratepaperController;
use Episciences\Paper\Spdx\LicenseManager;
use Episciences\Security\AccessLog;
use Episciences_Acl;
use Episciences_Paper;
use Episciences_Review;
use PHPUnit\Framework\Attributes\DataProvider;
use unit\library\Episciences\Security\SecurityLogCaptureTrait;
use unit\modules\ControllerTestCase;
use unit\modules\support\DispatchResult;
use Zend_Controller_Action_HelperBroker;

require_once dirname(__DIR__, 3) . '/library/Episciences/Security/SecurityLogCaptureTrait.php';

/**
 * License of a paper changed by the journal staff (getlicenselistform, savespdxlicense):
 * the licenses allowed by the journal, the current license of the paper, papers of the current journal the user may manage.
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
        // The SPDX codes cached by an earlier test would replace the license table of these tests
        LicenseManager::clearCache();
        // Variables of the shared view are set by the form of an earlier test
        Zend_Controller_Action_HelperBroker::getStaticHelper('viewRenderer')->view?->clearVars();
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY]);
    }

    #[\Override]
    protected function tearDown(): void
    {
        // The license table of these tests is not left to the next ones
        LicenseManager::clearCache();
    }

    /**
     * A paper of the journal $rvid, which allows CC-BY-4.0 only
     *
     * @param string|null $savedCode SPDX code saved for the paper
     * @param string|null $repositoryLicense license URL read from the repository
     * @param string|null $defaultLicense default license of the journal
     */
    private function givenPaper(?string $savedCode = null, ?string $repositoryLicense = null, int $rvid = RVID, ?string $defaultLicense = null): void
    {
        $settings = [Episciences_Review::SETTING_LICENSES_ALLOWED => json_encode(['CC-BY-4.0'], JSON_THROW_ON_ERROR)];
        if ($defaultLicense !== null) {
            $settings[Episciences_Review::SETTING_LICENSE_DEFAULT] = $defaultLicense;
        }
        $this->givenJournal($settings);
        $this->db->respondTo('/FROM `' . T_LICENSE . '`/', [
            ['code' => 'CC-BY-2.0', 'name' => 'Creative Commons Attribution 2.0 Generic', 'recommended' => 1],
            ['code' => 'CC-BY-4.0', 'name' => 'Creative Commons Attribution 4.0 International', 'recommended' => 1],
            ['code' => 'MIT', 'name' => 'MIT License', 'recommended' => 0],
        ]);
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

    public function testSecretarySavesALicenseAllowedByTheJournal(): void
    {
        $this->givenPaper();

        $result = $this->saveLicense('CC-BY-4.0');

        self::assertSame(200, $result->statusCode());
        $json = $result->json();
        self::assertIsArray($json);
        self::assertArrayNotHasKey('error', $json);
        self::assertCount(1, $this->licenseCodeWrites(), 'the license code of the paper is saved');
    }

    public function testLicenseFormOffersTheCurrentLicenseOfThePaper(): void
    {
        $this->givenPaper('CC-BY-2.0');

        $result = $this->dispatch(
            AdministratepaperController::class,
            'getlicenselistform',
            $this->xhrPostRequest(['docid' => (string)self::DOCID], true)
        );

        self::assertSame(200, $result->statusCode());
        self::assertNotNull($result->view);
        self::assertSame(self::DOCID, $result->view->docId);
        self::assertSame('CC-BY-2.0', $result->view->licenseCode);
    }

    /**
     * A paper without license: the default license of the journal is pre-selected, not shown as its current license
     */
    public function testLicenseFormPreselectsTheDefaultLicenseApartFromTheCurrentOne(): void
    {
        $this->givenPaper(defaultLicense: 'MIT');

        $result = $this->dispatch(
            AdministratepaperController::class,
            'getlicenselistform',
            $this->xhrPostRequest(['docid' => (string)self::DOCID], true)
        );

        self::assertSame(200, $result->statusCode());
        self::assertNotNull($result->view);
        self::assertNull($result->view->licenseCode);
        self::assertSame('MIT', $result->view->defaultLicenseCode);
        self::assertMatchesRegularExpression('/<option value="MIT"[^>]*selected="selected"[^>]*>MIT License \\(MIT\\)<\/option>/', $result->body());
    }

    public function testLicenseCodeIsAText(): void
    {
        $this->givenPaper();

        $warnings = [];
        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = $message;
            return true;
        }, E_WARNING | E_NOTICE | E_USER_WARNING | E_USER_NOTICE | E_DEPRECATED);
        try {
            $result = $this->dispatch(
                AdministratepaperController::class,
                'savespdxlicense',
                $this->xhrPostRequest(['docid' => (string)self::DOCID, 'license' => ['CC-BY-4.0']], true)
            );
        } finally {
            restore_error_handler();
        }

        self::assertSame([], $warnings);

        self::assertSame(400, $result->statusCode());
        self::assertSame(['error' => "Échec de l'enregistrement de la licence : aucun code de licence fourni."], $result->json());
        $this->assertNothingWritten();
    }

    /**
     * @return iterable<string, array{string, mixed}>
     */
    public static function unusablePaperIds(): iterable
    {
        foreach (self::licenseActions() as $name => [$action]) {
            yield $name . ', list of ids' => [$action, [(string)self::DOCID]];
            yield $name . ', zero' => [$action, '0'];
        }
    }

    #[DataProvider('unusablePaperIds')]
    public function testLicenseOfAnUnusablePaperIdIsAnsweredAsUnknown(string $action, mixed $docId): void
    {
        $this->givenPaper('CC-BY-2.0');

        $result = $this->dispatch(
            AdministratepaperController::class,
            $action,
            $this->xhrPostRequest(['docid' => $docId, 'license' => 'CC-BY-4.0'], true)
        );

        self::assertSame(404, $result->statusCode());
        self::assertFalse(isset($result->view->licenseCode), 'the license of the paper is not read');
        self::assertSame([[AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal']], $this->loggedEvents());
        $this->assertNothingWritten();
    }

    #[DataProvider('licenseActions')]
    public function testLicenseOfAnOwnSubmissionIsKept(string $action): void
    {
        $this->givenPaper('CC-BY-2.0');
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY], 99);

        $result = $this->dispatch(
            AdministratepaperController::class,
            $action,
            $this->xhrPostRequest(['docid' => (string)self::DOCID, 'license' => 'CC-BY-4.0'], true)
        );

        self::assertSame(403, $result->statusCode());
        self::assertNull($result->redirectUrl());
        self::assertFalse(isset($result->view->licenseCode), 'the license of the paper is not read');
        self::assertSame([[AccessLog::HTTP_FORBIDDEN, 'own_submission']], $this->loggedEvents());
        $this->assertNothingWritten();
    }

    public function testLicenseSavingExplainsTheRefusal(): void
    {
        $this->givenPaper('CC-BY-2.0');
        $this->logInAs([Episciences_Acl::ROLE_SECRETARY], 99);

        $result = $this->saveLicense('CC-BY-4.0');

        self::assertSame(['error' => 'Vous ne pouvez pas modifier un article que vous avez vous-même déposé.'], $result->json());
    }
}

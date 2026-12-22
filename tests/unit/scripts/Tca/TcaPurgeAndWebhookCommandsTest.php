<?php

declare(strict_types=1);

namespace unit\scripts\Tca;

use Episciences\Tca\Repository\SubmissionState;
use GuzzleHttp\Psr7\Response;
use Symfony\Component\Console\Command\Command;
use TcaGdprPurgeCommand;
use TcaRetentionPurgeCommand;
use TcaWebhookRegisterCommand;

/**
 * tca:gdpr:purge, tca:retention:purge, tca:webhook:register.
 */
final class TcaPurgeAndWebhookCommandsTest extends TcaCommandTestCase
{
    private const string URL = 'https://www.episciences.org/tca/webhook';

    public function testGdprPurgeOfAnAuthorErasesTheirChecksAndAnonymizesTheChecksTheyStarted(): void
    {
        $authored = $this->checkOfDocId(1, SubmissionState::UPLOADED);
        $started = $this->checks()->create(2, 1002, 3, 50, 42);
        self::assertNotNull($started);
        self::advance($this->checks(), $started->id, SubmissionState::UPLOADED, 'submission-2', 'pdf-1');
        $this->events()->record('SUBMISSION_COMPLETE', 'submission-2', '{"id":"submission-2","submitter":"42"}');
        $this->events()->record('SUBMISSION_COMPLETE', 'submission-9', '{"id":"submission-9","submitter":"77"}');
        $this->turnitinAnswers(new Response(204));

        $tester = $this->execute(new TcaGdprPurgeCommand($this->services()), ['--uid' => '42', '--force' => true]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), self::printed($tester));
        self::assertStringContainsString('1 check(s) erased, 1 check(s) started by this user anonymized', self::printed($tester));
        self::assertSame(SubmissionState::PURGED, $this->stateOf($authored));
        self::assertSame(['DELETE /api/v1/submissions/submission-1'], $this->calls());
        $other = $this->checks()->get($started->id);
        self::assertSame([SubmissionState::UPLOADED, 50, null], [$other->state, $other->ownerUid, $other->submitterUid]);
        self::assertSame(['submission-9'], $this->db()->fetchCol('SELECT submission_id FROM tca_webhook_events'), 'the payloads naming the editor are gone');
    }

    public function testGdprPurgeAsksForConfirmationAndReportsWhatTurnitinCouldNotDelete(): void
    {
        $checkId = $this->checkInState(SubmissionState::UPLOADED);

        $refused = $this->execute(new TcaGdprPurgeCommand($this->services()), ['--docid' => '5678'], ['no']);
        self::assertSame(Command::FAILURE, $refused->getStatusCode());
        self::assertStringContainsString('Erase for good the 1 Turnitin check(s) of the paper of DOCID 5678 (all versions)?', self::printed($refused));
        self::assertSame([], $this->calls());

        $this->turnitinAnswers(new Response(503));
        $failed = $this->execute(new TcaGdprPurgeCommand($this->services()), ['--docid' => '5678'], ['yes']);
        self::assertSame(Command::FAILURE, $failed->getStatusCode());
        self::assertStringContainsString(sprintf('#%d: left untouched', $checkId), self::printed($failed));
        self::assertSame(SubmissionState::UPLOADED, $this->stateOf($checkId));

        self::assertSame(Command::INVALID, $this->execute(new TcaGdprPurgeCommand($this->services()), ['--docid' => '1', '--uid' => '2'])->getStatusCode());
    }

    public function testGdprPurgeOfAPaperErasesEveryVersionAndPointsToTheTurnitinConsole(): void
    {
        $version1 = $this->checkInState(SubmissionState::UPLOADED, 1, 'submission-1', 1000);
        $version2 = $this->checkInState(SubmissionState::CREATING, 2, 'submission-2', 1000);
        $this->checks()->markFailed($version2, new \Episciences\Tca\Exception\OutcomeUnknownException('interrupted', 'POST /submissions'));
        $otherPaper = $this->checkInState(SubmissionState::UPLOADED, 3, 'submission-3', 3000);
        $this->turnitinAnswers(new Response(204));

        $tester = $this->execute(new TcaGdprPurgeCommand($this->services()), ['--docid' => '2', '--force' => true]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode(), 'an operator must check the Turnitin console');
        self::assertStringContainsString(sprintf('Check(s) #%d are erased here, but their Turnitin submission may', $version2), self::printed($tester));
        self::assertSame([SubmissionState::PURGED, SubmissionState::PURGED, SubmissionState::UPLOADED], [$this->stateOf($version1), $this->stateOf($version2), $this->stateOf($otherPaper)]);
        self::assertSame(['DELETE /api/v1/submissions/submission-1'], $this->calls());
    }

    public function testGdprPurgeRefusesLooseIdsAndTheMaintenanceMode(): void
    {
        foreach ([['--uid' => '42,43'], ['--docid' => '12abc'], ['--uid' => '0'], ['--docid' => 'x', '--uid' => '4']] as $input) {
            self::assertSame(Command::INVALID, $this->execute(new TcaGdprPurgeCommand($this->services()), $input + ['--force' => true])->getStatusCode(), (string)json_encode($input));
        }

        $this->maintenance()->turnOn();
        self::assertStringContainsString('maintenance mode is on', self::printed($this->execute(new TcaGdprPurgeCommand($this->services()), ['--uid' => '4', '--force' => true])));
    }

    public function testRetentionPurgeErasesTheChecksOfClosedPapersAndOldWebhookEvents(): void
    {
        $refused = $this->checkOfDocId(1, SubmissionState::UPLOADED);
        $underReview = $this->checkOfDocId(2, SubmissionState::UPLOADED);
        $this->db()->insert('PAPERS', ['DOCID' => 1, 'PAPERID' => 1001, 'STATUS' => \Episciences_Paper::STATUS_REFUSED]);
        $this->db()->insert('PAPERS', ['DOCID' => 2, 'PAPERID' => 1002, 'STATUS' => \Episciences_Paper::STATUS_SUBMITTED]);
        $this->events()->record('SIMILARITY_COMPLETE', 'old', '{"old":1}');
        $this->now = new \DateTimeImmutable('-1 month');
        $this->events()->record('SIMILARITY_COMPLETE', 'recent', '{"recent":1}');

        $preview = $this->execute(new TcaRetentionPurgeCommand($this->services()), ['--years' => '1', '--dry-run' => true]);
        self::assertStringContainsString('1 check(s) would be erased', self::printed($preview));
        self::assertSame([], $this->calls());

        $this->turnitinAnswers(new Response(204));
        $tester = $this->execute(new TcaRetentionPurgeCommand($this->services()), ['--years' => '1']);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), self::printed($tester));
        self::assertStringContainsString('1 check(s) erased (0 to check in the Turnitin console, 0 with report files left on the disk: see the tca log), 0 failed, 1 webhook event(s) deleted', self::printed($tester));
        self::assertSame([SubmissionState::PURGED, SubmissionState::UPLOADED], [$this->stateOf($refused), $this->stateOf($underReview)]);
        self::assertSame(['recent'], $this->db()->fetchCol('SELECT submission_id FROM tca_webhook_events'), 'events younger than 12 months are kept');
    }

    public function testRetentionPurgePausesInMaintenanceMode(): void
    {
        $this->maintenance()->turnOn();

        self::assertStringContainsString('nothing purged', self::printed($this->execute(new TcaRetentionPurgeCommand($this->services()))));
        foreach ([['--years' => '0'], ['--years' => 'five'], ['--limit' => '10x']] as $input) {
            self::assertSame(Command::INVALID, $this->execute(new TcaRetentionPurgeCommand($this->services()), $input)->getStatusCode());
        }
    }

    public function testWebhookRegisterRegistersTheWebhookOnceWithTheSecretAndTheThreeEvents(): void
    {
        $this->turnitinAnswers(
            new Response(200, [], '[]'),
            new Response(201, [], '{"id":"wh-1","url":"' . self::URL . '","event_types":["SUBMISSION_COMPLETE","SIMILARITY_COMPLETE","PDF_STATUS"]}')
        );

        $tester = $this->execute(new TcaWebhookRegisterCommand($this->services()), ['--url' => self::URL]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), self::printed($tester));
        self::assertSame(['GET /api/v1/webhooks', 'POST /api/v1/webhooks'], $this->calls());
        self::assertSame([
            'url' => self::URL,
            'signing_secret' => self::WEBHOOK_SECRET,
            'event_types' => ['SUBMISSION_COMPLETE', 'SIMILARITY_COMPLETE', 'PDF_STATUS'],
            'description' => 'Episciences',
        ], json_decode($this->sentBodies[1], true));
    }

    public function testWebhookRegisterIsIdempotent(): void
    {
        $this->turnitinAnswers(new Response(200, [], '[{"id":"wh-1","url":"' . self::URL . '","event_types":["PDF_STATUS","SIMILARITY_COMPLETE","SUBMISSION_COMPLETE"]}]'));

        $tester = $this->execute(new TcaWebhookRegisterCommand($this->services()), ['--url' => self::URL]);

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertStringContainsString('Already registered (webhook wh-1)', self::printed($tester));
        self::assertSame(['GET /api/v1/webhooks'], $this->calls());
    }

    public function testWebhookRegisterReportsAWebhookMissingAnEvent(): void
    {
        $this->turnitinAnswers(new Response(200, [], '[{"id":"wh-1","url":"' . self::URL . '","event_types":["SUBMISSION_COMPLETE"]}]'));

        $tester = $this->execute(new TcaWebhookRegisterCommand($this->services()), ['--url' => self::URL]);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('does not receive SIMILARITY_COMPLETE, PDF_STATUS', self::printed($tester));
    }

    public function testWebhookRegisterDryRunRegistersNothing(): void
    {
        $this->turnitinAnswers(new Response(200, [], '[]'));

        $tester = $this->execute(new TcaWebhookRegisterCommand($this->services()), ['--url' => self::URL, '--dry-run' => true]);

        self::assertStringContainsString('Would register', self::printed($tester));
        self::assertSame(['GET /api/v1/webhooks'], $this->calls());
    }

    public function testWebhookRegisterRequiresAnHttpsUrlAndASecret(): void
    {
        foreach (['http://www.episciences.org/tca/webhook', 'https://user:pass@www.episciences.org/tca/webhook', ''] as $url) {
            self::assertSame(Command::INVALID, $this->execute(new TcaWebhookRegisterCommand($this->services()), ['--url' => $url])->getStatusCode());
        }

        $noSecret = $this->execute(new TcaWebhookRegisterCommand($this->services('')), ['--url' => self::URL]);
        self::assertStringContainsString('TCA.WEBHOOK_SECRET is empty', self::printed($noSecret));
        self::assertSame([], $this->calls());
    }
}

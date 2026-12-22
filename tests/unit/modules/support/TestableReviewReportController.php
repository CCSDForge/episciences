<?php

declare(strict_types=1);

namespace unit\modules\support;

use AdministratereviewreportController;
use Episciences\Crossref\DoiDepositGuard;
use Episciences\Hal\Sword\SwordClient;
use Episciences\Hal\Sword\SwordConfig;
use Episciences\ReviewReport\EligibilityPolicy;
use Episciences\ReviewReport\PaperReviewers;
use Episciences\ReviewReport\ReportAuthor;
use Episciences\ReviewReport\ReportFileStore;
use Episciences\ReviewReport\ReportMetadata;
use Episciences_Paper;
use Episciences_User;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;

/**
 * The controller without HAL, without the account of the platform, and with a temporary directory.
 */
final class TestableReviewReportController extends AdministratereviewreportController
{
    public static string $directory = '';
    public static ?Response $answer = null;

    #[\Override]
    protected function eligibilityPolicy(): EligibilityPolicy
    {
        return new EligibilityPolicy(new DoiDepositGuard(), true, true, static fn(): bool => false);
    }

    #[\Override]
    protected function swordClient(): SwordClient
    {
        $answer = self::$answer ?? new Response(201, [], '<entry xmlns="http://www.w3.org/2005/Atom" xmlns:hal="http://hal.archives-ouvertes.fr/"><id>hal-01234567</id><hal:version>1</hal:version></entry>');

        return new SwordClient(
            new Client(['handler' => new MockHandler([$answer])]),
            new SwordConfig('https://api.example.org/sword/', 'hal', 'login', 'password'),
            static function (int $seconds): void {
            }
        );
    }

    #[\Override]
    protected function files(): ReportFileStore
    {
        return new ReportFileStore(self::$directory);
    }

    #[\Override]
    protected function metadata(Episciences_Paper $paper): ReportMetadata
    {
        return new ReportMetadata('A title', 'en', 'en', [new ReportAuthor('Ada', 'Lovelace')], ['math']);
    }

    #[\Override]
    protected function reviewers(int $paperId): array
    {
        return array_map(
            static fn(int $uid): Episciences_User => (new Episciences_User())->setUid($uid)->setFirstname('Grace')->setLastname('Hopper'),
            (new PaperReviewers())->uids($paperId)
        );
    }
}

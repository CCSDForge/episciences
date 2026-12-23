<?php

declare(strict_types=1);

namespace unit\library\Episciences\ReviewReport;

use Episciences\ReviewReport\ActionRequiredMailer;
use Episciences\ReviewReport\HalStatus;
use Episciences\ReviewReport\ReviewReport;
use Episciences_Mail_Tags;
use Episciences_Mail_TemplatesManager;
use Episciences_Paper;
use Episciences_User;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use unit\library\Episciences\Crossref\CrossrefTestFixtures;

require_once __DIR__ . '/../Crossref/CrossrefTestFixtures.php';
require_once __DIR__ . '/ReviewReportFixtures.php';

final class ActionRequiredMailerTest extends TestCase
{
    use WithHalRepository;

    /** @var list<array{tags: array<string, string|int>, journal: array{rvCode: string, rvId: int}}> */
    private array $sent = [];

    public function testTheDepositorReadsTheCommentOfHal(): void
    {
        self::assertTrue($this->notify('Please <b>fix</b> the date'));

        self::assertCount(1, $this->sent);
        self::assertSame(['rvCode' => CrossrefTestFixtures::RVCODE, 'rvId' => CrossrefTestFixtures::RVID], $this->sent[0]['journal']);
        $tags = $this->sent[0]['tags'];
        self::assertSame('Please &lt;b&gt;fix&lt;/b&gt; the date', $tags[Episciences_Mail_Tags::TAG_REVIEW_REPORT_HAL_COMMENT]);
        self::assertStringContainsString('hal-01234567', (string)$tags[Episciences_Mail_Tags::TAG_REVIEW_REPORT_HAL_URL]);
        self::assertSame('https://jtest.' . DOMAIN . '/administratepaper/view?id=999311', $tags[Episciences_Mail_Tags::TAG_PAPER_ADMINISTRATION_URL]);
    }

    public function testEveryTagOfTheTemplatesHasAValue(): void
    {
        $this->notify('');
        $available = Episciences_Mail_TemplatesManager::getAvailableTagsByKey(Episciences_Mail_TemplatesManager::TYPE_REVIEW_REPORT_HAL_ACTION_REQUIRED);

        foreach (['fr', 'en'] as $language) {
            ob_start();
            include APPLICATION_PATH . "/languages/$language/emails/review_report_hal_action_required.phtml";
            $template = (string)ob_get_clean();
            preg_match_all('/%%\w+%%/', $template, $matches);

            foreach (array_unique($matches[0]) as $tag) {
                self::assertContains($tag, $available);
                if (!str_starts_with($tag, '%%RECIPIENT_')) {
                    self::assertNotSame('', (string)($this->sent[0]['tags'][$tag] ?? ''), $tag);
                }
            }
        }
    }

    public function testAReportWithoutDepositorNotifiesNobody(): void
    {
        self::assertTrue($this->notify('x', ['uid' => null]));
        self::assertSame([], $this->sent);
    }

    public function testAFailureIsReported(): void
    {
        $mailer = new ActionRequiredMailer(findUser: static fn(): never => throw new RuntimeException('down'));

        self::assertFalse($mailer->notify(ReviewReport::fromRow(ReviewReportFixtures::row()), HalStatus::Refused, '', CrossrefTestFixtures::journal()));
    }

    /**
     * @param array<string, mixed> $row
     */
    private function notify(string $comment, array $row = []): bool
    {
        $user = new Episciences_User();
        $user->setLangueid('en');
        $mailer = new ActionRequiredMailer(
            function (Episciences_User $user, Episciences_Paper $paper, array $tags, array $journal): bool {
                $this->sent[] = ['tags' => $tags, 'journal' => $journal];

                return true;
            },
            static fn(): Episciences_User => $user,
            static function (): Episciences_Paper {
                $paper = CrossrefTestFixtures::publishedPaper();
                $paper->setMetadata('<record xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:title xml:lang="en">Notes on the engine</dc:title></record>');

                return $paper;
            }
        );

        return $mailer->notify(ReviewReport::fromRow(ReviewReportFixtures::row($row)), HalStatus::ChangesRequested, $comment, CrossrefTestFixtures::journal());
    }
}

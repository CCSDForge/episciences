<?php

declare(strict_types=1);

namespace Episciences\ReviewReport;

use Closure;
use Episciences\AppRegistry;
use Episciences\Hal\Sword\HalId;
use Episciences_Mail_Send;
use Episciences_Mail_Tags;
use Episciences_Mail_TemplatesManager;
use Episciences_Paper;
use Episciences_PapersManager;
use Episciences_Review;
use Episciences_User;
use Throwable;
use Zend_Registry;
use Zend_Translate;

/**
 * Tells the depositor of a report that HAL asks for changes or refused it, in the language of their account
 */
final readonly class ActionRequiredMailer
{
    private const string NO_COMMENT = "HAL n'a pas laissé de commentaire.";

    /** @var Closure(Episciences_User, Episciences_Paper, array<string, string|int>, array{rvCode: string, rvId: int}): bool */
    private Closure $send;

    /** @var Closure(int): (Episciences_User|null) */
    private Closure $findUser;

    /** @var Closure(int): (Episciences_Paper|null) */
    private Closure $findPaper;

    /**
     * @param (Closure(Episciences_User, Episciences_Paper, array<string, string|int>, array{rvCode: string, rvId: int}): bool)|null $send
     * @param (Closure(int): (Episciences_User|null))|null $findUser by UID
     * @param (Closure(int): (Episciences_Paper|null))|null $findPaper by DOCID
     */
    public function __construct(?Closure $send = null, ?Closure $findUser = null, ?Closure $findPaper = null)
    {
        $this->send = $send ?? static fn(Episciences_User $user, Episciences_Paper $paper, array $tags, array $journal): bool
            => Episciences_Mail_Send::sendMailFromReview(
                $user,
                Episciences_Mail_TemplatesManager::TYPE_REVIEW_REPORT_HAL_ACTION_REQUIRED,
                $tags,
                $paper,
                null,
                [],
                false,
                [],
                $journal
            );
        $this->findUser = $findUser ?? static function (int $uid): ?Episciences_User {
            $user = new Episciences_User();

            return $user->findWithCAS($uid) ? $user : null;
        };
        $this->findPaper = $findPaper ?? static function (int $docId): ?Episciences_Paper {
            $paper = Episciences_PapersManager::get($docId, false);

            return $paper instanceof Episciences_Paper ? $paper : null;
        };
    }

    /**
     * @param HalStatus $status what HAL decided
     * @return bool false when the mail could not be sent
     */
    public function notify(ReviewReport $report, HalStatus $status, string $comment, Episciences_Review $journal): bool
    {
        // A report that was already in HAL has no depositor here
        if ($report->uid === null) {
            return true;
        }

        try {
            $user = ($this->findUser)($report->uid);
            $paper = ($this->findPaper)($report->docId);

            return $user !== null && $paper !== null
                && ($this->send)($user, $paper, self::tags($report, $status, $comment, $journal, $user, $paper), [
                    'rvCode' => $journal->getCode(),
                    'rvId' => $journal->getRvid(),
                ]);
        } catch (Throwable $e) {
            AppRegistry::getMonoLogger()?->error('Review report: mail to the depositor not sent', ['paperid' => $report->paperId, 'exception' => $e]);

            return false;
        }
    }

    /**
     * @return array<string, string|int>
     */
    private static function tags(
        ReviewReport $report,
        HalStatus $status,
        string $comment,
        Episciences_Review $journal,
        Episciences_User $user,
        Episciences_Paper $paper,
    ): array {
        $locale = (string)$user->getLangueid();
        $title = $paper->getTitle($locale, true);

        return [
            Episciences_Mail_Tags::TAG_REVIEW_CODE => $journal->getMailDisplayCode(),
            Episciences_Mail_Tags::TAG_REVIEW_NAME => $journal->getName(),
            Episciences_Mail_Tags::TAG_ARTICLE_ID => $report->docId,
            Episciences_Mail_Tags::TAG_PERMANENT_ARTICLE_ID => $report->paperId,
            Episciences_Mail_Tags::TAG_ARTICLE_TITLE => self::html(is_string($title) ? $title : ''),
            Episciences_Mail_Tags::TAG_PAPER_ADMINISTRATION_URL => sprintf('https://%s.%s/administratepaper/view?id=%d', $journal->getCode(), DOMAIN, $report->docId),
            Episciences_Mail_Tags::TAG_REVIEW_REPORT_STATUS => self::html(self::translate($status->label(), $locale)),
            Episciences_Mail_Tags::TAG_REVIEW_REPORT_NEXT_STEP => self::html(self::translate($status->nextStep(), $locale)),
            Episciences_Mail_Tags::TAG_REVIEW_REPORT_HAL_URL => $report->halDocument instanceof HalId ? self::html(ReportPanel::halUrl($report->halDocument)) : '',
            Episciences_Mail_Tags::TAG_REVIEW_REPORT_HAL_COMMENT => self::html($comment === '' ? self::translate(self::NO_COMMENT, $locale) : $comment),
        ];
    }

    private static function translate(string $text, string $locale): string
    {
        $translator = Zend_Registry::isRegistered('Zend_Translate') ? Zend_Registry::get('Zend_Translate') : null;

        return $translator instanceof Zend_Translate ? (string)$translator->getAdapter()->translate($text, $locale) : $text;
    }

    private static function html(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

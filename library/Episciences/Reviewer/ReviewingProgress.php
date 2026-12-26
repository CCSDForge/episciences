<?php

declare(strict_types=1);

namespace Episciences\Reviewer;

use DateTimeImmutable;
use Episciences_Reviewer_Reviewing;

/**
 * What a reviewing status (Episciences_Reviewer_Reviewing::STATUS_*) means for the work left to do.
 */
final class ReviewingProgress
{
    /** What the reviewer still has to answer, start or finish */
    public const array TO_DO = [
        Episciences_Reviewer_Reviewing::STATUS_UNANSWERED,
        ...self::IN_PROGRESS,
    ];

    public const array IN_PROGRESS = [
        Episciences_Reviewer_Reviewing::STATUS_PENDING,
        Episciences_Reviewer_Reviewing::STATUS_WIP,
    ];

    /**
     * Days since the deadline of a review still to submit, null when it is not overdue. The day of the
     * deadline is not late, same rule as StatsQuery.
     */
    public static function overdueDays(int $status, ?string $deadline): ?int
    {
        $timestamp = strtotime((string)$deadline);
        if ($timestamp === false || !in_array($status, self::IN_PROGRESS, true)) {
            return null;
        }

        $dueDay = new DateTimeImmutable(date('Y-m-d', $timestamp));
        $today = new DateTimeImmutable('today');

        return $dueDay < $today ? (int)$dueDay->diff($today)->days : null;
    }

    /**
     * Reviewing statuses of the "ratingStatus" filter of a request, invalid values left out.
     *
     * @return list<int> sorted
     */
    public static function statusesFromRequest(mixed $filter): array
    {
        $statuses = [];
        foreach (is_array($filter) ? $filter : [$filter] as $value) {
            if ((is_int($value) || is_string($value)) && preg_match('/^\d$/D', (string)$value) === 1
                && array_key_exists((int)$value, Episciences_Reviewer_Reviewing::$_statusLabel)) {
                $statuses[] = (int)$value;
            }
        }
        $statuses = array_values(array_unique($statuses));
        sort($statuses);

        return $statuses;
    }

    /**
     * Label (translation key) of what the reviewer can do, null when there is nothing left to open.
     */
    public static function actionLabel(int $status): ?string
    {
        return match ($status) {
            Episciences_Reviewer_Reviewing::STATUS_UNANSWERED => 'Répondre à l’invitation',
            Episciences_Reviewer_Reviewing::STATUS_PENDING => 'Commencer la relecture',
            Episciences_Reviewer_Reviewing::STATUS_WIP => 'Continuer la relecture',
            Episciences_Reviewer_Reviewing::STATUS_COMPLETE => 'Voir ma relecture',
            default => null,
        };
    }
}

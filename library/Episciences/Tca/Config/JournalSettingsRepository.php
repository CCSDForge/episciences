<?php

declare(strict_types=1);

namespace Episciences\Tca\Config;

use Episciences\Tca\Repository\DefaultDbAdapter;
use Zend_Db_Adapter_Abstract;

/**
 * Reads the similarity check settings of a journal from REVIEW_SETTING.
 *
 * The worker and the console commands run outside of any journal (no RVID constant): the check carries its journal,
 * whose six settings are read here, rather than loading the journal and all its settings through Episciences_Review.
 */
final readonly class JournalSettingsRepository
{
    private const string TABLE = 'REVIEW_SETTING';

    public function __construct(private ?Zend_Db_Adapter_Abstract $db = null)
    {
    }

    public function forJournal(int $rvId): JournalSettings
    {
        $db = $this->db ?? DefaultDbAdapter::adapter();
        $select = $db->select()
            ->from(self::TABLE, ['SETTING', 'VALUE'])
            ->where('RVID = ?', $rvId)
            ->where('SETTING IN (?)', JournalSettings::NAMES);

        /** @var array<string, mixed> $values */
        $values = $db->fetchPairs($select);

        return JournalSettings::fromStoredValues($values);
    }
}

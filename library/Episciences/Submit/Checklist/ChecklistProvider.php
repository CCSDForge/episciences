<?php

declare(strict_types=1);

namespace Episciences\Submit\Checklist;

/**
 * Decides which checkboxes the submission forms show for a journal:
 * 1. its own list (REVIEW_SETTING row of the journal) when it has at least one checkbox;
 * 2. otherwise the default list (row of the portal, RVID = 0);
 * 3. otherwise [] : the caller uses the code fallback (DefaultChecklist).
 *
 * A stored list counts only through its usable checkboxes (key matching KEY_PATTERN): a list whose
 * items all have a missing or invalid key is treated as empty, so the next level is used.
 *
 * The rule lives only here: Submit.php, ChecklistFormBuilder and the admin page never read
 * the stored lists themselves. No cache: at most two indexed queries on REVIEW_SETTING.
 */
final class ChecklistProvider
{
    /** RVID of the portal, whose row holds the default list of all journals */
    public const DEFAULT_RVID = 0;

    public function __construct(
        private readonly ChecklistRepository $repository,
        private readonly ?DefaultChecklist $defaultChecklist = null,
    ) {
    }

    /**
     * Provider reading the application database.
     */
    public static function create(): self
    {
        return new self(new ChecklistRepository());
    }

    /**
     * Checkboxes shown to the authors of the journal, in order: its own list, else the default list,
     * else [] (code fallback: disclaimer1 / disclaimer2).
     *
     * @return list<ChecklistItem>
     */
    public function items(int $rvid): array
    {
        $journalItems = $this->storedItems($rvid);

        return $journalItems !== [] ? $journalItems : $this->storedItems(self::DEFAULT_RVID);
    }

    /**
     * Whether the journal has its own stored list with at least one usable checkbox. False when the
     * journal shows the default list (no own list, or own list without usable checkbox) and for the
     * portal (RVID 0). Saving texts identical to the default list deletes the journal row
     * (SubmissionchecklistController::saveAction), so an own list normally differs from the default one.
     */
    public function isCustomised(int $rvid): bool
    {
        return $rvid !== self::DEFAULT_RVID && $this->storedItems($rvid) !== [];
    }

    /**
     * The default list: copied into a journal when it clicks "Customise", shown read-only before.
     * Keys of the stored default list are kept, so a fresh copy keeps the same element IDs.
     * Without a stored default list: the code texts, without key.
     *
     * @return list<ChecklistItem>
     */
    public function defaultItems(): array
    {
        $items = $this->storedItems(self::DEFAULT_RVID);
        if ($items !== []) {
            return $items;
        }

        return ($this->defaultChecklist ?? new DefaultChecklist())->toPrefill();
    }

    /**
     * Usable checkboxes stored for $rvid; [] when nothing is stored or the JSON is invalid.
     * Keys are checked on save, but the stored JSON is read tolerantly: an item without a valid key
     * (e.g. edited by hand in SQL) is skipped rather than rendered under a wrong element name.
     *
     * @return list<ChecklistItem> every item has a key matching ChecklistValidator::KEY_PATTERN
     */
    private function storedItems(int $rvid): array
    {
        return array_values(array_filter(
            $this->repository->find($rvid)->items ?? [],
            static fn (ChecklistItem $item): bool => $item->key !== null
                && preg_match(ChecklistValidator::KEY_PATTERN, $item->key) === 1
        ));
    }
}

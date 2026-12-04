<?php

declare(strict_types=1);

use Episciences\Submit\Checklist\ChecklistItem;
use Episciences\Submit\Checklist\ChecklistPostedRows;
use Episciences\Submit\Checklist\ChecklistProvider;
use Episciences\Submit\Checklist\ChecklistRepository;
use Episciences\Submit\Checklist\ChecklistValidator;
use Episciences\Submit\Checklist\JournalChecklist;

/**
 * Journal settings > Submission checklist (/submissionchecklist).
 *
 * - Journal without own list: the default list and a "Customise" button, which opens an editor
 *   pre-filled with the default list. Nothing is written until "Save".
 * - Journal with its own list: its list and an "Edit" button opening the editor (same layout).
 * - The texts are typed in the languages of the journal only (Site web > Général): a journal in
 *   one language does not type the texts of the other one.
 * - Going back to the default list has no button: saving an empty list (every statement deleted
 *   or emptied), or a list with the same texts as the default list, deletes the journal row, so
 *   the journal follows the default list (and its later changes) again.
 *
 * Roles: secretary and above (journal.navigation.json, acl.ini). The POST checks its form token,
 * then redirects to the page (PRG); a list with errors, or posted with an expired token, is shown
 * again, nothing saved.
 *
 */
class SubmissionchecklistController extends Zend_Controller_Action
{
    public const TOKEN_SAVE = 'submission_checklist_save';

    public const MSG_SAVED = 'Les modifications ont bien été enregistrées.';
    public const MSG_BACK_TO_DEFAULT = 'Your journal now uses the default checklist.';
    public const MSG_STILL_DEFAULT = 'Your journal still uses the default checklist.';
    public const ERROR_EXPIRED = 'The page has expired or was open in another tab: the checklist has not been saved. Your texts have been kept: check them, then save again.';

    private ?ChecklistRepository $repository = null;
    private ?ChecklistProvider $provider = null;

    public function indexAction(): void
    {
        $this->showPage();
    }

    /**
     * Saves the list of the journal: creates its row the first time ("Customise" then "Save").
     * An empty list, or one identical to the default list, deletes the row instead (see
     * saveAsDefault()).
     */
    public function saveAction(): void
    {
        if (!$this->getRequest()->isPost()) {
            $this->redirectToPage();
            return;
        }

        $rows = ChecklistPostedRows::toRaw($this->getRequest()->getPost('items'));

        // Expired token (session expired, page opened again in another tab): nothing is saved, but
        // the typed texts are shown again with a fresh token instead of being lost by a redirect
        if (!$this->hasValidToken(self::TOKEN_SAVE)) {
            $this->showPosted($rows, [['message' => self::ERROR_EXPIRED, 'item' => null]]);
            return;
        }

        if ($rows === []) {
            $this->saveAsDefault();
            return;
        }

        $locales = self::journalLocales();
        $result = (new ChecklistValidator(requiredLocales: $locales))->validate($rows, $this->currentList());

        if ($result['checklist'] === null) {
            $this->showPosted($rows, $result['errors']);
            return;
        }

        if ($result['checklist']->hasSameLabelsAs($this->provider()->defaultItems(), $locales)) {
            $this->saveAsDefault();
            return;
        }

        $this->repository()->save(RVID, $result['checklist']);
        $this->redirectToPage('success', self::MSG_SAVED);
    }

    /**
     * Deletes the journal row: the journal follows the default list again, instead of keeping
     * a frozen copy of it. The message tells whether the journal had its own list until now.
     */
    private function saveAsDefault(): void
    {
        $wasCustomised = $this->provider()->isCustomised(RVID);
        $this->repository()->delete(RVID);
        $this->redirectToPage('success', $wasCustomised ? self::MSG_BACK_TO_DEFAULT : self::MSG_STILL_DEFAULT);
    }

    /**
     * List the posted keys are checked against: the journal list, or the default list the editor
     * was pre-filled with (its keys are kept, so the checkboxes keep their element IDs).
     * Same list as the page (ChecklistProvider): a stored list without any usable checkbox is not
     * the journal list, the default list is shown and used.
     */
    private function currentList(): JournalChecklist
    {
        return new JournalChecklist($this->editedItems($this->provider()->isCustomised(RVID)));
    }

    /**
     * The list shown read-only and in the editor: the journal list, or the default list to start
     * customising from.
     *
     * @return list<ChecklistItem>
     */
    private function editedItems(bool $isCustomised): array
    {
        return $isCustomised ? $this->provider()->items(RVID) : $this->provider()->defaultItems();
    }

    /**
     * View variables of the page.
     *
     * @param array{rows: list<array<string, mixed>>, errors: list<array{message: string, item: ?int}>}|null $posted
     *        rows and errors of a list posted with errors (null: rows of the stored or default list)
     */
    private function showPage(?array $posted = null): void
    {
        $view = $this->view;
        $isCustomised = $this->provider()->isCustomised(RVID);

        $view->isCustomised = $isCustomised;
        // Tabs of the journal settings: same rule as ReviewController
        $view->canEditDoiSettings = Episciences_Auth::isRoot();
        $view->locale = Episciences_Tools::getLocale() ?? ChecklistItem::DEFAULT_LOCALE;
        $view->maxItems = ChecklistValidator::MAX_ITEMS;
        $view->maxLength = ChecklistValidator::MAX_LABEL_LENGTH;
        // the editor shows the texts of the languages of the journal only
        $view->locales = self::journalLocales();

        $items = $this->editedItems($isCustomised);
        $view->listItems = $items;
        $view->rows = $posted['rows'] ?? self::rows($items);
        $view->errors = $posted['errors'] ?? [];
        // The editor opens with "Customise" / "Edit"; a list refused with errors keeps it open
        $view->editorOpen = $posted !== null;

        $view->tokens = [
            'save' => Episciences_Csrf_Helper::generateToken(self::TOKEN_SAVE),
        ];
    }

    /**
     * Page with the editor open on posted rows that were not saved.
     *
     * @param list<array<string, mixed>> $rows
     * @param list<array{message: string, item: ?int}> $errors
     */
    private function showPosted(array $rows, array $errors): void
    {
        $this->showPage(['rows' => $rows, 'errors' => $errors]);
        $this->_helper->viewRenderer->setRender('index');
    }

    /**
     * Languages of the journal the checklist is typed in (Site web > Général).
     *
     * @return list<string>
     */
    private static function journalLocales(): array
    {
        return ChecklistValidator::locales(Episciences_Tools::getRequiredLanguages());
    }

    private function hasValidToken(string $tokenName): bool
    {
        return Episciences_Csrf_Helper::validateToken(
            $tokenName,
            (string)$this->getRequest()->getPost($tokenName, '')
        );
    }

    private function redirectToPage(?string $namespace = null, string $message = ''): void
    {
        if ($namespace !== null) {
            $this->_helper->FlashMessenger->setNamespace($namespace)->addMessage($this->view->translate($message));
        }

        $this->_helper->redirector->gotoUrl($this->_helper->url('index', 'submissionchecklist'));
    }

    /**
     * @param list<ChecklistItem> $items
     * @return list<array{key: ?string, labels: array{en: string, fr: string}}>
     */
    private static function rows(array $items): array
    {
        return array_map(static fn(ChecklistItem $item): array => $item->toArray(), $items);
    }

    private function repository(): ChecklistRepository
    {
        return $this->repository ??= new ChecklistRepository();
    }

    private function provider(): ChecklistProvider
    {
        return $this->provider ??= new ChecklistProvider($this->repository());
    }
}

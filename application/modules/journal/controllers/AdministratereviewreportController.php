<?php

declare(strict_types=1);

require_once APPLICATION_PATH . '/modules/common/controllers/DefaultController.php';
require_once APPLICATION_PATH . '/modules/common/controllers/PaperDefaultController.php';

use Episciences\AppRegistry;
use Episciences\Hal\Sword\HalId;
use Episciences\Hal\Sword\SwordClient;
use Episciences\Hal\Sword\SwordException;
use Episciences\Http\MutationRequestGuard;
use Episciences\Http\MutationRequestRefusal;
use Episciences\Locale;
use Episciences\Paper\ManagementRefusal;
use Episciences\Paper\PaperAccess;
use Episciences\ReviewReport\AuthorRole;
use Episciences\ReviewReport\DepositForm;
use Episciences\ReviewReport\DepositFormValidator;
use Episciences\ReviewReport\DepositOutcome;
use Episciences\ReviewReport\DepositResult;
use Episciences\ReviewReport\DepositService;
use Episciences\ReviewReport\EligibilityPolicy;
use Episciences\ReviewReport\ExistingReportCheck;
use Episciences\ReviewReport\ExistingReportImporter;
use Episciences\ReviewReport\ExistingReportIssue;
use Episciences\ReviewReport\Hal\HalRecords;
use Episciences\ReviewReport\Hal\Language;
use Episciences\ReviewReport\Hal\ReportRecord;
use Episciences\ReviewReport\Ineligibility;
use Episciences\ReviewReport\Licence;
use Episciences\ReviewReport\PaperMetadataProvider;
use Episciences\ReviewReport\PaperReviewers;
use Episciences\ReviewReport\ReportAuthor;
use Episciences\ReviewReport\ReportDoi;
use Episciences\ReviewReport\ReportDraft;
use Episciences\ReviewReport\ReportFileStore;
use Episciences\ReviewReport\ReportMetadata;
use Episciences\ReviewReport\ReviewReport;
use Episciences\ReviewReport\ReviewReportRepository;
use Episciences\ReviewReport\SwordClientFactory;
use Episciences\Security\AccessLog;
use Episciences\Upload\MimeTypePolicy;
use Episciences\Upload\UploadChecker;

/**
 * Deposit of the review report of a published paper in HAL, by a secretary, an administrator or a chief editor.
 * The deposit is made in the name of the logged user: it is refused while they are connected as someone else.
 */
class AdministratereviewreportController extends DefaultController
{
    use Episciences_Paper_AccessControlControllerTrait;

    /** Paper management page, used by Episciences_Paper_AccessControlControllerTrait */
    public const ADMINISTRATE_PAPER_CONTROLLER = PaperDefaultController::ADMINISTRATE_PAPER_CONTROLLER;

    private const string FILE_FIELD = 'report';
    private const string MSG_IMPERSONATING = "Vous êtes connecté avec le compte d'une autre personne : revenez à votre compte pour déposer un rapport.";
    private const string MSG_NOT_ALLOWED = "Vous n'avez pas les droits suffisants pour déposer un rapport de relecture.";
    private const string MSG_NOT_ATTACHED = "Le document n'a pas pu être rattaché : HAL n'a pas confirmé son état. Réessayez plus tard.";
    private const string MSG_ATTACHED = 'Le document HAL a été rattaché à cet article.';
    private const string MSG_NOT_IN_HAL = "HAL ne donne pas ce document. Vérifiez son identifiant et qu'il est en ligne, puis réessayez.";
    private const string MSG_CHANGED = 'Le document a changé depuis son affichage : vérifiez-le de nouveau, ainsi que les rôles.';
    private const string MSG_CONFIRM = "Confirmez que ce document est le rapport de relecture de l'article.";
    private const string MSG_NOT_SAVED = "Rien n'a été enregistré : cet article ou ce document a déjà un rapport, ou son DOI est déjà envoyé à Crossref.";
    private const string MSG_DOI_RETRY_PLANNED = "L'enregistrement du DOI va être relancé automatiquement.";
    private const string MSG_DOI_NOT_FAILED = "L'enregistrement de ce DOI n'est pas en échec : rien n'a été relancé.";
    private const string MSG_FILE_REQUIRED = 'Choisissez le PDF du rapport.';
    private const string MSG_FILE_TOO_BIG = 'Le fichier dépasse la taille maximale autorisée.';

    /**
     * Form of the deposit
     */
    public function formAction(): void
    {
        $context = $this->resolveDeposit();

        if ($context === null) {
            return;
        }

        [$paper, $report] = $context;
        $metadata = $this->metadata($paper);
        $publicationDate = $paper->getPublication_date();

        $this->pageView()->assign([
            'paper' => $paper,
            'report' => $report,
            'metadata' => $report === null ? $metadata : self::withPreviousAnswers($metadata, $report),
            'people' => $this->people($paper),
            'languages' => array_filter(Locale::getLanguageNames(), Language::isValid(...), ARRAY_FILTER_USE_KEY),
            'reportDate' => $report->reportDate ?? (is_string($publicationDate) ? substr($publicationDate, 0, 10) : ''),
            'maxFileSize' => MAX_FILE_SIZE,
        ]);
    }

    /**
     * Deposit the report (script request). Answers JSON: {redirect} or {message, detail, errors}.
     */
    public function saveAction(): void
    {
        $this->disableView();
        $request = $this->httpRequest();
        $refusal = MutationRequestGuard::checkPostWithToken($request);

        if ($refusal !== null) {
            $this->reply($refusal->httpStatusCode(), self::mutationRefusalMessage($refusal));
            return;
        }

        $context = $this->resolveDeposit();

        if ($context === null) {
            return;
        }

        [$paper, $report] = $context;
        $file = $this->uploadedFile();
        $form = (new DepositFormValidator($this->reviewerNames($paper), new DateTimeImmutable('today')))->validate($request->getPost());

        if (is_array($form) || $file['error'] !== null) {
            $errors = ($file['error'] === null ? [] : [self::FILE_FIELD => $file['error']]) + (is_array($form) ? $form : []);
            $this->reply(422, 'Le formulaire contient des erreurs.', '', $errors);
            return;
        }

        $result = $this->deposit($paper, $report, $form, $file['path']);

        if ($result->outcome === DepositOutcome::Submitted) {
            $this->redirectAfterDeposit($paper, $result->outcome->message());
            return;
        }

        $this->reply($result->outcome === DepositOutcome::AlreadyInProgress ? 409 : 502, $result->outcome->message(), $result->detail);
    }

    /**
     * Tie the report to the HAL document reported as a duplicate, once the user recognized it
     */
    public function attachAction(): void
    {
        $this->disableView();
        $refusal = MutationRequestGuard::checkPostWithToken($this->httpRequest());

        if ($refusal !== null) {
            $this->redirectWithMessage('/', Ccsd_View_Helper_Message::MSG_ERROR, self::mutationRefusalMessage($refusal));
            return;
        }

        $context = $this->resolveDeposit();

        if ($context === null) {
            return;
        }

        [$paper, $report] = $context;

        try {
            $status = $report === null ? null : $this->depositService()->attachDuplicate($report);
        } catch (SwordException $e) {
            AppRegistry::getMonoLogger()?->warning('Review report: document not attached', ['paperid' => $paper->getPaperid(), 'exception' => $e]);
            $status = null;
        }

        if ($status === null) {
            $this->redirectWithMessage(self::paperUrl($paper), Ccsd_View_Helper_Message::MSG_ERROR, self::MSG_NOT_ATTACHED);
            return;
        }

        $attached = (new ReviewReportRepository())->findByPaperId((int)$paper->getPaperid());
        $paper->log(Episciences_Paper_Logger::CODE_REVIEW_REPORT_DEPOSITED, Episciences_Auth::getUid(), [
            'halId' => $attached?->halDocument?->toString(),
            'doi' => $attached?->doi,
            'attached' => true,
        ]);
        $this->redirectWithMessage(self::paperUrl($paper), Ccsd_View_Helper_Message::MSG_SUCCESS, self::MSG_ATTACHED);
    }

    /**
     * Tie the paper to a report that is already online in HAL, or change the parts its people took
     */
    public function existingAction(): void
    {
        $request = $this->httpRequest();
        $refusal = $request->isPost() ? MutationRequestGuard::checkPostWithToken($request) : null;

        if ($refusal !== null) {
            $this->redirectWithMessage('/', Ccsd_View_Helper_Message::MSG_ERROR, self::mutationRefusalMessage($refusal));
            return;
        }

        $context = $this->resolveDeposit(true);

        if ($context === null) {
            return;
        }

        [$paper, $report] = $context;
        $input = $request->getParam('halid');
        $input = is_string($input) ? trim($input) : '';
        $record = $report === null && $input !== '' ? $this->findRecord($input) : null;
        $authors = $report === null ? $record?->authors() ?? [] : self::storedAuthors($report);
        $issues = $record === null ? [] : ExistingReportCheck::issues($record, ExistingReportImporter::titles($paper));
        $errors = $report === null && $input !== '' && $record === null ? ['halid' => self::MSG_NOT_IN_HAL] : [];

        $digest = self::digest($report->halDocument ?? $record?->document, $record->title ?? '', $authors, $issues);
        $isUnchanged = $request->getPost('seen') === $digest;

        if ($request->isPost() && $authors !== [] && !$isUnchanged) {
            $errors = ['changed' => self::MSG_CHANGED];
        } elseif ($request->isPost() && $authors !== []) {
            $form = (new DepositFormValidator($this->reviewerNames($paper), new DateTimeImmutable('today')))->validateAuthors($this->submittedRoles($authors));
            $errors = $form['errors'] + ($issues === [] || $request->getPost('confirm') === '1' ? [] : ['confirm' => self::MSG_CONFIRM]);

            if ($errors === []) {
                $this->saveExisting($paper, $report, $record, $form['authors'], $form['reviewers']);
                return;
            }

            $authors = $form['authors'];
        }

        if ($errors !== []) {
            $this->getResponse()->setHttpResponseCode(422);
        }

        $this->pageView()->assign([
            'paper' => $paper,
            'report' => $report,
            'record' => $record,
            'halId' => $input,
            'authors' => $authors,
            'issues' => $issues,
            'seen' => $digest,
            'consenting' => $request->isPost() && !$isUnchanged ? [] : $this->consenting($report, $authors),
            'errors' => $errors,
        ]);
    }

    /**
     * Have the DOI refused by Crossref sent again by the automatic processing
     */
    public function retrydoiAction(): void
    {
        $this->retry(static fn(ReviewReportRepository $repository, int $id): bool => $repository->retryDoi($id));
    }

    /**
     * Have the DOI added to the HAL record by the automatic processing, after a refusal of HAL
     */
    public function retryhaldoiAction(): void
    {
        $this->retry(static fn(ReviewReportRepository $repository, int $id): bool => $repository->retryHalDoi($id));
    }

    /**
     * PDF of the report, for the roles that deposit it
     */
    public function fileAction(): void
    {
        $this->disableView();

        if (!Episciences_Auth::isSecretary()) {
            $this->refuse(self::MSG_NOT_ALLOWED);
            return;
        }

        $paper = $this->resolvePaper($this->httpRequest()->getParam('docid'), PaperAccess::READ, false);

        if ($paper instanceof ManagementRefusal) {
            $this->denyPaperAccess($paper, PaperAccess::READ);
            return;
        }

        $report = (new ReviewReportRepository())->findByPaperId((int)$paper->getPaperid());
        $path = $report === null ? null : $this->files()->path($report->docId, $report->fileName);

        if ($path === null) {
            $this->getResponse()->setHttpResponseCode(404);
            return;
        }

        $this->openFile($path);
    }

    protected function readTei(HalId $document): ?string
    {
        return HalRecords::read($document);
    }

    protected function eligibilityPolicy(): EligibilityPolicy
    {
        return EligibilityPolicy::create();
    }

    protected function depositService(): DepositService
    {
        return new DepositService(new ReviewReportRepository(), $this->swordClient(...));
    }

    protected function swordClient(): SwordClient
    {
        return SwordClientFactory::create();
    }

    protected function files(): ReportFileStore
    {
        return new ReportFileStore(REVIEW_FILES_PATH);
    }

    protected function metadata(Episciences_Paper $paper): ReportMetadata
    {
        $domain = $this->journal()->getSetting(Episciences_Review::SETTING_HAL_REVIEW_REPORT_DOMAIN);

        return (new PaperMetadataProvider())->forPaper($paper, is_string($domain) ? $domain : '');
    }

    /**
     * @param Closure(ReviewReportRepository, int): bool $retry
     */
    private function retry(Closure $retry): void
    {
        $this->disableView();
        $refusal = MutationRequestGuard::checkPostWithToken($this->httpRequest());

        if ($refusal !== null) {
            $this->redirectWithMessage('/', Ccsd_View_Helper_Message::MSG_ERROR, self::mutationRefusalMessage($refusal));
            return;
        }

        if (!Episciences_Auth::isSecretary()) {
            $this->refuse(self::MSG_NOT_ALLOWED);
            return;
        }

        $paper = $this->resolvePaper($this->httpRequest()->getParam('docid'), PaperAccess::MANAGE);

        if ($paper instanceof ManagementRefusal) {
            $this->denyPaperAccess($paper, PaperAccess::MANAGE);
            return;
        }

        if (!EligibilityPolicy::isEnabled($this->journal())) {
            $this->refuse(Ineligibility::Disabled->message());
            return;
        }

        $repository = new ReviewReportRepository();
        $report = $repository->findByPaperId((int)$paper->getPaperid());
        $isPlanned = $report !== null && $retry($repository, $report->id);

        $this->redirectWithMessage(
            self::paperUrl($paper),
            $isPlanned ? Ccsd_View_Helper_Message::MSG_SUCCESS : Ccsd_View_Helper_Message::MSG_ERROR,
            $isPlanned ? self::MSG_DOI_RETRY_PLANNED : self::MSG_DOI_NOT_FAILED
        );
    }

    /**
     * Identifies what the user is shown: the answers are given by position
     *
     * @param list<ReportAuthor> $authors
     * @param list<ExistingReportIssue> $issues
     */
    private static function digest(?HalId $document, string $title, array $authors, array $issues): string
    {
        return hash('sha256', json_encode([
            $document?->toString(),
            $title,
            array_map(static fn(ReportAuthor $author): string => $author->fullName(), $authors),
            array_column($issues, 'name'),
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * @param string $input identifier or address of a HAL document
     */
    private function findRecord(string $input): ?ReportRecord
    {
        $document = HalId::tryParse($input) ?? HalId::findInUrl($input);
        $tei = $document === null ? null : $this->readTei($document);

        return $tei === null ? null : ReportRecord::fromTei($tei);
    }

    /**
     * @param list<ReportAuthor> $authors
     * @return list<array<string, mixed>>
     */
    private function submittedRoles(array $authors): array
    {
        $roles = $this->httpRequest()->getPost('role');
        $consents = $this->httpRequest()->getPost('consent');
        $rows = [];

        foreach ($authors as $index => $author) {
            $role = is_array($roles) ? $roles[$index] ?? null : null;
            $rows[] = [
                'role' => is_string($role) && AuthorRole::tryFrom($role) !== null ? $role : $author->role->value,
                'consent' => is_array($consents) && ($consents[$index] ?? null) === '1',
            ] + $author->toArray();
        }

        return $rows;
    }

    /**
     * @param list<ReportAuthor> $authors
     * @return list<int> positions of the people whose consent is ticked or already recorded
     */
    private function consenting(?ReviewReport $report, array $authors): array
    {
        if ($this->httpRequest()->isPost()) {
            return array_keys(array_filter(array_column($this->submittedRoles($authors), 'consent')));
        }

        $names = array_column(array_filter($report->consents ?? [], is_array(...)), 'name');

        return array_keys(array_filter($authors, static fn(ReportAuthor $author): bool => in_array($author->fullName(), $names, true)));
    }

    /**
     * @param list<ReportAuthor> $authors
     * @param list<string> $reviewers
     */
    private function saveExisting(Episciences_Paper $paper, ?ReviewReport $report, ?ReportRecord $record, array $authors, array $reviewers): void
    {
        $this->disableView();
        $uid = (int)Episciences_Auth::getUid();
        $consents = DepositForm::consentsOf($reviewers, $uid, new DateTimeImmutable());
        $repository = new ReviewReportRepository();

        $isSaved = match (true) {
            $report !== null => $repository->updateAuthors($report, $authors, $consents),
            $record !== null => (new ExistingReportImporter($repository))->import($paper, $this->journal(), $record, $authors, $consents, $uid),
            default => false,
        };

        $this->redirectWithMessage(
            self::paperUrl($paper),
            $isSaved ? Ccsd_View_Helper_Message::MSG_SUCCESS : Ccsd_View_Helper_Message::MSG_ERROR,
            match (true) {
                !$isSaved => self::MSG_NOT_SAVED,
                $report === null => self::MSG_ATTACHED,
                default => 'Les rôles ont été enregistrés.',
            }
        );
    }

    /**
     * The paper and its report when the user may deposit it now. Otherwise the request is answered.
     *
     * @param bool $isExisting for a report that is already in HAL: it can only be added, or have its roles changed
     * @return array{Episciences_Paper, ReviewReport|null}|null
     */
    private function resolveDeposit(bool $isExisting = false): ?array
    {
        if (!Episciences_Auth::isSecretary()) {
            $this->refuse(self::MSG_NOT_ALLOWED);
            return null;
        }

        if (Episciences_Auth::isImpersonating()) {
            $this->refuse(self::MSG_IMPERSONATING);
            return null;
        }

        $paper = $this->resolvePaper($this->httpRequest()->getParam('docid'), PaperAccess::MANAGE);

        if ($paper instanceof ManagementRefusal) {
            $this->denyPaperAccess($paper, PaperAccess::MANAGE);
            return null;
        }

        $report = (new ReviewReportRepository())->findByPaperId((int)$paper->getPaperid());
        $doiStatus = Episciences_Paper_DoiQueueManager::findByPaperId((int)$paper->getPaperid())->getDoi_status();
        $canChangeRoles = $isExisting && $report?->canChangeRoles() === true;
        $ineligibility = $this->eligibilityPolicy()->check($this->journal(), $paper, (string)$doiStatus, $canChangeRoles ? null : $report);

        if ($ineligibility === null && $isExisting && $report !== null && !$canChangeRoles) {
            $ineligibility = Ineligibility::ReportInProgress;
        }

        if ($ineligibility !== null) {
            $this->answerRefusal(409, self::paperUrl($paper), $ineligibility->message());
            return null;
        }

        return [$paper, $report];
    }

    private function deposit(Episciences_Paper $paper, ?ReviewReport $report, DepositForm $form, string $uploadedPath): DepositResult
    {
        $uid = (int)Episciences_Auth::getUid();
        $docId = (int)$paper->getDocid();
        $metadata = $this->metadata($paper)->with($form->authors, $form->domains, $form->language, $form->licence);
        $fileName = $this->files()->store($docId, $uploadedPath);
        $draft = new ReportDraft($docId, $uid, $metadata->toArray(), $form->consents($uid, new DateTimeImmutable()), $fileName, $form->reportDate);
        $path = (string)$this->files()->path($docId, $fileName);
        $doi = ReportDoi::forPaper((string)$paper->getDoi(), $this->journal()->getDoiSettings()->getDoiPrefix());

        $result = $this->depositService()->deposit($paper, $report, $doi, $metadata, $draft, $path);

        $this->deleteUnusedFile($paper, $report, $fileName);

        return $result;
    }

    /**
     * The new file replaces the previous one, unless nothing was attempted with it
     */
    private function deleteUnusedFile(Episciences_Paper $paper, ?ReviewReport $previous, string $newFileName): void
    {
        $current = (new ReviewReportRepository())->findByPaperId((int)$paper->getPaperid());

        if ($current?->fileName !== $newFileName) {
            $this->files()->delete((int)$paper->getDocid(), $newFileName);
        } elseif ($previous !== null) {
            $this->files()->delete($previous->docId, $previous->fileName);
        }
    }

    private static function withPreviousAnswers(ReportMetadata $metadata, ReviewReport $report): ReportMetadata
    {
        $stored = $report->metadata;
        $authors = self::storedAuthors($report);
        $domains = is_array($stored['domains'] ?? null) ? array_values(array_filter($stored['domains'], is_string(...))) : [];
        $licence = is_string($stored['licence'] ?? null) ? Licence::tryFrom($stored['licence']) : null;

        return $metadata->with(
            $authors === [] ? $metadata->authors : $authors,
            $domains === [] ? $metadata->domains : $domains,
            Language::normalize($stored['language'] ?? null, $metadata->language),
            $licence ?? $metadata->licence
        );
    }

    /**
     * @return list<ReportAuthor>
     */
    private static function storedAuthors(ReviewReport $report): array
    {
        $authors = $report->metadata['authors'] ?? null;

        return is_array($authors) ? array_values(array_filter(array_map(ReportAuthor::tryFrom(...), $authors))) : [];
    }

    /**
     * People the user may add to the authors: the editors and the reviewers of the paper
     *
     * @return array{editor: list<array{given: string, family: string}>, reviewer: list<array{given: string, family: string}>}
     */
    private function people(Episciences_Paper $paper): array
    {
        $docId = (int)$paper->getDocid();
        $editors = Episciences_PapersManager::getEditors($docId, true, true);

        return [
            'editor' => self::names(is_array($editors) ? $editors : []),
            'reviewer' => self::names($this->reviewers((int)$paper->getPaperid())),
        ];
    }

    /**
     * @return list<Episciences_User>
     */
    protected function reviewers(int $paperId): array
    {
        return array_map(static function (int $uid): Episciences_User {
            $user = new Episciences_User();
            $user->findWithCAS($uid);

            return $user;
        }, (new PaperReviewers())->uids($paperId));
    }

    /**
     * @return list<string>
     */
    private function reviewerNames(Episciences_Paper $paper): array
    {
        return array_map(
            static fn(array $person): string => trim($person['given'] . ' ' . $person['family']),
            $this->people($paper)['reviewer']
        );
    }

    /**
     * @param array<array-key, Episciences_User> $users
     * @return list<array{given: string, family: string}>
     */
    private static function names(array $users): array
    {
        return array_map(static fn(Episciences_User $user): array => [
            'given' => (string)$user->getFirstname(),
            'family' => (string)$user->getLastname(),
        ], array_values($users));
    }

    /**
     * @return array{path: string, error: string|null}
     */
    private function uploadedFile(): array
    {
        $file = $_FILES[self::FILE_FIELD] ?? null;

        if ($this->isPostMaxSizeReached()) {
            return ['path' => '', 'error' => self::MSG_FILE_TOO_BIG];
        }

        if (!is_array($file) || !is_string($file['tmp_name'] ?? null) || !is_string($file['name'] ?? null)) {
            return ['path' => '', 'error' => self::MSG_FILE_REQUIRED];
        }

        $error = match (true) {
            $file['error'] === UPLOAD_ERR_NO_FILE => self::MSG_FILE_REQUIRED,
            $file['error'] === UPLOAD_ERR_INI_SIZE, $file['error'] === UPLOAD_ERR_FORM_SIZE, $file['size'] > MAX_FILE_SIZE => self::MSG_FILE_TOO_BIG,
            default => UploadChecker::firstError($file['tmp_name'], $file['name'], $file['error'], new MimeTypePolicy(['pdf' => ['application/pdf']])),
        };

        return ['path' => $file['tmp_name'], 'error' => $error];
    }

    private function journal(): Episciences_Review
    {
        $journal = Episciences_ReviewsManager::find(RVID);

        if (!$journal instanceof Episciences_Review) {
            throw new RuntimeException('Unknown journal');
        }

        $journal->loadSettings();

        return $journal;
    }

    private function pageView(): Zend_View
    {
        if (!$this->view instanceof Zend_View) {
            throw new RuntimeException('No view');
        }

        return $this->view;
    }

    private function translate(string $message): string
    {
        return (string)$this->pageView()->translate($message);
    }

    private function httpRequest(): Zend_Controller_Request_Http
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();

        return $request;
    }

    private function disableView(): void
    {
        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender();
    }

    private function refuse(string $message): void
    {
        AccessLog::denied(AccessLog::HTTP_FORBIDDEN, 'review_report_deposit');
        $this->answerRefusal(403, '/', $message);
    }

    /**
     * A script request gets a status and a message, never a redirection
     */
    private function answerRefusal(int $statusCode, string $url, string $message): void
    {
        if ($this->httpRequest()->isXmlHttpRequest()) {
            $this->reply($statusCode, $message);
            return;
        }

        $this->redirectWithMessage($url, Ccsd_View_Helper_Message::MSG_ERROR, $message);
    }

    private function redirectWithMessage(string $url, string $type, string $message): void
    {
        $this->_helper->FlashMessenger->setNamespace($type)->addMessage($this->translate($message));
        $this->_helper->redirector->gotoUrl($url);
    }

    private function redirectAfterDeposit(Episciences_Paper $paper, string $message): void
    {
        $this->_helper->FlashMessenger->setNamespace(Ccsd_View_Helper_Message::MSG_SUCCESS)->addMessage($this->translate($message));
        $this->sendJson(200, ['redirect' => self::paperUrl($paper)]);
    }

    /**
     * @param array<string, string> $errors field => message (translation key)
     */
    private function reply(int $statusCode, string $message, string $detail = '', array $errors = []): void
    {
        $this->sendJson($statusCode, [
            'message' => $this->translate($message),
            'detail' => $detail,
            'errors' => array_map(fn(string $error): string => $this->translate($error), $errors),
        ]);
    }

    /**
     * @param array<string, mixed> $answer
     */
    private function sendJson(int $statusCode, array $answer): void
    {
        $this->disableView();
        $this->getResponse()->setHttpResponseCode($statusCode)->setHeader('Content-Type', 'application/json', true);
        echo json_encode($answer, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    private static function paperUrl(Episciences_Paper $paper): string
    {
        return '/' . self::ADMINISTRATE_PAPER_CONTROLLER . '/view?id=' . (int)$paper->getDocid();
    }

    private static function mutationRefusalMessage(MutationRequestRefusal $refusal): string
    {
        return match ($refusal) {
            MutationRequestRefusal::INVALID_TOKEN => "Votre session a expiré ou la page est restée ouverte trop longtemps : par sécurité, votre demande n'a pas été enregistrée. Merci de recharger cette page puis de recommencer.",
            MutationRequestRefusal::METHOD_NOT_ALLOWED => 'Invalid request',
        };
    }
}

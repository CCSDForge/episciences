<?php

declare(strict_types=1);

require_once APPLICATION_PATH . '/modules/common/controllers/DefaultController.php';
require_once APPLICATION_PATH . '/modules/common/controllers/PaperDefaultController.php';

use Episciences\AppRegistry;
use Episciences\Hal\Sword\SwordClient;
use Episciences\Hal\Sword\SwordException;
use Episciences\Http\MutationRequestGuard;
use Episciences\Http\MutationRequestRefusal;
use Episciences\Locale;
use Episciences\Paper\ManagementRefusal;
use Episciences\Paper\PaperAccess;
use Episciences\ReviewReport\DepositForm;
use Episciences\ReviewReport\DepositFormValidator;
use Episciences\ReviewReport\DepositOutcome;
use Episciences\ReviewReport\DepositResult;
use Episciences\ReviewReport\DepositService;
use Episciences\ReviewReport\EligibilityPolicy;
use Episciences\ReviewReport\Hal\Language;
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
        $this->redirectWithMessage(self::paperUrl($paper), Ccsd_View_Helper_Message::MSG_SUCCESS, 'Le document HAL a été rattaché à cet article.');
    }

    /**
     * Have the DOI refused by Crossref sent again by the automatic processing
     */
    public function retrydoiAction(): void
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
        $isPlanned = $report !== null && $repository->retryDoi($report->id);

        $this->redirectWithMessage(
            self::paperUrl($paper),
            $isPlanned ? Ccsd_View_Helper_Message::MSG_SUCCESS : Ccsd_View_Helper_Message::MSG_ERROR,
            $isPlanned ? self::MSG_DOI_RETRY_PLANNED : self::MSG_DOI_NOT_FAILED
        );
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
     * The paper and its report when the user may deposit it now. Otherwise the request is answered.
     *
     * @return array{Episciences_Paper, ReviewReport|null}|null
     */
    private function resolveDeposit(): ?array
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
        $ineligibility = $this->eligibilityPolicy()->check($this->journal(), $paper, (string)$doiStatus, $report);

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
        $authors = is_array($stored['authors'] ?? null) ? array_map(ReportAuthor::tryFrom(...), array_values($stored['authors'])) : [];
        $authors = array_values(array_filter($authors));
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

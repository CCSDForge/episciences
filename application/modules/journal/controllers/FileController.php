<?php

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use Episciences\AppRegistry;
use Episciences\Files\UploadedFileToken;
use Episciences\Http\PositiveId;
use Episciences\Mail\HistoryScope;
use Episciences\Paper\ManagementRefusal;
use Episciences\Paper\PaperAccess;
use Episciences\Paper\Files\DocumentFilePolicy;
use Episciences\Paper\Files\DocumentFileWriteContext;
use Episciences\Security\AccessLog;
use Episciences\Upload\SafeFileName;

require_once APPLICATION_PATH . '/modules/common/controllers/DefaultController.php';
require_once APPLICATION_PATH . '/modules/common/controllers/PaperDefaultController.php';

class FileController extends DefaultController
{
    use Episciences_Paper_AccessControlControllerTrait;

    /** Paper management page, used by Episciences_Paper_AccessControlControllerTrait */
    public const ADMINISTRATE_PAPER_CONTROLLER = PaperDefaultController::ADMINISTRATE_PAPER_CONTROLLER;

    /** Upload directories (see buildStorageFolder()): mail attachments, temporary versions, copy-editing answers */
    public const PATH_ATTACHMENTS = '';
    public const PATH_TMP_ATTACHMENTS = 'tmp_attachments';
    public const PATH_CE_ATTACHMENTS = 'ce_attachments';
    private const UPLOAD_PATHS = [self::PATH_ATTACHMENTS, self::PATH_TMP_ATTACHMENTS, self::PATH_CE_ATTACHMENTS];

    /** The paper targeted by an upload or a removal is not one of the journal: answered 404, not 403 */
    private bool $isDocumentNotFound = false;

    public function indexAction(): void
    {
        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender();
        $params = $this->getRequest()->getParams();

        $filename = (string)($params['filename'] ?? '');
        $extension = (string)($params['extension'] ?? '');

        // Only serve flat file names (same shape as the "files" route).
        if (
            !preg_match('/^[\w ]+$/D', $filename) ||
            !preg_match('/^\w+$/D', $extension) ||
            str_ends_with($filename, '-crypto')
        ) {
            $this->logUnsafeFlatName($filename, $extension);
            $this->getResponse()->setHttpResponseCode(404);
            return;
        }

        $this->loadFile(REVIEW_FILES_PATH, $filename . '.' . $extension);
    }

    /**
     * The names refused by indexAction() are only logged when they try to reach another file:
     * a directory part, a control character or a reserved file (arXiv encryption key).
     */
    private function logUnsafeFlatName(string $filename, string $extension): void
    {
        if (str_ends_with($filename, '-crypto')) {
            AccessLog::denied(AccessLog::UNSAFE_PATH, 'reserved_file_name');
        } elseif (
            SafeFileName::isUnsafe($filename . '.' . $extension) ||
            SafeFileName::hasControlCharacter($filename . $extension)
        ) {
            AccessLog::denied(AccessLog::UNSAFE_PATH, 'unsafe_file_name');
        }
    }

    public function docfilesAction(): void
    {
        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender();
        $params = $this->getRequest()->getParams();

        $folder = $params['folder'] ?? '';
        if ($folder === 'ce') {
            $folder = Episciences_CommentsManager::COPY_EDITING_SOURCES;
        }

        // Other sub-directories of the document (reports, ratings, tmp...) have their own access rules
        if (!in_array($folder, DocumentFilePolicy::FOLDERS, true)) {
            if ($folder !== '') {
                AccessLog::denied(AccessLog::UNSAFE_PATH, 'unexpected_folder', ['folder' => $folder]);
            }
            $this->getResponse()->setHttpResponseCode(404);
            return;
        }

        $parentCommentId = $params['parentCommentId'] ?? null;
        $docId = (int)$params['docId'];
        $filename = $params['filename'] ?? null;
        $extension = $params['extension'] ?? null;

        // Missing name, or forged as an array (filename[]=...)
        if (!is_string($filename) || ($extension !== null && !is_string($extension))) {
            $this->getResponse()->setHttpResponseCode(404);
            return;
        }

        $file = $filename;

        if (!empty($extension)) {
            $file .= '.' . $extension;
        }

        // The folder allow-list would be pointless if a segment could climb out of it (e.g. "../reports").
        // Only copy-editing files are stored by comment: elsewhere the access check, made on the file name,
        // would not be about the file served.
        if (!SafeFileName::isBare($file)) {
            if (SafeFileName::isUnsafe($file)) {
                AccessLog::denied(AccessLog::UNSAFE_PATH, 'unsafe_file_name', ['file' => $file]);
            }
            $this->getResponse()->setHttpResponseCode(404);
            return;
        }

        if (
            null !== $parentCommentId &&
            ($folder !== DocumentFilePolicy::FOLDER_COPY_EDITING || !preg_match('/^\d+$/D', (string)$parentCommentId))
        ) {
            AccessLog::denied(AccessLog::UNSAFE_PATH, 'unexpected_parent_comment_id', [
                'folder' => $folder,
                'parent_comment_id' => $parentCommentId,
            ]);
            $this->getResponse()->setHttpResponseCode(404);
            return;
        }

        // Trusted base: the document directory. The folder / parentCommentId / file
        // segments are user-influenced and confined under it by resolveSafePath().
        $relativePath = $folder . '/';

        if (null !== $parentCommentId) {
            $relativePath .= $parentCommentId . '/';
        }

        $relativePath .= $file;

        // 404 rather than 403: do not disclose that the file exists
        if (!$this->isAllowedToReadDocumentFile($docId, $folder, $file)) {
            $this->getResponse()->setHttpResponseCode(404);
            return;
        }

        $this->loadFile(Episciences_PapersManager::buildDocumentPath($docId), $relativePath);
    }

    /**
     * The files of a paper version are only given to the users who see them on the paper pages
     * (see DocumentFilePolicy).
     */
    protected function isAllowedToReadDocumentFile(int $docId, string $folder, string $file): bool
    {
        try {
            $paper = $this->findPaper($docId);

            if (!$paper) {
                return false;
            }

            // Public file: the user's roles do not matter
            if (DocumentFilePolicy::isPublic($folder, $paper->isPublished())) {
                return true;
            }

            $review = $this->findJournal();
            $uid = (int)Episciences_Auth::getUid();

            // As on the paper pages: a deleted or removed paper is closed to its author, co-authors and reviewers
            $isClosed = self::isDeletedOrRemoved($paper);
            $isOwnerOrCoAuthor = !$isClosed && $paper->isOwnerOrCoAuthor();
            $isReviewer = !$isClosed && array_key_exists($uid, $paper->getReviewers());

            // The author and the reviewers only see some of the comments: the type of the comment carrying the file decides
            $commentTypes = ($isOwnerOrCoAuthor || $isReviewer) && $folder === DocumentFilePolicy::FOLDER_COMMENTS
                ? $this->findCommentTypes($docId, $file)
                : [];

            $isAllowed = DocumentFilePolicy::isAllowed(
                $folder,
                $paper->isPublished(),
                $isOwnerOrCoAuthor,
                static::isConflictDetected($paper, $review),
                // As on the administration page (findManagementRefusal()), the author never handles their own paper
                !$paper->isOwner() && static::isEditorialStaff($paper, $review->getSettings()),
                $isReviewer,
                $commentTypes
            );

            if (!$isAllowed) {
                AccessLog::denied(AccessLog::NOT_FOUND_MASKED, 'document_file_access', [
                    'docid' => $docId,
                    'folder' => $folder,
                    'file' => $file,
                ]);
            }

            return $isAllowed;
        } catch (Exception $e) {
            // Refused, but not to be mistaken for a missing file
            AppRegistry::getMonoLogger()?->warning('Document file access check failed', [
                'docId' => $docId,
                'folder' => $folder,
                'file' => $file,
                'exception' => $e->getMessage(),
            ]);
            return false;
        }
    }

    /**
     * The files of the temporary versions are shared by all the versions of the paper: the user must be allowed
     * on one of them (see DocumentFilePolicy::isTemporaryVersionFileAllowed()).
     */
    protected function isAllowedToReadTemporaryVersionFile(int $paperId): bool
    {
        return $this->isAllowedOnTemporaryVersionFiles($paperId, false);
    }

    /**
     * @param bool $toWrite upload or removal (see DocumentFilePolicy::isTemporaryVersionFileWritable()), else reading
     */
    private function isAllowedOnTemporaryVersionFiles(int $paperId, bool $toWrite): bool
    {
        try {
            $review = $this->findJournal();
            $uid = (int)Episciences_Auth::getUid();
            $hasConflict = null;
            $hasVersion = false;
            // Only the assignment to the paper depends on the version
            $isStaffOfEveryPaper = static::isEditorialStaffOfEveryPaper($review->getSettings());

            // The versions are loaded one at a time, the latest first: the first one granting access ends the check
            foreach ($this->findPaperVersions($paperId) as $paper) {
                $hasVersion = true;
                // Reading follows the paper pages: a deleted or removed version is closed to its author, co-authors
                // and reviewers (see isAllowedToReadDocumentFile())
                $isClosed = !$toWrite && self::isDeletedOrRemoved($paper);
                $isOwnerOrCoAuthor = !$isClosed && $paper->isOwnerOrCoAuthor();
                // Not isAssignedEditorOrCopyEditor(), which loads the latest version again: it is one of the versions.
                // The author never handles their own paper (findManagementRefusal()).
                $isEditorialStaff = !$paper->isOwner()
                    && ($isStaffOfEveryPaper || $paper->getEditor($uid) || $paper->getCopyEditor($uid));

                // Only withdraws the access of the editorial staff: not looked up for the others. Declared for the
                // paper, not for a version: looked up once.
                if ($isEditorialStaff) {
                    $hasConflict ??= static::isConflictDetected($paper, $review);
                }

                $isAllowed = $toWrite
                    ? DocumentFilePolicy::isTemporaryVersionFileWritable($isOwnerOrCoAuthor, (bool)$hasConflict, $isEditorialStaff)
                    : DocumentFilePolicy::isTemporaryVersionFileAllowed(
                        $isOwnerOrCoAuthor,
                        (bool)$hasConflict,
                        $isEditorialStaff,
                        !$isClosed && array_key_exists($uid, $paper->getReviewers())
                    );

                if ($isAllowed) {
                    return true;
                }
            }

            // No version: the paper is not one of the journal, refused as an unknown paper
            if (!$hasVersion) {
                $this->isDocumentNotFound = true;
            } else {
                // Reading is refused with a 404, upload and removal with a 403
                AccessLog::denied(
                    $toWrite ? AccessLog::HTTP_FORBIDDEN : AccessLog::NOT_FOUND_MASKED,
                    $toWrite ? 'temporary_version_file_write' : 'temporary_version_file_access',
                    ['paperid' => $paperId]
                );
            }

            return false;
        } catch (Exception $e) {
            // Refused, but not to be mistaken for a missing file
            AppRegistry::getMonoLogger()?->warning('Temporary version file access check failed', [
                'paperId' => $paperId,
                'exception' => $e->getMessage(),
            ]);
            return false;
        }
    }

    /**
     * A paper version deleted by its author or removed by the journal: its pages are closed to everyone but its
     * editorial staff (see findManagementRefusal()).
     */
    private static function isDeletedOrRemoved(Episciences_Paper $paper): bool
    {
        return $paper->isDeleted() || $paper->isRemoved();
    }

    /**
     * Versions of the paper in the current journal, the latest first (see
     * Episciences_PapersManager::getDocIdsByPaperIdInJournal()), each one loaded when it is reached
     *
     * @return iterable<Episciences_Paper>
     * @throws Exception
     */
    protected function findPaperVersions(int $paperId): iterable
    {
        foreach (Episciences_PapersManager::getDocIdsByPaperIdInJournal($paperId, RVID) as $docId) {
            $paper = $this->findPaper($docId);

            if ($paper) {
                yield $paper;
            }
        }
    }

    /**
     * @throws Exception
     */
    protected function findPaper(int $docId): ?Episciences_Paper
    {
        return Episciences_PapersManager::get($docId, false, RVID) ?: null;
    }

    /**
     * @throws Exception
     */
    protected function findJournal(): Episciences_Review
    {
        $review = Episciences_ReviewsManager::find(RVID);

        if (!$review) {
            throw new RuntimeException(sprintf('Journal #%d not found', RVID));
        }

        $review->loadSettings();
        return $review;
    }

    /**
     * @return int[]
     */
    protected function findCommentTypes(int $docId, string $file): array
    {
        return Episciences_CommentsManager::findTypesByAttachment($docId, $file);
    }

    // load an e-mail attached file

    /**
     * @throws Exception
     */
    public function attachmentsAction(): void
    {
        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender();

        // E-mail attachments are not public: require an authenticated user.
        if (!Episciences_Auth::isLogged()) {
            $this->getResponse()->setHttpResponseCode(403);
            return;
        }

        $params = $this->getRequest()->getParams();

        // No sub-directory when the route does not give one
        $subDirectories = $params['sub_directories'] ?? '';
        $filename = $params['filename'] ?? null;
        $extension = $params['extension'] ?? null;

        if (!is_string($subDirectories) || !self::isFileNamePart($filename) || !self::isFileNamePart($extension)) {
            $this->getResponse()->setHttpResponseCode(404);
            return;
        }

        $file = $filename . '.' . $extension;

        // Same answer as a missing file
        if (!$this->isAllowedToReadMailAttachment(self::mailAttachmentPath($subDirectories, $file))) {
            $this->redirectToMissingFile();
            return;
        }

        // Trusted base: the attachments directory. sub_directories and file are
        // user-influenced and confined under it by resolveSafePath().
        $baseDir = REVIEW_FILES_PATH . Episciences_Mail_Send::ATTACHMENTS;
        $relativePath = DIRECTORY_SEPARATOR . rtrim($subDirectories, '/\\') . DIRECTORY_SEPARATOR . $file;

        $this->loadFile($baseDir, $relativePath, true);
    }

    /**
     * Path of a mail attachment relative to REVIEW_FILES_PATH, as written in the mail log
     */
    private static function mailAttachmentPath(string $subDirectories, string $file): string
    {
        $directories = trim((string)preg_replace('#/+#', '/', $subDirectories), '/');

        return Episciences_Mail_Send::ATTACHMENTS . '/' . ($directories === '' ? '' : $directories . '/') . $file;
    }

    /**
     * A mail attachment is given to the user writing the mail (attachments directory of their session), or when a
     * mail of the journal carrying exactly this file is in their mail history (see HistoryScope) or concerns a
     * paper they may manage (as the paper history, see findManagementRefusal()).
     *
     * @param string $path relative to REVIEW_FILES_PATH (see mailAttachmentPath())
     */
    protected function isAllowedToReadMailAttachment(string $path): bool
    {
        if ($this->isInCurrentAttachmentsDirectory($path)) {
            return true;
        }

        // Roles of the mail history and of the paper management: the mail log is not searched for the others
        if (!Episciences_Auth::isAllowedToManagePaper()) {
            AccessLog::denied(AccessLog::NOT_FOUND_MASKED, 'mail_attachment_access');
            return false;
        }

        try {
            // The mails of the paper the directory is named after first: searching the whole mail log is slow
            $paperEntries = Episciences_Mail::findLogEntriesWithAttachment($path, RVID, $this->findDocIdsOfAttachmentsDirectory($path));

            if ($this->hasReadableMail($paperEntries)) {
                return true;
            }

            // The directory may have been used for a mail about another paper, or about none
            $entries = Episciences_Mail::findLogEntriesWithAttachment($path, RVID);
            $refusedIds = array_column($paperEntries, 'id');
            $otherEntries = array_values(array_filter(
                $entries,
                static fn(array $entry): bool => !in_array($entry['id'], $refusedIds, true)
            ));

            if ($this->hasReadableMail($otherEntries)) {
                return true;
            }
        } catch (Exception $e) {
            // Refused, but not to be mistaken for a missing file
            AppRegistry::getMonoLogger()?->warning('Mail attachment access check failed', [
                'exception' => $e->getMessage(),
            ]);
            return false;
        }

        AccessLog::denied(AccessLog::NOT_FOUND_MASKED, 'mail_attachment_access', [
            'mail_ids' => array_column($entries, 'id'),
        ]);

        return false;
    }

    /**
     * Versions of the paper whose attachments directory holds the file: the directory is named after a paper id or
     * a document id (see Episciences_Tools::getAttachmentsPath()). None for a mailing.
     *
     * @return list<int>
     */
    private function findDocIdsOfAttachmentsDirectory(string $path): array
    {
        $docId = PositiveId::from(explode('/', $path)[1] ?? null);

        return $docId === null ? [] : Episciences_PapersManager::getDocIdsOfSamePaperInJournal($docId, RVID);
    }

    /**
     * @param list<array{id: int, docid: int|null}> $entries mail log entries of the journal
     * @throws Exception
     */
    private function hasReadableMail(array $entries): bool
    {
        // The paper first: the scope of the mail history is longer to compute
        return $entries !== [] && ($this->hasMailOfManagedPaper($entries) || $this->hasMailInHistory($entries));
    }

    /**
     * The attachments directory of the mail being written, kept in session by the upload
     */
    private function isInCurrentAttachmentsDirectory(string $path): bool
    {
        // Plain directory and file names only: no relative segment, no backslash
        if (str_contains($path, '\\') || preg_match('#(^|/)\.{1,2}(/|$)#', $path) === 1) {
            return false;
        }

        $session = new Zend_Session_Namespace(SESSION_NAMESPACE);
        $directory = $session->currentAttachmentsPath ?? null;
        $attachmentsRoot = REVIEW_FILES_PATH . Episciences_Mail_Send::ATTACHMENTS . '/';

        if (!is_string($directory)) {
            return false;
        }

        $directory = rtrim($directory, '/') . '/';

        // A directory of one mail, never the whole attachments directory
        return strlen($directory) > strlen($attachmentsRoot)
            && str_starts_with($directory, $attachmentsRoot)
            && str_starts_with(REVIEW_FILES_PATH . $path, $directory);
    }

    /**
     * @param list<array{id: int, docid: int|null}> $entries mail log entries of the journal
     * @throws Exception
     */
    private function hasMailInHistory(array $entries): bool
    {
        // Same roles as the mail history page
        if (!Episciences_Auth::isSecretary() && !Episciences_Auth::isEditor()) {
            return false;
        }

        $scope = HistoryScope::forLoggedUser($this->findJournal());
        $mail = new Episciences_Mail();
        $mail->setRvid(RVID);

        foreach ($entries as $entry) {
            if ($mail->isInHistory($entry['id'], $scope->docIds, $scope->historyOptions())) {
                return true;
            }
        }

        return false;
    }

    /**
     * Mail sent from a paper page: read by the users allowed on the paper history (administratepaper/log)
     *
     * @param list<array{id: int, docid: int|null}> $entries mail log entries of the journal
     * @throws Exception
     */
    private function hasMailOfManagedPaper(array $entries): bool
    {
        if (!Episciences_Auth::isAllowedToManagePaper()) {
            return false;
        }

        $journal = null;

        foreach (array_unique(array_filter(array_column($entries, 'docid'))) as $docId) {
            $paper = $this->findPaper($docId);

            if ($paper === null) {
                continue;
            }

            $journal ??= $this->findJournal();
            $refusal = $this->findManagementRefusal($journal, $paper);

            // As the paper history: a deleted or removed paper is still read by its editorial staff
            if ($refusal !== null && !PaperAccess::READ->refuses($refusal)) {
                $refusal = $this->findEditorialRefusal($journal, $paper);
            }

            if ($refusal === null) {
                return true;
            }
        }

        return false;
    }

    /**
     * Files of the temporary versions of a paper: the route segment is the paper id, the files being stored by paper
     */
    public function tmpAction(): void
    {
        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender();
        $params = $this->getRequest()->getParams();

        $paperId = (int)($params['docId'] ?? 0);
        $filename = $params['filename'] ?? '';
        $extension = $params['extension'] ?? '';

        // Forged as an array (filename[]=...)
        if (!is_string($filename) || !is_string($extension)) {
            $this->getResponse()->setHttpResponseCode(404);
            return;
        }

        $file = $filename . '.' . $extension;

        if (!SafeFileName::isBare($file)) {
            if (SafeFileName::isUnsafe($file)) {
                AccessLog::denied(AccessLog::UNSAFE_PATH, 'unsafe_file_name', ['file' => $file]);
            }
            $this->getResponse()->setHttpResponseCode(404);
            return;
        }

        // 404 rather than 403: do not disclose that the file exists
        if ($paperId <= 0 || !$this->isAllowedToReadTemporaryVersionFile($paperId)) {
            $this->getResponse()->setHttpResponseCode(404);
            return;
        }

        $this->loadFile(Episciences_PapersManager::buildDocumentPath($paperId) . '/tmp', $file);
    }

    // access to a rating report attachment
    public function reportAction(): void
    {
        $params = $this->getRequest()->getParams();

        $id = PositiveId::from($params['id'] ?? null);
        $filename = $params['filename'] ?? null;
        $extension = $params['extension'] ?? null;

        if (!self::isFileNamePart($filename) || !self::isFileNamePart($extension)) {
            $this->renderNotFound();
            return;
        }

        $file = $filename . '.' . $extension;

        // Only the reports on a paper of the journal: an unknown report and a report of another journal are answered alike
        $report = $id === null ? false : Episciences_Rating_Report::findById($id);
        $paper = $report ? Episciences_PapersManager::get($report->getDocid(), true, RVID) : false;

        if (!$report || !$paper || $paper->getRvid() !== RVID) {
            $this->renderNotFound('report_not_in_journal');
            return;
        }

        // Rating reports are confidential: access control aligns with the report
        // display gate that filters by user role and criterion visibility.

        $review = Episciences_ReviewsManager::find(RVID);
        $review->loadSettings();

        // Resolve all role-related flags here (controller context) to keep
        // the Access class free of static dependencies and fully testable.
        // Note: isReportsVisibleToAuthor() already calls isOwner() internally,
        // which handles the "switch user" (su) case via getOriginalIdentity().
        $uid = Episciences_Auth::isLogged() ? Episciences_Auth::getUid() : null;

        // Same conflict of interest check as the other paper pages, including the
        // answer of the original user when signed in as another one (su).
        // A visitor is not logged in: no role grants them access anyway.
        $hasConflict = $uid !== null && static::isConflictDetected($paper, $review);

        $isAllowed = Episciences_Rating_Report_Access::mayDownloadAttachment(
            paper: $paper,
            report: $report,
            filename: $file,
            uid: $uid,
            review: $review,
            isSecretary: Episciences_Auth::isSecretary(),
            isEditor: Episciences_Auth::isEditor(),
            isCopyEditor: Episciences_Auth::isCopyEditor(),
            isReportsVisibleToAuthor: $paper->isReportsVisibleToAuthor(),
            hasConflict: $hasConflict
        );

        if (!$isAllowed) {
            // Return 404 rather than 403 to avoid disclosing the report's existence.
            $this->renderNotFound('rating_report_access');
            return;
        }

        // Trusted base derived from the persisted report (docid/uid), the file name is
        // user-influenced and confined under it by resolveSafePath().
        $baseDir = REVIEW_FILES_PATH . $report->getDocid() . '/reports/' . $report->getUid();
        $filepath = $this->resolveSafePath($baseDir, $file);

        if ($filepath === null) {
            $this->renderNotFound();
            return;
        }

        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender();
        $this->openFile($filepath);
    }

    /**
     * Renders a generic 404 "file not found" error page.
     *
     * @param string $deniedReason set when the 404 hides an access refusal rather than a missing file
     */
    private function renderNotFound(string $deniedReason = ''): void
    {
        if ($deniedReason !== '') {
            AccessLog::denied(AccessLog::NOT_FOUND_MASKED, $deniedReason);
        }

        $this->getResponse()->setHttpResponseCode(404);
        $this->view->message = "Fichier introuvable";
        $this->view->description = "Le fichier demandé n'existe pas, ou bien vous n'avez pas les autorisations nécessaires pour y accéder.";
        $this->renderScript('error/error.phtml');
    }

    /**
     * Resolves a user-influenced relative path under a trusted base directory
     * (preventing path traversal) and streams the file if it is readable.
     *
     * @param string $baseDir Trusted base directory
     * @param string $relativePath User-influenced path, relative to $baseDir
     * @param bool $forceDownload
     */
    protected function loadFile(string $baseDir, string $relativePath, bool $forceDownload = false): void
    {
        $filepath = $this->resolveSafePath($baseDir, $relativePath);

        if ($filepath !== null && is_readable($filepath)) {
            $this->openFile($filepath, $forceDownload);
        } else {
            $this->redirectToMissingFile();
        }
    }

    private function redirectToMissingFile(): void
    {
        $message = '<strong>' . $this->view->translate("Le fichier n'existe pas.") . '</strong>';
        $this->_helper->FlashMessenger->setNamespace('warning')->addMessage($message);
        $this->_helper->redirector('notfound', 'index', null, [PREFIX_ROUTE => RVCODE]);
    }

    /**
     *
     */
    public function uploadAction(): void
    {
        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender();

        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();

        // Uploading files is reserved to authenticated users (submission /
        // paper-management flows) and requires a valid request token.
        if (!Episciences_Auth::isLogged() || !Episciences_Csrf_Helper::validateRequestToken($request)) {
            $this->getResponse()->setHttpResponseCode(403);
            echo Zend_Json::encode(['status' => 'error']);
            return;
        }

        $result = [];
        $fileToken = $this->uploadedFileToken();

        if (!$fileToken->isConfigured()) {
            // Without a token, the file could neither be removed nor attached to an answer
            AppRegistry::getMonoLogger()?->error(sprintf('Upload refused: %s is not configured', UploadedFileToken::SECRET_CONSTANT_NAME));
            $result['status'] = 'error';
            $result['messages'] = [$this->view->translate("Le fichier n'a pas pu être enregistré. Veuillez réessayer.")];
        } elseif ($this->isPostMaxSizeReached()) {
            $result ['status'] = 'error';
            $result ['messages'][] = $this->buildReachedMessage();
        } else {
            // Copy editing : modifier le path
            $path = (string)$request->getPost('path');
            $pcId = self::optionalId($request->getPost('pcId'));
            $docId = self::optionalId($request->getPost('docId'));
            $givenPaperId = self::optionalId($request->getPost('paperId'));

            if (!in_array($path, self::UPLOAD_PATHS, true) || $pcId === null || $docId === null || $givenPaperId === null) {
                $this->getResponse()->setHttpResponseCode(400);
                echo Zend_Json::encode(['status' => 'error']);
                return;
            }

            $paperId = $this->resolvePaperId($docId, $givenPaperId);

            if ($paperId === null || !$this->isAllowedToHandleDocumentFiles($path, $docId, $paperId, $pcId)) {
                $this->getResponse()->setHttpResponseCode($this->documentRefusalCode($paperId));
                echo Zend_Json::encode(['status' => 'error']);
                return;
            }

            try {
                $adapter = new Zend_File_Transfer_Adapter_Http();
                $adapter->addValidators([
                    ['FilesSize', false, MAX_FILE_SIZE],
                    ['Extension', false, ALLOWED_EXTENSIONS],
                    new Episciences_Form_Validate_MimeType()
                ]);

                $files = $adapter->getFileInfo();
                foreach ($files as $info) {

                    $filename = Ccsd_Tools::cleanFileName($info['name']);

                    if (!$adapter->isUploaded() || !$adapter->isValid()) {
                        $result ['status'] = 'error';
                        $result['messages'] = $adapter->getMessages();
                        break;
                    }

                    // todo : créer classe upload
                    // todo: créer classe filesManager
                    // todo: prendre le chemin en paramètre

                    $sFolder = $this->buildStorageFolder($path, $paperId, $docId, $pcId);

                    Episciences_Tools::recursiveMkdir($sFolder);

                    // only for files uploaded in attachments directory

                    if (empty($path)) {
                        Episciences_Auth::setCurrentAttachmentsPathInSession($sFolder);
                    } else {
                        Episciences_Auth::resetCurrentAttachmentsPath();
                    }

                    // rotate filename
                    $filename = $this->uploadFileName($sFolder, $filename, $path, $docId, $pcId);

                    if ($filename === null) {
                        $result['status'] = 'error';
                        $result['messages'] = [$this->view->translate("Le fichier n'a pas pu être enregistré. Veuillez réessayer.")];
                        break;
                    }

                    // move file to tmp folder
                    if (move_uploaded_file($info['tmp_name'], $sFolder . $filename)) {
                        $result['status'] = 'success';
                        $result['filename'] = $filename;
                        $result['fileUrl'] = $this->buildFileUrl($filename, $path, $paperId, $docId, $pcId);
                        // Only whoever uploaded the file can remove it or attach it to an answer
                        $result['fileToken'] = $fileToken->sign($sFolder, $filename);
                    }
                }

            } catch (Exception $e) {
                // The message may hold server paths (e.g. Episciences_Tools::recursiveMkdir()): logged, not displayed
                AppRegistry::getMonoLogger()?->error('Upload failed', ['exception' => $e->getMessage()]);
                $result['status'] = 'error';
                $result['messages'] = [$this->view->translate("Le fichier n'a pas pu être enregistré. Veuillez réessayer.")];
            }

            // No file received or the file could not be stored: never let the client believe the upload succeeded
            if (!isset($result['status'])) {
                $result['status'] = 'error';
                $result['messages'] = [$this->view->translate("Le fichier n'a pas pu être enregistré. Veuillez réessayer.")];
            }

        }

        echo Zend_Json::encode($result);

    }

    /**
     * @throws Zend_Db_Statement_Exception
     */
    public function deleteAction(): void
    {
        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender();
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();

        // Mutating action: require POST, an authenticated user and a valid
        // request token.
        if (!$request->isPost() || !Episciences_Auth::isLogged()) {
            $this->getResponse()->setHttpResponseCode(403);
            return;
        }

        if (!Episciences_Csrf_Helper::validateRequestToken($request)) {
            $this->getResponse()->setHttpResponseCode(403);
            return;
        }

        // attachments path
        $path = (string)$request->getPost('path');
        $filename = (string)$request->getPost('file');
        $docId = self::optionalId($request->getPost('docId'));
        $pcId = self::optionalId($request->getPost('pcId'));
        $givenPaperId = self::optionalId($request->getPost('paperId'));

        if (!in_array($path, self::UPLOAD_PATHS, true) || $docId === null || $pcId === null || $givenPaperId === null) {
            $this->getResponse()->setHttpResponseCode(400);
            return;
        }

        $paperId = $this->resolvePaperId($docId, $givenPaperId);

        // Only a flat file name is expected here; strip any directory component
        // to neutralise path traversal (e.g. "../../somefile").
        if (SafeFileName::isUnsafe($filename)) {
            AccessLog::denied(AccessLog::UNSAFE_PATH, 'unsafe_file_name', ['file' => $filename]);
        }
        $filename = basename($filename);

        if ($filename === '' || $filename === '.' || $filename === '..') {
            $this->getResponse()->setHttpResponseCode(400);
            return;
        }

        if ($paperId === null || !$this->isAllowedToHandleDocumentFiles($path, $docId, $paperId, $pcId)) {
            $this->getResponse()->setHttpResponseCode($this->documentRefusalCode($paperId));
            return;
        }

        $baseDir = $this->buildStorageFolder($path, $paperId, $docId, $pcId);

        // Only the files uploaded by the user, not the other files of the same directory
        if (!$this->uploadedFileToken()->isValid($baseDir, $filename, $request->getPost('token'))) {
            AccessLog::denied(AccessLog::TOKEN_INVALID, 'uploaded_file_token', ['path' => $path, 'file' => $filename]);
            $this->getResponse()->setHttpResponseCode(403);
            return;
        }

        // Only the uploads not submitted yet can be removed: the files of a saved answer are read by the editors
        if (
            ($path === self::PATH_TMP_ATTACHMENTS && $this->isSubmittedTemporaryVersionFile($paperId, $filename)) ||
            ($path === self::PATH_CE_ATTACHMENTS && $this->isSubmittedCopyEditingFile($docId, $pcId, $filename))
        ) {
            $this->getResponse()->setHttpResponseCode(403);
            return;
        }

        $filepath = $this->resolveSafePath($baseDir, $filename);

        if ($filepath !== null && is_file($filepath)) {
            unlink($filepath);
        }
    }

    /**
     * @throws GuzzleException
     * @throws Zend_Db_Adapter_Exception
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     */
    public function oafilesAction(): void
    {
        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender();

        $params = $this->getRequest()->getParams();

        $docId = PositiveId::from($params['docId'] ?? null);
        $file = self::repositoryFileName($params);

        if ($docId === null || $file === null) {
            $this->renderRepositoryFileNotFound();
            return;
        }

        $paper = Episciences_PapersManager::get($docId, true, RVID);

        // An unknown paper and a paper of another journal are answered alike
        if (!$paper || $paper->getRvid() !== RVID) {
            AccessLog::denied(AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal', ['docid' => $docId]);
            $this->renderRepositoryFileNotFound();
            return;
        }

        if (!$paper->hasFilesEnrichment() || $paper->getRepoid() === 0) {
            $this->renderRepositoryFileNotFound();
            return;
        }

        $this->redirectsIfHaveNotEnoughPermissions($paper);

        $this->redirectWithFlashMessageIfPaperIsRemovedOrDeleted($paper);

        /** @var Episciences_Paper_File | null $oFile */
        $oFile = $paper->getFileByName($file);

        if (!$oFile) {
            $message = $this->view->translate("Le document demandé a été supprimé par son auteur.");
            $this->_helper->FlashMessenger->setNamespace('warning')->addMessage($message);
            $this->redirect($this->url(['controller' => 'index']));
            return;
        }

        $url = $oFile->getSelfLink();

        $mainDocumentContent = $this->getMainDocumentContent($paper, $url);

        $this->updatePaperStats($paper, Episciences_Paper_Visits::CONSULT_TYPE_FILE);
        header("Content-Disposition: attachment; filename=$file");
        header('Content-type: ' . $oFile->getFileType());
        header('Cache-Control: private, max-age=0, must-revalidate');
        header('Pragma: public');

        echo $mainDocumentContent;

    }

    /**
     * Name of a repository file of a paper: name, extension and optional second extension (e.g. "data.tar.gz")
     *
     * @param array<string, mixed> $params
     */
    private static function repositoryFileName(array $params): ?string
    {
        $filename = $params['filename'] ?? null;
        $extension = $params['first-extension'] ?? null;
        $latestExtension = $params['latest-extension'] ?? null;

        if (!self::isFileNamePart($filename) || !self::isFileNamePart($extension)) {
            return null;
        }

        if ($latestExtension === null) {
            return $filename . '.' . $extension;
        }

        return is_string($latestExtension) ? $filename . '.' . $extension . '.' . $latestExtension : null;
    }

    /**
     * A file name or an extension given by the request: a non-empty string
     */
    private static function isFileNamePart(mixed $value): bool
    {
        return is_string($value) && $value !== '';
    }

    private function renderRepositoryFileNotFound(): void
    {
        $this->getResponse()->setHttpResponseCode(404);
        $this->renderScript('index/notfound.phtml');
    }

    /**
     * When an upload or a removal targets a document's storage (docId or paperId given), the paper must be one of
     * the journal, and the user its author, a co-author or its editorial staff out of conflict of interest (see
     * isAllowedToHandleDocumentAttachments()).
     * The files of the temporary versions and of the copy-editing answers have their own rules (see
     * isAllowedToHandleTemporaryVersionFiles() and isAllowedToHandleCopyEditingFiles()).
     */
    protected function isAllowedToHandleDocumentFiles(string $path, int $docId, int $paperId, int $pcId = 0): bool
    {
        if ($path === self::PATH_TMP_ATTACHMENTS) {
            return $this->isAllowedToHandleTemporaryVersionFiles($paperId);
        }

        if ($path === self::PATH_CE_ATTACHMENTS) {
            return $this->isAllowedToHandleCopyEditingFiles($docId, $pcId);
        }

        if (!$docId && !$paperId) {
            // session-scoped attachments directory: no document involved
            return true;
        }

        return $this->isAllowedToHandleDocumentAttachments($docId, $paperId);
    }

    /**
     * Files attached to a message about a paper of the journal (see DocumentFilePolicy::isDocumentAttachmentWritable()).
     * An unknown paper and a paper of another journal are refused alike.
     */
    private function isAllowedToHandleDocumentAttachments(int $docId, int $paperId): bool
    {
        $logContext = ['docid' => $docId, 'paperid' => $paperId];

        try {
            $paper = $docId ? $this->findPaper($docId) : $this->findLatestVersion($paperId);

            if (!$paper || $paper->getRvid() !== RVID) {
                AccessLog::denied(AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal', $logContext);
                $this->isDocumentNotFound = true;
                return false;
            }

            $review = $this->findJournal();
            $uid = (int)Episciences_Auth::getUid();
            // Assignments are withdrawn from the earlier versions: looked up on the latest one for those
            $isEditorialStaff = static::isEditorialStaffOfEveryPaper($review->getSettings())
                || $paper->isAssignedEditorOrCopyEditor($uid);

            $context = new DocumentFileWriteContext(
                $paper->isOwnerOrCoAuthor(),
                $isEditorialStaff,
                // Only withdraws the access of the editorial staff: not looked up for the others
                $isEditorialStaff && static::isConflictDetected($paper, $review)
            );

            if (DocumentFilePolicy::isDocumentAttachmentWritable($context)) {
                return true;
            }

            AccessLog::denied(AccessLog::HTTP_FORBIDDEN, 'document_file_write', $logContext);
            return false;
        } catch (Exception $e) {
            AppRegistry::getMonoLogger()?->warning('Document file access check failed', [
                'docId' => $docId,
                'paperId' => $paperId,
                'exception' => $e->getMessage(),
            ]);
            return false;
        }
    }

    /**
     * Latest version of the paper in the current journal, temporary versions included
     *
     * @throws Zend_Db_Statement_Exception
     */
    protected function findLatestVersion(int $paperId): ?Episciences_Paper
    {
        return Episciences_PapersManager::getLastPaper($paperId, true, RVID);
    }

    /**
     * Answer to a refused upload or removal: 404 when the version or the paper is not one of the journal (the
     * version of the docId is looked up in the current journal only), else 403
     */
    private function documentRefusalCode(?int $paperId): int
    {
        return $paperId === null || $this->isDocumentNotFound ? 404 : 403;
    }

    /**
     * Optional id posted with an upload or a removal: 0 when it is not given (missing, empty or "0")
     *
     * @return int|null null when it is given but is not a strictly positive integer
     */
    private static function optionalId(mixed $raw): ?int
    {
        if ($raw === null || $raw === '' || $raw === '0' || $raw === 0) {
            return 0;
        }

        return PositiveId::from($raw);
    }

    /**
     * The paper id of the version when a docId is given, else the paper id given: resolved once for the access
     * check, the storage folder and the link to the file, so that they cannot disagree. A paper id given with the
     * docId must be the one of the version.
     * Like the save paths of the temporary versions, a version without paper id falls back to its docId.
     *
     * @return int|null null when the version cannot be loaded or does not belong to the paper id given
     */
    protected function resolvePaperId(int $docId, int $paperId): ?int
    {
        if (!$docId) {
            return $paperId;
        }

        try {
            $paper = $this->findPaper($docId);
        } catch (Exception $e) {
            return null;
        }

        if (!$paper) {
            return null;
        }

        $versionPaperId = (int)$paper->getPaperid() ?: (int)$paper->getDocid();

        return !$paperId || $paperId === $versionPaperId ? $versionPaperId : null;
    }

    /**
     * Files of an answer to a copy-editing request, uploaded in the directory of the request before the answer is
     * saved: the request must be one of the paper version, and the user the author, a co-author or the editorial
     * staff of the paper out of conflict of interest (see DocumentFilePolicy::isCopyEditingFileWritable()).
     */
    protected function isAllowedToHandleCopyEditingFiles(int $docId, int $pcId): bool
    {
        try {
            if (!$this->isCopyEditingRequest($docId, $pcId)) {
                AccessLog::denied(AccessLog::HTTP_FORBIDDEN, 'unexpected_copy_editing_request', ['docid' => $docId, 'pcid' => $pcId]);
                return false;
            }

            $paper = $this->findPaper($docId);

            // An unknown paper and a paper of another journal are refused alike
            if (!$paper || $paper->getRvid() !== RVID) {
                AccessLog::denied(AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal', ['docid' => $docId, 'pcid' => $pcId]);
                $this->isDocumentNotFound = true;
                return false;
            }

            $review = $this->findJournal();
            $uid = (int)Episciences_Auth::getUid();
            $isOwnerOrCoAuthor = $paper->isOwnerOrCoAuthor();
            $isEditorialStaff = static::isEditorialStaffOfEveryPaper($review->getSettings())
                || $paper->getEditor($uid)
                || $paper->getCopyEditor($uid);
            // Only withdraws the access of the editorial staff: not looked up for the others
            $hasConflict = $isEditorialStaff && static::isConflictDetected($paper, $review);

            if (DocumentFilePolicy::isCopyEditingFileWritable($isOwnerOrCoAuthor, $hasConflict, $isEditorialStaff)) {
                return true;
            }

            AccessLog::denied(AccessLog::HTTP_FORBIDDEN, 'copy_editing_file_write', ['docid' => $docId, 'pcid' => $pcId]);
            return false;
        } catch (Exception $e) {
            AppRegistry::getMonoLogger()?->warning('Copy-editing file access check failed', [
                'docId' => $docId,
                'pcId' => $pcId,
                'exception' => $e->getMessage(),
            ]);
            return false;
        }
    }

    /**
     * @throws Zend_Db_Statement_Exception
     */
    protected function isCopyEditingRequest(int $docId, int $pcId): bool
    {
        return Episciences_CommentsManager::isCopyEditingRequest($docId, $pcId);
    }

    /**
     * The file is attached to the copy-editing request or to an answer already saved (see
     * copyEditingAttachedFiles()). Considered submitted when the lookup fails, so that it is not removed.
     */
    protected function isSubmittedCopyEditingFile(int $docId, int $pcId, string $file): bool
    {
        $attachedFiles = $this->copyEditingAttachedFiles($docId, $pcId);

        return $attachedFiles === null || in_array($file, $attachedFiles, true);
    }

    /**
     * Names of the files attached to the copy-editing request and to its saved answers (see
     * Episciences_CommentsManager::getCopyEditingAttachments()), null when the lookup fails
     *
     * @return string[]|null
     */
    protected function copyEditingAttachedFiles(int $docId, int $pcId): ?array
    {
        try {
            return Episciences_CommentsManager::getCopyEditingAttachments($docId, $pcId);
        } catch (Exception $e) {
            AppRegistry::getMonoLogger()?->warning('Copy-editing file lookup failed', [
                'docId' => $docId,
                'pcId' => $pcId,
                'exception' => $e->getMessage(),
            ]);
            return null;
        }
    }

    /**
     * Name under which an uploaded file is stored: not the name of another file of the directory and, in the
     * directory of a copy-editing request, not the name of a file of the request or of a saved answer either (an
     * answer's files are moved out of the directory once saved), whose removal is refused (see
     * isSubmittedCopyEditingFile()). Null when these names cannot be looked up.
     */
    protected function uploadFileName(string $folder, string $filename, string $path, int $docId, int $pcId): ?string
    {
        $reservedNames = [];

        if ($path === self::PATH_CE_ATTACHMENTS) {
            $reservedNames = $this->copyEditingAttachedFiles($docId, $pcId);

            if ($reservedNames === null) {
                return null;
            }
        }

        return Episciences_Tools::filenameRotate($folder, $filename, $reservedNames);
    }

    /**
     * Signs the uploaded files and checks the tokens sent back (see UploadedFileToken)
     */
    protected function uploadedFileToken(): UploadedFileToken
    {
        return new UploadedFileToken((int)Episciences_Auth::getUid());
    }

    /**
     * The file is attached to an answer already saved with a temporary version of the paper
     * (see Episciences_CommentsManager::isTemporaryVersionAnswerAttachment()). Considered submitted when the
     * lookup fails, so that it is not removed.
     */
    protected function isSubmittedTemporaryVersionFile(int $paperId, string $file): bool
    {
        try {
            return Episciences_CommentsManager::isTemporaryVersionAnswerAttachment(
                Episciences_PapersManager::getDocIdsByPaperIdInJournal($paperId, RVID),
                $file
            );
        } catch (Exception $e) {
            AppRegistry::getMonoLogger()?->warning('Temporary version file lookup failed', [
                'paperId' => $paperId,
                'file' => $file,
                'exception' => $e->getMessage(),
            ]);
            return true;
        }
    }

    /**
     * The files of the temporary versions are stored by paper (see buildStorageFolder()): uploading or removing
     * one is reserved to the authors and the editorial staff, the reviewers only read them.
     */
    private function isAllowedToHandleTemporaryVersionFiles(int $paperId): bool
    {
        // Without a paper, the files would be stored in a "0/tmp/" directory
        return $paperId > 0 && $this->isAllowedOnTemporaryVersionFiles($paperId, true);
    }

    /**
     * return storage folder
     * @param string $path
     * @param int $paperId
     * @param int $docId
     * @param int $pcId
     * @return string
     * @throws Exception
     */
    private function buildStorageFolder(string $path = "", int $paperId = 0, int $docId = 0, int $pcId = 0): string
    {
        if ($path === self::PATH_TMP_ATTACHMENTS) {
            $folder = $paperId . '/tmp/';
        } elseif ($path === self::PATH_CE_ATTACHMENTS) {
            $folder = $docId;
            $folder .= DIRECTORY_SEPARATOR;
            $folder .= Episciences_CommentsManager::COPY_EDITING_SOURCES;
            $folder .= DIRECTORY_SEPARATOR;
            $folder .= $pcId;
            $folder .= DIRECTORY_SEPARATOR;
        } else {
            return Episciences_Tools::getAttachmentsPath((string)$paperId);
        }
        return REVIEW_FILES_PATH . $folder;
    }

    /**
     * return file url
     * @param string $fileName
     * @param string $path
     * @param int $paperId
     * @param int $docId
     * @param int $pcId
     * @return string
     * @throws Exception
     */
    private function buildFileUrl(string $fileName, string $path, int $paperId, int $docId, int $pcId): string
    {
        // Relative to PREFIX_URL, like the other links built here
        if ($path === self::PATH_TMP_ATTACHMENTS) {
            $fileUrl = ltrim(Episciences_Tools::buildTmpFileUrl($paperId, $fileName), '/');
        } elseif ($path === self::PATH_CE_ATTACHMENTS) {
            $fileUrl = 'docfiles/ce/' . $docId . '/' . $fileName . '/' . $pcId;
        } else {
            $fileUrl = substr(Episciences_Tools::getAttachmentsPath((string)$paperId), mb_strlen(REVIEW_FILES_PATH));
            $fileUrl .= $fileName;
        }
        return self::prefixPath($fileUrl);
    }
}

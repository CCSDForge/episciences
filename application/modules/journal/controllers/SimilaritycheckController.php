<?php

declare(strict_types=1);

use Episciences\Paper\ManagementRefusal;
use Episciences\Paper\PaperAccess;
use Episciences\Security\AccessLog;
use Episciences\Tca\Http\RetryPolicy;
use Episciences\Tca\TcaServices;
use Episciences\Tca\Ui\ActionOutcome;
use Episciences\Tca\Ui\PanelContext;
use Episciences\Tca\Ui\PaperSimilarity;
use Episciences\Tca\Ui\SimilarityAccess;

require_once APPLICATION_PATH . '/modules/common/controllers/PaperDefaultController.php';

/**
 * Turnitin similarity check of a paper version, from its management page (spec §6.3, §6.4): the panel and its buttons.
 *
 * Every action checks, server side (§6.2): the paper access rules of the page (journal, own submission, conflict of
 * interest), then SimilarityAccess (chief editors, administrators, secretaries, assigned editors and guest editors).
 * A button is only accepted when the panel offers it (PaperSimilarity). The script requests get JSON, never cached
 * (scores, viewer URL); changes are POST requests with the CSRF token of the session.
 */
class SimilaritycheckController extends PaperDefaultController
{
    use Episciences_Paper_AccessControlControllerTrait;

    private const string DENIAL_REASON = 'similarity_check_role';
    private const string FORBIDDEN = "Vous n'avez pas les droits suffisants pour accéder à cet article";
    private const string UNAVAILABLE = "Le contrôle de similarité n'est pas disponible sur cette plateforme.";

    private ?PaperSimilarity $similarity = null;
    private ?PanelContext $context = null;

    /** Panel of the version (GET), asked again by the page while Turnitin works. */
    public function statusAction(): void
    {
        $paper = $this->paperFor(PaperAccess::READ, false);

        if ($paper instanceof Episciences_Paper) {
            $this->answer(null, $paper);
        }
    }

    /** "Start the check" (billable). */
    public function startAction(): void
    {
        $paper = $this->paperFor(PaperAccess::MANAGE, true);

        if ($paper instanceof Episciences_Paper) {
            $this->answer($this->similarity()->start((int)$paper->getDocid(), $this->editorUid(), $this->contextOf($paper)), $paper);
        }
    }

    /** "Refresh the status" (tca:status --refresh). */
    public function refreshAction(): void
    {
        $paper = $this->paperFor(PaperAccess::MANAGE, true);

        if ($paper instanceof Episciences_Paper) {
            $this->answer($this->similarity()->refresh((int)$paper->getDocid(), $this->contextOf($paper)), $paper);
        }
    }

    /** "Start the check again" (tca:retry). */
    public function retryAction(): void
    {
        $paper = $this->paperFor(PaperAccess::MANAGE, true);

        if ($paper instanceof Episciences_Paper) {
            $this->answer($this->similarity()->retry((int)$paper->getDocid(), $this->contextOf($paper)), $paper);
        }
    }

    /** "View the interactive report": the signed viewer URL, in this answer only (spec §4.5.2). Never logged nor stored. */
    public function viewerAction(): void
    {
        $paper = $this->paperFor(PaperAccess::READ, true);

        if (!$paper instanceof Episciences_Paper) {
            return;
        }

        $locale = Zend_Registry::isRegistered('lang') ? (string)Zend_Registry::get('lang') : 'en';
        $url = $this->similarity()->viewerUrl((int)$paper->getDocid(), $this->editorUid(), $locale, $this->contextOf($paper));

        $this->json($url instanceof ActionOutcome
            ? ['done' => false, 'message' => $this->viewOrFail()->translate($url->message)]
            : ['done' => true, 'url' => $url]);
    }

    /** "Download the PDF report": the archived report, served by the application (spec §4.5.3). */
    public function pdfAction(): void
    {
        $paper = $this->paperFor(PaperAccess::READ, false, false);

        if (!$paper instanceof Episciences_Paper) {
            return;
        }

        $path = $this->similarity()->latestPdf((int)$paper->getDocid(), $this->contextOf($paper));

        if ($path === null) {
            $this->getResponse()->setHttpResponseCode(404);
            return;
        }

        $this->sendReport($path, sprintf('similarity-report-%d.pdf', (int)$paper->getDocid()));
    }

    /**
     * The Turnitin services of the platform; replaced in tests. A web request makes a single attempt per call.
     *
     * @throws InvalidArgumentException no Turnitin configuration on this platform
     */
    protected function services(): TcaServices
    {
        return TcaServices::fromConstants(new RetryPolicy(maxAttempts: 1));
    }

    /**
     * Headers of the report download, kept out of shared caches (a confidential report): the cache headers of a
     * file download are replaced by "private, no-store".
     *
     * @return list<string>
     */
    final protected static function reportHeaders(string $path, string $filename): array
    {
        $headers = array_filter(
            self::buildFileHeaders($filename, 'application/pdf', (int)filesize($path), true),
            static fn(string $header): bool => preg_match('/^(Pragma|Cache-Control|Expires):/i', $header) !== 1
        );

        return [...array_values($headers), 'Cache-Control: private, no-store'];
    }

    /**
     * Sends the report file; replaced in tests.
     *
     * @param string $filename name offered to the browser
     */
    protected function sendReport(string $path, string $filename): void
    {
        foreach (self::reportHeaders($path, $filename) as $header) {
            header($header);
        }

        if (ob_get_level() > 0) {
            ob_clean();
        }
        flush();
        readfile($path);
    }

    /**
     * The paper of the request when the logged user may use its similarity check; null when the request was
     * answered (refused).
     *
     * @param bool $change a POST request with the CSRF token
     * @param bool $script a request of the page script (XHR); a download is a link the browser follows
     */
    private function paperFor(PaperAccess $access, bool $change, bool $script = true): ?Episciences_Paper
    {
        /** @var Zend_Controller_Request_Http $request */
        $request = $this->getRequest();
        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender();
        $this->getResponse()->setHeader('Cache-Control', 'private, no-store', true);

        if ($change !== $request->isPost() || ($script && !$request->isXmlHttpRequest())) {
            $this->getResponse()->setHeader('Allow', $change ? 'POST' : 'GET', true)->setHttpResponseCode(405);
            return null;
        }

        if ($change && !Episciences_Csrf_Helper::validateRequestToken($request)) {
            $this->refuse(403, Episciences_Csrf_Helper::EXPIRED_REQUEST_TOKEN_MESSAGE);
            return null;
        }

        $paper = $this->resolvePaper($change ? $request->getPost('docid') : $request->getQuery('docid'), $access, false);

        if ($paper instanceof ManagementRefusal) {
            // A paper of another journal is answered as unknown, without message
            $this->getResponse()->setHttpResponseCode($paper->httpStatus());
            if ($paper !== ManagementRefusal::OTHER_JOURNAL) {
                $this->json(['done' => false, 'message' => $this->viewOrFail()->translate($this->paperRefusalMessage($paper, $access))]);
            }
            return null;
        }

        if (!SimilarityAccess::allows($paper)) {
            AccessLog::denied(AccessLog::HTTP_FORBIDDEN, self::DENIAL_REASON, ['docid' => $paper->getDocid()]);
            $this->refuse(403, self::FORBIDDEN);
            return null;
        }

        try {
            $this->similarity = new PaperSimilarity($this->services());
        } catch (InvalidArgumentException) {
            $this->refuse(503, self::UNAVAILABLE);
            return null;
        }

        $this->context = $this->similarity->contextOf($paper);

        // Access and CSRF token checked, nothing more to write in the session: release its lock, so that a call to
        // Turnitin (up to a minute) or a download does not freeze the other pages of the editor meanwhile
        Zend_Session::writeClose(false);

        return $paper;
    }

    private function answer(?ActionOutcome $outcome, Episciences_Paper $paper): void
    {
        $panel = $this->similarity()->panel((int)$paper->getDocid(), $this->contextOf($paper));
        $body = [
            'done' => $outcome->done ?? true,
            'panel' => $this->viewOrFail()->partial('partials/paper_similarity_body.phtml', ['panel' => $panel, 'docId' => (int)$paper->getDocid()]),
        ];

        if ($outcome instanceof ActionOutcome) {
            $body['message'] = $this->viewOrFail()->translate($outcome->message);
        }

        $this->json($body);
    }

    private function refuse(int $status, string $message): void
    {
        $this->getResponse()->setHttpResponseCode($status);
        $this->json(['done' => false, 'message' => $this->viewOrFail()->translate($message)]);
    }

    /** @param array<string, mixed> $body */
    private function json(array $body): void
    {
        $this->getResponse()
            ->setHeader('Content-Type', 'application/json; charset=utf-8', true)
            ->setBody(Zend_Json::encode($body));
    }

    /** The services of the request, built once the access is granted (paperFor()). */
    private function similarity(): PaperSimilarity
    {
        return $this->similarity ?? throw new LogicException('The similarity check services are built by paperFor().');
    }

    /** What the panel of the paper of the request may offer, read once by paperFor(). */
    private function contextOf(Episciences_Paper $paper): PanelContext
    {
        return $this->context ?? $this->similarity()->contextOf($paper);
    }

    private function editorUid(): int
    {
        return (int)Episciences_Auth::getUid();
    }

    /** The view of the action, set up by the ViewRenderer before it runs. */
    private function viewOrFail(): Zend_View_Interface
    {
        $view = $this->view;

        if (!$view instanceof Zend_View_Interface) {
            throw new RuntimeException('The view of the similarity check actions is not set up');
        }

        return $view;
    }
}

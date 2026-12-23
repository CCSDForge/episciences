<?php

declare(strict_types=1);

require_once APPLICATION_PATH . '/modules/common/controllers/DefaultController.php';

use Episciences\Http\PositiveId;
use Episciences\ReviewReport\PublicReport;
use Episciences\ReviewReport\ReportUrl;
use Episciences\ReviewReport\ReviewReportRepository;
use Episciences\Security\AccessLog;

/**
 * Public page of the review report of a paper, where the DOI of the report leads. Read only.
 *
 * The page stays open when the journal disables the deposits: a registered DOI must keep its page.
 */
class ReviewreportController extends DefaultController
{
    /**
     * The id is the one of any version of the paper, or the one shared by its versions
     */
    public function viewAction(): void
    {
        $id = PositiveId::from($this->getRequest()->getParam('id'));
        $paper = $id === null ? null : $this->publishedPaper($id);
        $stored = $paper === null ? null : (new ReviewReportRepository())->findByPaperId((int)$paper->getPaperid());
        $report = $stored === null ? null : PublicReport::fromReport($stored);

        // Same answer whatever the reason
        if ($paper === null || $report === null) {
            AccessLog::denied(AccessLog::NOT_FOUND_MASKED, 'no_public_review_report', ['id' => $id]);
            $this->getResponse()->setHttpResponseCode(404);
            $this->renderScript('index/notfound.phtml');

            return;
        }

        // The same page answers at several addresses: the one declared with the DOI is the reference
        $this->getResponse()->setHeader('Link', sprintf('<%s>; rel="canonical"', ReportUrl::absolute((string)RVCODE, (int)$paper->getPaperid())));

        $view = $this->view;

        if ($view instanceof Zend_View) {
            $view->assign(['paper' => $paper, 'report' => $report]);
        }
    }

    /**
     * Published version of a paper of the current journal
     */
    private function publishedPaper(int $id): ?Episciences_Paper
    {
        $paper = Episciences_PapersManager::get($id, false, RVID);

        if (!$paper instanceof Episciences_Paper || !$paper->isPublished()) {
            // The id shared by the versions may be the one of a version that no longer exists
            $paperId = $paper instanceof Episciences_Paper ? (int)$paper->getPaperid() : $id;
            $publishedDocId = Episciences_PapersManager::getPublishedPaperId($paperId);
            $paper = $publishedDocId > 0 ? Episciences_PapersManager::get($publishedDocId, false, RVID) : null;
        }

        return $paper instanceof Episciences_Paper && $paper->getRvid() === RVID ? $paper : null;
    }
}

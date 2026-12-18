<?php

use Episciences\Http\PositiveId;
use Episciences\Paper\Export;
use Episciences\Security\AccessLog;

require_once APPLICATION_PATH . '/modules/common/controllers/DefaultController.php';

/**
 * Class ExportController
 * Export formats of a paper
 */
class ExportController extends DefaultController
{
    const TEXT_XML_CHARSET_UTF_8 = 'text/xml; charset=utf-8';

    /**
     * @throws Zend_Db_Statement_Exception
     */
    public function jsonAction(): void
    {
        $paper = $this->getPaperToExport();
        header('Content-Type: application/json; charset=UTF-8');
        echo Export::getJson($paper);
    }

    /**
     * @return Episciences_Paper
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     */
    protected function getPaperToExport(): Episciences_Paper
    {
        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender();
        /** @var Zend_Controller_Request_Http $request */

        $request = $this->getRequest();
        $docId = PositiveId::from($request->getParam('id'));

        $paper = $docId === null ? null : $this->findPaper($docId);

        if (!$paper instanceof Episciences_Paper || $paper->getRvid() !== RVID) {
            // Unknown paper, or paper of another journal: answered as unknown in both cases
            AccessLog::denied(AccessLog::NOT_FOUND_MASKED, 'paper_not_in_journal', ['docid' => $docId]);
            $this->notFound();
        }

        if ($paper->getRepoid() === 0 || $paper->isDeleted() || $paper->isRemoved()) {
            $this->notFound();
        }

        $this->redirectIfNotPublished($request, $paper);
        return $paper;
    }

    /**
     * @throws Zend_Db_Statement_Exception
     */
    protected function findPaper(int $docId): ?Episciences_Paper
    {
        return Episciences_PapersManager::get($docId, false, RVID) ?: null;
    }

    /**
     * Answers 404 and stops the request
     */
    protected function notFound(): never
    {
        $this->getResponse()->setHttpResponseCode(404);
        $this->renderScript('index/notfound.phtml');
        echo $this->getResponse()->getBody();
        exit;
    }

    /**
     * Restricts the export of an unpublished paper to the users allowed to see it (same rule as the paper page,
     * see redirectFromUnpublishedVersion())
     * @throws Zend_Db_Statement_Exception
     * @throws Zend_Exception
     */
    private function redirectIfNotPublished(Zend_Controller_Request_Http $request, Episciences_Paper $paper): void
    {
        $this->redirectFromUnpublishedVersion(
            $paper,
            '/%d/' . $request->getActionName(),
            $this->url(['controller' => 'user', 'action' => 'login', 'forward-controller' => $request->getControllerName(), 'forward-action' => $request->getActionName(), 'id' => $paper->getDocid()])
        );
    }

    public function jsonv2Action(): void
    {
        $paper = $this->getPaperToExport();
        header('Content-Type: application/json; charset=UTF-8');
        echo $paper->toJson();
    }

    /**
     * exporte en format BIBTEX
     * @throws Zend_Db_Statement_Exception
     */
    public function bibtexAction()
    {
        $paper = $this->getPaperToExport();
        header('Content-Type: text/plain; charset=utf-8');
        echo Export::getBibtex($paper);
    }

    /**
     * Export to DataCite Metadata Schema 4.0
     */
    public function dataciteAction()
    {
        $paper = $this->getPaperToExport();
        return $this->displayXml(Export::getOpenaire($paper));
    }

    /**
     * @param string $output
     * @return bool
     */
    public function displayXml(string $output): bool
    {
        $dom = new DOMDocument();
        $dom->preserveWhiteSpace = false;
        $dom->formatOutput = false;

        $loadResult = $dom->loadXML($output);
        header('Content-Type: text/xml; charset: utf-8');
        if ($loadResult) {
            $output = $dom->saveXML();
            $output = str_replace(array("\r\n", "\r", "\n"), '', $output);
            echo $output;
            return true;
        }

        echo '<error>Error loading XML source. Please report to Journal Support.</error>';
        trigger_error('XML Fail in export: ' . $output, E_USER_WARNING);
        return false;
    }

    /**
     * Export to Crossref
     */
    public function crossrefAction()
    {
        $paper = $this->getPaperToExport();
        return $this->displayXml(Export::getCrossref($paper));
    }

    /**
     * Export to doaj
     */
    public function doajAction()
    {
        $paper = $this->getPaperToExport();
        return $this->displayXml(Export::getDoaj($paper));
    }


    /**
     * Export to ZbJats
     * https://zbmath.org/zbjats/
     */
    public function zbjatsAction()
    {
        $paper = $this->getPaperToExport();
        return $this->displayXml(Export::getZbjats($paper));
    }

    /**
     * Exporte en format TEI
     * @throws Zend_Db_Statement_Exception
     */

    public function teiAction()
    {
        $paper = $this->getPaperToExport();
        return $this->displayXml(Export::getTei($paper));
    }

    /**
     * Exporte en format DC
     * @throws Zend_Db_Statement_Exception
     */
    public function dcAction()
    {
        $paper = $this->getPaperToExport();
        return $this->displayXml(Export::getDc($paper));
    }

}

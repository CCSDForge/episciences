<?php

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;

class ArxivController extends Zend_Controller_Action
{
    public const int DEFAULT_LIMIT = 1000;
    public const int MAX_LIMIT = 10000;
    public const int CACHE_TTL = 3600;

    private string $locale = 'en';

    public function bibfeedAction(): void
    {
        $this->disableLayoutAndRender();
        $this->setResponseHeader();

        $settings = $this->getSettings();
        $limitKey = array_key_exists('limit', $settings) ? (string)$settings['limit'] : 'all';
        $cacheKey = 'arxiv_bibfeed_' . $limitKey . '_' . date('Y-m-d');
        $cache = $this->getFeedCache();
        $item = $cache->getItem($cacheKey);
        if ($item->isHit()) {
            $cachedXml = $item->get();
            if (is_string($cachedXml)) {
                $this->getResponse()->setBody($cachedXml);
                return;
            }
        }

        $dom = $this->initializeDomDocument();
        $root = $this->createRootElement($dom);
        $date = $this->createDateElement($dom);
        $root->appendChild($date);

        $papers = $this->loadPapers($settings);
        $reviews = $this->getReviews($papers);

        foreach ($papers as $paper) {
            $journalId = $paper->getRvid();
            if (!isset($reviews[$journalId])) {
                continue;
            }
            $article = $this->createArticleElement($dom, $paper, $reviews);
            $root->appendChild($article);
        }

        $xml = $this->renderXml($dom);
        $item->set($xml);
        $item->expiresAfter(self::CACHE_TTL);
        $cache->save($item);

        $this->getResponse()->setBody($xml);
    }

    protected function getFeedCache(): CacheItemPoolInterface
    {
        return new FilesystemAdapter('arxivBibfeed', self::CACHE_TTL, dirname(APPLICATION_PATH) . '/cache/');
    }

    /**
     * @param array<string, mixed> $settings
     * @return array<int|string, Episciences_Paper>
     */
    protected function loadPapers(array $settings): array
    {
        return Episciences_PapersManager::getList($settings);
    }

    protected function loadReview(int $journalId): ?Episciences_Review
    {
        if ($journalId <= 0 || !Episciences_Review::exist($journalId)) {
            return null;
        }

        $review = Episciences_ReviewsManager::find($journalId);
        return $review instanceof Episciences_Review ? $review : null;
    }

    private function disableLayoutAndRender(): void
    {
        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender();
    }

    private function setResponseHeader(): void
    {
        $this->getResponse()->setHeader('Content-Type', 'text/xml; charset=utf-8', true);
    }

    private function initializeDomDocument(): Ccsd_DOMDocument
    {
        $dom = new Ccsd_DOMDocument('1.0', 'utf-8');
        $dom->preserveWhiteSpace = false;
        return $dom;
    }

    private function createRootElement($dom)
    {
        $root = $dom->createElement("preprint");
        $root->setAttribute("xmlns", "http://arxiv.org/doi_feed");
        $root->setAttribute("xmlns:xsi", "http://www.w3.org/2001/XMLSchema-instance");
        $root->setAttribute("identifier", "Episciences.org - arXiv.org DOI feed");
        $root->setAttribute("version", "episciences-arxiv-feed v1.0");
        $root->setAttribute("xsi:schemaLocation", "http://arxiv.org/doi_feed http://arxiv.org/schemas/doi_feed.xsd");
        $dom->appendChild($root);
        return $root;
    }

    private function createDateElement($dom)
    {
        $date = $dom->createElement('date');
        $date->setAttribute('year', date('Y'));
        $date->setAttribute('month', date('m'));
        $date->setAttribute('day', date('d'));
        return $date;
    }

    private function getSettings(): array
    {
        $request = $this->getRequest();
        $settings = [
            'is' => [
                'repoid' => Episciences_Repositories::getRepoIdByLabel('arXiv'),
                'status' => Episciences_Paper::STATUS_PUBLISHED
            ]
        ];

        $rawLimit = $request->getParam('limit');
        if ($rawLimit !== 'all') {
            $limit = self::DEFAULT_LIMIT;
            if ((is_int($rawLimit) || (is_string($rawLimit) && ctype_digit($rawLimit))) && (int)$rawLimit > 0) {
                $limit = min((int)$rawLimit, self::MAX_LIMIT);
            }
            $settings['limit'] = $limit;
            $settings['offset'] = 1;
        }

        return $settings;
    }

    /**
     * @param array<int|string, Episciences_Paper> $papers
     * @return array<int, Episciences_Review>
     */
    private function getReviews(array $papers): array
    {
        $reviews = [];

        foreach ($papers as $paper) {
            $journalId = (int)$paper->getRvid();
            if (!array_key_exists($journalId, $reviews)) {
                $review = $this->loadReview($journalId);
                if ($review !== null && (int)$review->getStatus() === Episciences_Review::STATUS_VALID) {
                    $reviews[$journalId] = $review;
                }
            }
        }

        return $reviews;
    }

    private function createArticleElement($dom, $paper, $reviews)
    {
        $article = $dom->createElement('article');
        $article->setAttribute('preprint_id', 'arXiv:' . $paper->getIdentifier());

        if ($paper->getDoi() != '') {
            $article->setAttribute('doi', $paper->getDoi());
        }

        $volumeName = Episciences_VolumesManager::translateVolumeKey('volume_' . $paper->getVid() . '_title', $this->locale, false);
        $sectionName = Episciences_SectionsManager::translateSectionKey('section_' . $paper->getSid() . '_title', $this->locale, false);

        $volumeName = $volumeName ? ', ' . $volumeName : '';
        $sectionName = $sectionName ? ', ' . $sectionName : '';

        $publicationDate = $this->view->date($paper->getPublication_date(), $this->locale);
        $journalId = $paper->getRvid();
        $journalCode = $reviews[$journalId]->getCode();
        $journalName = $reviews[$journalId]->getName();

        $ref_biblio = sprintf("%s%s%s (%s) %s:%s", $journalName, $volumeName, $sectionName, $publicationDate, $journalCode, $paper->getPaperid());
        $article->setAttribute('journal_ref', $ref_biblio);

        return $article;
    }

    private function renderXml($dom): string
    {
        $dom->formatOutput = false;
        $dom->normalizeDocument();
        return (string)$dom->saveXML();
    }
}

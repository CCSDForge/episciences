<?php

use Episciences\Http\PositiveId;
use Episciences\Search\Solr\JsonResponse;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;

class SitemapController extends Episciences_Controller_Action
{
    public const int CACHE_TTL = 3600;

    public function indexAction(): void
    {
        $this->_helper->layout()->disableLayout();
        $this->_helper->viewRenderer->setNoRender(true);

        $sitemapEntries = $this->getCachedSitemapEntries();

        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . PHP_EOL
            . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . PHP_EOL
            . $sitemapEntries
            . '</urlset>' . PHP_EOL;

        $this->getResponse()
            ->setHeader('Content-Type', 'text/xml; charset=utf-8', true)
            ->setBody($xml);
    }

    protected function getSitemapCache(): CacheItemPoolInterface
    {
        return new FilesystemAdapter('sitemap', self::CACHE_TTL, dirname(APPLICATION_PATH) . '/cache/');
    }

    protected function fetchSitemapResponse(string $query): string|false
    {
        return Episciences_Tools::solrCurl($query);
    }

    private function getCachedSitemapEntries(): string
    {
        $rvid = defined('RVID') ? (int)RVID : 0;
        $cache = $this->getSitemapCache();
        $item = $cache->getItem('sitemap_' . $rvid);
        if ($item->isHit()) {
            $cached = $item->get();
            if (is_string($cached)) {
                return $cached;
            }
        }

        $query = 'q=*%3A*';
        $query .= '&sort=publication_date_tdate+desc&' . JsonResponse::QUERY_PARAMETERS . '&omitHeader=true&rows=50000&fl=docid,publication_date_tdate';

        if ($rvid > 0) {
            $query .= '&fq=revue_id_i:' . $rvid;
        }

        $result = $this->fetchSitemapResponse($query);
        if (!is_string($result) || $result === '') {
            return '';
        }

        $decoded = JsonResponse::decode($result);
        if (!isset($decoded['response']['docs']) || !is_array($decoded['response']['docs'])) {
            return '';
        }

        $sitemapEntries = '';
        foreach ($decoded['response']['docs'] as $paper) {
            if (is_array($paper)) {
                $sitemapEntries .= $this->createOneSitemapEntry($paper);
            }
        }

        $item->set($sitemapEntries);
        $item->expiresAfter(self::CACHE_TTL);
        $cache->save($item);

        return $sitemapEntries;
    }

    /**
     * @param array<mixed> $paper
     */
    private function createOneSitemapEntry(array $paper): string
    {
        $docId = PositiveId::from($paper['docid'] ?? null);
        if ($docId === null) {
            return '';
        }

        $loc = htmlspecialchars(APPLICATION_URL . '/' . $docId, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        return '<url><loc>' . $loc . '</loc></url>' . PHP_EOL;
    }

}


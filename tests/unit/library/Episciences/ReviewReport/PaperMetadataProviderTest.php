<?php

declare(strict_types=1);

namespace unit\library\Episciences\ReviewReport;

use Episciences\ReviewReport\Affiliation;
use Episciences\ReviewReport\PaperMetadataProvider;
use Episciences_Hal_TeiCacheManager;
use Episciences_Paper;
use Episciences_Paper_Authors_Repository;
use Episciences_Repositories;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use unit\library\Episciences\ReviewReport\Hal\ArticleTei;
use Zend_Db_Adapter_Abstract;
use Zend_Db_Table_Abstract;

final class PaperMetadataProviderTest extends TestCase
{
    use WithHalRepository;

    private const PAPER_ID = 999302;

    private Zend_Db_Adapter_Abstract $db;

    protected function setUp(): void
    {
        $db = Zend_Db_Table_Abstract::getDefaultAdapter();
        self::assertInstanceOf(Zend_Db_Adapter_Abstract::class, $db);
        $this->db = $db;
        $this->db->beginTransaction();
        Episciences_Hal_TeiCacheManager::setCachePool(new ArrayAdapter());
        Episciences_Paper_Authors_Repository::setCachePool(new ArrayAdapter());
    }

    protected function tearDown(): void
    {
        $this->db->rollBack();
        Episciences_Hal_TeiCacheManager::setCachePool(null);
        Episciences_Hal_TeiCacheManager::setHttpClient(null);
    }

    public function testAHalPaperIsReadFromHal(): void
    {
        $tei = (string)preg_replace('/<\?xml.*?\?>/', '', ArticleTei::xml());
        $this->halAnswers(new Response(200, [], '<OAI-PMH xmlns="http://www.openarchives.org/OAI/2.0/"><GetRecord><record><metadata>'
            . $tei . '</metadata></record></GetRecord></OAI-PMH>'));

        $metadata = (new PaperMetadataProvider())->forPaper($this->paper(Episciences_Repositories::HAL_REPO_ID), 'info');

        self::assertSame('Notes on the Analytical Engine', $metadata->paperTitle);
        self::assertSame(['spi.meca', 'math'], $metadata->domains);
    }

    public function testAHalPaperIsReadFromEpisciencesWhenHalDoesNotAnswer(): void
    {
        $this->halAnswers(new Response(503));
        $this->givenAuthors();

        $metadata = (new PaperMetadataProvider())->forPaper($this->paper(Episciences_Repositories::HAL_REPO_ID), 'info');

        self::assertSame('A title & more', $metadata->paperTitle);
        self::assertSame('Ada Lovelace', $metadata->authors[0]->fullName());
    }

    public function testAnotherPaperIsReadFromEpisciences(): void
    {
        $this->givenAuthors();

        $metadata = (new PaperMetadataProvider())->forPaper($this->paper(Episciences_Repositories::ARXIV_REPO_ID), 'math');

        self::assertSame('A title & more', $metadata->paperTitle);
        self::assertSame('en', $metadata->language);
        self::assertSame(['math'], $metadata->domains);
        self::assertSame([['language' => 'en', 'text' => 'An abstract']], $metadata->abstracts);
        self::assertCount(1, $metadata->authors);
        self::assertSame('0000-0002-1825-0097', $metadata->authors[0]->orcid);
        self::assertEquals([Affiliation::organization('Society', 'https://ror.org/02feahw73')], $metadata->authors[0]->affiliations);
    }

    private function halAnswers(Response $response): void
    {
        Episciences_Hal_TeiCacheManager::setHttpClient(new Client(['handler' => new MockHandler([$response])]));
    }

    private function givenAuthors(): void
    {
        $this->db->insert(T_PAPER_AUTHORS, [
            'paperid' => self::PAPER_ID,
            'authors' => json_encode([[
                'fullname' => 'Ada Lovelace', 'given' => 'Ada', 'family' => 'Lovelace', 'orcid' => '0000-0002-1825-0097',
                'affiliation' => [['name' => 'Society', 'id' => [['id' => 'https://ror.org/02feahw73', 'id-type' => 'ROR']]]],
            ]], JSON_THROW_ON_ERROR),
        ]);
    }

    private function paper(int|string $repoId): Episciences_Paper
    {
        $record = '<record xmlns="http://www.openarchives.org/OAI/2.0/"><metadata><oai_dc:dc xmlns:oai_dc="http://www.openarchives.org/OAI/2.0/oai_dc/" xmlns:dc="http://purl.org/dc/elements/1.1/">'
            . '<dc:title xml:lang="en">A title &amp;amp; more</dc:title><dc:creator>Lovelace, Ada</dc:creator>'
            . '<dc:description xml:lang="en">An abstract</dc:description><dc:language>eng</dc:language></oai_dc:dc></metadata></record>';

        $paper = new Episciences_Paper(['paperid' => self::PAPER_ID, 'docid' => self::PAPER_ID, 'rvid' => 1, 'withxsl' => false]);
        $paper->setRepoid($repoId);
        $paper->setIdentifier('hal-01234567');
        $paper->setVersion(1);
        $paper->setRecord($record);

        return $paper;
    }
}

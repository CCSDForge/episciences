<?php

declare(strict_types=1);

namespace unit\library\Episciences\paper;

use Episciences\Api\BiblioRefApiClient;
use Episciences\Paper\Export;
use Episciences_BibliographicalsReferencesTools;
use Episciences_Paper;
use Episciences_Review;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\NullAdapter;
use unit\modules\support\RecordingDbAdapter;
use Zend_Db_Adapter_Abstract;
use Zend_Db_Table_Abstract;
use Zend_Registry;

/**
 * The references of a paper come from a remote API: the exports of one paper must share one call.
 */
final class PaperBibRefTest extends TestCase
{
    private const int RVID_UNDER_TEST = 988;

    private ?Zend_Db_Adapter_Abstract $previousAdapter = null;
    private ?MockHandler $api = null;

    #[\Override]
    protected function setUp(): void
    {
        $this->previousAdapter = Zend_Db_Table_Abstract::getDefaultAdapter();
        Zend_Db_Table_Abstract::setDefaultAdapter((new RecordingDbAdapter())
            ->respondTo('/FROM `REVIEW`/', [['RVID' => self::RVID_UNDER_TEST, 'CODE' => 'testjournal', 'is_new_front_switched' => 'no']]));

        $body = (string)json_encode([['ref' => ['raw_reference' => 'Lovelace, Notes, 1843']]]);
        $this->api = new MockHandler([new Response(200, [], $body), new Response(200, [], $body)]);
        Episciences_BibliographicalsReferencesTools::setClient(new BiblioRefApiClient(
            new Client(['handler' => HandlerStack::create($this->api)]),
            new NullAdapter(),
            new NullLogger(),
            'https://biblioref.example.com'
        ));
    }

    #[\Override]
    protected function tearDown(): void
    {
        Zend_Db_Table_Abstract::setDefaultAdapter($this->previousAdapter);
        Episciences_BibliographicalsReferencesTools::setClient(null);

        $key = 'reviewSettings-' . self::RVID_UNDER_TEST;
        if (Zend_Registry::isRegistered($key)) {
            Zend_Registry::getInstance()->offsetUnset($key);
        }
    }

    public function testTheApiIsCalledOncePerPaper(): void
    {
        self::skipUnlessEnabled(EPISCIENCES_BIBLIOREF);

        $paper = self::paper(Episciences_Paper::STATUS_PUBLISHED);

        $first = $paper->getBibRef('testjournal');

        self::assertSame([['unstructured_citation' => 'Lovelace, Notes, 1843']], $first);
        self::assertSame($first, $paper->getBibRef('testjournal'));
        self::assertFalse($paper->isBibRefUnavailable());
        self::assertCount(1, $this->api ?? [], 'one of the two programmed answers is left');
    }

    /**
     * @dataProvider statusesWithReferences
     */
    public function testTheReferencesAreReadForEveryStatusReadyToPublish(int $status): void
    {
        self::skipUnlessEnabled(EPISCIENCES_BIBLIOREF);

        self::assertCount(1, self::paper($status)->getBibRef('testjournal'));
    }

    /**
     * @return array<string, array{int}>
     */
    public static function statusesWithReferences(): array
    {
        return [
            'ready to publish' => [Episciences_Paper::STATUS_CE_READY_TO_PUBLISH],
            'approved by the author' => [Episciences_Paper::STATUS_APPROVED_BY_AUTHOR_WAITING_FOR_FINAL_PUBLICATION],
            'published' => [Episciences_Paper::STATUS_PUBLISHED],
        ];
    }

    public function testAnApiThatDoesNotAnswerIsRememberedAndCalledOnce(): void
    {
        self::skipUnlessEnabled(EPISCIENCES_BIBLIOREF);
        $this->api?->reset();
        $this->api?->append(new ConnectException('timeout', new Request('GET', '/')), new Response(200, [], '[]'));
        $paper = self::paper(Episciences_Paper::STATUS_PUBLISHED);

        self::assertSame([], $paper->getBibRef('testjournal'));
        self::assertSame([], $paper->getBibRef('testjournal'));

        self::assertTrue($paper->isBibRefUnavailable());
        self::assertCount(1, $this->api ?? []);
    }

    public function testTheZbjatsExportReadsTheReferencesFromThePaper(): void
    {
        $journal = $this->createMock(Episciences_Review::class);
        $journal->method('getCode')->willReturn('testjournal');
        Zend_Registry::set('reviewSettings-' . self::RVID_UNDER_TEST, $journal);

        $paper = $this->getMockBuilder(Episciences_Paper::class)
            ->setConstructorArgs([['docid' => 1, 'paperid' => 1, 'rvid' => self::RVID_UNDER_TEST]])
            ->onlyMethods(['getBibRef'])
            ->getMock();
        $paper->expects(self::once())
            ->method('getBibRef')
            ->with('testjournal')
            ->willThrowException(new \DomainException('references requested'));

        // The export stops at the references: only their source is under test here
        $this->expectExceptionObject(new \DomainException('references requested'));
        Export::getZbjats($paper);
    }

    private static function paper(int $status): Episciences_Paper
    {
        return new Episciences_Paper(['docid' => 1, 'rvid' => self::RVID_UNDER_TEST, 'status' => $status]);
    }

    /**
     * @param array<string, mixed> $settings
     */
    private static function skipUnlessEnabled(array $settings): void
    {
        if (empty($settings['ENABLE'])) {
            self::markTestSkipped('EPISCIENCES_BIBLIOREF is disabled in this environment.');
        }
    }
}

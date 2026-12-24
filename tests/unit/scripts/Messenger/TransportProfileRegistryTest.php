<?php

namespace unit\scripts\Messenger;

use Episciences\Crossref\Messenger\CrossrefDepositTransport;
use Episciences\Crossref\Messenger\Message\UpdateDoiMetadataMessage;
use Episciences\Next\Messenger\NextRevalidationTransport;
use Episciences\Solr\Indexing\Messenger\Message\IndexPaperMessage;
use Episciences\Solr\Indexing\Messenger\SolrIndexTransport;
use Episciences_User;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use TransportProfileInterface;
use TransportProfileRegistry;
use Zend_Registry;

require_once __DIR__ . '/../../../../scripts/Messenger/TransportProfileRegistry.php';

class TransportProfileRegistryTest extends TestCase
{
    public function testNamesIncludesEveryKnownTransport(): void
    {
        self::assertSame(['solr_index', 'next_revalidation', 'crossref_deposit'], TransportProfileRegistry::names());
    }

    public function testRegistryKeysStayInSyncWithTheTransportDescriptorConstants(): void
    {
        // The registry uses literal string keys (not SolrIndexTransport::NAME
        // / NextRevalidationTransport::NAME) so names()/get() work before any
        // profile's bootstrap() has registered the Zend fallback autoloader —
        // this guards against the two ever drifting apart.
        self::assertSame(SolrIndexTransport::NAME, TransportProfileRegistry::get('solr_index')->config()->name);
        self::assertSame(NextRevalidationTransport::NAME, TransportProfileRegistry::get('next_revalidation')->config()->name);
        self::assertSame(CrossrefDepositTransport::NAME, TransportProfileRegistry::get('crossref_deposit')->config()->name);
    }

    public function testGetReturnsAProfileForEachKnownTransport(): void
    {
        foreach (TransportProfileRegistry::names() as $name) {
            self::assertInstanceOf(TransportProfileInterface::class, TransportProfileRegistry::get($name));
        }
    }

    public function testGetThrowsOnUnknownTransport(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/Unknown transport "not_a_real_transport"/');

        TransportProfileRegistry::get('not_a_real_transport');
    }

    public function testGetReturnsANewInstanceEachTime(): void
    {
        // The registry deliberately does no bootstrapping and holds no
        // shared state, so --transport validation can run before any
        // bootstrap() call — a fresh profile instance per get() call keeps
        // that true.
        self::assertNotSame(
            TransportProfileRegistry::get('solr_index'),
            TransportProfileRegistry::get('solr_index')
        );
    }

    public function testTheCrossrefDepositProfileRebuildsAMessageFromADispatchFailure(): void
    {
        $profile = TransportProfileRegistry::get('crossref_deposit');

        $message = $profile->rebuildMessage(['id' => 1, 'action' => 'update', 'paperid' => '42']);

        self::assertInstanceOf(UpdateDoiMetadataMessage::class, $message);
        self::assertSame(42, $message->paperId);
        self::assertSame([UpdateDoiMetadataMessage::class], $profile->messageClasses());
        self::assertContains('paperid', $profile->dispatchFailureColumns());
    }

    /**
     * @dataProvider profilesBuildingExports
     */
    public function testTheExportRegistryCacheIsClearedBeforeEachMessage(string $transport, object $message): void
    {
        Zend_Registry::set('reviewSettings-1', 'journal');
        Zend_Registry::set('volume-2', 'volume');
        Zend_Registry::set('section-3', 'section');
        Zend_Registry::set('unrelated-key', 'kept');

        $dispatcher = new EventDispatcher();
        TransportProfileRegistry::get($transport)->registerWorkerListeners($dispatcher);
        $dispatcher->dispatch(new WorkerMessageReceivedEvent(new Envelope($message), $transport));

        try {
            self::assertFalse(Zend_Registry::isRegistered('reviewSettings-1'));
            self::assertFalse(Zend_Registry::isRegistered('volume-2'));
            self::assertFalse(Zend_Registry::isRegistered('section-3'));
            self::assertSame('kept', Zend_Registry::get('unrelated-key'));
        } finally {
            Zend_Registry::getInstance()->offsetUnset('unrelated-key');
        }
    }

    /**
     * @dataProvider profilesBuildingExports
     */
    public function testTheUserCacheIsClearedBeforeEachMessage(string $transport, object $message): void
    {
        Episciences_User::setStaticCache(42, ['UID' => 42, 'LASTNAME' => 'Stale']);

        $dispatcher = new EventDispatcher();
        TransportProfileRegistry::get($transport)->registerWorkerListeners($dispatcher);
        $dispatcher->dispatch(new WorkerMessageReceivedEvent(new Envelope($message), $transport));

        $cache = new \ReflectionProperty(Episciences_User::class, '_identityMap');
        self::assertSame([], $cache->getValue());
    }

    /**
     * @return array<string, array{string, object}>
     */
    public static function profilesBuildingExports(): array
    {
        return [
            'solr_index' => ['solr_index', new IndexPaperMessage(1)],
            'crossref_deposit' => ['crossref_deposit', new UpdateDoiMetadataMessage(1)],
        ];
    }
}

<?php

declare(strict_types=1);

namespace unit\library\Episciences\Hal\Sword;

use Closure;
use Episciences\Hal\Sword\DepositOptions;
use Episciences\Hal\Sword\DepositPackage;
use Episciences\Hal\Sword\DocumentStatus;
use Episciences\Hal\Sword\HalId;
use Episciences\Hal\Sword\OnBehalfOf;
use Episciences\Hal\Sword\SwordAuthenticationException;
use Episciences\Hal\Sword\SwordClient;
use Episciences\Hal\Sword\SwordConfig;
use Episciences\Hal\Sword\SwordDuplicateException;
use Episciences\Hal\Sword\SwordException;
use Episciences\Hal\Sword\SwordMetadataException;
use Episciences\Hal\Sword\SwordUnavailableException;
use Episciences\Hal\Sword\SwordUnknownResultException;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Throwable;

final class SwordClientTest extends TestCase
{
    private const RECEIPT = '<?xml version="1.0"?>
<entry xmlns="http://www.w3.org/2005/Atom" xmlns:sword="http://purl.org/net/sword/" xmlns:hal="http://hal.archives-ouvertes.fr/">
  <title>Accepted media deposit to HAL</title><id>hal-01234567</id>
  <hal:password>s3cret</hal:password><hal:version>1</hal:version>
  <link rel="alternate" href="https://hal.archives-ouvertes.fr/hal-01234567"/>
</entry>';

    /** @var list<array{request: RequestInterface, options: array<array-key, mixed>}> */
    private array $history = [];

    /** @var list<int> */
    private array $delays = [];

    public function testDepositSendsThePackageAndReadsTheReceipt(): void
    {
        $package = $this->package();
        $receipt = $this->client(new Response(201, [], self::RECEIPT))
            ->deposit($package, new DepositOptions(OnBehalfOf::uid(42)));

        self::assertSame('hal-01234567v1', $receipt->document?->toString());
        self::assertSame('s3cret', $receipt->password);
        self::assertSame('https://hal.archives-ouvertes.fr/hal-01234567', $receipt->url);

        $request = $this->history[0]['request'];
        self::assertSame('POST', $request->getMethod());
        self::assertSame('https://api.example.org/sword/hal/', (string)$request->getUri());
        self::assertSame('application/zip', $request->getHeaderLine('Content-Type'));
        self::assertSame('attachment; filename="hal.xml"', $request->getHeaderLine('Content-Disposition'));
        self::assertSame('http://purl.org/net/sword-types/AOfr', $request->getHeaderLine('Packaging'));
        self::assertSame('http://purl.org/net/sword-types/AOfr', $request->getHeaderLine('X-Packaging'));
        self::assertSame('uid|42', $request->getHeaderLine('On-Behalf-Of'));
        self::assertSame('0', $request->getHeaderLine('ForceDoublonByTitle'));
        self::assertSame($package->md5, $request->getHeaderLine('Content-MD5'));
        self::assertFalse($request->hasHeader('X-test'));
        self::assertSame(['login', 'password'], $this->history[0]['options']['auth']);
        self::assertFalse($this->history[0]['options']['allow_redirects']);
    }

    public function testReceiptIdentifierIsReadFromTheLocationHeaderWhenTheEntryHasNone(): void
    {
        $receipt = $this->client(new Response(201, ['Location' => 'https://hal.science/hal-01234567v1'], ''))
            ->deposit($this->package(), new DepositOptions());

        self::assertSame('hal-01234567v1', $receipt->document?->toString());
    }

    public function testATestDepositNeedsNoIdentifier(): void
    {
        $receipt = $this->client(new Response(200, [], ''))->deposit($this->package(), new DepositOptions(test: true));

        self::assertNull($receipt->document);
        self::assertSame('1', $this->history[0]['request']->getHeaderLine('X-test'));
    }

    public function testAnAcceptedDepositWithoutIdentifierIsAnUnknownResult(): void
    {
        $this->expectException(SwordUnknownResultException::class);
        $this->client(new Response(201, [], '<entry/>'))->deposit($this->package(), new DepositOptions());
    }

    #[DataProvider('ambiguousFailures')]
    public function testADepositWhoseAnswerIsLostIsNeverSentAgain(Response|Throwable $failure): void
    {
        $client = $this->client($failure, new Response(201, [], self::RECEIPT));

        try {
            $client->deposit($this->package(), new DepositOptions());
            self::fail('An unknown result was expected');
        } catch (SwordUnknownResultException) {
            self::assertCount(1, $this->history);
        }
    }

    /**
     * @return iterable<string, array{Response|Throwable}>
     */
    public static function ambiguousFailures(): iterable
    {
        $request = new Request('POST', 'https://api.example.org');
        yield 'timeout' => [new ConnectException('timed out', $request, null, ['errno' => 28])];
        yield 'error without cause' => [new ConnectException('failed', $request)];
        yield 'HTTP 500' => [new Response(500)];
        yield 'HTTP 504' => [new Response(504)];
    }

    public function testADepositThatWasNotSentMayBeSentAgain(): void
    {
        $this->expectException(SwordUnavailableException::class);
        $this->client(new ConnectException('refused', new Request('POST', 'https://api.example.org'), null, ['errno' => 7]))
            ->deposit($this->package(), new DepositOptions());
    }

    #[DataProvider('duplicates')]
    public function testADuplicateGivesTheExistingDocument(string $json, ?string $expected): void
    {
        $body = '<sword:error xmlns="http://www.w3.org/2005/Atom" xmlns:sword="http://purl.org/net/sword/"><summary>Bad</summary>'
            . '<sword:verboseDescription>' . htmlspecialchars($json, ENT_XML1) . '</sword:verboseDescription></sword:error>';

        try {
            $this->client(new Response(400, [], $body))->deposit($this->package(), new DepositOptions());
            self::fail('A duplicate was expected');
        } catch (SwordDuplicateException $e) {
            self::assertSame($expected, $e->document?->toString());
            self::assertSame(400, $e->statusCode);
        }
    }

    /**
     * @return iterable<string, array{string, string|null}>
     */
    public static function duplicates(): iterable
    {
        yield 'identifiers as keys' => ['{"duplicate-entry":{"hal-01234567v2":{"title":1}}}', 'hal-01234567v2'];
        yield 'link' => ['{"duplicate-entry":"See <a href=\"https:\/\/hal.science\/hal-07654321v1\">it<\/a>"}', 'hal-07654321v1'];
        yield 'encoded link' => ['{&quot;duplicate-entry&quot;:&quot;https://hal.science/tel-07654321&quot;}', 'tel-07654321'];
        yield 'identifier alone' => ['{"duplicate-entry":"already in hal-07654321"}', 'hal-07654321'];
        yield 'no identifier' => ['{"duplicate-entry":[]}', null];
    }

    /**
     * @param class-string<SwordException> $exception
     */
    #[DataProvider('refusals')]
    public function testRefusals(int $statusCode, string $exception): void
    {
        $body = '<error><summary>Missing &lt;b&gt;domain&lt;/b&gt;</summary></error>';

        try {
            $this->client(new Response($statusCode, [], $body))->deposit($this->package(), new DepositOptions());
            self::fail('A refusal was expected');
        } catch (SwordException $e) {
            self::assertInstanceOf($exception, $e);
            self::assertSame("HAL answered HTTP $statusCode: Missing domain", $e->getMessage());
        }
    }

    /**
     * @return iterable<string, array{int, class-string<SwordException>}>
     */
    public static function refusals(): iterable
    {
        yield 'wrong account' => [401, SwordAuthenticationException::class];
        yield 'forbidden' => [403, SwordAuthenticationException::class];
        yield 'metadata' => [400, SwordMetadataException::class];
        yield 'too many requests' => [429, SwordUnavailableException::class];
        yield 'unknown document' => [404, SwordException::class];
        yield 'redirection' => [302, SwordException::class];
    }

    public function testReplacePutsThePackageOnTheIdentifierWithoutVersion(): void
    {
        $this->client(new Response(201, [], self::RECEIPT))
            ->replace(new HalId('hal-01234567', 1), $this->package(), new DepositOptions());

        self::assertSame('PUT', $this->history[0]['request']->getMethod());
        self::assertSame('https://api.example.org/sword/hal-01234567', (string)$this->history[0]['request']->getUri());
    }

    public function testReplaceKeepsTheKnownIdentifierWhenTheAnswerHasNone(): void
    {
        $receipt = $this->client(new Response(200))
            ->replace(new HalId('hal-01234567', 1), $this->package(), new DepositOptions());

        self::assertSame('hal-01234567v1', $receipt->document?->toString());
    }

    public function testUpdateMetadataSendsTheTeiWithoutItsFiles(): void
    {
        $tei = '<TEI xmlns="http://www.tei-c.org/ns/1.0"><biblFull><editionStmt/><publicationStmt><availability>'
            . '<licence target="https://example.org/by"><ref corresp="#file-1"/></licence></availability></publicationStmt></biblFull></TEI>';

        $this->client(new Response(200))->updateMetadata(new HalId('hal-01234567', 2), $tei, new DepositOptions());

        $request = $this->history[0]['request'];
        $body = (string)$request->getBody();
        self::assertSame('PUT', $request->getMethod());
        self::assertSame('https://api.example.org/sword/hal-01234567v2', (string)$request->getUri());
        self::assertSame('text/xml', $request->getHeaderLine('Content-Type'));
        self::assertStringNotContainsString('editionStmt', $body);
        self::assertStringNotContainsString('<ref', $body);
        self::assertStringContainsString('https://example.org/by', $body);
    }

    public function testAFailedMetadataUpdateMayBeSentAgain(): void
    {
        $this->expectException(SwordUnavailableException::class);
        $this->client(new Response(503))
            ->updateMetadata(new HalId('hal-01234567', 1), '<TEI xmlns="http://www.tei-c.org/ns/1.0"/>', new DepositOptions());
    }

    public function testDelete(): void
    {
        $this->client(new Response(204))->delete(new HalId('hal-01234567', 1), new DepositOptions(OnBehalfOf::uid(3)));

        self::assertSame('DELETE', $this->history[0]['request']->getMethod());
        self::assertSame('uid|3', $this->history[0]['request']->getHeaderLine('On-Behalf-Of'));
    }

    public function testStatusIsReadAgainAfterATemporaryFailure(): void
    {
        $report = $this->client(
            new Response(503),
            new ConnectException('timed out', new Request('GET', 'https://api.example.org'), null, ['errno' => 28]),
            new Response(200, [], '<document id="hal-01234567" version="1"><status>update</status><comment>Add a date</comment></document>')
        )->status(new HalId('hal-01234567', 1));

        self::assertSame(DocumentStatus::Update, $report->status);
        self::assertSame('Add a date', $report->comment);
        self::assertSame([2, 5], $this->delays);
    }

    public function testStatusGivesUpAfterTheLastAttempt(): void
    {
        try {
            $this->client(new Response(503), new Response(503), new Response(503))->status(new HalId('hal-01234567', 1));
            self::fail('A failure was expected');
        } catch (SwordUnavailableException) {
            self::assertCount(3, $this->history);
        }
    }

    public function testStatusIsNotReadAgainWhenTheAccountIsRefused(): void
    {
        try {
            $this->client(new Response(401))->status(new HalId('hal-01234567', 1));
            self::fail('A refusal was expected');
        } catch (SwordAuthenticationException) {
            self::assertSame([], $this->delays);
        }
    }

    public function testAnUnknownStatusIsAnError(): void
    {
        $this->expectException(SwordException::class);
        $this->client(new Response(200, [], '<document><status>other</status></document>'))->status(new HalId('hal-01234567', 1));
    }

    public function testStatusNeedsAVersion(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->client()->status(new HalId('hal-01234567'));
    }

    private function package(): DepositPackage
    {
        return DepositPackage::create('<TEI/>', []);
    }

    private function client(Response|Throwable ...$answers): SwordClient
    {
        $stack = HandlerStack::create(new MockHandler(array_values($answers)));
        $stack->push(fn(callable $handler): Closure => function (RequestInterface $request, array $options) use ($handler): mixed {
            $this->history[] = ['request' => $request, 'options' => $options];

            return $handler($request, $options);
        });
        $sleep = function (int $seconds): void {
            $this->delays[] = $seconds;
        };

        return new SwordClient(
            new Client(['handler' => $stack]),
            new SwordConfig('https://api.example.org/sword/', 'hal', 'login', 'password'),
            Closure::fromCallable($sleep)
        );
    }
}

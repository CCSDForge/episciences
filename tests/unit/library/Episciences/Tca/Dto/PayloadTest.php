<?php

declare(strict_types=1);

namespace unit\library\Episciences\Tca\Dto;

use Episciences\Tca\Dto\Payload;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * @covers \Episciences\Tca\Dto\Payload
 */
final class PayloadTest extends TestCase
{
    /**
     * @dataProvider timestampProvider
     */
    public function testParsesRfc3339Variants(string $value, string $expectedUtc): void
    {
        $date = Payload::parseTimestamp($value);

        self::assertNotNull($date);
        self::assertSame($expectedUtc, $date->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u'));
    }

    /** @return array<string, array{string, string}> */
    public static function timestampProvider(): array
    {
        return [
            'no fraction' => ['2017-08-30T22:13:41Z', '2017-08-30T22:13:41.000000'],
            'milliseconds' => ['2017-11-06T01:42:56.017Z', '2017-11-06T01:42:56.017000'],
            'microseconds' => ['2017-11-06T01:42:56.123456Z', '2017-11-06T01:42:56.123456'],
            'nanoseconds truncated' => ['2017-11-06T01:42:56.123456789Z', '2017-11-06T01:42:56.123456'],
            'offset' => ['2017-11-06T03:42:56+02:00', '2017-11-06T01:42:56.000000'],
            'offset without colon' => ['2017-11-06T03:42:56+0200', '2017-11-06T01:42:56.000000'],
            'lower case' => ['2017-11-06t01:42:56z', '2017-11-06T01:42:56.000000'],
        ];
    }

    /**
     * @dataProvider invalidTimestampProvider
     */
    public function testUnparsableTimestampsReadAsNull(string $value): void
    {
        self::assertNull(Payload::parseTimestamp($value));
    }

    /** @return array<string, array{string}> */
    public static function invalidTimestampProvider(): array
    {
        return [
            'date only' => ['2017-11-06'],
            'no offset' => ['2017-11-06T01:42:56'],
            'garbage' => ['yesterday'],
            'empty' => [''],
        ];
    }

    public function testReadsPlainDatesAndTimestampsAsDates(): void
    {
        $payload = new Payload(['submitted_date' => '2021-05-05', 'full' => '2021-05-05T10:00:00Z', 'bad' => '2021-02-30']);

        self::assertSame('2021-05-05', $payload->optionalDate('submitted_date')?->format('Y-m-d'));
        self::assertSame('2021-05-05', $payload->optionalDate('full')?->format('Y-m-d'));
        self::assertNull($payload->optionalDate('bad'));
        self::assertNull($payload->optionalDate('missing'));
    }

    public function testPercentagesAcceptIntegersAndFloats(): void
    {
        $payload = new Payload(['int' => 15, 'float' => 15.5, 'string' => '7.25', 'null' => null, 'bool' => true]);

        self::assertSame(15.0, $payload->optionalFloat('int'));
        self::assertSame(15.5, $payload->optionalFloat('float'));
        self::assertSame(7.25, $payload->optionalFloat('string'));
        self::assertNull($payload->optionalFloat('null'));
        self::assertNull($payload->optionalFloat('bool'));
    }

    public function testCountersAreNullableUntilComplete(): void
    {
        $payload = new Payload(['page_count' => null, 'word_count' => 145, 'float' => 3.0, 'fraction' => 3.5]);

        self::assertNull($payload->optionalInt('page_count'));
        self::assertSame(145, $payload->optionalInt('word_count'));
        self::assertSame(3, $payload->optionalInt('float'));
        self::assertNull($payload->optionalInt('fraction'));
    }

    public function testIdentifiersSentAsNumbersAreReadAsStrings(): void
    {
        self::assertSame('123312', (new Payload(['submission_id' => 123312]))->optionalString('submission_id'));
    }

    public function testAMissingStructuralFieldFails(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('"id"');

        (new Payload(['status' => 'COMPLETE']))->requiredString('id');
    }

    public function testRejectsInvalidJson(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Payload::fromJson('{"id":');
    }

    public function testRejectsAJsonScalar(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Payload::fromJson('"text"');
    }

    public function testListsSkipItemsOfTheWrongType(): void
    {
        $payload = Payload::fromJson('{"tags":["a",1,null,"b"],"objects":[{"x":1},"no",{"y":2}],"scalar":"x"}');

        self::assertSame(['a', 'b'], $payload->stringList('tags'));
        self::assertCount(2, $payload->objectList('objects'));
        self::assertSame([], $payload->stringList('scalar'));
        self::assertSame([], $payload->objectList('scalar'));
        self::assertSame([], $payload->object('scalar')->toArray());
    }

    public function testReadsAListOfObjects(): void
    {
        $items = Payload::fromJson('[{"id":"a"},{"id":"b"},"skipped"]')->items();

        self::assertCount(2, $items);
        self::assertSame('b', $items[1]->requiredString('id'));
    }

    public function testHasIgnoresNullValues(): void
    {
        $payload = new Payload(['a' => null, 'b' => 0]);

        self::assertFalse($payload->has('a'));
        self::assertTrue($payload->has('b'));
        self::assertFalse($payload->has('c'));
    }

    public function testBooleansAreStrict(): void
    {
        $payload = new Payload(['yes' => true, 'one' => 1]);

        self::assertTrue($payload->optionalBool('yes'));
        self::assertNull($payload->optionalBool('one'));
    }
}

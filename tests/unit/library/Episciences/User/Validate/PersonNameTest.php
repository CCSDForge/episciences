<?php

declare(strict_types=1);

namespace unit\library\Episciences\User\Validate;

use Episciences\User\Validate\PersonName;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PersonNameTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function legitimateNames(): iterable
    {
        yield 'apostrophe' => ["O'Brien"];
        yield 'typographic apostrophe' => ['O’Brien'];
        yield 'lone ampersand' => ['Smith & Sons'];
        yield 'ampersand without spaces' => ['R&D'];
        yield 'ampersand and number sign' => ['Smith &# Sons'];
        yield 'ampersand between letters' => ['Q&A'];
        yield 'ampersand before a name starting like a reference' => ['Smith &Regan'];
        yield 'accents and hyphen' => ['Jean-François'];
        yield 'initials' => ['J. R. R.'];
        yield 'nickname' => ['John "Jack"'];
        yield 'parentheses' => ['Lovelace (Byron)'];
        yield 'Chinese' => ['赵'];
        yield 'Arabic' => ['محمد'];
        yield 'combining accent' => ["Zoe\u{0308}"];
    }

    #[DataProvider('legitimateNames')]
    public function testLegitimateNameIsAccepted(string $name): void
    {
        $validator = new PersonName();

        self::assertTrue($validator->isValid($name));
        self::assertSame([], $validator->getMessages());
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function refusedNames(): iterable
    {
        yield 'tag' => ['<b>Jane</b>'];
        yield 'opening bracket alone' => ['Jane <'];
        yield 'closing bracket alone' => ['Jane >'];
        yield 'named character reference' => ['&lt;b&gt;'];
        yield 'decimal character reference' => ['&#60;'];
        yield 'hexadecimal character reference' => ['&#X3C;'];
        yield 'decimal character reference without semicolon' => ['&#60b&#62Jane'];
        yield 'hexadecimal character reference without semicolon' => ['&#x3cb'];
        yield 'named angle bracket without semicolon' => ['&ltb&gtJane'];
        yield 'ampersand reference without semicolon' => ['Smith &amp Sons'];
        yield 'named reference without semicolon' => ['Smith &copy Sons'];
        yield 'named reference without semicolon before letters' => ['Ren&eacutee'];
        yield 'uppercase named reference without semicolon' => ['&LTb&GTJane'];
        yield 'line break' => ["Jane\nDoe"];
        yield 'trailing line break' => ["Jane\n"];
        yield 'null byte' => ["Jane\0"];
        yield 'invalid UTF-8' => ["Jane\xC3"];
        yield 'array' => [['Jane']];
        yield 'null' => [null];
    }

    #[DataProvider('refusedNames')]
    public function testOtherValueIsRefusedWithAMessage(mixed $name): void
    {
        $validator = new PersonName();

        self::assertFalse($validator->isValid($name));
        self::assertSame([PersonName::INVALID_CHARACTERS], array_keys($validator->getMessages()));
    }
}

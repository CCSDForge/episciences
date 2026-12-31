<?php

use PHPUnit\Framework\TestCase;

/**
 * Unit tests for Episciences_Page.
 *
 * Pure-logic: id/code/uid/dates setters/getters, title/content/visibility
 * serialization, pageCode, setOptions.
 *
 * @covers Episciences_Page
 */
class Episciences_PageTest extends TestCase
{
    private Episciences_Page $page;

    protected function setUp(): void
    {
        $this->page = new Episciences_Page();
    }

    // =========================================================================
    // Default values
    // =========================================================================

    public function testDefaultIdIsZero(): void
    {
        self::assertSame(0, $this->page->getId());
    }

    public function testDefaultCodeIsEmpty(): void
    {
        self::assertSame('', $this->page->getCode());
    }

    public function testDefaultUidIsZero(): void
    {
        self::assertSame(0, $this->page->getUid());
    }

    public function testDefaultDateCreationIsEmpty(): void
    {
        self::assertSame('', $this->page->getDateCreation());
    }

    public function testDefaultPageCodeIsEmpty(): void
    {
        self::assertSame('', $this->page->getPageCode());
    }

    // =========================================================================
    // id setter/getter
    // =========================================================================

    public function testSetAndGetId(): void
    {
        $this->page->setId(5);
        self::assertSame(5, $this->page->getId());
    }

    // =========================================================================
    // code setter/getter
    // =========================================================================

    public function testSetAndGetCode(): void
    {
        $this->page->setCode('about');
        self::assertSame('about', $this->page->getCode());
    }

    // =========================================================================
    // uid setter/getter
    // =========================================================================

    public function testSetAndGetUid(): void
    {
        $this->page->setUid(42);
        self::assertSame(42, $this->page->getUid());
    }

    // =========================================================================
    // dateCreation setter/getter
    // =========================================================================

    public function testSetAndGetDateCreation(): void
    {
        $this->page->setDateCreation('2024-01-01');
        self::assertSame('2024-01-01', $this->page->getDateCreation());
    }

    public function testSetDateCreationDefaultIsEmpty(): void
    {
        $this->page->setDateCreation();
        self::assertSame('', $this->page->getDateCreation());
    }

    // =========================================================================
    // dateUpdated setter/getter
    // =========================================================================

    public function testSetAndGetDateUpdated(): void
    {
        $this->page->setDateUpdated('2024-06-15 10:00:00');
        self::assertSame('2024-06-15 10:00:00', $this->page->getDateUpdated());
    }

    // =========================================================================
    // pageCode setter/getter
    // =========================================================================

    public function testSetAndGetPageCode(): void
    {
        $this->page->setPageCode('contact');
        self::assertSame('contact', $this->page->getPageCode());
    }

    // =========================================================================
    // title — string without serialization
    // =========================================================================

    public function testSetTitleStringWithoutSerialization(): void
    {
        $this->page->setTitle('My Page', false);
        self::assertSame('My Page', $this->page->getTitle());
    }

    public function testGetTitleDeserializeWithJsonString(): void
    {
        $json = json_encode(['en' => 'About', 'fr' => 'À propos'], JSON_UNESCAPED_UNICODE);
        $this->page->setTitle($json, false);

        $result = $this->page->getTitle(true);
        self::assertIsArray($result);
        self::assertSame('About', $result['en']);
        self::assertSame('À propos', $result['fr']);
    }

    public function testSetTitleArraySerializesToJson(): void
    {
        $this->page->setTitle(['en' => 'Home', 'fr' => 'Accueil']);
        $raw = $this->page->getTitle(false);
        self::assertIsString($raw);
        $decoded = json_decode($raw, true);
        self::assertSame('Home', $decoded['en']);
        self::assertSame('Accueil', $decoded['fr']);
    }

    public function testGetTitleWithoutDeserializeReturnsStoredValue(): void
    {
        $this->page->setTitle('plain string', false);
        // false = do not deserialize
        self::assertSame('plain string', $this->page->getTitle(false));
    }

    // =========================================================================
    // visibility — string and array
    // =========================================================================

    public function testSetVisibilityString(): void
    {
        $this->page->setVisibility('public', false);
        self::assertSame('public', $this->page->getVisibility());
    }

    /**
     * Visibility is stored as the value of the `visibility_set` SET column: comma-separated roles
     */
    public function testSetVisibilityArraySerializesToCommaSeparatedRoles(): void
    {
        $this->page->setVisibility(['editor', 'chief_editor']);
        self::assertSame('editor,chief_editor', $this->page->getVisibility());
    }

    public function testSetVisibilityEmptyArrayIsPublic(): void
    {
        $this->page->setVisibility([]);
        self::assertSame('public', $this->page->getVisibility());
    }

    public function testGetVisibilityDeserializesCommaSeparatedRoles(): void
    {
        $this->page->setVisibility('editor,chief_editor', false);
        self::assertSame(['editor', 'chief_editor'], $this->page->getVisibility(true));
    }

    public function testGetVisibilityDeserializesEmptyValueAsPublic(): void
    {
        $this->page->setVisibility('', false);
        self::assertSame(['public'], $this->page->getVisibility(true));
    }

    public function testVisibilityRoundTrip(): void
    {
        $this->page->setVisibility(['member']);
        self::assertSame(['member'], $this->page->getVisibility(true));
    }

    // =========================================================================
    // content — HTML→Markdown conversion
    // =========================================================================

    public function testSetContentStringPassthrough(): void
    {
        // Non-serialized string passthrough
        $this->page->setContent('some text', false);
        self::assertSame('some text', $this->page->getContent(false));
    }

    public function testSetContentArrayConvertsHtmlAndSerializes(): void
    {
        $this->page->setContent(['en' => '<p>Hello</p>']);
        $raw = $this->page->getContent(false);
        // After conversion, stored as JSON; decoded array has 'en' key
        $decoded = json_decode($raw, true);
        self::assertArrayHasKey('en', $decoded);
        // HtmlConverter strips tags or converts to Markdown
        self::assertNotEmpty($decoded['en']);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function headingLineBreakProvider(): array
    {
        return [
            'line break' => ['<h2>Appel à<br>articles</h2><p>Texte.</p>', "## Appel à articles\n\nTexte."],
            'several line breaks, with attributes' => ["<h3 class=\"x\">A <br />\n<br class=\"y\">B</h3>", '### A B'],
            'inside bold text' => ['<h2><strong>A<br>B</strong></h2>', '## **A B**'],
            'two headings' => ['<h2>A<br>B</h2><p>C<br>D</p><h2>E<br>F</h2>', "## A B\n\nC  \nD\n\n## E F"],
            'at the end' => ['<h2>A<br></h2><p>B</p>', "## A\n\nB"],
        ];
    }

    /**
     * @dataProvider headingLineBreakProvider
     */
    public function testSetContentKeepsEachHeadingOnOneLine(string $html, string $markdown): void
    {
        $this->page->setContent(['fr' => $html]);

        $content = $this->page->getContent(true);
        self::assertIsArray($content);
        // the spaces left at the end of a heading are not displayed
        self::assertSame($markdown, preg_replace('/^(#.*?) +$/m', '$1', $content['fr']));
    }

    // =========================================================================
    // setOptions via constructor
    // =========================================================================

    public function testConstructorWithOptions(): void
    {
        $page = new Episciences_Page([
            'id'        => 10,
            'code'      => 'team',
            'uid'       => 3,
            'page_code' => 'team-page',
        ]);

        self::assertSame(10, $page->getId());
        self::assertSame('team', $page->getCode());
        self::assertSame(3, $page->getUid());
        self::assertSame('team-page', $page->getPageCode());
    }

    public function testConstructorWithEmptyArrayDoesNotThrow(): void
    {
        $page = new Episciences_Page([]);
        self::assertInstanceOf(Episciences_Page::class, $page);
    }
}

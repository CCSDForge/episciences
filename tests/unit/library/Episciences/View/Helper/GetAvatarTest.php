<?php

namespace unit\library\Episciences\View\Helper;

use Episciences_View_Helper_GetAvatar;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for Episciences_View_Helper_GetAvatar
 *
 * @covers Episciences_View_Helper_GetAvatar
 */
class GetAvatarTest extends TestCase
{
    /**
     * Test that getPaperStatusColors() returns an array
     */
    public function testGetPaperStatusColorsReturnsArray(): void
    {
        $colors = Episciences_View_Helper_GetAvatar::getPaperStatusColors();
        $this->assertIsArray($colors);
    }

    /**
     * Test that getPaperStatusColors() contains the expected number of entries
     */
    public function testGetPaperStatusColorsCount(): void
    {
        $colors = Episciences_View_Helper_GetAvatar::getPaperStatusColors();
        // Indices 0 to 33 inclusive = 34 entries
        $this->assertCount(34, $colors);
    }

    /**
     * Test that all color values are non-empty strings
     */
    public function testGetPaperStatusColorsAllNonEmpty(): void
    {
        $colors = Episciences_View_Helper_GetAvatar::getPaperStatusColors();
        foreach ($colors as $index => $color) {
            $this->assertIsString($color, "Color at index $index should be a string");
            $this->assertNotEmpty($color, "Color at index $index should not be empty");
        }
    }

    /**
     * Test specific color values for well-known statuses
     */
    public function testGetPaperStatusColorsKnownValues(): void
    {
        $colors = Episciences_View_Helper_GetAvatar::getPaperStatusColors();

        $this->assertSame('#aaa', $colors[0]);   // status 0
        $this->assertSame('#666', $colors[1]);   // status 1
        $this->assertSame('#333', $colors[2]);   // status 2
        $this->assertSame('#004876', $colors[3]); // status 3
        $this->assertSame('#9d0', $colors[4]);   // status 4 (accepted)
        $this->assertSame('#FE1B00', $colors[5]); // status 5
        $this->assertSame('#d22', $colors[6]);   // status 6
        $this->assertSame('#f8e806', $colors[7]); // status 7 (yellow fg)
        $this->assertSame('#f89406', $colors[8]); // status 8
        $this->assertSame('#ca6d00', $colors[9]); // status 9
        $this->assertSame('#FF4500', $colors[10]); // status 10
    }

    /**
     * Test that statuses 25-31 share the same color as status 4
     */
    public function testGetPaperStatusColorsSharedWithStatus4(): void
    {
        $colors = Episciences_View_Helper_GetAvatar::getPaperStatusColors();
        $colorStatus4 = $colors[4];

        foreach (range(25, 31) as $status) {
            $this->assertSame(
                $colorStatus4,
                $colors[$status],
                "Status $status should share color with status 4"
            );
        }
    }

    /**
     * Test that status 32 shares the same color as status 20
     */
    public function testGetPaperStatusColor32SharesWithStatus20(): void
    {
        $colors = Episciences_View_Helper_GetAvatar::getPaperStatusColors();
        $this->assertSame($colors[20], $colors[32]);
    }

    /**
     * Test that status 33 shares the same color as status 23
     */
    public function testGetPaperStatusColor33SharesWithStatus23(): void
    {
        $colors = Episciences_View_Helper_GetAvatar::getPaperStatusColors();
        $this->assertSame($colors[23], $colors[33]);
    }

    /**
     * Test that all color values look like valid CSS color strings
     */
    public function testGetPaperStatusColorsLookLikeCssColors(): void
    {
        $colors = Episciences_View_Helper_GetAvatar::getPaperStatusColors();

        foreach ($colors as $index => $color) {
            // CSS colors start with '#'
            $this->assertStringStartsWith('#', $color, "Color at index $index should start with '#'");
        }
    }

    /**
     * Test exact color values for statuses 11-24 (previously uncovered)
     */
    public function testGetPaperStatusColorsKnownValuesIndices11To24(): void
    {
        $colors = Episciences_View_Helper_GetAvatar::getPaperStatusColors();

        $this->assertSame('#ff7f50', $colors[11]);
        $this->assertSame('#D90115', $colors[12]);
        $this->assertSame('#F7230C', $colors[13]);
        $this->assertSame('#1E7FCB', $colors[14]);
        $this->assertSame('#f89406', $colors[15]);
        $this->assertSame('#009527', $colors[16]);
        $this->assertSame('#ff6347', $colors[17]);
        $this->assertSame('#DD985C', $colors[18]);
        $this->assertSame('#3A8EBA', $colors[19]);
        $this->assertSame('#175732', $colors[20]);
        $this->assertSame('#c50',    $colors[21]);
        $this->assertSame('#708D23', $colors[22]);
        $this->assertSame('#689D71', $colors[23]);
        $this->assertSame('#048B9A', $colors[24]);
    }

    /**
     * Test that asSvg() returns a non-empty SVG string
     */
    public function testAsSvgReturnsValidSvgString(): void
    {
        $result = Episciences_View_Helper_GetAvatar::asSvg('John Doe');

        $this->assertIsString($result);
        $this->assertNotEmpty($result);
        $this->assertStringContainsStringIgnoringCase('<svg', $result);
    }

    /**
     * A well formed hex background color is written in the SVG
     */
    public function testAsSvgAcceptsHexBackgroundColor(): void
    {
        $this->assertStringContainsString('#FFC107', Episciences_View_Helper_GetAvatar::asSvg('John Doe', 'FFC107'));
        $this->assertStringContainsString('#abc', Episciences_View_Helper_GetAvatar::asSvg('John Doe', 'abc'));
    }

    /**
     * A background color that is not a hex code never reaches the SVG attributes
     */
    public function testAsSvgIgnoresMalformedBackgroundColor(): void
    {
        $result = Episciences_View_Helper_GetAvatar::asSvg('John Doe', 'red" onload="alert(1)');

        $this->assertStringNotContainsString('onload', $result);
        $this->assertStringNotContainsString('alert', $result);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function rejectedColorProvider(): array
    {
        return [
            'trailing newline' => ["abc\n"],
            'four digits' => ['abcd'],
            'five digits' => ['abcde'],
            'seven digits' => ['abcdef1'],
            'not hexadecimal' => ['ggg'],
            'attribute injection' => ['abc" onload="alert(1)'],
        ];
    }

    /**
     * Only 3 or 6 hex digits are written in the SVG: anything else gives the default palette
     *
     * @dataProvider rejectedColorProvider
     */
    public function testAsSvgOnlyWritesWellFormedColors(string $color): void
    {
        $result = Episciences_View_Helper_GetAvatar::asSvg('John Doe', $color);

        $this->assertStringNotContainsString('#' . $color, $result);
        $this->assertStringNotContainsString("\n\"", $result, 'no line break left inside an attribute');
        $this->assertStringNotContainsString('onload', $result);
    }

    /**
     * The text of the avatar cannot inject markup into the SVG
     */
    public function testAsSvgStripsMarkupCharactersFromTheName(): void
    {
        $result = Episciences_View_Helper_GetAvatar::asSvg('<script>alert(1)</script> <x');

        $this->assertStringNotContainsString('<script', $result);
        $this->assertStringNotContainsString('<x', $result);
        $this->assertNotFalse(simplexml_load_string($result), 'The SVG stays well formed');
    }

    /**
     * A leading # on the background color is tolerated
     */
    public function testAsSvgAcceptsHexBackgroundColorWithHash(): void
    {
        $this->assertStringContainsString('#FFC107', Episciences_View_Helper_GetAvatar::asSvg('John Doe', '#FFC107'));
    }

    /**
     * A name made only of markup characters still produces a well formed SVG
     */
    public function testAsSvgFallsBackWhenTheNameIsOnlyMarkupCharacters(): void
    {
        $result = Episciences_View_Helper_GetAvatar::asSvg('<>&');

        $this->assertNotFalse(simplexml_load_string($result), 'The SVG stays well formed');
        $this->assertStringContainsString('?', $result);
    }

    /**
     * Quotes are kept: they cannot break out of a text node
     */
    public function testAsSvgKeepsApostropheInTheName(): void
    {
        $result = Episciences_View_Helper_GetAvatar::asSvg("D'Artagnan");

        $this->assertNotFalse(simplexml_load_string($result), 'The SVG stays well formed');
        $this->assertStringContainsString('D', $result);
    }

    /**
     * Test that asPaperStatusSvg() returns '404.svg' for an unknown status
     */
    public function testAsPaperStatusSvgInvalidStatusReturns404(): void
    {
        $result = Episciences_View_Helper_GetAvatar::asPaperStatusSvg('ACC', 999);
        $this->assertSame('404.svg', $result);
    }

    /**
     * Test that asPaperStatusSvg() returns '404.svg' for a crafted string status
     * that would pass an int-cast check but contain path traversal characters.
     */
    public function testAsPaperStatusSvgPathTraversalStatusIsRejected(): void
    {
        // (int)"4/../../../evil" === 4, which is valid — the fix must use (int) in the filename too
        $paperStatusDir = REVIEW_PUBLIC_PATH . 'paper-status';
        if (!is_dir($paperStatusDir)) {
            mkdir($paperStatusDir, 0755, true);
        }

        $result = Episciences_View_Helper_GetAvatar::asPaperStatusSvg('ACC', '4/../../../evil');

        // The returned path must not escape the paper-status directory
        $this->assertStringNotContainsString('..', $result);
        $this->assertStringStartsWith('/public/paper-status/4.', $result);

        // Cleanup any written file
        $writtenFile = $paperStatusDir . '/' . basename($result);
        if (file_exists($writtenFile)) {
            unlink($writtenFile);
        }
    }

    /**
     * Test that asPaperStatusSvg() returns the expected URL path for a valid status
     * and that the SVG file is actually written to disk.
     */
    public function testAsPaperStatusSvgValidStatusCreatesFile(): void
    {
        $paperStatusDir = REVIEW_PUBLIC_PATH . 'paper-status';
        if (!is_dir($paperStatusDir)) {
            mkdir($paperStatusDir, 0755, true);
        }

        // Label of this test only: its file does not exist yet, so asPaperStatusSvg creates it
        $result = Episciences_View_Helper_GetAvatar::asPaperStatusSvg('ACC ' . bin2hex(random_bytes(4)), 4);

        $this->assertMatchesRegularExpression('#^/public/paper-status/4\.en\.[0-9a-f]{8}\.svg$#', $result);
        $writtenFile = $paperStatusDir . '/' . basename($result);

        $this->assertFileExists($writtenFile);
        $this->assertStringContainsStringIgnoringCase('<svg', file_get_contents($writtenFile));

        // Accepted: light green, the initials are black
        $this->assertStringContainsString('fill="#000000"', (string)file_get_contents($writtenFile));

        // Cleanup
        unlink($writtenFile);
    }

    /**
     * A file already written is not reused when the label of the status changes
     */
    public function testAsPaperStatusSvgFileDependsOnTheLabel(): void
    {
        $first = Episciences_View_Helper_GetAvatar::asPaperStatusSvg('Label one', 5);
        $second = Episciences_View_Helper_GetAvatar::asPaperStatusSvg('Another label', 5);
        $again = Episciences_View_Helper_GetAvatar::asPaperStatusSvg('Label one', 5);

        foreach ([$first, $second] as $path) {
            unlink(REVIEW_PUBLIC_PATH . 'paper-status/' . basename($path));
        }

        $this->assertNotSame($first, $second);
        $this->assertSame($first, $again);
    }

    /**
     * White is kept on the dark colours only (contrast of 4.5:1 at least)
     */
    public function testPaperStatusTextColor(): void
    {
        $white = [];

        foreach (array_keys(Episciences_View_Helper_GetAvatar::getPaperStatusColors()) as $status) {
            $color = Episciences_View_Helper_GetAvatar::getPaperStatusTextColor($status);
            $this->assertContains($color, ['#FFFFFF', '#000000']);

            if ($color === '#FFFFFF') {
                $white[] = $status;
            }
        }

        $this->assertSame([1, 2, 3, 6, 12, 20, 32], $white);
    }

    public function testAsSvgStripsControlCharactersFromInitials(): void
    {
        $svg = Episciences_View_Helper_GetAvatar::asSvg("A\x01B\x1F");

        $this->assertDoesNotMatchRegularExpression('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $svg);
        $this->assertNotFalse(simplexml_load_string($svg), 'Generated SVG must be well-formed XML');
    }

    public function testAsSvgStripsXmlForbiddenNonCharactersFromInitials(): void
    {
        $svg = Episciences_View_Helper_GetAvatar::asSvg("\u{FFFE}A\u{FFFF}B");

        $this->assertNotFalse(simplexml_load_string($svg), 'Generated SVG must be well-formed XML');
    }
}

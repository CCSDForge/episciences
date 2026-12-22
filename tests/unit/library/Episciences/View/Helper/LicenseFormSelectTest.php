<?php

namespace unit\library\Episciences\View\Helper;

use Episciences\Paper\Spdx\License;
use Episciences_View_Helper_LicenseFormSelect;
use PHPUnit\Framework\TestCase;
use Zend_Form_Element_Multiselect;
use Zend_Form_Element_Select;
use Zend_View;

/**
 * Unit tests for Episciences_View_Helper_LicenseFormSelect
 *
 * @covers Episciences_View_Helper_LicenseFormSelect
 */
class LicenseFormSelectTest extends TestCase
{
    private function createHelper(array $licenses, array $names = []): Episciences_View_Helper_LicenseFormSelect
    {
        $helper = new class ($licenses, $names) extends Episciences_View_Helper_LicenseFormSelect {
            public function __construct(private array $licenses, private array $names)
            {
            }

            public function exposeBuildOptions(?string $currentValue = null, ?array $licenseCodes = null): array
            {
                return $this->buildOptions($currentValue !== null ? [$currentValue] : [], $licenseCodes);
            }

            protected function fetchRecommendedLicenses(): array
            {
                return array_map(static fn(array $data) => new License($data), $this->licenses);
            }

            protected function fetchLicenseName(string $code): ?string
            {
                return $this->names[$code] ?? null;
            }
        };

        $helper->setView(new Zend_View());

        return $helper;
    }

    private function recommended(): array
    {
        return [
            ['code' => 'MIT', 'name' => 'MIT License'],
            ['code' => 'CC-BY-4.0', 'name' => 'Creative Commons Attribution 4.0 International'],
            ['code' => 'Apache-2.0', 'name' => 'Apache License 2.0'],
        ];
    }

    public function testEmptyOptionIsFirstAndOptionsAreSortedByName(): void
    {
        $options = $this->createHelper($this->recommended())->exposeBuildOptions();

        $this->assertSame(
            ['', 'Apache-2.0', 'CC-BY-4.0', 'MIT'],
            array_keys($options)
        );
        $this->assertSame(Episciences_View_Helper_LicenseFormSelect::EMPTY_LABEL, $options['']);
    }

    public function testNonRecommendedCurrentLicenseIsAdded(): void
    {
        $options = $this->createHelper($this->recommended(), ['GPL-3.0-only' => 'GNU General Public License v3.0 only'])
            ->exposeBuildOptions('GPL-3.0-only');

        $this->assertSame(
            'GNU General Public License v3.0 only (GPL-3.0-only) — ' . Episciences_View_Helper_LicenseFormSelect::CURRENT_OUTSIDE_LIST_LABEL,
            $options['GPL-3.0-only']
        );
        $this->assertSame(['', 'Apache-2.0', 'CC-BY-4.0', 'GPL-3.0-only', 'MIT'], array_keys($options));
    }

    public function testUnknownCurrentLicenseFallsBackToCode(): void
    {
        $options = $this->createHelper($this->recommended())->exposeBuildOptions('Unknown-1.0');

        $this->assertSame('Unknown-1.0 — ' . Episciences_View_Helper_LicenseFormSelect::CURRENT_OUTSIDE_LIST_LABEL, $options['Unknown-1.0']);
    }

    public function testLabelsContainNameAndCode(): void
    {
        $options = $this->createHelper($this->recommended())->exposeBuildOptions();

        $this->assertSame('MIT License (MIT)', $options['MIT']);
        $this->assertSame('Apache License 2.0 (Apache-2.0)', $options['Apache-2.0']);
    }

    public function testFormatLabel(): void
    {
        $this->assertSame('MIT License (MIT)', Episciences_View_Helper_LicenseFormSelect::formatLabel('MIT License', 'MIT'));
        $this->assertSame('MIT', Episciences_View_Helper_LicenseFormSelect::formatLabel('mit', 'MIT'));
        $this->assertSame('MIT', Episciences_View_Helper_LicenseFormSelect::formatLabel('  ', 'MIT'));
    }

    public function testRecommendedCurrentLicenseIsNotDuplicated(): void
    {
        $options = $this->createHelper($this->recommended())->exposeBuildOptions('MIT');

        $this->assertCount(4, $options);
    }

    public function testNoLicensesReturnsOnlyEmptyOption(): void
    {
        $options = $this->createHelper([])->exposeBuildOptions();

        $this->assertSame([''], array_keys($options));
    }

    public function testRendersSelectWithIdClassAndSelectedValue(): void
    {
        $html = $this->createHelper($this->recommended())
            ->licenseFormSelect('license', 'CC-BY-4.0', ['id' => 'license-value-42', 'class' => 'form-control']);

        $this->assertStringContainsString('name="license"', $html);
        $this->assertStringContainsString('id="license-value-42"', $html);
        $this->assertStringContainsString('class="form-control"', $html);
        $this->assertMatchesRegularExpression('/value="CC-BY-4.0"[^>]*selected="selected"/', $html);
    }

    public function testDefaultIdAndClassAreDerivedFromName(): void
    {
        $html = $this->createHelper($this->recommended())->licenseFormSelect('license', '  ');

        $this->assertStringContainsString('id="license"', $html);
        $this->assertStringContainsString('class="license-select"', $html);
        $this->assertStringNotContainsString('selected="selected"', $html);
    }

    public function testLicenseCodesRestrictTheOptions(): void
    {
        $options = $this->createHelper($this->recommended())->exposeBuildOptions(null, ['MIT', 'Apache-2.0']);

        $this->assertSame(['', 'Apache-2.0', 'MIT'], array_keys($options));
    }

    /**
     * An offered code missing from the SPDX licenses table (e.g. removed since it was allowed)
     * could not be saved: it is not offered, unless it is the current value.
     */
    public function testUnknownOfferedCodeIsNotOfferedUnlessCurrent(): void
    {
        $helper = $this->createHelper($this->recommended(), ['GPL-3.0-only' => 'GNU General Public License v3.0 only']);

        $options = $helper->exposeBuildOptions(null, ['MIT', 'GPL-3.0-only', 'Removed-1.0']);
        $this->assertSame(['', 'GPL-3.0-only', 'MIT'], array_keys($options));

        $options = $helper->exposeBuildOptions('Removed-1.0', ['MIT', 'Removed-1.0']);
        $this->assertSame('Removed-1.0 — ' . Episciences_View_Helper_LicenseFormSelect::CURRENT_OUTSIDE_LIST_LABEL, $options['Removed-1.0']);
    }

    /**
     * A code offered or saved with a different case must neither exclude the recommended license
     * nor add a duplicate option.
     */
    public function testCodesAreMatchedCaseInsensitively(): void
    {
        $helper = $this->createHelper($this->recommended(), ['cc-by-4.0' => 'Creative Commons Attribution 4.0 International']);

        $this->assertSame(['', 'CC-BY-4.0'], array_keys($helper->exposeBuildOptions(null, ['cc-by-4.0'])));
        $this->assertSame(['', 'CC-BY-4.0'], array_keys($helper->exposeBuildOptions('cc-by-4.0', ['CC-BY-4.0'])));
        $this->assertSame(['', 'CC-BY-4.0'], array_keys($helper->exposeBuildOptions('CC-BY-4.0', ['cc-by-4.0'])));
    }

    public function testSavedCodeWithDifferentCaseSelectsTheRenderedOption(): void
    {
        $html = $this->createHelper($this->recommended())->licenseFormSelect('license', 'cc-by-4.0');

        $this->assertMatchesRegularExpression('/value="CC-BY-4.0"[^>]*selected="selected"/', $html);
        $this->assertStringNotContainsString('value="cc-by-4.0"', $html);

        $html = $this->createHelper($this->recommended())
            ->licenseFormSelect('licenses', ['mit', 'CC-BY-4.0'], ['multiple' => 'multiple']);

        $this->assertMatchesRegularExpression('/value="MIT"[^>]*selected="selected"/', $html);
        $this->assertMatchesRegularExpression('/value="CC-BY-4.0"[^>]*selected="selected"/', $html);
        $this->assertStringNotContainsString('value="mit"', $html);
    }

    public function testCurrentValueIsKeptWhenNotInRestriction(): void
    {
        $options = $this->createHelper($this->recommended())->exposeBuildOptions('CC-BY-4.0', ['MIT']);

        $this->assertSame(['', 'CC-BY-4.0', 'MIT'], array_keys($options));
        $this->assertStringEndsWith(' — ' . Episciences_View_Helper_LicenseFormSelect::CURRENT_OUTSIDE_LIST_LABEL, $options['CC-BY-4.0']);
        $this->assertSame('MIT License (MIT)', $options['MIT']);
    }

    public function testOfferedCurrentLicenseHasNoOutsideListLabel(): void
    {
        $html = $this->createHelper($this->recommended())
            ->licenseFormSelect('license', 'MIT', [], ['MIT', 'CC-BY-4.0'], true);

        $this->assertStringNotContainsString(Episciences_View_Helper_LicenseFormSelect::CURRENT_OUTSIDE_LIST_LABEL, $html);
    }

    public function testCurrentLicenseOutsideTheListIsSelectedWithItsLabel(): void
    {
        $html = $this->createHelper($this->recommended(), ['CC0-1.0' => 'Creative Commons Zero v1.0 Universal'])
            ->licenseFormSelect('license', 'CC0-1.0', [], ['CC-BY-4.0'], true);

        $this->assertMatchesRegularExpression(
            '/<option value="CC0-1.0"[^>]*selected="selected"[^>]*>Creative Commons Zero v1.0 Universal \(CC0-1.0\) — '
            . preg_quote(Episciences_View_Helper_LicenseFormSelect::CURRENT_OUTSIDE_LIST_LABEL, '/') . '<\/option>/u',
            $html
        );
    }

    /**
     * A paper without license: the default license of the journal is pre-selected, but it is not
     * the current license of the paper, even when it is no longer recommended.
     */
    public function testDefaultOutsideTheListIsSelectedWithoutTheCurrentLicenseLabel(): void
    {
        $html = $this->createHelper($this->recommended(), ['CC0-1.0' => 'Creative Commons Zero v1.0 Universal'])
            ->licenseFormSelect('license', null, [], null, true, 'CC0-1.0');

        $this->assertMatchesRegularExpression(
            '/<option value="CC0-1.0"[^>]*selected="selected"[^>]*>Creative Commons Zero v1.0 Universal \(CC0-1.0\)<\/option>/u',
            $html
        );
        $this->assertStringNotContainsString(Episciences_View_Helper_LicenseFormSelect::CURRENT_OUTSIDE_LIST_LABEL, $html);
    }

    public function testDefaultIsIgnoredWhenThereIsACurrentLicense(): void
    {
        $html = $this->createHelper($this->recommended(), ['CC0-1.0' => 'Creative Commons Zero v1.0 Universal'])
            ->licenseFormSelect('license', 'MIT', [], null, true, 'CC0-1.0');

        $this->assertMatchesRegularExpression('/value="MIT"[^>]*selected="selected"/', $html);
        $this->assertStringNotContainsString('value="CC0-1.0"', $html);
    }

    public function testRecommendedDefaultIsSelectedWithoutDuplicate(): void
    {
        $html = $this->createHelper($this->recommended())
            ->licenseFormSelect('license', null, [], null, false, 'cc-by-4.0');

        $this->assertSame(1, substr_count($html, 'value="CC-BY-4.0"'));
        $this->assertMatchesRegularExpression('/value="CC-BY-4.0"[^>]*selected="selected"/', $html);
    }

    public function testRestrictionAcceptsCodeLabelMapFromZendForm(): void
    {
        $html = $this->createHelper($this->recommended())
            ->licenseFormSelect('license', null, [], ['' => 'empty', 'MIT' => 'ignored label']);

        $this->assertStringContainsString('value="MIT"', $html);
        $this->assertStringContainsString('MIT License (MIT)', $html);
        $this->assertStringNotContainsString('CC-BY-4.0', $html);
        $this->assertStringNotContainsString('ignored label', $html);
    }

    public function testMultipleSelectHasNoEmptyOptionAndSelectsAllValues(): void
    {
        $html = $this->createHelper($this->recommended())
            ->licenseFormSelect('licensesAllowed', ['MIT', 'Apache-2.0'], ['multiple' => 'multiple']);

        $this->assertStringContainsString('name="licensesAllowed[]"', $html);
        $this->assertStringNotContainsString('value=""', $html);
        $this->assertMatchesRegularExpression('/value="MIT"[^>]*selected="selected"/', $html);
        $this->assertMatchesRegularExpression('/value="Apache-2.0"[^>]*selected="selected"/', $html);
        $this->assertDoesNotMatchRegularExpression('/value="CC-BY-4.0"[^>]*selected="selected"/', $html);
    }

    public function testRendersAsZendFormElementHelper(): void
    {
        $helper = $this->createHelper($this->recommended());
        $view = new Zend_View();
        $view->registerHelper($helper, 'licenseFormSelect');

        $element = new Zend_Form_Element_Multiselect('licensesAllowed', [
            'helper' => 'licenseFormSelect',
            'multiOptions' => ['MIT' => 'MIT License', 'Apache-2.0' => 'Apache License 2.0'],
        ]);
        $element->setView($view)->setValue(['MIT']);
        $html = $element->render();

        $this->assertStringContainsString('name="licensesAllowed[]"', $html);
        $this->assertStringContainsString('Apache License 2.0 (Apache-2.0)', $html);
        $this->assertStringNotContainsString('CC-BY-4.0', $html);
        $this->assertMatchesRegularExpression('/value="MIT"[^>]*selected="selected"/', $html);

        $this->assertTrue($element->isValid(['MIT', 'Apache-2.0']));
        $this->assertFalse($element->isValid(['GPL-3.0-only']), 'InArray validator still applies');
    }

    public function testSingleZendFormElementKeepsEmptyOption(): void
    {
        $helper = $this->createHelper($this->recommended());
        $view = new Zend_View();
        $view->registerHelper($helper, 'licenseFormSelect');

        $element = new Zend_Form_Element_Select('licenseDefault', [
            'helper' => 'licenseFormSelect',
            'multiOptions' => ['' => 'empty', 'MIT' => 'MIT License', 'CC-BY-4.0' => 'CC BY'],
        ]);
        $html = $element->setView($view)->render();

        $this->assertStringContainsString('value=""', $html);
        $this->assertStringContainsString(Episciences_View_Helper_LicenseFormSelect::EMPTY_LABEL, $html);
        $this->assertStringNotContainsString('Apache-2.0', $html);
    }

    public function testLabelsAreEscaped(): void
    {
        $html = $this->createHelper([['code' => 'X', 'name' => '<script>alert(1)</script>']])
            ->licenseFormSelect('license');

        $this->assertStringNotContainsString('<script>', $html);
    }

    public function testNoLicenseOptionIsOfferedAfterTheEmptyOption(): void
    {
        $html = $this->createHelper($this->recommended())
            ->licenseFormSelect('license', 'CC-BY-4.0', [], ['CC-BY-4.0'], true);

        preg_match_all('/<option value="([^"]*)"/', $html, $matches);

        $this->assertSame(['', 'NONE', 'CC-BY-4.0'], $matches[1]);
        $this->assertStringContainsString(Episciences_View_Helper_LicenseFormSelect::NO_LICENSE_LABEL, $html);
        $this->assertMatchesRegularExpression('/value="CC-BY-4.0"[^>]*selected="selected"/', $html);
    }

    public function testNoLicenseIsSelectedAndNotAddedAsALicense(): void
    {
        $html = $this->createHelper($this->recommended())
            ->licenseFormSelect('license', 'NONE', [], null, true);

        $this->assertSame(1, substr_count($html, 'value="NONE"'));
        $this->assertMatchesRegularExpression('/value="NONE"[^>]*selected="selected"/', $html);
    }

    public function testNoLicenseOptionIsNotOfferedByDefault(): void
    {
        $html = $this->createHelper($this->recommended())->licenseFormSelect('license');

        $this->assertStringNotContainsString('value="NONE"', $html);
    }
}

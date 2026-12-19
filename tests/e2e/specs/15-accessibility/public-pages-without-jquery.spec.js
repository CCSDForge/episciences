/**
 * Public pages seen by an anonymous visitor: neither jQuery nor Bootstrap JS is loaded (see
 * layout/commons/head_scripts.phtml), the pages run without script error, the Bootstrap data
 * attributes still work (js/components/ui-compat.js) and axe finds no serious violation in the
 * controls handled without jQuery (navigation, buttons of the foldable panels and of the facets).
 */
const { test, expect } = require('@playwright/test');
const { expectNoA11yViolations } = require('../../helpers/axe');

/**
 * Components handled by ui-compat.js, functions.js and the migrated views (the content of the
 * panels and of the pages is out of the scope of these tests)
 */
const MIGRATED_COMPONENTS = [
    '#global-navigation',
    '.navbar',
    '.collapseButton',
    '.facet-toggle',
    '.news-toggle',
];

/**
 * axe on the migrated components present in the page
 * @param {import('@playwright/test').Page} page
 */
async function expectMigratedComponentsAccessible(page) {
    const present = [];
    for (const selector of MIGRATED_COMPONENTS) {
        if ((await page.locator(selector).count()) > 0) {
            present.push(selector);
        }
    }
    if (present.length > 0) {
        await expectNoA11yViolations(page, { include: present });
    }
}

const PUBLIC_PAGES = [
    '',
    'browse/latest',
    'browse/regularissues',
    'search',
    'user/login',
    'user/lostpassword',
    'user/create',
];

/**
 * Collects the script errors of the page
 * @param {import('@playwright/test').Page} page
 * @returns {string[]}
 */
function collectScriptErrors(page) {
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    page.on('console', message => {
        if (
            message.type() === 'error' &&
            /ReferenceError|TypeError|SyntaxError/.test(message.text())
        ) {
            errors.push(message.text());
        }
    });
    return errors;
}

/**
 * @param {import('@playwright/test').Page} page
 */
async function expectWithoutLegacyLibrary(page) {
    const scripts = await page
        .locator('script[src]')
        .evaluateAll(elements =>
            elements.map(element => element.getAttribute('src'))
        );
    expect(
        scripts.filter(src =>
            /\/build\/(jquery|bootstrap-legacy)\.js/.test(src)
        )
    ).toEqual([]);
    expect(
        scripts.some(src => src.includes('/js/components/ui-compat.js'))
    ).toBe(true);
    expect(await page.evaluate(() => typeof window.jQuery)).toBe('undefined');
}

test.describe('Public pages without jQuery', () => {
    for (const path of PUBLIC_PAGES) {
        test(`/${path} loads without jQuery nor script error`, async ({
            page,
        }) => {
            const errors = collectScriptErrors(page);
            const response = await page.goto(path);
            expect(response.status()).toBe(200);
            await page.waitForLoadState('load');

            await expectWithoutLegacyLibrary(page);
            expect(errors).toEqual([]);
            await expectMigratedComponentsAccessible(page);
        });
    }

    test('a published paper loads without jQuery, its panels can be folded', async ({
        page,
    }) => {
        await page.goto('browse/latest');
        // paper URL: /{docid}, /articles/{paperid}/ or paper/view
        const paperUrl = await page
            .locator('a[href]')
            .evaluateAll(links =>
                links
                    .map(link => link.href)
                    .find(href =>
                        /\/(\d+|articles\/\d+\/?|paper\/view\/id\/\d+)$/.test(
                            new URL(href).pathname
                        )
                    )
            );
        test.skip(paperUrl === undefined, 'no published paper on this journal');

        const errors = collectScriptErrors(page);
        await page.goto(paperUrl);
        await page.waitForLoadState('load');

        await expectWithoutLegacyLibrary(page);
        expect(errors).toEqual([]);

        const button = page
            .locator('.collapsable .panel-heading .collapseButton')
            .first();
        if ((await button.count()) > 0) {
            const expanded = await button.getAttribute('aria-expanded');
            await button.click();
            await expect(button).toHaveAttribute(
                'aria-expanded',
                expanded === 'true' ? 'false' : 'true'
            );
        }
        await expectMigratedComponentsAccessible(page);
    });

    test('a dropdown of the navigation opens and closes with Escape', async ({
        page,
    }) => {
        await page.goto('');
        const toggle = page.locator('[data-toggle="dropdown"]:visible').first();
        test.skip(
            (await toggle.count()) === 0,
            'no dropdown in the navigation of this journal'
        );

        await toggle.click();
        await expect(toggle).toHaveAttribute('aria-expanded', 'true');
        await page.keyboard.press('Escape');
        await expect(toggle).toHaveAttribute('aria-expanded', 'false');
        await expect(toggle).toBeFocused();
    });
});

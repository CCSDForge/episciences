/**
 * Accessibility gate of the E2E tests (@axe-core/playwright): WCAG 2.0 / 2.1 / 2.2 A and AA
 * rules, failing only on "serious" and "critical" violations.
 */
const { AxeBuilder } = require('@axe-core/playwright');
const { expect } = require('@playwright/test');

const WCAG_TAGS = ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'];
const BLOCKING_IMPACTS = ['serious', 'critical'];

/**
 * Checks the page (or the part of the page matched by `include`) with axe.
 * @param {import('@playwright/test').Page} page
 * @param {{include?: string|string[]}} [options] CSS selector(s) of the parts of the page to check
 */
async function expectNoA11yViolations(page, options = {}) {
    let builder = new AxeBuilder({ page }).withTags(WCAG_TAGS);
    const includes = [].concat(options.include || []);
    for (const selector of includes) {
        builder = builder.include(selector);
    }

    const { violations } = await builder.analyze();
    const blocking = violations
        .filter(violation => BLOCKING_IMPACTS.includes(violation.impact))
        .map(violation => ({
            id: violation.id,
            impact: violation.impact,
            help: violation.help,
            targets: violation.nodes.map(node => node.target.join(' ')),
        }));

    expect(blocking).toEqual([]);
}

module.exports = { expectNoA11yViolations, WCAG_TAGS };

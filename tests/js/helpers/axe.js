/**
 * jest-axe configured as the CI gate of the project: WCAG 2.0 / 2.1 / 2.2 A and AA rules,
 * failing only on "serious" and "critical" violations.
 * Disabled rules: "region" (components are tested out of the page landmarks) and
 * "color-contrast" (jsdom renders nothing: checked by the E2E tests, see tests/e2e/helpers/axe.js).
 *
 * Usage:
 *   const { axe } = require('../helpers/axe');
 *   expect(await axe(document.body)).toHaveNoViolations();
 */
const { configureAxe, toHaveNoViolations } = require('jest-axe');

expect.extend(toHaveNoViolations);

const WCAG_TAGS = ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa'];

const axe = configureAxe({
    impactLevels: ['serious', 'critical'],
    runOnly: { type: 'tag', values: WCAG_TAGS },
    rules: {
        region: { enabled: false },
        'color-contrast': { enabled: false },
    },
});

module.exports = { axe, WCAG_TAGS };

/**
 * Contrast of the paper status badges, measured in the compiled style sheet.
 *
 * @jest-environment-options {"customExportConditions": ["node", "node-addons"]}
 */
const path = require('path');
const sass = require('sass');

const WHITE = '#ffffff';
const BLACK = '#000000';

function luminance(hex) {
    const digits =
        hex.length === 4
            ? [...hex.slice(1)].map(digit => digit + digit).join('')
            : hex.slice(1);
    const [red, green, blue] = [0, 2, 4].map(start => {
        const value = parseInt(digits.slice(start, start + 2), 16) / 255;
        return value <= 0.04045
            ? value / 12.92
            : ((value + 0.055) / 1.055) ** 2.4;
    });

    return 0.2126 * red + 0.7152 * green + 0.0722 * blue;
}

function contrast(first, second) {
    const [light, dark] = [luminance(first), luminance(second)].sort(
        (a, b) => b - a
    );

    return (light + 0.05) / (dark + 0.05);
}

/** Colours of the status badges in the compiled style sheet, by status */
function compiledBadges() {
    const { css } = sass.compileString(
        '@import "abstracts/variables"; @import "components/paper-status-colors";',
        {
            loadPaths: [path.resolve(__dirname, '../../../sass')],
            logger: sass.Logger.silent,
        }
    );

    return [...css.matchAll(/\.label-status-(\d+) \{([^}]*)\}/g)].map(
        ([, status, rules]) => ({
            status: Number(status),
            text: rules.match(/(?:^|\s)color: ([^;]+);/)[1].toLowerCase(),
            background: rules
                .match(/background-color: ([^;]+);/)[1]
                .toLowerCase(),
        })
    );
}

describe('paper status badges', () => {
    const badges = compiledBadges();

    test('every status has a badge', () => {
        expect(badges.map(({ status }) => status)).toEqual(
            Array.from({ length: 34 }, (_, status) => status)
        );
    });

    test.each(badges)(
        'status $status: the text $text is readable on $background',
        ({ text, background }) => {
            expect(contrast(text, background)).toBeGreaterThanOrEqual(4.5);
        }
    );

    test('white is kept on the dark colours only, as on the icons of the paper lists', () => {
        expect(
            badges
                .filter(({ text }) => [WHITE, '#fff', 'white'].includes(text))
                .map(({ status }) => status)
        ).toEqual([1, 2, 3, 6, 12, 20, 32]);
        expect(
            badges.filter(({ text }) => [BLACK, '#000', 'black'].includes(text))
        ).toHaveLength(27);
    });
});

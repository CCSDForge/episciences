const { violationItems } = require('../../bombadil/violation-items.cjs');

describe('violationItems', () => {
    test('lists every failed resource, whatever their parameters', () => {
        const snapshots = {
            brokenSameOriginSubresources: [
                '404 img /public/a.gif',
                '404 xmlhttprequest /paper/x?draw=1&q=a%20b',
                '404 xmlhttprequest /paper/x?draw=2',
            ],
        };

        expect(
            violationItems('noBrokenSameOriginSubresources', snapshots)
        ).toEqual(['404 img /public/a.gif', '404 xmlhttprequest /paper/x']);
    });

    test('keeps the server errors apart from the missing files', () => {
        const snapshots = {
            serverErrorSubresources: [
                '500 xmlhttprequest /administratepaper/list',
            ],
            brokenSameOriginSubresources: ['404 img /public/a.gif'],
        };

        expect(violationItems('noServerErrorSubresources', snapshots)).toEqual([
            '500 xmlhttprequest /administratepaper/list',
        ]);
    });

    test('accepts a single message, on one line and without backticks', () => {
        expect(
            violationItems('noPhpFatalOrWarningInDom', {
                phpFatalOrWarningSnippet: 'Warning: `x`\n in file.php',
            })
        ).toEqual(["Warning: 'x' in file.php"]);
    });

    test.each([
        [
            'a property without items',
            'hasMainHeading',
            { currentPathname: '/x' },
        ],
        ['a missing snapshot', 'noServerErrorSubresources', {}],
        [
            'an empty snapshot',
            'noPhpDeprecationInDom',
            { phpDeprecationSnippet: null },
        ],
    ])('returns nothing for %s', (_label, property, snapshots) => {
        expect(violationItems(property, snapshots)).toEqual([]);
    });
});

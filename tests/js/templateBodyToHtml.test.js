// Runs public/js/functions.js (a browser script defining global functions) in its own context
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const context = vm.createContext({
    window: {},
    document: {},
    navigator: {},
    translate: text => text,
    // functions.js registers jQuery handlers when it loads
    $: () => ({ ready: () => undefined, on: () => undefined }),
});
vm.runInContext(
    fs.readFileSync(
        path.join(__dirname, '../../public/js/functions.js'),
        'utf8'
    ),
    context
);
const { templateBodyToHtml } = context;

describe('templateBodyToHtml', function () {
    it('returns an empty text for a missing body', function () {
        expect(templateBodyToHtml(null)).toBe('');
        expect(templateBodyToHtml(undefined)).toBe('');
    });

    it('converts the line breaks of a default template, plain text with inline tags', function () {
        expect(
            templateBodyToHtml(
                'Dear Alice,\n<a href="%%PAPER_URL%%"><i>title</i></a>'
            )
        ).toBe('Dear Alice,<br>\n<a href="%%PAPER_URL%%"><i>title</i></a>');
    });

    it('keeps the lists of a template customised in the editor', function () {
        const html =
            '<p>Please send:</p>\n<ul>\n<li>sources</li>\n<li>figures</li>\n</ul>';
        expect(templateBodyToHtml(html)).toBe(html);
    });

    it('keeps a body already holding line break tags', function () {
        expect(templateBodyToHtml('line 1<br />\nline 2')).toBe(
            'line 1<br />\nline 2'
        );
    });

    it('does not take a tag starting like a block tag for HTML', function () {
        expect(templateBodyToHtml('<pre-formatted>\nend')).toBe(
            '<pre-formatted><br>\nend'
        );
    });
});

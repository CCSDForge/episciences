'use strict';

/**
 * Template of the editor reassignment window (public/js/administratepaper/reassign-editor.js):
 * the values inserted in the HTML of the mail editor are shown as text
 */

global.translate = jest.fn(s => s);
global.$ = Object.assign(() => ({ ready: () => {} }), {
    type: value => (value === null ? 'null' : typeof value),
});

// htmlEntities() of public/js/functions.js, which the page loads before this script
let htmlEntities;
jest.isolateModules(() => {
    ({ htmlEntities } = require('../../../public/js/functions'));
});
global.htmlEntities = htmlEntities;

global.review = { code: 'jtest', name: 'Journal & Co' };
global.paper = {
    id: 42,
    title: { en: '<b>Title</b> & co' },
    url: 'https://example.org/paper?id=42&lang=en',
};

const {
    replaceTags,
} = require('../../../public/js/administratepaper/reassign-editor');

const editor = {
    screen_name: '&lt;a href="https://evil.example"&gt;Click',
    full_name: '<img src=x onerror=alert(1)>',
    user_name: 'user$&name',
};

/**
 * Text of the paragraphs of the HTML loaded by the mail editor
 * @param {string} html
 * @returns {string[]}
 */
function paragraphTexts(html) {
    const container = document.createElement('div');
    container.innerHTML = html;
    return [...container.querySelectorAll('p')].map(p => {
        expect(p.children).toHaveLength(0);
        return p.textContent;
    });
}

describe('reassign-editor replaceTags', () => {
    test('the values of the body are shown as text in the mail editor', () => {
        const body = replaceTags(
            '<p>%%RECIPIENT_SCREEN_NAME%%</p><p>%%RECIPIENT_FULL_NAME%%</p><p>%%RECIPIENT_USERNAME%%</p>' +
                '<p>%%ARTICLE_TITLE%%</p><p>%%REVIEW_NAME%%</p>',
            editor,
            'en',
            true
        );

        expect(paragraphTexts(body)).toEqual([
            editor.screen_name,
            editor.full_name,
            editor.user_name,
            '<b>Title</b> & co',
            'Journal & Co',
        ]);
    });

    test('a link of the body stays a valid attribute value', () => {
        const container = document.createElement('div');
        container.innerHTML = replaceTags(
            '<a href="%%PAPER_URL%%">paper</a>',
            editor,
            'en',
            true
        );

        expect(container.querySelector('a').getAttribute('href')).toBe(
            paper.url
        );
    });

    test('every occurrence of a tag is replaced', () => {
        // the default assignment mail links twice to the paper
        const container = document.createElement('div');
        container.innerHTML = replaceTags(
            '<a href="%%PAPER_URL%%">#%%ARTICLE_ID%%</a> <a href="%%PAPER_URL%%">this page</a> %%ARTICLE_ID%%',
            editor,
            'en',
            true
        );

        expect(
            [...container.querySelectorAll('a')].map(a =>
                a.getAttribute('href')
            )
        ).toEqual([paper.url, paper.url]);
        expect(container.textContent).toBe('#42 this page 42');
    });

    test('the subject gets the raw values', () => {
        expect(
            replaceTags(
                '%%RECIPIENT_FULL_NAME%% - %%RECIPIENT_USERNAME%% - %%ARTICLE_ID%%',
                editor,
                'en'
            )
        ).toBe('<img src=x onerror=alert(1)> - user$&name - 42');
    });

    test('the full name replaces a missing screen name', () => {
        expect(
            replaceTags(
                '%%RECIPIENT_SCREEN_NAME%%',
                { full_name: 'A & B' },
                'en',
                true
            )
        ).toBe('A &amp; B');
    });
});

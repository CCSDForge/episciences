/**
 * Language tabs and editors of the mail template form (public/js/administratemail/template-form.js).
 */

global.CopyToClipboard = require('../../../public/js/library/episciences.copy-to-clipboard.js');

const {
    nameTemplateEditor,
} = require('../../../public/js/administratemail/template-form.js');

describe('mail template form', () => {
    const LANGUAGES = ['en', 'es', 'fr'];

    beforeEach(() => {
        document.body.innerHTML = `
            <ul id="languages_tabs" role="tablist">
                ${LANGUAGES.map(code => `<li><a href="#${code}_form" id="${code}_tab" role="tab" aria-controls="${code}_form">${code}</a></li>`).join('')}
            </ul>
            ${LANGUAGES.map(code => `<div class="tab-pane" id="${code}_form"></div>`).join('')}
            <label for="fr-body"> Message </label><textarea id="fr-body" lang="fr"></textarea>`;
        tab('en').click();
    });

    const tab = code => document.getElementById(`${code}_tab`);
    const press = key =>
        document.activeElement.dispatchEvent(
            new KeyboardEvent('keydown', {
                key,
                bubbles: true,
                cancelable: true,
            })
        );

    function expectShown(code) {
        for (const other of LANGUAGES) {
            const isShown = other === code;
            expect(tab(other).getAttribute('aria-selected')).toBe(
                String(isShown)
            );
            expect(tab(other).tabIndex).toBe(isShown ? 0 : -1);
            expect(
                document
                    .getElementById(`${other}_form`)
                    .classList.contains('active')
            ).toBe(isShown);
        }
    }

    it('shows the language of the clicked tab only', () => {
        tab('fr').click();

        expectShown('fr');
    });

    it.each([
        ['ArrowRight', 'es'],
        ['ArrowLeft', 'fr'],
        ['End', 'fr'],
        ['Home', 'en'],
    ])('moves with %s', (key, expected) => {
        tab('en').focus();

        press(key);

        expectShown(expected);
        expect(document.activeElement).toBe(tab(expected));
    });

    it('ignores the other keys', () => {
        tab('en').focus();

        expect(press('a')).toBe(true);
        expectShown('en');
    });

    it('gives the editor the label and the language of its field', () => {
        const editor = {
            body: document.createElement('body'),
            iframeElement: document.createElement('iframe'),
            focus: jest.fn(),
            getBody: () => editor.body,
            getElement: () => document.getElementById('fr-body'),
        };

        nameTemplateEditor(editor);
        document.querySelector('label').click();

        expect(editor.iframeElement.title).toBe('Message');
        expect(editor.body.lang).toBe('fr');
        expect(editor.focus).toHaveBeenCalledTimes(1);
    });
});

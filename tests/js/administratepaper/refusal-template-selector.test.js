/**
 * Choice of the refusal template (public/js/administratepaper/refusal-template-selector.js).
 */

global.translate = text => text;
global.locale = 'en';

const {
    initRefusalTemplateSelectors,
} = require('../../../public/js/administratepaper/refusal-template-selector.js');

const TEMPLATES = {
    '': { subject: 'Main', body: '<p>Main message</p>' },
    42: { subject: 'Scope', body: '<p>Out of scope</p>' },
    43: { subject: 'Quality', body: '<p>Too weak</p>' },
};

describe('refusal template selector', () => {
    let answer;

    function showForm() {
        document.body.innerHTML = `
            <form>
                <select name="refusal_template_id">
                    <option value="" selected>Main</option>
                    <option value="42">Scope</option>
                    <option value="43">Quality</option>
                    <option value="44" disabled>Not translated</option>
                </select>
                <input name="refusalsubject" value="Main">
                <textarea name="refusalmessage" id="refusalmessage">&lt;p&gt;Main message&lt;/p&gt;</textarea>
            </form>`;
        field('refusal_template_id').dataset.templates =
            JSON.stringify(TEMPLATES);
        initRefusalTemplateSelectors();
    }

    const field = name => document.querySelector(`[name="${name}"]`);
    const select = id => {
        field('refusal_template_id').value = id;
        field('refusal_template_id').dispatchEvent(new Event('change'));
    };

    /** Editor rewriting the HTML it is given, as TinyMCE does */
    function givenEditor() {
        let content = '<p>Main message</p>\n';
        const editor = {
            dirty: false,
            getContent: () => content,
            setContent: html => {
                content = `${html}\n`;
            },
            isDirty: () => editor.dirty,
            type: html => {
                content = html;
                editor.dirty = true;
            },
        };
        window.tinymce = {
            get: id => (id === 'refusalmessage' ? editor : null),
        };

        return editor;
    }

    beforeEach(() => {
        delete window.tinymce;
        answer = null;
        global.bootbox = {
            setDefaults: jest.fn(),
            confirm: jest.fn(options => {
                answer = isConfirmed => {
                    options.callback(isConfirmed);
                    options.onHidden();
                };
            }),
        };
        showForm();
    });

    it('fills in the subject and the message, and announces it', () => {
        const editor = givenEditor();

        select('42');

        expect(field('refusalsubject').value).toBe('Scope');
        expect(editor.getContent()).toBe('<p>Out of scope</p>\n');
        expect(document.querySelector('[role="status"]').textContent).toContain(
            'ont été remplacés'
        );
        expect(bootbox.confirm).not.toHaveBeenCalled();
    });

    it('works without editor', () => {
        select('42');

        expect(field('refusalmessage').value).toBe('<p>Out of scope</p>');
    });

    it('does not take the HTML rewritten by the editor for a change of the user', () => {
        givenEditor();

        select('42');
        select('43');
        select('');

        expect(bootbox.confirm).not.toHaveBeenCalled();
        expect(field('refusalsubject').value).toBe('Main');
    });

    it('asks before replacing a message typed by the user', () => {
        const editor = givenEditor();
        editor.type('<p>Mine</p>');

        select('42');

        expect(bootbox.confirm).toHaveBeenCalledTimes(1);
        expect(editor.getContent()).toBe('<p>Mine</p>');
        expect(field('refusal_template_id').value).toBe('');

        answer(true);

        expect(editor.getContent()).toBe('<p>Out of scope</p>\n');
        expect(field('refusal_template_id').value).toBe('42');
    });

    it('keeps the text and the previous choice when the user cancels', () => {
        select('42');
        field('refusalsubject').value = 'My subject';

        select('43');
        answer(false);

        expect(field('refusalsubject').value).toBe('My subject');
        expect(field('refusalmessage').value).toBe('<p>Out of scope</p>');
        expect(field('refusal_template_id').value).toBe('42');
        expect(document.activeElement).toBe(field('refusal_template_id'));
    });

    it('asks before replacing a message typed without editor', () => {
        field('refusalmessage').value = 'Mine';

        select('42');

        expect(bootbox.confirm).toHaveBeenCalledTimes(1);
    });

    it('ignores a template without text', () => {
        select('44');

        expect(field('refusal_template_id').value).toBe('');
        expect(field('refusalsubject').value).toBe('Main');
    });

    it('does nothing when the journal has no variant', () => {
        document.body.innerHTML =
            '<form><input name="refusalsubject" value="Main"></form>';

        expect(() => initRefusalTemplateSelectors()).not.toThrow();
        expect(document.querySelector('[role="status"]')).toBeNull();
    });
});

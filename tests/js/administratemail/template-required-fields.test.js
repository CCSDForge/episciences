/**
 * Required fields of the mail template form (public/js/administratemail/template-required-fields.js).
 */

global.CopyToClipboard = require('../../../public/js/library/episciences.copy-to-clipboard.js');

global.translate = text => text;

require('../../../public/js/administratemail/template-form.js');
require('../../../public/js/administratemail/template-required-fields.js');

describe('required fields of the mail template form', () => {
    let sent;

    beforeEach(() => {
        document.body.innerHTML = `
            <ul id="languages_tabs">
                <li class="active"><a href="#en_form" role="tab" aria-controls="en_form">English</a></li>
                <li><a href="#fr_form" role="tab" aria-controls="fr_form">French</a></li>
            </ul>
            <div id="modal-box">
                <form data-required-fields="true">
                    <div>
                        <select id="refusal_type" aria-required="true" aria-describedby="refusal_type-help">
                            <option value=""></option><option value="other">Other</option>
                        </select>
                        <p id="refusal_type-help">Help</p>
                    </div>
                    <div class="tab-pane active in" id="en_form"><div><input id="en-name" aria-required="true" value="Name"></div></div>
                    <div class="tab-pane" id="fr_form">
                        <div><input id="fr-name" aria-required="true" value=" "></div>
                        <div><textarea id="fr-body" aria-required="true">Texte</textarea></div>
                    </div>
                </form>
                <button type="button" id="submit-modal">OK</button>
            </div>`;
        sent = jest.fn();
        document.getElementById('submit-modal').addEventListener('click', sent);
        delete window.tinymce;
    });

    const field = id => document.getElementById(id);
    const send = () => field('submit-modal').click();

    it('is sent when it is complete', () => {
        field('refusal_type').value = 'other';
        field('fr-name').value = 'Nom';

        send();

        expect(sent).toHaveBeenCalledTimes(1);
        expect(document.querySelector('[aria-invalid]')).toBeNull();
    });

    it('is not sent when a field is empty, and tells which one', () => {
        send();

        expect(sent).not.toHaveBeenCalled();
        expect(document.activeElement).toBe(field('refusal_type'));
        expect(field('refusal_type').getAttribute('aria-describedby')).toBe(
            'refusal_type-help refusal_type-error'
        );
        expect(field('refusal_type-error').textContent).toBe(
            'Ce champ est obligatoire'
        );
        expect(field('en-name').hasAttribute('aria-invalid')).toBe(false);
    });

    it('shows the language of the first empty field', () => {
        field('refusal_type').value = 'other';

        send();

        expect(field('fr_form').classList.contains('active')).toBe(true);
        expect(field('en_form').classList.contains('active')).toBe(false);
        expect(document.querySelector('#languages_tabs li.active a').hash).toBe(
            '#fr_form'
        );
        expect(document.activeElement).toBe(field('fr-name'));
    });

    it('removes the error once the field is filled in', () => {
        send();
        field('refusal_type').value = 'other';
        field('refusal_type').dispatchEvent(new Event('input'));

        expect(field('refusal_type-error')).toBeNull();
        expect(field('refusal_type').hasAttribute('aria-invalid')).toBe(false);
        expect(field('refusal_type').getAttribute('aria-describedby')).toBe(
            'refusal_type-help'
        );
    });

    it('does not pile the errors up when it is sent again', () => {
        send();
        send();

        expect(document.querySelectorAll('.text-danger')).toHaveLength(2);
    });

    it('reads the message in its editor', () => {
        const editor = {
            getContent: options =>
                options?.format === 'text' ? '\u00a0' : '<p>&nbsp;</p>',
            focus: jest.fn(),
            once: jest.fn(),
        };
        window.tinymce = { get: id => (id === 'fr-body' ? editor : null) };
        field('refusal_type').value = 'other';
        field('fr-name').value = 'Nom';

        send();

        expect(sent).not.toHaveBeenCalled();
        expect(editor.focus).toHaveBeenCalled();
    });

    it('is also checked when it is sent from the keyboard', () => {
        const event = new Event('submit', { bubbles: true, cancelable: true });

        document.querySelector('form').dispatchEvent(event);

        expect(event.defaultPrevented).toBe(true);
    });

    it('leaves the other forms alone', () => {
        document.querySelector('form').removeAttribute('data-required-fields');

        send();

        expect(sent).toHaveBeenCalledTimes(1);
    });
});

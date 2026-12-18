global.EpMailCombobox = require('../../../public/js/library/es.mail-combobox.js');
const mail = require('../../../public/js/library/es.mail.js');

const ADA = {
    uid: 1,
    fullname: 'Ada Lovelace',
    username: 'ada',
    mail: 'ada@example.org',
};
const ALAN = {
    uid: 2,
    fullname: 'Alan Turing',
    username: 'alan',
    mail: 'alan@example.org',
};

// Limits of the mail (data-max-* of the lists): none unless a test sets them
let limits = '';

/** Markup of Episciences\Mail\RecipientFieldDecorator */
function field(formId, target, extra = '') {
    return `
        <div class="form-group">
            <label for="${formId}-${target}">${target}</label>
            <div class="col">
                <ul id="${formId}-${target}-tags" class="recipient-tags list-unstyled"
                    data-recipient-target="${target}" data-hidden-input="${formId}-hidden_${target}"
                    ${limits}></ul>
                <input type="text" id="${formId}-${target}" class="recipient-input"
                       data-recipient-target="${target}" ${extra}>
            </div>
        </div>
        <input type="hidden" id="${formId}-hidden_${target}" name="hidden_${target}" value="[]">`;
}

function setUp(toExtra = '') {
    document.body.innerHTML = `
        <form id="f">
            ${field('f', 'to', toExtra)}
            ${field('f', 'cc')}
            ${field('f', 'bcc')}
            <input type="checkbox" id="copy">
        </form>`;
    return document.getElementById('f');
}

function hidden(target) {
    return JSON.parse(document.getElementById('f-hidden_' + target).value);
}

function tags(target) {
    return Array.from(
        document.querySelectorAll('#f-' + target + '-tags .recipient-tag')
    );
}

describe('es.mail recipients list', () => {
    afterEach(() => {
        delete window.sender;
    });

    test('a known user becomes a tag with a real remove button and is stored with its uid', () => {
        jest.useFakeTimers();
        setUp();

        const id = mail.addRecipient('cc', ADA, 'known');
        // The live region of the page, created on the fly, gets its message once known to screen readers
        expect(document.getElementById('ep-mail-live').textContent).toBe('');
        jest.advanceTimersByTime(100);
        jest.useRealTimers();

        const tag = document.getElementById(id);
        expect(tag.tagName).toBe('LI');
        expect(tag.dataset.uid).toBe('1');
        expect(tag.querySelector('.recipient-name').textContent).toBe(
            'Ada Lovelace'
        );
        const button = tag.querySelector('button.remove-recipient');
        expect(button.type).toBe('button');
        expect(button.textContent).toBe('Retirer Ada Lovelace');
        expect(
            button.querySelector('.glyphicon').getAttribute('aria-hidden')
        ).toBe('true');
        expect(hidden('cc')).toEqual([
            { key: id, value: 'Ada Lovelace <ada@example.org>', uid: '1' },
        ]);
        expect(
            document.getElementById('f-cc-tags').getAttribute('aria-label')
        ).toBe('Destinataires (Cc), 1');
        expect(document.getElementById('ep-mail-live').textContent).toBe(
            'Ada Lovelace ajouté aux destinataires (Cc).'
        );
    });

    test('the live region of the page exists, empty, before its first message', () => {
        setUp();

        mail.epInitRecipientFields(document);

        const region = document.getElementById('ep-mail-live');
        expect(region.getAttribute('role')).toBe('status');
        expect(region.textContent).toBe('');
        mail.epAnnounce(null, 'nowhere', 'Hello');
        expect(region.textContent).toBe('Hello');
    });

    test('a typed address is stored as typed, without uid (resolved by the server)', () => {
        setUp();

        const id = mail.addRecipient(
            'bcc',
            'Some One <some@example.org>',
            'manual'
        );

        expect(document.getElementById(id).classList).toContain(
            'recipient-tag-manual'
        );
        expect(hidden('bcc')).toEqual([
            { key: id, value: 'Some One <some@example.org>', uid: null },
        ]);
    });

    test('names are rendered as text', () => {
        setUp();

        mail.addRecipient(
            'cc',
            Object.assign({}, ADA, {
                fullname: '<img src=x onerror=alert(1)>',
            }),
            'known'
        );

        expect(document.querySelector('#f-cc-tags img')).toBeNull();
    });

    test('a recipient already chosen in another field is not added twice', () => {
        setUp();
        mail.addRecipient('cc', ADA, 'known');

        mail.addRecipient('bcc', 'ADA@example.org', 'manual');

        expect(tags('bcc')).toHaveLength(0);
        expect(document.getElementById('ep-mail-live').textContent).toBe(
            'ADA@example.org est déjà destinataire en Cc.'
        );
    });

    test('removing a tag moves the focus to the next tag, then the previous one, then the input', () => {
        setUp();
        mail.addRecipient('cc', ADA, 'known');
        mail.addRecipient('cc', ALAN, 'known');
        mail.addRecipient('cc', 'c@example.org', 'manual');
        const [first, second, third] = tags('cc');

        first.querySelector('button').click();
        expect(document.activeElement).toBe(second.querySelector('button'));

        third.querySelector('button').click();
        expect(document.activeElement).toBe(second.querySelector('button'));

        second.querySelector('button').click();
        expect(document.activeElement).toBe(document.getElementById('f-cc'));
        expect(hidden('cc')).toEqual([]);
        expect(
            document.getElementById('f-cc-tags').getAttribute('aria-label')
        ).toBe('Destinataires (Cc), 0');
    });

    test('Backspace and Delete on a focused tag remove it', () => {
        setUp();
        mail.addRecipient('cc', ADA, 'known');
        mail.addRecipient('cc', ALAN, 'known');
        const button = tags('cc')[1].querySelector('button');
        button.focus();

        button.dispatchEvent(
            new KeyboardEvent('keydown', { key: 'Backspace', bubbles: true })
        );

        expect(tags('cc')).toHaveLength(1);
        expect(document.getElementById('ep-mail-live').textContent).toBe(
            'Alan Turing retiré des destinataires (Cc).'
        );
        expect(document.activeElement).toBe(
            tags('cc')[0].querySelector('button')
        );
    });

    test('the "receive a copy" box follows the sender in Bcc', () => {
        setUp();
        window.sender = ADA;

        const id = mail.addRecipient('bcc', ADA, 'known');
        expect(document.getElementById('copy').checked).toBe(true);

        mail.removeRecipient(document.getElementById(id));
        expect(document.getElementById('copy').checked).toBe(false);
    });

    test('the recipients set by the server are shown when the page opens', () => {
        setUp();
        document.getElementById('f-hidden_bcc').value = JSON.stringify([
            { key: 'init-0', value: 'r1@example.org', uid: null },
            {
                key: 'init-1',
                value: 'Reviewer Two <r2@example.org>',
                uid: null,
            },
        ]);

        mail.initPaperModalRecipientTagsFromHidden();

        expect(tags('bcc').map(tag => tag.dataset.email)).toEqual([
            'r1@example.org',
            'r2@example.org',
        ]);
        expect(hidden('bcc').map(r => r.value)).toEqual([
            'r1@example.org',
            'Reviewer Two <r2@example.org>',
        ]);
    });

    test('a form shown again keeps its recipients known, with their role in the paper', () => {
        setUp();
        mail.addRecipient(
            'cc',
            {
                uid: 9,
                fullname: 'Rev Iewer',
                mail: 'rev@example.org',
                paperRole: 'reviewer',
            },
            'known'
        );
        const posted = document.getElementById('f-hidden_cc').value;
        // the server sends the posted JSON back after a validation error
        setUp();
        document.getElementById('f-hidden_to').value = JSON.stringify([
            {
                key: 'k',
                value: 'Au Thor <au@example.org>',
                uid: '8',
                paperRole: 'author',
            },
        ]);
        document.getElementById('f-hidden_cc').value = posted;

        mail.initPaperModalRecipientTagsFromHidden();

        expect(
            tags('to').map(tag => [tag.dataset.uid, tag.dataset.paperRole])
        ).toEqual([['8', 'author']]);
        expect(
            tags('cc').map(tag => [tag.dataset.uid, tag.dataset.paperRole])
        ).toEqual([['9', 'reviewer']]);
        expect(hidden('to')[0]).toMatchObject({
            value: 'Au Thor <au@example.org>',
            uid: '8',
            paperRole: 'author',
        });
        expect(document.querySelector('.ep-anonymity-warning')).not.toBeNull();
    });

    test('epRemoveRecipientByEmail removes the tag of an address', () => {
        const form = setUp();
        mail.addRecipient('cc', 'co@example.org', 'manual');

        mail.epRemoveRecipientByEmail(form, 'CO@example.org');

        expect(tags('cc')).toHaveLength(0);
    });

    test('without a form, a recipient is not added when several mail forms of the page have this field', () => {
        setUp();
        const other = document.createElement('form');
        other.innerHTML =
            '<ul class="recipient-tags" data-recipient-target="cc"></ul>';
        document.body.appendChild(other);

        expect(mail.addRecipient('cc', ADA, 'known')).toBe('');
        expect(
            mail.addRecipient('cc', ADA, 'known', {
                form: document.getElementById('f'),
            })
        ).not.toBe('');
        expect(tags('cc')).toHaveLength(1);
    });

    describe('limits of the mail', () => {
        beforeEach(() => {
            limits = 'data-max-recipients="2" data-max-total="3"';
        });

        afterEach(() => {
            limits = '';
        });

        test('a field takes no more recipients than allowed, and says so', () => {
            setUp();
            mail.addRecipient('cc', 'a@example.org', 'manual');
            mail.addRecipient('cc', 'b@example.org', 'manual');

            const id = mail.addRecipient('cc', 'c@example.org', 'manual');

            expect(id).toBe('');
            expect(tags('cc')).toHaveLength(2);
            const error = document.getElementById('f-cc-tags-limit');
            expect(error.getAttribute('role')).toBe('alert');
            expect(error.textContent).toBe(
                'Trop de destinataires (2 au maximum).'
            );

            expect(
                document.getElementById('f-cc').getAttribute('aria-describedby')
            ).toBe('f-cc-tags-limit');

            mail.removeRecipient(tags('cc')[0]);
            expect(document.getElementById('f-cc-tags-limit')).toBeNull();
            expect(
                document.getElementById('f-cc').hasAttribute('aria-describedby')
            ).toBe(false);
            expect(mail.addRecipient('cc', 'c@example.org', 'manual')).not.toBe(
                ''
            );
        });

        test('above the given number of recipients in all, the form warns once that the mail goes to many people', () => {
            limits = 'data-warning-above="2"';
            const form = setUp();
            mail.addRecipient('to', 'a@example.org', 'manual');
            mail.addRecipient('cc', 'b@example.org', 'manual');
            expect(form.querySelector('.ep-large-mailing-warning')).toBeNull();

            mail.addRecipient('bcc', 'c@example.org', 'manual');

            const warning = form.querySelector('.ep-large-mailing-warning');
            expect(warning.getAttribute('role')).toBe('alert');
            expect(warning.textContent).toBe(
                "Vous allez écrire à plus de 2 personnes en même temps. Vérifiez les destinataires avant d'envoyer le message."
            );
            // After the field Bcc, the last recipients field
            expect(warning.previousElementSibling).toBe(
                document.getElementById('f-bcc-tags').closest('.form-group')
            );

            mail.removeRecipient(tags('cc')[0]);
            expect(form.querySelector('.ep-large-mailing-warning')).toBeNull();
        });

        test('the fixed "To" of a form counts in the recipients in all, as on the server', () => {
            document.body.innerHTML = `
                <form id="f">
                    <input type="text" id="f-to" name="to" disabled value="Au Thor <au@example.org>">
                    ${field('f', 'cc')}
                    ${field('f', 'bcc')}
                </form>`;
            mail.addRecipient('cc', 'b@example.org', 'manual');
            mail.addRecipient('cc', 'c@example.org', 'manual');

            mail.addRecipient('bcc', 'd@example.org', 'manual');

            expect(tags('bcc')).toHaveLength(0);
            expect(
                document.getElementById('f-bcc-tags-limit').textContent
            ).toContain('(3 au maximum)');
        });

        test('recipients given back by the server above the limits are all shown, with the reason', () => {
            setUp();
            document.getElementById('f-hidden_cc').value = JSON.stringify(
                ['a', 'b', 'c'].map((name, i) => ({
                    key: 'k' + i,
                    value: name + '@example.org',
                    uid: null,
                }))
            );

            mail.initPaperModalRecipientTagsFromHidden();

            expect(tags('cc').map(tag => tag.dataset.email)).toEqual([
                'a@example.org',
                'b@example.org',
                'c@example.org',
            ]);
            expect(hidden('cc')).toHaveLength(3);
            expect(document.getElementById('f-cc-tags-limit').textContent).toBe(
                'Trop de destinataires (2 au maximum).'
            );

            mail.removeRecipient(tags('cc')[0]);
            expect(document.getElementById('f-cc-tags-limit')).toBeNull();
        });

        test('the form takes no more recipients than allowed in all', () => {
            setUp();
            mail.addRecipient('to', 'a@example.org', 'manual');
            mail.addRecipient('cc', 'b@example.org', 'manual');
            mail.addRecipient('cc', 'c@example.org', 'manual');

            mail.addRecipient('bcc', 'd@example.org', 'manual');

            expect(tags('bcc')).toHaveLength(0);
            expect(
                document.getElementById('f-bcc-tags-limit').textContent
            ).toContain('(3 au maximum)');
        });
    });

    describe('mail sent from the modal', () => {
        let request;

        beforeEach(() => {
            request = {};
            global.tinyMCE = { triggerSave: jest.fn() };
            global.getLoader = () => '<div class="loader">…</div>';
            global.ajaxRequest = jest.fn(() => ({
                done(callback) {
                    request.done = callback;
                    return this;
                },
                fail(callback) {
                    request.fail = callback;
                    return this;
                },
            }));
        });

        afterEach(() => {
            delete global.tinyMCE;
            delete global.getLoader;
            delete window.setModalSubmitHandler;
            delete global.ajaxRequest;
        });

        /** "Valider" of the shared modal */
        const modalButton = () => document.getElementById('submit-modal');

        function sendForm() {
            const form = setUp();
            if (!modalButton()) {
                document.body.insertAdjacentHTML(
                    'beforeend',
                    '<button id="submit-modal" type="button"></button>'
                );
            }
            form.id = 'send_form';
            form.insertAdjacentHTML(
                'beforeend',
                '<input name="subject" value="Hello"><textarea name="content">Body</textarea>'
            );
            mail.addRecipient('cc', ADA, 'known');
            return form;
        }

        test('the fields are posted, the form being hidden while sending', () => {
            const form = sendForm();

            mail.epSendModalMail(form);

            const posted = new URLSearchParams(
                global.ajaxRequest.mock.calls[0][1]
            );
            expect(global.ajaxRequest.mock.calls[0][0]).toBe(
                '/administratemail/send'
            );
            expect(posted.get('subject')).toBe('Hello');
            expect(JSON.parse(posted.get('hidden_cc'))[0].uid).toBe('1');
            expect(form.hidden).toBe(true);
            expect(document.querySelector('.loader')).not.toBeNull();
            expect(modalButton().disabled).toBe(true);
        });

        test('a refused mail shows the form again, as typed, with the reasons as text', () => {
            const form = sendForm();
            mail.epSendModalMail(form);

            request.fail({
                responseText:
                    "<p><strong>Votre message n'a pas pu être envoyé :</strong></p>" +
                    '<div>Trop de destinataires (100 au maximum).</div>' +
                    '<div><img src=x onerror="window.hacked=1"></div>',
            });

            expect(form.hidden).toBe(false);
            expect(document.querySelector('.loader')).toBeNull();
            expect(tags('cc')).toHaveLength(1);
            expect(form.querySelector('[name="subject"]').value).toBe('Hello');
            const alert = form.querySelector('.ep-send-error');
            expect(alert.getAttribute('role')).toBe('alert');
            expect(document.activeElement).toBe(alert);
            expect(alert.querySelector('strong').textContent).toBe(
                "Votre message n'a pas pu être envoyé :"
            );
            expect(
                Array.from(alert.querySelectorAll('li')).map(
                    li => li.textContent
                )
            ).toEqual(['Trop de destinataires (100 au maximum).']);
            expect(alert.querySelector('img')).toBeNull();
            expect(modalButton().disabled).toBe(false);
        });

        test('a page not built by the application is never shown whole', () => {
            const form = sendForm();
            mail.epSendModalMail(form);

            request.fail({
                responseText:
                    '<html><head><style>body{color:red}</style></head><body>' +
                    '<script>var tracking = 1;</script>' +
                    '<div>' +
                    'Bad gateway. '.repeat(30) +
                    '</div></body></html>',
            });

            const alert = form.querySelector('.ep-send-error');
            expect(alert.querySelector('strong').textContent).toBe(
                "Votre message n'a pas pu être envoyé :"
            );
            expect(alert.querySelector('li')).toBeNull();
            expect(alert.textContent).not.toContain('tracking');
        });

        test('a short error without a message of the application is shown as is', () => {
            const form = sendForm();
            mail.epSendModalMail(form);

            request.fail({ responseText: 'Service unavailable' });

            expect(
                form.querySelector('.ep-send-error strong').textContent
            ).toBe('Service unavailable');
        });

        test('a second click while the mail is being sent sends nothing more', () => {
            const form = sendForm();

            mail.epSendModalMail(form);
            mail.epSendModalMail(form);

            expect(global.ajaxRequest).toHaveBeenCalledTimes(1);
        });

        test('a mail sent after its form left the modal only tells the result', () => {
            global.message = jest.fn();
            const form = sendForm();
            const listener = jest.fn();
            form.addEventListener('ep:mail-sent', listener);
            mail.epSendModalMail(form);
            // The modal now shows another content
            document.body.innerHTML = '<form id="other"></form>';

            request.done('<strong>Votre e-mail a bien été envoyé.</strong>');

            expect(listener).not.toHaveBeenCalled();
            expect(global.message).toHaveBeenCalledWith(
                'Votre e-mail a bien été envoyé.',
                'alert-success'
            );
            delete global.message;
        });

        test('the answer of a former mail does not give back the button while the next one is being sent', () => {
            global.message = jest.fn();
            const first = sendForm();
            mail.epSendModalMail(first);
            const firstRequest = request;
            request = {};
            const second = sendForm();
            mail.epSendModalMail(second);

            firstRequest.fail({ responseText: 'Service unavailable' });
            firstRequest.done(
                '<strong>Votre e-mail a bien été envoyé.</strong>'
            );

            expect(modalButton().disabled).toBe(true);
            expect(second.hidden).toBe(true);

            request.done('<strong>Votre e-mail a bien été envoyé.</strong>');
            expect(modalButton().disabled).toBe(false);
            delete global.message;
        });

        test('a sent mail is announced by the form, with the message of the server', () => {
            const form = sendForm();
            const listener = jest.fn();
            form.addEventListener('ep:mail-sent', listener);
            mail.epSendModalMail(form);

            request.done('<strong>Votre e-mail a bien été envoyé.</strong>');

            expect(listener).toHaveBeenCalledTimes(1);
            expect(listener.mock.calls[0][0].detail.message).toBe(
                'Votre e-mail a bien été envoyé.'
            );
            expect(modalButton().disabled).toBe(false);
            expect(document.querySelector('.loader')).toBeNull();
        });

        test('the button of the modal sends the mail form shown in it', () => {
            const form = sendForm();
            modalButton().disabled = true;
            window.setModalSubmitHandler = jest.fn();

            mail.updateModalButton('send_mail');

            expect(modalButton().disabled).toBe(false);
            const handler = window.setModalSubmitHandler.mock.calls[0][0];
            handler();
            expect(global.ajaxRequest).toHaveBeenCalledTimes(1);
            expect(form.hidden).toBe(true);
        });

        test('another step gives the button of the modal no handler', () => {
            window.setModalSubmitHandler = jest.fn();

            mail.updateModalButton('other');

            expect(window.setModalSubmitHandler).toHaveBeenCalledWith(null);
        });
    });

    describe('co-authors of the contributor link', () => {
        let dialog;

        beforeEach(() => {
            document.body.innerHTML =
                '<a id="modal-contributor" class="modal-opener" href="/administratemail/send/recipient/3/paper/12">Contact</a>' +
                '<dialog id="modal-box"><div class="modal-body"></div></dialog>';
            dialog = document.getElementById('modal-box');
            window.getModal = () => dialog;
        });

        afterEach(() => {
            delete window.getModal;
        });

        function loadMailForm() {
            dialog.querySelector('.modal-body').innerHTML = `
                <form id="f">
                    ${field('f', 'to')}
                    ${field('f', 'cc')}
                    ${field('f', 'bcc')}
                    <input type="hidden" id="coAuthorsInfo" value='${JSON.stringify(ADA)}'>
                    <input type="hidden" id="coAuthorsInfo" value='${JSON.stringify(ALAN)}'>
                </form>`;
            dialog.dispatchEvent(new CustomEvent('modal:loaded'));
        }

        test('the co-authors of the paper are added in Cc once the mail form is loaded', () => {
            document.getElementById('modal-contributor').click();
            loadMailForm();

            expect(tags('cc').map(tag => tag.dataset.uid)).toEqual(['1', '2']);
        });

        test('only for the content opened by the link', () => {
            document.getElementById('modal-contributor').click();
            loadMailForm();
            tags('cc').forEach(tag => tag.remove());

            loadMailForm();

            expect(tags('cc')).toHaveLength(0);
        });

        test('nothing is added when the modal is closed before the form is loaded', () => {
            document.getElementById('modal-contributor').click();
            dialog.dispatchEvent(new Event('close'));

            loadMailForm();

            expect(tags('cc')).toHaveLength(0);
        });
    });

    describe('peer review anonymity', () => {
        const REVIEWER = {
            uid: 9,
            fullname: 'Rev Iewer',
            mail: 'rev@example.org',
            paperRole: 'reviewer',
        };
        const AUTHOR = {
            uid: 8,
            fullname: 'Au Thor',
            mail: 'au@example.org',
            paperRole: 'author',
        };

        test('an author and a reviewer of the paper in To/Cc raise a warning', () => {
            const form = setUp();

            mail.addRecipient('to', AUTHOR, 'known');
            expect(form.querySelector('.ep-anonymity-warning')).toBeNull();

            mail.addRecipient('cc', REVIEWER, 'known');
            const warning = form.querySelector('.ep-anonymity-warning');
            expect(warning.getAttribute('role')).toBe('alert');
        });

        test('the fixed "To" of the paper modals counts as the author', () => {
            const form = setUp('data-paper-role="author" disabled');

            mail.addRecipient('cc', REVIEWER, 'known');

            expect(form.querySelector('.ep-anonymity-warning')).not.toBeNull();
        });

        test('a reviewer in Bcc does not raise the warning', () => {
            const form = setUp();
            mail.addRecipient('to', AUTHOR, 'known');

            mail.addRecipient('bcc', REVIEWER, 'known');

            expect(form.querySelector('.ep-anonymity-warning')).toBeNull();
        });

        test('an author in Bcc would see a reviewer in To/Cc: the warning is raised', () => {
            const form = setUp();
            mail.addRecipient('bcc', AUTHOR, 'known');
            expect(form.querySelector('.ep-anonymity-warning')).toBeNull();

            mail.addRecipient('cc', REVIEWER, 'known');
            expect(form.querySelector('.ep-anonymity-warning')).not.toBeNull();

            // Both in Bcc: nobody sees the other
            form.querySelector('.ep-anonymity-warning button').click();
            expect(tags('bcc').map(tag => tag.dataset.uid)).toEqual(['8', '9']);
            expect(form.querySelector('.ep-anonymity-warning')).toBeNull();
        });

        test('the mail is not sent while the warning is shown: the warning gets the focus', () => {
            const form = setUp();
            const submit = document.createElement('button');
            submit.type = 'submit';
            form.appendChild(submit);
            const onSubmit = jest.fn(event => event.preventDefault());
            form.addEventListener('submit', onSubmit);
            mail.addRecipient('to', AUTHOR, 'known');
            mail.addRecipient('cc', REVIEWER, 'known');

            submit.click();

            expect(onSubmit).not.toHaveBeenCalled();
            expect(document.activeElement).toBe(
                form.querySelector('.ep-anonymity-warning')
            );

            form.querySelector('.ep-anonymity-warning button').click();
            submit.click();
            expect(onSubmit).toHaveBeenCalledTimes(1);
        });

        test('the button of the shared modal (dialog) is stopped too', () => {
            document.body.innerHTML =
                '<dialog id="modal-box"><div class="modal-content"><div class="modal-body"><form id="m">' +
                '<div class="ep-anonymity-warning" tabindex="-1"></div></form></div>' +
                '<div class="modal-footer"><button id="submit-modal" type="button"></button></div></div></dialog>';
            const button = document.getElementById('submit-modal');
            const onClick = jest.fn();
            button.addEventListener('click', onClick);

            button.click();

            expect(onClick).not.toHaveBeenCalled();
            expect(document.activeElement).toBe(
                document.querySelector('.ep-anonymity-warning')
            );
        });

        test.each([
            ['a modal', '<button id="submit-modal" type="button"></button>'],
            [
                'a paper status modal',
                '<button id="submit-modal-refuse" class="submit-modal" type="button"></button>',
            ],
        ])('the button of %s is stopped too', (_, buttonHtml) => {
            document.body.innerHTML =
                '<div class="modal"><div class="modal-body"></div>' +
                buttonHtml +
                '</div>';
            const modalBody = document.querySelector('.modal-body');
            const form = document.createElement('form');
            form.id = 'm';
            form.innerHTML =
                '<div class="ep-anonymity-warning" tabindex="-1"></div>';
            modalBody.appendChild(form);
            const button = document.querySelector('.modal button');
            const onClick = jest.fn();
            button.addEventListener('click', onClick);

            button.click();

            expect(onClick).not.toHaveBeenCalled();
            expect(document.activeElement).toBe(
                form.querySelector('.ep-anonymity-warning')
            );
        });

        test('when the fixed "To" is a reviewer, the warning button removes the authors', () => {
            document.body.innerHTML = `
                <form id="f">
                    <input type="text" id="f-to" name="to" disabled value="Rev Iewer <rev@example.org>">
                    <input type="hidden" name="hidden_to">
                    ${field('f', 'cc')}
                    ${field('f', 'bcc')}
                </form>`;
            const form = document.getElementById('f');
            form.querySelector('input[name="hidden_to"]').value =
                JSON.stringify([
                    {
                        key: 'k',
                        value: 'Rev Iewer <rev@example.org>',
                        uid: '9',
                        paperRole: 'reviewer',
                    },
                ]);

            mail.addRecipient('cc', AUTHOR, 'known');
            mail.addRecipient('cc', ADA, 'known');
            const warning = form.querySelector('.ep-anonymity-warning');
            const button = warning.querySelector('button');
            expect(button.textContent).toBe(
                'Retirer les auteurs des destinataires'
            );

            button.click();

            expect(tags('cc').map(tag => tag.dataset.uid)).toEqual(['1']);
            expect(tags('bcc')).toHaveLength(0);
            expect(form.querySelector('.ep-anonymity-warning')).toBeNull();
            expect(document.activeElement).toBe(
                document.getElementById('f-cc')
            );
        });

        test('when the fixed "To" is a reviewer, an author in Bcc is removed too', () => {
            document.body.innerHTML = `
                <form id="f">
                    <input type="text" id="f-to" name="to" disabled data-paper-role="reviewer" value="Rev Iewer <rev@example.org>">
                    ${field('f', 'cc')}
                    ${field('f', 'bcc')}
                </form>`;
            const form = document.getElementById('f');

            mail.addRecipient('bcc', AUTHOR, 'known');
            mail.addRecipient('bcc', ADA, 'known');
            const button = form.querySelector('.ep-anonymity-warning button');
            expect(button.textContent).toBe(
                'Retirer les auteurs des destinataires'
            );

            button.click();

            expect(tags('bcc').map(tag => tag.dataset.uid)).toEqual(['1']);
            expect(form.querySelector('.ep-anonymity-warning')).toBeNull();
        });

        test('the warning button moves the reviewers to Bcc', () => {
            const form = setUp();
            mail.addRecipient('to', AUTHOR, 'known');
            mail.addRecipient('cc', REVIEWER, 'known');

            form.querySelector('.ep-anonymity-warning button').click();

            expect(tags('cc')).toHaveLength(0);
            expect(tags('bcc').map(tag => tag.dataset.uid)).toEqual(['9']);
            expect(tags('bcc')[0].dataset.paperRole).toBe('reviewer');
            expect(form.querySelector('.ep-anonymity-warning')).toBeNull();
            expect(document.activeElement).toBe(
                document.getElementById('f-bcc')
            );
        });
    });

    describe('search inputs', () => {
        test('Backspace in an empty input focuses the last tag without removing it', () => {
            setUp();
            mail.epInitRecipientFields(document);
            mail.addRecipient('cc', ADA, 'known');
            const input = document.getElementById('f-cc');
            input.focus();

            input.dispatchEvent(
                new KeyboardEvent('keydown', {
                    key: 'Backspace',
                    bubbles: true,
                    cancelable: true,
                })
            );

            expect(tags('cc')).toHaveLength(1);
            expect(document.activeElement).toBe(
                tags('cc')[0].querySelector('button')
            );
        });

        test('the browsable list of a field shows the users already chosen in another field', async () => {
            const form = setUp();
            form.insertAdjacentHTML(
                'beforeend',
                '<input type="hidden" name="docid" value="12">'
            );
            global.fetch = jest.fn(() =>
                Promise.resolve({
                    ok: true,
                    json: () =>
                        Promise.resolve({
                            results: [
                                Object.assign({ group: 'paper' }, ADA),
                                Object.assign({ group: 'paper' }, ALAN),
                            ],
                        }),
                })
            );
            mail.epInitRecipientFields(document);
            mail.addRecipient('cc', ADA, 'known');

            document.getElementById('f-bcc').click();
            for (let i = 0; i < 5; i++) {
                await Promise.resolve();
            }

            const options = Array.from(
                document.querySelectorAll('#f-bcc-listbox [role="option"]')
            ).slice(0, 2);
            expect(options.map(o => o.getAttribute('aria-disabled'))).toEqual([
                'true',
                null,
            ]);
            delete global.fetch;
        });

        test('a typed address goes to the field of the input', () => {
            setUp();
            mail.epInitRecipientFields(document);
            const input = document.getElementById('f-bcc');

            input.value = 'x@example.org';
            input.dispatchEvent(
                new KeyboardEvent('keydown', {
                    key: 'Enter',
                    bubbles: true,
                    cancelable: true,
                })
            );

            expect(tags('bcc').map(tag => tag.dataset.email)).toEqual([
                'x@example.org',
            ]);
        });
    });
});

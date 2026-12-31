'use strict';

const { chooseMainFile } = require('../../../public/js/paper/edit_master_file');

function buildPanel() {
    document.head.innerHTML = '<meta name="csrf-token" content="token">';
    document.body.innerHTML = `
        <a class="btn main-file-download hidden">Télécharger</a>
        <div id="paper-files" data-docid="42" data-success-message="« %s » est maintenant le manuscrit.">
            <table><tbody>
                <tr class="paper-file"><td><span class="main-file-label" tabindex="-1">Manuscrit</span>
                    <button class="main-file-choice hidden" data-file="a.pdf" data-name="a.pdf" data-url="/tmp_files/1/a.pdf">Définir</button></td></tr>
                <tr class="paper-file"><td><span class="main-file-label hidden" tabindex="-1">Manuscrit</span>
                    <button class="main-file-choice" data-file="$&amp;.pdf" data-name="$&amp;.pdf" data-url="/tmp_files/1/b.pdf"><span>Définir</span></button></td></tr>
                <tr class="paper-file"><td>readme.zip</td></tr>
            </tbody></table>
            <p class="main-file-missing">Aucun</p>
            <p class="main-file-status" role="status"></p>
            <p class="main-file-error" role="alert"></p>
        </div>`;
    return document.getElementById('paper-files');
}

function answer(body, ok = true) {
    return { ok, json: () => Promise.resolve(body) };
}

describe('chooseMainFile', () => {
    let panel;
    let buttons;
    let labels;

    beforeEach(() => {
        global.JS_PREFIX_URL = '/dev/';
        global.translate = jest.fn(text => text);
        global.fetch = jest.fn(() => Promise.resolve(answer({ success: true })));
        panel = buildPanel();
        buttons = panel.querySelectorAll('.main-file-choice');
        labels = panel.querySelectorAll('.main-file-label');
    });

    afterEach(() => {
        delete global.fetch;
        delete global.translate;
        delete global.JS_PREFIX_URL;
    });

    const isHidden = element => element.classList.contains('hidden');
    const error = () => panel.querySelector('.main-file-error').textContent;
    const status = () => panel.querySelector('.main-file-status').textContent;

    test('posts the file with the request token', async () => {
        await chooseMainFile(panel, buttons[1]);

        const [url, options] = global.fetch.mock.calls[0];
        expect(url).toBe('/dev/paper/savemasterfile');
        expect(options.method).toBe('POST');
        expect(options.headers['X-CSRF-Token']).toBe('token');
        expect(options.headers['X-Requested-With']).toBe('XMLHttpRequest');
        expect(options.body.get('docid')).toBe('42');
        expect(options.body.get('master-file')).toBe('$&.pdf');
    });

    test('moves the label, the buttons and the focus, then confirms', async () => {
        await chooseMainFile(panel, buttons[1]);

        expect([...labels].map(isHidden)).toEqual([true, false]);
        expect([...buttons].map(isHidden)).toEqual([false, true]);
        expect(document.activeElement).toBe(labels[1]);
        expect(panel.querySelector('.main-file-missing')).toBeNull();
        expect(status()).toBe('« $&.pdf » est maintenant le manuscrit.');
        expect(error()).toBe('');
        expect(panel.hasAttribute('aria-busy')).toBe(false);
    });

    test('shows the download button of the header, leading to the chosen file', async () => {
        const link = document.querySelector('.main-file-download');

        await chooseMainFile(panel, buttons[1]);

        expect(isHidden(link)).toBe(false);
        expect(link.getAttribute('href')).toBe('/tmp_files/1/b.pdf');
    });

    test('does without a download button in the header', async () => {
        document.querySelector('.main-file-download').remove();

        await chooseMainFile(panel, buttons[1]);

        expect(error()).toBe('');
        expect(isHidden(labels[1])).toBe(false);
    });

    test.each([
        ['the message of the server', () => Promise.resolve(answer({ success: false, message: 'Page expirée' }, false)), 'Page expirée'],
        ['a generic message without one', () => Promise.resolve(answer({ success: false }, false)), 'Une erreur est survenue.'],
        ['a generic message for an answer that is not JSON', () => Promise.resolve({ ok: true, json: () => Promise.reject(new SyntaxError()) }), 'Une erreur est survenue.'],
        ['a generic message when the network fails', () => Promise.reject(new TypeError('Failed to fetch')), 'Une erreur est survenue.'],
    ])('shows %s and changes nothing', async (_, respond, message) => {
        global.fetch.mockImplementation(respond);

        await chooseMainFile(panel, buttons[1]);

        expect(error()).toBe(message);
        expect(status()).toBe('');
        expect([...labels].map(isHidden)).toEqual([false, true]);
        expect(isHidden(document.querySelector('.main-file-download'))).toBe(true);
        expect(panel.hasAttribute('aria-busy')).toBe(false);
    });

    test('ignores a second click while the first one is being saved', async () => {
        const first = chooseMainFile(panel, buttons[1]);
        await chooseMainFile(panel, buttons[1]);
        await first;

        expect(global.fetch).toHaveBeenCalledTimes(1);
    });

    test('is started by a click anywhere in the button, once the page is loaded', async () => {
        document.dispatchEvent(new Event('DOMContentLoaded'));

        panel.querySelector('td').click();
        expect(global.fetch).not.toHaveBeenCalled();

        buttons[1].querySelector('span').click();
        expect(global.fetch).toHaveBeenCalledTimes(1);
        await new Promise(resolve => setTimeout(resolve, 0));
        expect(isHidden(labels[1])).toBe(false);
    });
});

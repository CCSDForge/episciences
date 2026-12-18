const fs = require('fs');
const path = require('path');

/**
 * jsdom does not fetch external scripts: each test fires the load or error
 * event of the injected <script> element itself.
 */
function injectedScripts() {
    return Array.from(document.head.querySelectorAll('script[src]'));
}

function fire(script, type) {
    script.dispatchEvent(new Event(type));
}

describe('loadScript', () => {
    let loadScript;
    let loadScripts;

    beforeEach(() => {
        jest.resetModules();
        document.head.innerHTML = '';
        ({
            loadScript,
            loadScripts,
        } = require('../../../public/js/common/script-loader'));
    });

    test('adds an ordered <script src> element and resolves on load', async () => {
        const promise = loadScript('/js/paper/answerrequest.js?_=v1');

        const [script] = injectedScripts();
        expect(script.src).toBe(
            'http://localhost/js/paper/answerrequest.js?_=v1'
        );
        expect(script.async).toBe(false);

        fire(script, 'load');
        await expect(promise).resolves.toBe(script);
    });

    test('loads a URL once', async () => {
        const first = loadScript('/js/a.js');
        fire(injectedScripts()[0], 'load');
        await first;

        const second = loadScript('http://localhost/js/a.js');

        expect(injectedScripts()).toHaveLength(1);
        await expect(second).resolves.toBe(injectedScripts()[0]);
    });

    test('runs the script again with the reload option', async () => {
        const first = loadScript('/js/a.js');
        fire(injectedScripts()[0], 'load');
        await first;

        loadScript('/js/a.js', { reload: true });

        expect(injectedScripts()).toHaveLength(2);
    });

    test('refuses a script of another origin', async () => {
        await expect(loadScript('https://evil.example/x.js')).rejects.toThrow(
            'another origin'
        );
        await expect(loadScript('//evil.example/x.js')).rejects.toThrow(
            'another origin'
        );
        expect(injectedScripts()).toHaveLength(0);
    });

    test('rejects on error, removes the element and allows a new try', async () => {
        const first = loadScript('/js/missing.js');
        fire(injectedScripts()[0], 'error');

        await expect(first).rejects.toThrow('Failed to load script');
        expect(injectedScripts()).toHaveLength(0);

        loadScript('/js/missing.js');
        expect(injectedScripts()).toHaveLength(1);
    });

    test('loadScripts loads a script after the previous one', async () => {
        const promise = loadScripts(['/js/first.js', '/js/second.js']);

        expect(injectedScripts()).toHaveLength(1);
        fire(injectedScripts()[0], 'load');
        await Promise.resolve();
        await Promise.resolve();

        expect(injectedScripts()).toHaveLength(2);
        fire(injectedScripts()[1], 'load');

        await expect(promise).resolves.toHaveLength(2);
    });
});

describe('scripts run again when their modal is opened again', () => {
    // loadScript() with reload adds a classic <script> element each time:
    // a top-level const or let declared twice throws a SyntaxError
    let errors;
    const onError = event => errors.push(event.error || event.message);
    const runClassicScript = file => {
        const element = document.createElement('script');
        element.textContent = fs.readFileSync(
            path.join(__dirname, '../../../public/js', file),
            'utf8'
        );
        document.head.appendChild(element);
    };

    beforeEach(() => {
        errors = [];
        window.addEventListener('error', onError);
        window.$ = window.jQuery = require('jquery');
        window.__initMCE = jest.fn();
        window.tinyMCE = { activeEditor: { on: jest.fn() } };
        window.enableModalSubmitButton = jest.fn();
        window.disableModalSubmitButton = jest.fn();
        window.setModalSubmitHandler = jest.fn();
        window.tinymce = { get: jest.fn() };
        // globals copied by app-modal.js from the data of the modal content (data-js-init-data)
        Object.assign(window, {
            available_languages: { en: 'English' },
            reviewer: { locale: 'en', full_name: 'Ada Lovelace' },
            review: { code: 'test', name: 'Test' },
            paper: { id: 1, title: 'Title' },
            editor: { full_name: 'Ada Lovelace' },
            isUninvited: true,
            template: null,
            editors: {},
        });
    });

    afterEach(() => {
        window.removeEventListener('error', onError);
    });

    // the scripts of JS_INITIALIZERS (public/js/components/app-modal.js) loaded with reload: true
    test.each([
        'paper/answerrequest.js',
        'paper/abandon_continue_publication_process.js',
        'common/visualDeleteFile.js',
        'submit/checklist.js',
        'submit/functions.js',
        'administratepaper/updatedeadline-modal.js',
        'administratepaper/accept-invitation-modal.js',
        'administratepaper/reviewer-removal-modal.js',
        'administratepaper/reassign-editor.js',
    ])('%s', file => {
        runClassicScript(file);
        runClassicScript(file);

        expect(errors).toEqual([]);
    });

    test('the check detects a redeclared top-level const', () => {
        // jsdom also reports the SyntaxError on the console
        const consoleError = jest
            .spyOn(console, 'error')
            .mockImplementation(() => {});
        const element = document.createElement('script');
        element.textContent = 'const redeclaredInTest = 1;';
        document.head.appendChild(element.cloneNode(true));
        document.head.appendChild(element);

        expect(errors).toHaveLength(1);
        consoleError.mockRestore();
    });
});

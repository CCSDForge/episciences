/**
 * Metadata form of a volume (public/js/volume/form.js) in the shared modal: the openers name
 * the callbacks registered with registerModalCallback() (public/js/components/app-modal.js).
 */

const callbacks = new Map();

function buildPage(titleValue) {
    document.body.innerHTML = `
        <div id="metadatas"></div>
        <button type="button" id="addmetadata" data-width="50%"
                data-init="volume-metadata-init" data-callback="volume-metadata-submit">Add</button>
        <dialog id="modal-box">
            <div class="modal-body">
                <form>
                    <input id="mTitle">
                    <span><ul><li><a val="en">English</a></li></ul></span>
                    <input name="mTitle[en]" value="${titleValue}">
                    <textarea id="mContent"></textarea>
                    <input id="mTmpData" type="hidden">
                </form>
            </div>
        </dialog>`;
}

beforeAll(async () => {
    window.$ = window.jQuery = require('jquery');
    global.registerModalCallback = jest.fn((name, callback) =>
        callbacks.set(name, callback)
    );
    global.openModal = jest.fn();
    global.closeModal = jest.fn();
    global.initReorderableList = jest.fn(() => ({ refresh: jest.fn() }));
    global.getFirstOf = values => Object.values(values)[0];
    global.lang = 'en';

    buildPage('');
    require('../../../public/js/volume/form');
    // jQuery runs the ready handlers asynchronously once the document is loaded
    await new Promise(resolve => setTimeout(resolve, 0));
});

describe('volume metadata modal', () => {
    test('registers the callbacks named by the openers', () => {
        expect(Array.from(callbacks.keys())).toEqual([
            'volume-metadata-init',
            'volume-metadata-submit',
        ]);
    });

    test('opens the frame of the page with the parameters of the opener', () => {
        buildPage('');

        document.getElementById('addmetadata').click();

        expect(global.openModal).toHaveBeenCalledWith(
            undefined,
            expect.any(String),
            expect.objectContaining({
                init: 'volume-metadata-init',
                callback: 'volume-metadata-submit',
            }),
            expect.anything()
        );
    });

    test('adds the metadata and closes the modal', () => {
        buildPage('Edito');
        const opener = document.getElementById('addmetadata');

        callbacks.get('volume-metadata-init')(opener);
        // the form is reset when the modal is opened
        document.querySelector('input[name="mTitle[en]"]').value = 'Edito';
        callbacks.get('volume-metadata-submit')(opener);

        expect(global.closeModal).toHaveBeenCalled();
        const item = document.querySelector('#metadatas .metadata');
        expect(item.textContent).toContain('Edito');
        const edit = item.querySelector('.metadata-edit');
        expect(edit.dataset.init).toBe('volume-metadata-init');
        expect(edit.dataset.callback).toBe('volume-metadata-submit');
        expect(edit.hasAttribute('data-onclose')).toBe(false);
    });

    test('keeps the modal open while the title is missing', () => {
        buildPage('');

        callbacks.get('volume-metadata-submit')(
            document.getElementById('addmetadata')
        );

        expect(global.closeModal).not.toHaveBeenCalled();
        expect(
            document.querySelector('#modal-box .modal-body .errors')
        ).not.toBeNull();
        expect(document.querySelector('#metadatas .metadata')).toBeNull();
    });
});

/**
 * @jest-environment jsdom
 */

let request;
const ajaxMock = jest.fn(() => request);
const messageElement = {
    addClass: jest.fn(() => messageElement),
    html: jest.fn(() => messageElement),
    text: jest.fn(() => messageElement),
};

global.$ = Object.assign(
    jest.fn(() => messageElement),
    {
        ajax: ajaxMock,
    }
);

const {
    doAction,
    initPublicationProcessModal,
} = require('../../../public/js/paper/abandon_continue_publication_process');

/**
 * Deferred-like answer of $.ajax(): the test resolves or rejects it
 */
function pendingRequest() {
    const callbacks = {};
    return {
        done: jest.fn(fn => (callbacks.done = fn)),
        fail: jest.fn(fn => (callbacks.fail = fn)),
        callbacks,
    };
}

describe('abandon_continue_publication_process doAction', () => {
    beforeEach(() => {
        request = pendingRequest();
        document.head.innerHTML = '';
    });

    test('sends X-CSRF-Token header from meta tag on POST request', () => {
        document.head.innerHTML =
            '<meta name="csrf-token" content="test-token">';

        doAction('/paper/abandonpublicationprocess', 42);

        expect(ajaxMock).toHaveBeenCalledTimes(1);
        expect(ajaxMock).toHaveBeenCalledWith({
            url: '/paper/abandonpublicationprocess',
            type: 'POST',
            dataType: 'json',
            headers: { 'X-CSRF-Token': 'test-token' },
            data: { docid: 42, doaction: 1 },
        });
    });

    test('sends empty headers object when meta tag is absent', () => {
        doAction('/paper/continuepublicationprocess', 42);

        expect(ajaxMock).toHaveBeenCalledTimes(1);
        expect(ajaxMock).toHaveBeenCalledWith({
            url: '/paper/continuepublicationprocess',
            type: 'POST',
            dataType: 'json',
            headers: {},
            data: { docid: 42, doaction: 1 },
        });
    });
});

describe('initPublicationProcessModal', () => {
    let submitHandler;

    beforeEach(() => {
        request = pendingRequest();
        submitHandler = null;
        global.setModalSubmitHandler = jest.fn(fn => (submitHandler = fn));
        global.closeModal = jest.fn();
        window.controller = 'administratepaper';
        window.action = 'view';
    });

    test('posts to the action of the view when "Valider" is clicked', () => {
        initPublicationProcessModal({
            controller: 'paper',
            action: 'continuepublicationprocess',
            docId: 7,
        });

        expect(ajaxMock).not.toHaveBeenCalled();
        submitHandler();

        expect(ajaxMock).toHaveBeenCalledWith(
            expect.objectContaining({
                url: '/paper/continuepublicationprocess',
                data: { docid: 7, doaction: 1 },
            })
        );
    });

    test('does not change the globals of the page', () => {
        initPublicationProcessModal({
            controller: 'paper',
            action: 'abandonpublicationprocess',
            docId: 7,
        });

        expect(window.controller).toBe('administratepaper');
        expect(window.action).toBe('view');
    });

    test('keeps the modal open and shows the refusal as text', () => {
        initPublicationProcessModal({
            controller: 'paper',
            action: 'abandonpublicationprocess',
            docId: 7,
        });
        submitHandler();
        request.callbacks.fail({ responseJSON: { error: '<b>Expired</b>' } });

        expect(global.closeModal).not.toHaveBeenCalled();
        expect(messageElement.text).toHaveBeenCalledWith('<b>Expired</b>');
        expect(messageElement.html).not.toHaveBeenCalled();
    });

    test('closes the modal once the action is done', () => {
        // jsdom does not navigate: the reload of the page is not checked
        initPublicationProcessModal({
            controller: 'paper',
            action: 'abandonpublicationprocess',
            docId: 7,
        });
        submitHandler();
        try {
            request.callbacks.done(true);
        } catch (e) {
            // jsdom: "Not implemented: navigation"
        }

        expect(global.closeModal).toHaveBeenCalled();
    });
});

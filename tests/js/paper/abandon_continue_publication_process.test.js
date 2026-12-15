/**
 * @jest-environment jsdom
 */

const ajaxMock = jest.fn(() => ({
    done: jest.fn(),
    fail: jest.fn(),
}));

global.$ = Object.assign(jest.fn(() => ({
    unbind: jest.fn(),
    on: jest.fn(),
})), {
    ajax: ajaxMock,
});

const { doAction } = require('../../../public/js/paper/abandon_continue_publication_process');

describe('abandon_continue_publication_process doAction', () => {
    beforeEach(() => {
        ajaxMock.mockClear();
        document.head.innerHTML = '';
    });

    test('sends X-CSRF-Token header from meta tag on POST request', () => {
        document.head.innerHTML = '<meta name="csrf-token" content="test-token">';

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

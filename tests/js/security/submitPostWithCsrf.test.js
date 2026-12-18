/**
 * @jest-environment jsdom
 */

global.$ = jest.fn(() => ({
    ready: jest.fn(),
    find: jest.fn(() => ({})),
    on: jest.fn(),
    popover: jest.fn(),
}));

// Loaded before public/js/functions.js by the layout
const { getCsrfToken } = require('../../../public/js/common/http');
global.getCsrfToken = getCsrfToken;
const { submitPostWithCsrf } = require('../../../public/js/functions');

describe('submitPostWithCsrf', () => {
    beforeEach(() => {
        document.head.innerHTML = '<meta name="csrf-token" content="test-csrf-token-123">';
        document.body.innerHTML = '';
    });

    afterEach(() => {
        jest.restoreAllMocks();
    });

    test('getCsrfToken reads meta[name="csrf-token"]', () => {
        expect(getCsrfToken()).toBe('test-csrf-token-123');
    });

    test('getCsrfToken returns empty string when meta tag is absent', () => {
        document.head.innerHTML = '';
        expect(getCsrfToken()).toBe('');
    });

    test('submitPostWithCsrf creates a hidden POST form with csrf_token and submits it', () => {
        const submitSpy = jest
            .spyOn(HTMLFormElement.prototype, 'submit')
            .mockImplementation(() => {});

        submitPostWithCsrf('/administratepaper/refreshrating/id/42/reviewer_uid/7');

        const form = document.body.querySelector('form');
        expect(form).not.toBeNull();
        expect(form.method.toUpperCase()).toBe('POST');
        expect(form.getAttribute('action')).toBe('/administratepaper/refreshrating/id/42/reviewer_uid/7');

        const tokenInput = form.querySelector('input[name="csrf_token"]');
        expect(tokenInput).not.toBeNull();
        expect(tokenInput.type).toBe('hidden');
        expect(tokenInput.value).toBe('test-csrf-token-123');
        expect(submitSpy).toHaveBeenCalledTimes(1);
    });
});

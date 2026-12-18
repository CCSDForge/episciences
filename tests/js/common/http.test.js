const {
    ApiFetchError,
    apiFetch,
    getCsrfToken,
} = require('../../../public/js/common/http');

function okResponse() {
    return { ok: true, status: 200, statusText: 'OK' };
}

describe('getCsrfToken', () => {
    test('reads the token of the meta tag', () => {
        document.head.innerHTML =
            '<meta name="csrf-token" content="token-123">';

        expect(getCsrfToken()).toBe('token-123');
    });

    test('returns an empty string without meta tag', () => {
        expect(getCsrfToken()).toBe('');
    });
});

describe('apiFetch', () => {
    beforeEach(() => {
        document.head.innerHTML =
            '<meta name="csrf-token" content="token-123">';
        global.fetch = jest.fn().mockResolvedValue(okResponse());
    });

    afterEach(() => {
        jest.useRealTimers();
    });

    const lastInit = () => global.fetch.mock.calls[0][1];

    test('sends the session cookies, the XHR header and the CSRF token', async () => {
        await apiFetch('/administratemail/savereminder', { method: 'POST' });

        expect(lastInit().credentials).toBe('same-origin');
        expect(lastInit().method).toBe('POST');
        expect(lastInit().headers.get('X-Requested-With')).toBe(
            'XMLHttpRequest'
        );
        expect(lastInit().headers.get('X-CSRF-Token')).toBe('token-123');
    });

    test('never sends the CSRF token to another origin', async () => {
        await apiFetch('https://api.example.org/data', { method: 'POST' });

        expect(lastInit().headers.has('X-CSRF-Token')).toBe(false);
    });

    test('serializes the json option', async () => {
        await apiFetch('/endpoint', { method: 'POST', json: { id: 42 } });

        expect(lastInit().body).toBe('{"id":42}');
        expect(lastInit().headers.get('Content-Type')).toBe('application/json');
    });

    test('rejects with the HTTP status on a non-2xx answer', async () => {
        global.fetch.mockResolvedValue({
            ok: false,
            status: 403,
            statusText: 'Forbidden',
        });

        const error = await apiFetch('/endpoint').catch(e => e);

        expect(error).toBeInstanceOf(ApiFetchError);
        expect(error.status).toBe(403);
    });

    test('aborts when the caller signal aborts', async () => {
        const controller = new AbortController();
        controller.abort();

        await apiFetch('/endpoint', { signal: controller.signal });

        expect(lastInit().signal.aborted).toBe(true);
    });

    test('aborts after the timeout', async () => {
        jest.useFakeTimers();
        let signal = null;
        global.fetch.mockImplementation((url, init) => {
            signal = init.signal;
            return new Promise(() => {});
        });

        apiFetch('/endpoint', { timeout: 1000 });
        jest.advanceTimersByTime(1000);

        expect(signal.aborted).toBe(true);
        expect(signal.reason.name).toBe('TimeoutError');
    });
});

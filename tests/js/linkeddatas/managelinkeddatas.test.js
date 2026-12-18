const fs = require('fs');
const path = require('path');

describe('linkeddatas/managelinkeddatas.js', () => {
    const source = fs.readFileSync(
        path.resolve(
            __dirname,
            '../../../public/js/linkeddatas/managelinkeddatas.js'
        ),
        'utf8'
    );

    let ajaxMock;
    let reloadMock;
    let alertMock;
    let messageMock;
    // Requests sent by the script, whose answer is given by each test
    let pendingRequests;

    /**
     * jqXHR-like stub: done()/fail() keep their callbacks, so that a test can answer the request
     */
    function createPendingRequest(options) {
        const request = {
            options,
            doneCallbacks: [],
            failCallbacks: [],
            done(cb) {
                request.doneCallbacks.push(cb);
                return request;
            },
            fail(cb) {
                request.failCallbacks.push(cb);
                return request;
            },
        };
        pendingRequests.push(request);
        return request;
    }

    function lastRequestTo(url) {
        return pendingRequests.filter(r => r.options.url === url).pop();
    }

    function createJqWrapper(elements) {
        const wrapper = {
            length: elements.length,
            on: jest.fn((event, handler) => {
                elements.forEach(el => {
                    el.addEventListener(event, handler);
                });
                return wrapper;
            }),
            submit: jest.fn(handler => {
                elements.forEach(el => {
                    el.addEventListener('submit', handler);
                });
                return wrapper;
            }),
            remove: jest.fn(() => {
                elements.forEach(el => el.remove());
                return wrapper;
            }),
            val: jest.fn(value => {
                const el = elements[0];
                if (!el) {
                    return undefined;
                }
                if (value === undefined) {
                    return el.value;
                }
                el.value = value;
                return wrapper;
            }),
            data: jest.fn((key, val) => {
                const el = elements[0];
                if (!el) {
                    return undefined;
                }
                if (val === undefined) {
                    return el.dataset[key];
                }
                el.dataset[key] = val;
                return wrapper;
            }),
            find: jest.fn(() => ({
                val: jest.fn(() => {
                    const select = document.getElementById(
                        'select-relationship'
                    );
                    return select ? select.value : '';
                }),
                is: () => true,
            })),
            trigger: jest.fn(),
            append: jest.fn(html => {
                if (elements[0]) {
                    elements[0].innerHTML += html;
                }
                return wrapper;
            }),
            attr: jest.fn(() => wrapper),
            addClass: jest.fn(() => wrapper),
            css: jest.fn(() => wrapper),
            text: jest.fn(() => ''),
            insertAfter: jest.fn(() => wrapper),
            insertBefore: jest.fn(() => wrapper),
            each: jest.fn(),
        };
        return wrapper;
    }

    beforeEach(() => {
        document.head.innerHTML =
            '<meta name="csrf-token" content="ld-csrf-token">';
        document.body.innerHTML = `
            <div id="manage-linked-data">
                <div class="panel-heading"></div>
                <div class="panel-body"></div>
            </div>
            <button id="add-linkdata" type="button">Add</button>
            <a class="edit-ld" data-type="dataset" data-relationship="isSupplementedBy" data-ldval="10.1234/example" data-ld="15"></a>
            <div id="container-manager-linkeddatas"></div>
            <input type="hidden" id="paper_docId" value="42">
            <input type="hidden" id="paper_id" value="40">
            <button class="btn" data-ld="99" type="button">Remove</button>
        `;

        global.translate = text => text;
        global.window.confirm = jest.fn(() => true);
        global.window.scroll = jest.fn();

        ajaxMock = jest.fn(options => {
            if (options.url === '/administratelinkeddata/ajaxgetldform/') {
                const isModify = options.data?.option?.modifyForm === true;
                const formId = isModify ? 'modifyLd' : 'addld';
                return {
                    success: cb =>
                        cb(`
                            <form id="${formId}">
                                <div id="container-datasets"></div>
                                <select id="select-ld-type"></select>
                                <label id="input-ld-label"></label>
                                <input id="input-ld" data-typeld="dataset" data-id="15" value="10.1234/example">
                                <select id="select-relationship">
                                    <option value="isSupplementedBy" selected>isSupplementedBy</option>
                                </select>
                                <button id="btn-cancel-dataset" type="button"></button>
                            </form>
                        `),
                };
            }
            return createPendingRequest(options);
        });

        const jq = jest.fn(selector => {
            if (typeof selector === 'function') {
                selector();
                return {};
            }
            if (typeof selector === 'string') {
                if (selector.startsWith('<')) {
                    return createJqWrapper([]);
                }
                const normalized = selector
                    .replace('form[id="modifyLd"]', 'form#modifyLd')
                    .replace('form[id="addld"]', 'form#addld');
                const elements = Array.from(
                    document.querySelectorAll(normalized)
                );
                return createJqWrapper(elements);
            }
            return createJqWrapper([selector]);
        });
        jq.ajax = ajaxMock;
        global.$ = jq;

        global.fetch = jest.fn(() =>
            Promise.resolve({
                json: () => Promise.resolve([false]),
            })
        );

        pendingRequests = [];
        reloadMock = jest.fn();
        alertMock = jest.fn();
        // Errors are shown by message() (public/js/functions.js, a toast)
        messageMock = jest.spyOn(global, 'message').mockImplementation(() => {});
        // jsdom cannot reload: the script gets a window whose location and alert are stubbed
        const fakeWindow = Object.create(window);
        fakeWindow.location = { hash: '', reload: reloadMock };
        fakeWindow.alert = alertMock;
        fakeWindow.confirm = () => true;
        fakeWindow.scroll = jest.fn();
        new Function('window', source)(fakeWindow);
    });

    afterEach(() => {
        document.head.innerHTML = '';
        document.body.innerHTML = '';
        jest.restoreAllMocks();
        delete global.$;
        delete global.translate;
    });

    test('addld sends X-CSRF-Token header', () => {
        document.getElementById('add-linkdata').click();
        const form = document.getElementById('addld');
        form.dispatchEvent(new Event('submit', { cancelable: true }));

        expect(ajaxMock).toHaveBeenCalledWith(
            expect.objectContaining({
                type: 'POST',
                url: '/administratelinkeddata/addld/',
                headers: { 'X-CSRF-Token': 'ld-csrf-token' },
            })
        );
    });

    test('setnewinfold sends X-CSRF-Token header', () => {
        document.querySelector('a.edit-ld').click();
        const form = document.getElementById('modifyLd');
        form.dispatchEvent(new Event('submit', { cancelable: true }));

        expect(ajaxMock).toHaveBeenCalledWith(
            expect.objectContaining({
                type: 'POST',
                url: '/administratelinkeddata/setnewinfold/',
                headers: { 'X-CSRF-Token': 'ld-csrf-token' },
            })
        );
    });

    test('removeld sends X-CSRF-Token header and top-level credentials option', async () => {
        const removeButton = document.querySelector('button.btn[data-ld]');
        removeButton.click();

        await new Promise(resolve => setTimeout(resolve, 0));

        expect(global.fetch).toHaveBeenCalledWith(
            '/administratelinkeddata/removeld/',
            expect.objectContaining({
                method: 'POST',
                credentials: 'same-origin',
                headers: expect.objectContaining({
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-CSRF-Token': 'ld-csrf-token',
                }),
            })
        );
    });

    function submitAddForm() {
        document.getElementById('add-linkdata').click();
        document
            .getElementById('addld')
            .dispatchEvent(new Event('submit', { cancelable: true }));
    }

    test('a refused addition shows the message of the server in the form', () => {
        submitAddForm();
        const request = lastRequestTo('/administratelinkeddata/addld/');

        request.failCallbacks.forEach(cb =>
            cb({ responseJSON: { result: false, message: 'Page expired' } })
        );

        const errorBox = document.getElementById('error-ld-request');
        expect(errorBox).not.toBeNull();
        expect(errorBox.getAttribute('role')).toBe('alert');
        expect(errorBox.textContent).toBe('Page expired');
        expect(reloadMock).not.toHaveBeenCalled();
    });

    test('a refused addition without a message shows a generic one, once', () => {
        submitAddForm();
        const request = lastRequestTo('/administratelinkeddata/addld/');

        request.failCallbacks.forEach(cb => cb({}));
        request.failCallbacks.forEach(cb => cb({}));

        const errorBoxes = document.querySelectorAll('#error-ld-request');
        expect(errorBoxes).toHaveLength(1);
        expect(errorBoxes[0].textContent).toBe('Une erreur est survenue.');
    });

    test('an accepted addition reloads the page', () => {
        submitAddForm();
        const request = lastRequestTo('/administratelinkeddata/addld/');

        request.doneCallbacks.forEach(cb => cb([true]));

        expect(reloadMock).toHaveBeenCalled();
    });

    test('a refused update shows the message of the server in the form', () => {
        document.querySelector('a.edit-ld').click();
        document
            .getElementById('modifyLd')
            .dispatchEvent(new Event('submit', { cancelable: true }));
        const request = lastRequestTo('/administratelinkeddata/setnewinfold/');

        request.failCallbacks.forEach(cb =>
            cb({ responseJSON: { result: false, message: 'Not allowed' } })
        );

        expect(document.getElementById('error-ld-request').textContent).toBe(
            'Not allowed'
        );
    });

    async function clickRemove(answer) {
        global.fetch = jest.fn(answer);
        document.querySelector('button.btn[data-ld]').click();
        await new Promise(resolve => setTimeout(resolve, 0));
    }

    test('a refused removal alerts the message of the server', async () => {
        await clickRemove(() =>
            Promise.resolve({
                json: () =>
                    Promise.resolve({ result: false, message: 'Page expired' }),
            })
        );

        expect(messageMock).toHaveBeenCalledWith('Page expired', 'error');
        expect(reloadMock).not.toHaveBeenCalled();
    });

    test('a removal that failed in the database reloads the page to show the flash message', async () => {
        await clickRemove(() =>
            Promise.resolve({ json: () => Promise.resolve([false]) })
        );

        expect(reloadMock).toHaveBeenCalled();
        expect(messageMock).not.toHaveBeenCalled();
    });

    test('a removal whose answer cannot be read alerts a generic message', async () => {
        jest.spyOn(console, 'error').mockImplementation(() => {});
        await clickRemove(() => Promise.reject(new Error('network')));

        expect(messageMock).toHaveBeenCalledWith(
            'Une erreur est survenue.',
            'error'
        );
    });
});

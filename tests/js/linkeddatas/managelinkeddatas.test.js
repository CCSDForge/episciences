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
            return {
                success: jest.fn(),
            };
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

        eval(source);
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
});

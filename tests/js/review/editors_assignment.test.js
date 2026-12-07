const fs = require('fs');
const path = require('path');

// Journal path prefix declared by the layout on the *-epi-manager branches
global.JS_PREFIX_URL = '/';

describe('review/editors_assignment.js', () => {
    const source = fs.readFileSync(
        path.resolve(
            __dirname,
            '../../../public/js/review/editors_assignment.js'
        ),
        'utf8'
    );

    let ajaxDeferred;
    let ajaxMock;
    let selectElement;

    function createJQueryStub() {
        const $ = jest.fn(selector => {
            if (selector === document) {
                return {
                    ready: cb => cb(),
                };
            }
            if (typeof selector === 'string') {
                const el = document.querySelector(
                    selector.replace(/:selected\b/g, ':checked')
                );
                return {
                    length: el ? 1 : 0,
                    val: val => {
                        if (!el) {
                            return undefined;
                        }
                        if (val === undefined) {
                            return el.value;
                        }
                        el.value = val;
                        return el;
                    },
                    on: (event, handler) => {
                        if (el) {
                            el.addEventListener(event, handler);
                        }
                    },
                    text: () => (el ? el.textContent : ''),
                    empty: () => {
                        if (el) {
                            el.innerHTML = '';
                        }
                    },
                    append: html => {
                        if (el) {
                            el.innerHTML += html;
                        }
                    },
                };
            }
            return {
                val: val => {
                    if (val === undefined) {
                        return selector.value;
                    }
                    selector.value = val;
                    return selector;
                },
            };
        });
        $.ajax = ajaxMock;
        return $;
    }

    beforeEach(() => {
        document.head.innerHTML =
            '<meta name="csrf-token" content="editor-assign-csrf-token">';
        document.body.innerHTML = `
            <select id="systemAutoEditorsAssignment">
                <option value="predefined" selected>Predefined</option>
                <option value="advanced">Advanced</option>
            </select>
            <div id="advancedAssignation-editorsAssignmentDetails-element"></div>
            <div id="save-content"></div>
        `;
        selectElement = document.getElementById('systemAutoEditorsAssignment');

        global.locale = 'en';
        global.translate = text => text;
        global.bootbox = {
            setDefaults: jest.fn(),
            confirm: jest.fn(options => {
                options.callback(true);
            }),
        };

        ajaxDeferred = {
            done: jest.fn(cb => {
                ajaxDeferred._done = cb;
                return ajaxDeferred;
            }),
            fail: jest.fn(cb => {
                ajaxDeferred._fail = cb;
                return ajaxDeferred;
            }),
        };
        ajaxMock = jest.fn(() => ajaxDeferred);
        global.$ = createJQueryStub();

        jest.spyOn(console, 'log').mockImplementation(() => {});
        eval(source);
    });

    afterEach(() => {
        document.head.innerHTML = '';
        document.body.innerHTML = '';
        jest.restoreAllMocks();
        delete global.$;
        delete global.bootbox;
        delete global.translate;
        delete global.locale;
    });

    test('sends X-CSRF-Token header when changing assignation mode', () => {
        selectElement.value = 'advanced';
        selectElement.dispatchEvent(new Event('change'));

        expect(ajaxMock).toHaveBeenCalledWith(
            expect.objectContaining({
                type: 'POST',
                url: '/review/assignationmode',
                headers: { 'X-CSRF-Token': 'editor-assign-csrf-token' },
                data: { editors_assignment_mode: 'advanced' },
            })
        );

        ajaxDeferred._done('<form>details</form>');
        expect(
            document.getElementById(
                'advancedAssignation-editorsAssignmentDetails-element'
            ).innerHTML
        ).toBe('<form>details</form>');
    });

    test('restores the previous mode when the request fails', () => {
        jest.spyOn(window, 'alert').mockImplementation(() => {});
        selectElement.value = 'advanced';
        selectElement.dispatchEvent(new Event('change'));

        ajaxDeferred._fail({}, 'error');

        expect(selectElement.value).toBe('predefined');
    });

    test('alerts the message of the server when the change is refused', () => {
        const alertMock = jest
            .spyOn(window, 'alert')
            .mockImplementation(() => {});
        selectElement.value = 'advanced';
        selectElement.dispatchEvent(new Event('change'));

        ajaxDeferred._fail(
            { responseJSON: { message: 'Page expired' } },
            'error'
        );

        expect(alertMock).toHaveBeenCalledWith('Page expired');
    });

    test('an expired page is explained by a bootbox alert, without the browser alert', () => {
        const alertMock = jest
            .spyOn(window, 'alert')
            .mockImplementation(() => {});
        global.bootbox.alert = jest.fn();
        selectElement.value = 'advanced';
        selectElement.dispatchEvent(new Event('change'));

        ajaxDeferred._fail(
            { status: 403, responseJSON: { message: 'Page expired' } },
            'error'
        );

        expect(global.bootbox.alert).toHaveBeenCalledWith(
            expect.objectContaining({
                message: expect.stringContaining(
                    "le mode d'assignation n'a pas été modifié"
                ),
            })
        );
        expect(alertMock).not.toHaveBeenCalled();
    });

    test('alerts a generic message when the server gives none', () => {
        const alertMock = jest
            .spyOn(window, 'alert')
            .mockImplementation(() => {});
        selectElement.value = 'advanced';
        selectElement.dispatchEvent(new Event('change'));

        ajaxDeferred._fail({}, 'error');

        expect(alertMock).toHaveBeenCalledWith('Une erreur est survenue.');
    });
});

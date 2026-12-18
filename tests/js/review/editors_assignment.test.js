const fs = require('fs');
const path = require('path');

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
        global.confirmDialog = jest.fn(() => Promise.resolve(true));
        global.alertDialog = jest.fn(() => Promise.resolve());
        global.message = jest.fn();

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
        delete global.confirmDialog;
        delete global.alertDialog;
        delete global.message;
        delete global.translate;
        delete global.locale;
    });

    /** Changes the mode and lets the confirmation resolve */
    async function changeMode(value) {
        selectElement.value = value;
        selectElement.dispatchEvent(new Event('change'));
        await Promise.resolve();
    }

    test('asks to confirm the new mode, not a deletion', async () => {
        await changeMode('advanced');

        expect(global.confirmDialog).toHaveBeenCalledWith(
            expect.objectContaining({
                title: 'Advanced',
                confirmLabel: 'Confirmer',
                destructive: false,
            })
        );
    });

    test('keeps the previous mode when the change is cancelled', async () => {
        global.confirmDialog.mockReturnValue(Promise.resolve(false));

        await changeMode('advanced');

        expect(ajaxMock).not.toHaveBeenCalled();
        expect(selectElement.value).toBe('predefined');
    });

    test('sends X-CSRF-Token header when changing assignation mode', async () => {
        await changeMode('advanced');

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

    test('restores the previous mode when the request fails', async () => {
        await changeMode('advanced');

        ajaxDeferred._fail({}, 'error');

        expect(selectElement.value).toBe('predefined');
    });

    test('shows the message of the server when the change is refused', async () => {
        await changeMode('advanced');

        ajaxDeferred._fail(
            { responseJSON: { message: 'Page expired' } },
            'error'
        );

        expect(global.message).toHaveBeenCalledWith('Page expired', 'error');
    });

    test('an expired page is explained in a dialog, then the page is reloaded', async () => {
        await changeMode('advanced');

        ajaxDeferred._fail(
            { status: 403, responseJSON: { message: 'Page expired' } },
            'error'
        );

        expect(global.alertDialog).toHaveBeenCalledWith(
            expect.objectContaining({
                message: expect.stringContaining(
                    "le mode d'assignation n'a pas été modifié"
                ),
                closeLabel: 'Recharger la page',
            })
        );
        expect(global.message).not.toHaveBeenCalled();
    });

    test('shows a generic message when the server gives none', async () => {
        await changeMode('advanced');

        ajaxDeferred._fail({}, 'error');

        expect(global.message).toHaveBeenCalledWith(
            'Une erreur est survenue.',
            'error'
        );
    });
});

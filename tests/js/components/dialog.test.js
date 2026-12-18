/**
 * Native <dialog> helpers (public/js/components/dialog.js)
 */
const { axe } = require('../helpers/axe');

/**
 * jsdom has no modal dialog and does not submit <form method="dialog">: the open state, the
 * return value, the close event and the submission by a button are enough for these tests
 */
function polyfillDialog() {
    const proto = window.HTMLDialogElement.prototype;
    proto.showModal = function () {
        this.setAttribute('open', '');
        const autofocus = this.querySelector('[autofocus]');
        if (autofocus) {
            autofocus.focus();
        }
    };
    proto.close = function (returnValue) {
        if (!this.hasAttribute('open')) {
            return;
        }
        if (returnValue !== undefined) {
            this.returnValue = returnValue;
        }
        this.removeAttribute('open');
        this.dispatchEvent(new Event('close'));
    };
}

function submitDialogForm(event) {
    const form = event.target;
    if (form.getAttribute('method') === 'dialog') {
        event.preventDefault();
        form.closest('dialog').close(
            event.submitter ? event.submitter.value : ''
        );
    }
}

const openDialog = () => document.querySelector('dialog[open]');

let dialogApi;

beforeAll(() => {
    polyfillDialog();
    document.addEventListener('submit', submitDialogForm);
    dialogApi = require('../../../public/js/components/dialog.js');
});

afterAll(() => {
    document.removeEventListener('submit', submitDialogForm);
});

afterEach(() => {
    document.body.innerHTML = '';
});

describe('confirmDialog', () => {
    const options = {
        title: 'Supprimer la relance',
        message: 'Êtes-vous sûr ?',
        confirmLabel: 'Supprimer la relance',
    };

    test('is an alertdialog named by its title and described by its message', async () => {
        dialogApi.confirmDialog(options);
        const dialog = openDialog();

        expect(dialog.getAttribute('role')).toBe('alertdialog');
        expect(
            document.getElementById(dialog.getAttribute('aria-labelledby'))
                .textContent
        ).toBe('Supprimer la relance');
        expect(
            document.getElementById(dialog.getAttribute('aria-describedby'))
                .textContent
        ).toBe('Êtes-vous sûr ?');
        expect(await axe(document.body)).toHaveNoViolations();
    });

    test('the focus starts on Cancel; the confirm button names the action', () => {
        dialogApi.confirmDialog(options);
        const [cancel, confirm] = openDialog().querySelectorAll(
            '.modal-footer button'
        );

        expect(document.activeElement).toBe(cancel);
        expect(cancel.textContent).toBe('Annuler');
        expect(confirm.textContent).toBe('Supprimer la relance');
        expect(confirm.className).toBe('btn btn-danger');
    });

    test('resolves to true with the confirm button, then removes the dialog', async () => {
        const result = dialogApi.confirmDialog(options);

        openDialog().querySelector('button[value="confirm"]').click();

        await expect(result).resolves.toBe(true);
        expect(document.querySelector('dialog')).toBeNull();
    });

    test.each([
        [
            'Cancel',
            dialog => dialog.querySelector('button[value="cancel"]').click(),
        ],
        ['Escape', dialog => dialog.close()],
    ])('resolves to false with %s', async (_name, dismiss) => {
        const result = dialogApi.confirmDialog(options);

        dismiss(openDialog());

        await expect(result).resolves.toBe(false);
    });

    test('a non destructive action gets a primary button', () => {
        dialogApi.confirmDialog({ ...options, destructive: false });

        expect(
            openDialog().querySelector('button[value="confirm"]').className
        ).toBe('btn btn-primary');
    });

    test('the texts are inserted as text', () => {
        dialogApi.confirmDialog({
            title: '<img src=x onerror=alert(1)>',
            message: '<img src=x onerror=alert(2)>',
            confirmLabel: '<b>x</b>',
        });

        expect(openDialog().querySelector('img, b')).toBeNull();
    });

    test('two dialogs get distinct ids', () => {
        dialogApi.confirmDialog(options);
        dialogApi.confirmDialog(options);
        const ids = Array.from(
            document.querySelectorAll('[id]'),
            node => node.id
        );

        expect(new Set(ids).size).toBe(ids.length);
    });

    test('falls back to window.confirm() without modal dialog support', async () => {
        const showModal = window.HTMLDialogElement.prototype.showModal;
        delete window.HTMLDialogElement.prototype.showModal;
        const confirmSpy = jest.spyOn(window, 'confirm').mockReturnValue(true);

        await expect(dialogApi.confirmDialog(options)).resolves.toBe(true);
        expect(confirmSpy).toHaveBeenCalledWith('Êtes-vous sûr ?');

        confirmSpy.mockRestore();
        window.HTMLDialogElement.prototype.showModal = showModal;
    });
});

describe('alertDialog', () => {
    test('shows the message with a single button, focused, and resolves once closed', async () => {
        const result = dialogApi.alertDialog({
            message: 'La page va être rechargée.',
            closeLabel: 'Recharger la page',
        });
        const dialog = openDialog();
        const buttons = dialog.querySelectorAll('button');

        expect(dialog.getAttribute('role')).toBe('alertdialog');
        expect(buttons).toHaveLength(1);
        expect(document.activeElement).toBe(buttons[0]);
        expect(buttons[0].textContent).toBe('Recharger la page');
        expect(await axe(document.body)).toHaveNoViolations();

        buttons[0].click();
        await expect(result).resolves.toBeUndefined();
        expect(document.querySelector('dialog')).toBeNull();
    });
});

describe('enableDialogLightDismiss', () => {
    function dialogAt(rect) {
        const dialog = document.createElement('dialog');
        dialog.getBoundingClientRect = () => rect;
        document.body.appendChild(dialog);
        dialog.showModal();
        return dialog;
    }

    function pointer(dialog, type, x, y) {
        const event = new MouseEvent(type, {
            bubbles: true,
            clientX: x,
            clientY: y,
        });
        dialog.dispatchEvent(event);
    }

    const rect = { left: 100, right: 500, top: 100, bottom: 400 };

    test('closes on a press and a release outside of the dialog', () => {
        const dialog = dialogAt(rect);
        dialogApi.enableDialogLightDismiss(dialog);

        pointer(dialog, 'pointerdown', 10, 10);
        pointer(dialog, 'pointerup', 10, 10);

        expect(dialog.open).toBe(false);
    });

    test('stays open when the press started inside (text selection)', () => {
        const dialog = dialogAt(rect);
        dialogApi.enableDialogLightDismiss(dialog);

        pointer(dialog, 'pointerdown', 200, 200);
        pointer(dialog, 'pointerup', 10, 10);

        expect(dialog.open).toBe(true);
    });

    test('uses closedby="any" where the browser supports it', () => {
        window.HTMLDialogElement.prototype.closedBy = 'auto';
        const dialog = dialogAt(rect);

        dialogApi.enableDialogLightDismiss(dialog);

        expect(dialog.getAttribute('closedby')).toBe('any');
        delete window.HTMLDialogElement.prototype.closedBy;
    });
});

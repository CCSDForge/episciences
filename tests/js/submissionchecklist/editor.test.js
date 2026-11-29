const {
    addChecklistRow,
    canAddChecklistRow,
    hasUnsavedChecklist,
    initChecklistEditor,
    nextChecklistIndex,
    onChecklistBeforeUnload,
    removeChecklistRow,
} = require('../../../public/js/submissionchecklist/editor.js');

/**
 * One block as rendered by submissionchecklist/editor.phtml.
 */
function block(index, position, key = '') {
    return `
        <fieldset class="submission-checklist-row">
            <legend>Déclaration ${position}</legend>
            <button type="button" class="js-submission-checklist-remove" hidden
                    aria-label="Supprimer la déclaration ${position}">Supprimer</button>
            <input type="hidden" name="items[${index}][key]" value="${key}">
            <label for="submission-checklist-${position}-en">EN</label>
            <textarea id="submission-checklist-${position}-en" name="items[${index}][en]"
                      aria-describedby="submission-checklist-${position}-errors"></textarea>
            <ul id="submission-checklist-${position}-errors"></ul>
        </fieldset>`;
}

/**
 * Editor as rendered by submissionchecklist/editor.phtml: saved blocks, the <template> of a new
 * block, the hidden "+" button.
 */
function renderEditor(savedKeys, maxItems = 10) {
    const rows = savedKeys
        .map((key, index) => block(index, index + 1, key))
        .join('');

    document.body.innerHTML = `
        <form class="submission-checklist-editor" data-max-items="${maxItems}"
              data-legend="Déclaration __POSITION__" data-remove-label="Supprimer la déclaration __POSITION__"
              data-remove-confirm="Supprimer la déclaration __POSITION__ ?">
            <div class="submission-checklist-rows">${rows}</div>
            <template class="submission-checklist-row-template">${block('__INDEX__', '__POSITION__')}</template>
            <button type="button" class="js-submission-checklist-add" hidden>+ Add a statement</button>
        </form>`;

    return document.querySelector('.submission-checklist-editor');
}

function rows(form) {
    return Array.from(
        form.querySelectorAll(
            '.submission-checklist-rows .submission-checklist-row'
        )
    );
}

function removeButton(row) {
    return row.querySelector('.js-submission-checklist-remove');
}

describe('submission checklist editor: add', () => {
    test('init shows the "+" and "Delete" buttons', () => {
        const form = renderEditor(['c_000001', 'c_000002']);

        initChecklistEditor();

        expect(form.querySelector('.js-submission-checklist-add').hidden).toBe(
            false
        );
        rows(form).forEach(row => expect(removeButton(row).hidden).toBe(false));
    });

    test('"+" adds an empty block after the saved ones, with the next position and index', () => {
        const form = renderEditor(['c_000001', 'c_000002']);
        initChecklistEditor();

        form.querySelector('.js-submission-checklist-add').click();

        const added = rows(form)[2];
        expect(rows(form)).toHaveLength(3);
        expect(added.querySelector('legend').textContent).toBe('Déclaration 3');
        expect(added.querySelector('input').name).toBe('items[2][key]');
        expect(added.querySelector('input').value).toBe('');
        expect(added.querySelector('textarea').id).toBe(
            'submission-checklist-3-en'
        );
        expect(removeButton(added).hidden).toBe(false);
        expect(document.activeElement).toBe(added.querySelector('textarea'));
    });

    test('one click adds one block, even if the script is initialised twice', () => {
        const form = renderEditor(['c_000001']);
        initChecklistEditor();
        initChecklistEditor();

        form.querySelector('.js-submission-checklist-add').click();

        expect(rows(form)).toHaveLength(2);
    });

    test('each added block gets its own index', () => {
        const form = renderEditor(['c_000001']);

        addChecklistRow(form);
        addChecklistRow(form);

        const names = Array.from(
            form.querySelectorAll('input[name$="[key]"]')
        ).map(input => input.name);
        expect(names).toEqual([
            'items[0][key]',
            'items[1][key]',
            'items[2][key]',
        ]);
    });

    test('the next index follows the highest one, even with a gap', () => {
        const form = renderEditor(['c_000001']);
        form.querySelector('input').name = 'items[5][key]';

        expect(nextChecklistIndex(form)).toBe(6);
    });

    test('no block is added at the limit and the button is disabled', () => {
        const form = renderEditor(['c_000001'], 2);
        initChecklistEditor();
        const button = form.querySelector('.js-submission-checklist-add');

        expect(addChecklistRow(form)).not.toBeNull();
        expect(button.disabled).toBe(true);
        expect(canAddChecklistRow(form)).toBe(false);
        expect(addChecklistRow(form)).toBeNull();
        expect(rows(form)).toHaveLength(2);
    });

    test('the template is not counted as a block', () => {
        const form = renderEditor([]);

        expect(rows(form)).toHaveLength(0);
        expect(canAddChecklistRow(form)).toBe(true);
    });
});

describe('submission checklist editor: delete', () => {
    test('"Delete" removes the block and renumbers the next ones', () => {
        const form = renderEditor(['c_000001', 'c_000002', 'c_000003']);
        initChecklistEditor();

        removeButton(rows(form)[0]).click();

        const left = rows(form);
        expect(left).toHaveLength(2);
        expect(left.map(row => row.querySelector('input').value)).toEqual([
            'c_000002',
            'c_000003',
        ]);
        expect(left[0].querySelector('legend').textContent).toBe(
            'Déclaration 1'
        );
        expect(left[0].querySelector('textarea').id).toBe(
            'submission-checklist-1-en'
        );
        expect(left[0].querySelector('label').getAttribute('for')).toBe(
            'submission-checklist-1-en'
        );
        expect(
            left[0].querySelector('textarea').getAttribute('aria-describedby')
        ).toBe('submission-checklist-1-errors');
        expect(removeButton(left[1]).getAttribute('aria-label')).toBe(
            'Supprimer la déclaration 2'
        );
    });

    test('field names are kept: the server keeps the order of the page', () => {
        const form = renderEditor(['c_000001', 'c_000002']);
        initChecklistEditor();

        removeButton(rows(form)[0]).click();

        expect(rows(form)[0].querySelector('input').name).toBe('items[1][key]');
    });

    test('a block added with "+" can be removed', () => {
        const form = renderEditor(['c_000001']);
        initChecklistEditor();
        const added = addChecklistRow(form);

        removeButton(added).click();

        expect(rows(form)).toHaveLength(1);
        expect(document.activeElement).toBe(
            form.querySelector('.js-submission-checklist-add')
        );
    });

    test('the last block cannot be removed', () => {
        const form = renderEditor(['c_000001']);
        initChecklistEditor();
        const last = rows(form)[0];

        expect(removeButton(last).disabled).toBe(true);
        expect(removeChecklistRow(form, last)).toBe(false);
        expect(rows(form)).toHaveLength(1);
    });

    test('removing a block re-enables "+" below the limit', () => {
        const form = renderEditor(['c_000001', 'c_000002'], 2);
        initChecklistEditor();
        const addButton = form.querySelector('.js-submission-checklist-add');
        expect(addButton.disabled).toBe(true);

        removeButton(rows(form)[1]).click();

        expect(addButton.disabled).toBe(false);
    });
});

describe('submission checklist editor: warning before deleting', () => {
    /**
     * Confirmation dialog of editor.phtml. jsdom cannot open a <dialog>: showModal() and close()
     * behave as in a browser (open flag, returnValue, "close" event).
     */
    function addDialog(form) {
        form.dataset.confirmDialog = 'submission-checklist-confirm';
        document.body.insertAdjacentHTML(
            'beforeend',
            `<dialog id="submission-checklist-confirm">
                <p class="submission-checklist-confirm-message"></p>
                <button type="button" class="js-submission-checklist-confirm-cancel">Annuler</button>
                <button type="button" class="js-submission-checklist-confirm-ok">Supprimer</button>
            </dialog>`
        );
        const dialog = document.getElementById('submission-checklist-confirm');
        dialog.showModal = function () {
            this.open = true;
        };
        dialog.close = function (value) {
            this.returnValue = value ?? '';
            this.open = false;
            this.dispatchEvent(new Event('close'));
        };
        return dialog;
    }

    function typeInto(row, text) {
        row.querySelector('textarea').value = text;
    }

    afterEach(() => {
        jest.restoreAllMocks();
    });

    test('a block with text opens the dialog with its message, focus on "Annuler"', () => {
        const form = renderEditor(['c_000001', 'c_000002']);
        const dialog = addDialog(form);
        initChecklistEditor();
        typeInto(rows(form)[1], 'I confirm...');

        removeButton(rows(form)[1]).click();

        expect(dialog.open).toBe(true);
        expect(dialog.querySelector('p').textContent).toBe(
            'Supprimer la déclaration 2 ?'
        );
        expect(document.activeElement).toBe(
            dialog.querySelector('.js-submission-checklist-confirm-cancel')
        );
        expect(rows(form)).toHaveLength(2);
    });

    test('"Supprimer" in the dialog removes the block', () => {
        const form = renderEditor(['c_000001', 'c_000002']);
        const dialog = addDialog(form);
        initChecklistEditor();
        typeInto(rows(form)[1], 'I confirm...');
        removeButton(rows(form)[1]).click();

        dialog.querySelector('.js-submission-checklist-confirm-ok').click();

        expect(dialog.open).toBe(false);
        expect(rows(form)).toHaveLength(1);
    });

    test('"Annuler" (or Escape) keeps the block and puts the focus back on its button', () => {
        const form = renderEditor(['c_000001', 'c_000002']);
        const dialog = addDialog(form);
        initChecklistEditor();
        const row = rows(form)[0];
        typeInto(row, 'I confirm...');
        removeButton(row).click();

        dialog.querySelector('.js-submission-checklist-confirm-cancel').click();

        expect(rows(form)).toHaveLength(2);
        expect(row.querySelector('textarea').value).toBe('I confirm...');
        expect(document.activeElement).toBe(removeButton(row));

        // Escape closes the dialog without return value
        removeButton(row).click();
        dialog.close();
        expect(rows(form)).toHaveLength(2);
    });

    test('an empty block is removed without dialog', () => {
        const form = renderEditor(['c_000001']);
        const dialog = addDialog(form);
        initChecklistEditor();
        const added = addChecklistRow(form);
        typeInto(added, '   ');

        removeButton(added).click();

        expect(dialog.open).toBeFalsy();
        expect(rows(form)).toHaveLength(1);
    });

    test('without <dialog> support, the browser confirmation is used', () => {
        const form = renderEditor(['c_000001', 'c_000002']);
        initChecklistEditor();
        const confirm = jest.spyOn(window, 'confirm').mockReturnValue(true);
        typeInto(rows(form)[1], 'I confirm...');

        removeButton(rows(form)[1]).click();

        expect(confirm).toHaveBeenCalledWith('Supprimer la déclaration 2 ?');
        expect(rows(form)).toHaveLength(1);
    });
});

describe('submission checklist editor: unsaved changes', () => {
    function beforeUnload() {
        const event = new Event('beforeunload', { cancelable: true });
        onChecklistBeforeUnload(event);
        return event;
    }

    function addCancelLink(form) {
        form.insertAdjacentHTML(
            'beforeend',
            '<a class="js-submission-checklist-cancel" href="#">Annuler</a>'
        );
        return form.querySelector('.js-submission-checklist-cancel');
    }

    test('a page opened without change leaves without warning', () => {
        renderEditor(['c_000001']);
        initChecklistEditor();

        expect(hasUnsavedChecklist()).toBe(false);
        expect(beforeUnload().defaultPrevented).toBe(false);
    });

    test('typing a text warns before leaving', () => {
        const form = renderEditor(['c_000001']);
        initChecklistEditor();

        form.querySelector('textarea').dispatchEvent(
            new Event('input', { bubbles: true })
        );

        expect(hasUnsavedChecklist()).toBe(true);
        expect(beforeUnload().defaultPrevented).toBe(true);
    });

    test('adding or removing a block warns before leaving', () => {
        const added = renderEditor(['c_000001']);
        initChecklistEditor();
        addChecklistRow(added);
        expect(hasUnsavedChecklist()).toBe(true);

        const removed = renderEditor(['c_000001', 'c_000002']);
        initChecklistEditor();
        removeChecklistRow(removed, rows(removed)[1]);
        expect(hasUnsavedChecklist()).toBe(true);
    });

    test('a list refused with errors warns before leaving', () => {
        const form = renderEditor(['c_000001']);
        form.dataset.unsaved = '1';
        initChecklistEditor();

        expect(beforeUnload().defaultPrevented).toBe(true);
    });

    test('"Save" and "Cancel" leave without warning', () => {
        const saved = renderEditor(['c_000001']);
        initChecklistEditor();
        addChecklistRow(saved);
        saved.dispatchEvent(new Event('submit', { cancelable: true }));
        expect(hasUnsavedChecklist()).toBe(false);

        const cancelled = renderEditor(['c_000001']);
        const cancel = addCancelLink(cancelled);
        initChecklistEditor();
        addChecklistRow(cancelled);
        cancel.addEventListener('click', event => event.preventDefault());
        cancel.click();
        expect(hasUnsavedChecklist()).toBe(false);
    });
});

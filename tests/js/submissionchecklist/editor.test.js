const {
    addChecklistRow,
    canAddChecklistRow,
    checklistMarkdownText,
    hasUnsavedChecklist,
    initChecklistEditor,
    moveChecklistRowTo,
    nextChecklistIndex,
    onChecklistBeforeUnload,
    parseChecklistMarkdown,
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
              data-remove-confirm="Supprimer la déclaration __POSITION__, « __TEXT__ » ?">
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

    test('the last block can be removed: a list saved empty goes back to the default list', () => {
        const form = renderEditor(['c_000001']);
        initChecklistEditor();
        const last = rows(form)[0];

        expect(removeButton(last).disabled).toBe(false);
        removeButton(last).click();

        expect(rows(form)).toHaveLength(0);
        expect(hasUnsavedChecklist()).toBe(true);
        // A block can be added again
        const addButton = form.querySelector('.js-submission-checklist-add');
        expect(addButton.disabled).toBe(false);
        expect(document.activeElement).toBe(addButton);
        expect(addChecklistRow(form).querySelector('legend').textContent).toBe(
            'Déclaration 1'
        );
    });

    test('a block already removed is not removed twice', () => {
        const form = renderEditor(['c_000001', 'c_000002']);
        const first = rows(form)[0];

        expect(removeChecklistRow(form, first)).toBe(true);
        expect(removeChecklistRow(form, first)).toBe(false);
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

describe('submission checklist editor: warning before deleting', () => {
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
            'Supprimer la déclaration 2, « I confirm... » ?'
        );
        expect(document.activeElement).toBe(
            dialog.querySelector('.js-submission-checklist-confirm-cancel')
        );
        expect(rows(form)).toHaveLength(2);
    });

    test('the message shows the start of the text, without marks, cut at a word', () => {
        const form = renderEditor(['c_000001']);
        const dialog = addDialog(form);
        initChecklistEditor();
        typeInto(
            rows(form)[0],
            'I acknowledge that **artificial intelligence** (AI) tools may be used to improve the language'
        );

        removeButton(rows(form)[0]).click();

        expect(dialog.querySelector('p').textContent).toBe(
            'Supprimer la déclaration 1, « I acknowledge that artificial intelligence (AI) tools may… » ?'
        );
    });

    test('the message shows "$" sequences of the text as typed', () => {
        const form = renderEditor(['c_000001']);
        const dialog = addDialog(form);
        initChecklistEditor();
        typeInto(rows(form)[0], "Fees: $$5, $' and $&");

        removeButton(rows(form)[0]).click();

        expect(dialog.querySelector('p').textContent).toBe(
            "Supprimer la déclaration 1, « Fees: $$5, $' and $& » ?"
        );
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

        expect(confirm).toHaveBeenCalledWith(
            'Supprimer la déclaration 2, « I confirm... » ?'
        );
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

describe('submission checklist: preview list and order', () => {
    /**
     * One block with its texts, as rendered by editor.phtml: both, or only those of the languages
     * of the journal.
     */
    function textBlock(
        index,
        en,
        fr = '',
        invalid = false,
        languages = ['en', 'fr']
    ) {
        const english = `
                    <textarea id="submission-checklist-${index + 1}-en" name="items[${index}][en]" data-max-length="2000"
                              aria-describedby="submission-checklist-format-help submission-checklist-${index + 1}-en-counter"${invalid ? ' aria-invalid="true"' : ''}>${en}</textarea>
                    <div class="submission-checklist-counter" id="submission-checklist-${index + 1}-en-counter"></div>`;
        const french = `
                    <textarea id="submission-checklist-${index + 1}-fr" name="items[${index}][fr]" data-max-length="2000">${fr}</textarea>
                    <div class="submission-checklist-counter" id="submission-checklist-${index + 1}-fr-counter"></div>`;
        return `
            <fieldset class="submission-checklist-row">
                <legend><span class="submission-checklist-row-title">Déclaration ${index + 1}</span></legend>
                <div class="submission-checklist-row-bar" hidden>
                    <button type="button" class="js-submission-checklist-toggle" aria-expanded="true"
                            data-toggle="collapse" data-target="#submission-checklist-${index + 1}-body"
                            aria-controls="submission-checklist-${index + 1}-body">
                        <i class="fa-solid fa-chevron-down" aria-hidden="true"></i>
                        <span class="submission-checklist-row-title">Déclaration ${index + 1}</span>
                        <span class="submission-checklist-row-excerpt"></span>
                    </button>
                    <button type="button" class="js-submission-checklist-remove" hidden>Supprimer</button>
                </div>
                <div class="panel-body" id="submission-checklist-${index + 1}-body">
                    <input type="hidden" name="items[${index}][key]" value="c_00000${index}">${languages.includes('en') ? english : ''}${languages.includes('fr') ? french : ''}
                </div>
            </fieldset>`;
    }

    /**
     * index.phtml: intro, saved list, order help, then the editor in a <details>.
     * @param {string[]} texts English texts of the blocks (French ones with languages ['fr'])
     */
    function renderPage(
        texts,
        {
            open = true,
            firstMovable = null,
            invalid = [],
            refused = false,
            languages = ['en', 'fr'],
            locale = 'en',
        } = {}
    ) {
        const frenchOnly = !languages.includes('en');
        const blocks = texts
            .map((text, index) =>
                textBlock(
                    index,
                    frenchOnly ? '' : text,
                    frenchOnly ? text : '',
                    invalid.includes(index),
                    languages
                )
            )
            .join('');
        document.body.innerHTML = `
            <p id="submission-checklist-intro" data-preview-text="Preview (not saved)">Saved intro</p>
            <ul class="submission-checklist-preview" id="submission-checklist-preview"
                data-intro="submission-checklist-intro" data-order-help="submission-checklist-order-help">
                <li class="saved">Saved statement</li>
            </ul>
            <p id="submission-checklist-order-help" hidden>Drag or use the arrows.</p>
            <details${open ? ' open' : ''}>
                <summary>Edit</summary>
                <form class="submission-checklist-editor" data-max-items="10"
                      data-legend="Déclaration __POSITION__"
                      data-up-label="Monter la déclaration __POSITION__"
                      data-down-label="Descendre la déclaration __POSITION__"
                      data-empty-label="Déclaration __POSITION__ (vide)"
                      data-edit-label="Modifier la déclaration __POSITION__ :"
                      data-moved-message="Déplacée en position __POSITION__ sur __TOTAL__"
                      data-locale="${locale}" data-preview="submission-checklist-preview" data-counter="__COUNT__ / __MAX__ caractères"
                      ${firstMovable === null ? '' : `data-first-movable="${firstMovable}"`}
                      ${refused ? 'data-unsaved="1"' : ''}>
                    <div class="submission-checklist-rows">${blocks}</div>
                    <div class="sr-only" aria-live="polite"></div>
                    <template class="submission-checklist-row-template">${textBlock('__INDEX__', '', '', false, languages)}</template>
                    <button type="button" class="js-submission-checklist-add" hidden>+</button>
                </form>
            </details>`;
        initChecklistEditor();
        return document.querySelector('.submission-checklist-editor');
    }

    function preview() {
        return document.getElementById('submission-checklist-preview');
    }

    /**
     * Opens / closes the <details>: jsdom sends "toggle" itself, later (as browsers do); wait for it.
     */
    function setOpen(details, open) {
        const toggled = new Promise(resolve =>
            details.addEventListener('toggle', resolve, { once: true })
        );
        details.open = open;
        return toggled;
    }

    function previewItems() {
        return Array.from(
            preview().querySelectorAll('.submission-checklist-preview-item')
        );
    }

    function previewTexts() {
        return previewItems().map(
            item =>
                item.querySelector('.submission-checklist-preview-text')
                    .textContent
        );
    }

    function blockTexts(form) {
        return rows(form).map(row => row.querySelector('textarea').value);
    }

    function arrow(item, direction) {
        return item.querySelector(`.js-submission-checklist-${direction}`);
    }

    test('editor open: the list is rebuilt from the blocks, with a handle and two arrows', () => {
        renderPage(['A', 'B', 'C']);

        expect(previewTexts()).toEqual(['A', 'B', 'C']);
        expect(preview().classList.contains('is-interactive')).toBe(true);
        expect(
            document.getElementById('submission-checklist-order-help').hidden
        ).toBe(false);
        // Nothing changed yet: the intro is the saved one
        expect(
            document.getElementById('submission-checklist-intro').textContent
        ).toBe('Saved intro');

        const [first, second, last] = previewItems();
        expect(
            first
                .querySelector('.js-submission-checklist-drag')
                .getAttribute('aria-hidden')
        ).toBe('true');
        // A drawn box before the text, as on the authors' form; not an input
        const box = first.querySelector('.submission-checklist-preview-box');
        expect(box.tagName).toBe('SPAN');
        expect(box.childNodes).toHaveLength(0);
        expect(box.getAttribute('aria-hidden')).toBe('true');
        // Then the text, a button opening its block, named with the visible text (WCAG 2.5.3)
        const edit = box.nextElementSibling;
        expect(edit.tagName).toBe('BUTTON');
        expect(edit.textContent).toBe('Modifier la déclaration 1 : A');
        expect(edit.querySelector('.sr-only').textContent).toBe(
            'Modifier la déclaration 1 : '
        );
        expect(preview().querySelector('input')).toBeNull();
        expect(arrow(second, 'up').getAttribute('aria-label')).toBe(
            'Monter la déclaration 2'
        );
        expect(arrow(second, 'down').getAttribute('aria-label')).toBe(
            'Descendre la déclaration 2'
        );
        expect(arrow(first, 'up').disabled).toBe(true);
        expect(arrow(first, 'down').disabled).toBe(false);
        expect(arrow(last, 'down').disabled).toBe(true);
    });

    test('editor closed without change: the saved list is shown, without controls', () => {
        renderPage(['A', 'B'], { open: false });

        expect(preview().querySelector('li.saved')).not.toBeNull();
        expect(previewItems()).toHaveLength(0);
        expect(
            document.getElementById('submission-checklist-order-help').hidden
        ).toBe(true);
    });

    test('opening then closing the editor without change puts the saved list back', async () => {
        renderPage(['A', 'B'], { open: false });
        const details = document.querySelector('details');

        await setOpen(details, true);
        expect(previewTexts()).toEqual(['A', 'B']);

        await setOpen(details, false);
        expect(preview().querySelector('li.saved')).not.toBeNull();
    });

    test('typing updates the preview, as plain text, and the intro says it is not saved', () => {
        const form = renderPage(['A', 'B']);
        const textarea = rows(form)[1].querySelector('textarea');

        textarea.value = '<b>New</b> text';
        textarea.dispatchEvent(new Event('input', { bubbles: true }));

        expect(previewTexts()).toEqual(['A', '<b>New</b> text']);
        expect(preview().querySelector('b')).toBeNull();
        expect(
            document.getElementById('submission-checklist-intro').textContent
        ).toBe('Preview (not saved)');
    });

    test('changes stay in the preview, without controls, when the editor is closed', async () => {
        const form = renderPage(['A', 'B']);
        const textarea = rows(form)[0].querySelector('textarea');
        textarea.value = 'Changed';
        textarea.dispatchEvent(new Event('input', { bubbles: true }));
        const details = document.querySelector('details');

        await setOpen(details, false);

        expect(previewTexts()).toEqual(['Changed', 'B']);
        expect(preview().querySelector('button')).toBeNull();
        expect(
            previewItems()[0].querySelector('.submission-checklist-preview-box')
        ).not.toBeNull();
    });

    test('a block without English text shows the French one, an empty block its position', () => {
        const form = renderPage(['A']);
        const added = addChecklistRow(form);
        expect(previewTexts()).toEqual(['A', 'Déclaration 2 (vide)']);
        expect(previewItems()[1].classList.contains('is-empty')).toBe(true);

        const french = added.querySelector('textarea[name$="[fr]"]');
        french.value = 'Texte FR';
        french.dispatchEvent(new Event('input', { bubbles: true }));

        expect(previewTexts()).toEqual(['A', 'Texte FR']);
    });

    test('a journal in French only: the preview shows the French texts, an added block has the French text only', () => {
        const form = renderPage(['A FR'], { languages: ['fr'], locale: 'fr' });
        expect(previewTexts()).toEqual(['A FR']);

        const added = addChecklistRow(form);
        expect(added.querySelectorAll('textarea')).toHaveLength(1);
        expect(added.querySelector('textarea').name).toBe('items[1][fr]');

        added.querySelector('textarea').value = 'B FR';
        added
            .querySelector('textarea')
            .dispatchEvent(new Event('input', { bubbles: true }));

        expect(previewTexts()).toEqual(['A FR', 'B FR']);
    });

    test('deleting a block removes it from the preview', () => {
        const form = renderPage(['A', 'B']);

        removeChecklistRow(form, rows(form)[0]);

        expect(previewTexts()).toEqual(['B']);
    });

    test('"down" moves the block in the form, keeps the field names and the focus on the arrow', () => {
        const form = renderPage(['A', 'B', 'C']);

        arrow(previewItems()[0], 'down').click();

        expect(blockTexts(form)).toEqual(['B', 'A', 'C']);
        expect(previewTexts()).toEqual(['B', 'A', 'C']);
        // Posted in the new order, under the same names
        expect(rows(form)[1].querySelector('textarea').name).toBe(
            'items[0][en]'
        );
        expect(
            rows(form)[1].querySelector('.submission-checklist-row-title')
                .textContent
        ).toBe('Déclaration 2');
        expect(document.activeElement).toBe(arrow(previewItems()[1], 'down'));
        expect(form.querySelector('[aria-live]').textContent).toBe(
            'Déplacée en position 2 sur 3'
        );
        expect(hasUnsavedChecklist()).toBe(true);
    });

    test('at an end, the focus goes to the other arrow', () => {
        const form = renderPage(['A', 'B']);

        arrow(previewItems()[1], 'up').click();

        expect(blockTexts(form)).toEqual(['B', 'A']);
        expect(document.activeElement).toBe(arrow(previewItems()[0], 'down'));
    });

    test('statements before data-first-movable have no controls and nothing goes above them', () => {
        const form = renderPage(['M1', 'M2', 'A', 'B'], { firstMovable: 2 });
        const items = previewItems();

        expect(
            items[0].querySelector('.js-submission-checklist-up')
        ).toBeNull();
        expect(
            items[1].querySelector('.js-submission-checklist-drag')
        ).toBeNull();
        expect(arrow(items[2], 'up').disabled).toBe(true);

        moveChecklistRowTo(form, rows(form)[3], 0);

        expect(blockTexts(form)).toEqual(['M1', 'M2', 'B', 'A']);
    });

    describe('drag and drop from the handle', () => {
        /**
         * jsdom computes no layout: each statement is 40px high, from y = 0.
         */
        function mockLayout() {
            previewItems().forEach((item, index) => {
                item.getBoundingClientRect = () => ({
                    top: index * 40,
                    height: 40,
                });
            });
        }

        function pointer(type, target, clientY) {
            target.dispatchEvent(
                new MouseEvent(type, {
                    bubbles: true,
                    cancelable: true,
                    button: 0,
                    clientY,
                })
            );
        }

        test('the statement follows the pointer, a dashed line shows the drop place, release moves it', () => {
            const form = renderPage(['A', 'B', 'C']);
            mockLayout();
            const item = previewItems()[0];

            pointer(
                'pointerdown',
                item.querySelector('.js-submission-checklist-drag'),
                20
            );
            pointer('pointermove', document, 110);

            expect(item.classList.contains('is-dragging')).toBe(true);
            expect(item.style.transform).toBe('translateY(90px)');
            const line = preview().querySelector(
                '.submission-checklist-drop-line'
            );
            expect(line).not.toBeNull();
            expect(line.previousElementSibling).toBe(previewItems()[2]);

            pointer('pointerup', document, 110);

            expect(blockTexts(form)).toEqual(['B', 'C', 'A']);
            expect(previewTexts()).toEqual(['B', 'C', 'A']);
            expect(
                preview().querySelector('.submission-checklist-drop-line')
            ).toBeNull();
        });

        test('a cancelled gesture moves nothing', () => {
            const form = renderPage(['A', 'B', 'C']);
            mockLayout();
            const item = previewItems()[0];

            pointer(
                'pointerdown',
                item.querySelector('.js-submission-checklist-drag'),
                20
            );
            pointer('pointermove', document, 110);
            pointer('pointercancel', document, 110);

            expect(blockTexts(form)).toEqual(['A', 'B', 'C']);
            expect(item.classList.contains('is-dragging')).toBe(false);
            expect(
                preview().querySelector('.submission-checklist-drop-line')
            ).toBeNull();
        });

        test('a click on the handle without moving changes nothing', () => {
            renderPage(['A', 'B']);
            mockLayout();

            pointer(
                'pointerdown',
                previewItems()[0].querySelector(
                    '.js-submission-checklist-drag'
                ),
                20
            );
            pointer('pointerup', document, 20);

            expect(hasUnsavedChecklist()).toBe(false);
        });

        test('the pointer moving afterwards does nothing', () => {
            const form = renderPage(['A', 'B', 'C']);
            mockLayout();

            pointer(
                'pointerdown',
                previewItems()[2].querySelector(
                    '.js-submission-checklist-drag'
                ),
                100
            );
            pointer('pointerup', document, 100);
            pointer('pointermove', document, 0);

            expect(blockTexts(form)).toEqual(['A', 'B', 'C']);
        });
    });

    describe('formatting (Markdown subset)', () => {
        function englishText(row) {
            return row.querySelector('textarea[name$="[en]"]');
        }

        function type(textarea, value) {
            textarea.value = value;
            textarea.dispatchEvent(new Event('input', { bubbles: true }));
        }

        /** Formatting button of a text, as rendered by editor.phtml */
        function formatButton(textarea, format) {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'js-submission-checklist-format';
            button.dataset.format = format;
            button.setAttribute('aria-controls', textarea.id);
            textarea.before(button);
            return button;
        }

        test('bold, italic and links are parsed; escaped marks stay text', () => {
            expect(
                parseChecklistMarkdown('A **b** *i* _i_ [l](https://a.org)')
            ).toEqual([
                { type: 'text', text: 'A ' },
                { type: 'strong', children: [{ type: 'text', text: 'b' }] },
                { type: 'text', text: ' ' },
                { type: 'em', children: [{ type: 'text', text: 'i' }] },
                { type: 'text', text: ' ' },
                { type: 'em', children: [{ type: 'text', text: 'i' }] },
                { type: 'text', text: ' ' },
                {
                    type: 'link',
                    url: 'https://a.org',
                    children: [{ type: 'text', text: 'l' }],
                },
            ]);
            expect(
                checklistMarkdownText('\\*not italic\\* 2 * 3 snake_case_name')
            ).toBe('*not italic* 2 * 3 snake_case_name');
        });

        test('the preview shows bold, italic and links (not clickable inside the button)', () => {
            const form = renderPage(['A']);
            const [row] = rows(form);

            type(
                englishText(row),
                'I accept the **AI policy**, *see* [our rules](https://journal.example.org)'
            );

            const text = previewItems()[0].querySelector(
                '.submission-checklist-preview-text'
            );
            expect(text.querySelector('strong').textContent).toBe('AI policy');
            expect(text.querySelector('em').textContent).toBe('see');
            const link = text.querySelector('.submission-checklist-link');
            expect(link.tagName).toBe('SPAN');
            expect(link.textContent).toBe('our rules');
            expect(text.querySelector('a')).toBeNull();
            expect(text.textContent).toBe(
                'I accept the AI policy, see our rules'
            );
        });

        test('typed HTML and unsafe links stay text in the preview', () => {
            const form = renderPage(['A']);
            const [row] = rows(form);

            type(
                englishText(row),
                '<img src=x onerror="alert(1)"> [click](javascript:alert(1))'
            );

            const text = previewItems()[0].querySelector(
                '.submission-checklist-preview-text'
            );
            expect(text.querySelector('img')).toBeNull();
            expect(text.querySelector('.submission-checklist-link')).toBeNull();
            expect(text.textContent).toBe(
                '<img src=x onerror="alert(1)"> click'
            );
        });

        test('the excerpt of a folded block has no marks', () => {
            const form = renderPage(['A']);
            const [row] = rows(form);

            type(englishText(row), 'The **AI** [policy](https://a.org)');

            expect(
                row.querySelector('.submission-checklist-row-excerpt')
                    .textContent
            ).toBe('— The AI policy');
        });

        test('"Bold" puts ** around the selection, keeps it selected and updates the preview', () => {
            const form = renderPage(['I accept the AI policy']);
            const [row] = rows(form);
            const textarea = englishText(row);
            textarea.setSelectionRange(13, 22);

            formatButton(textarea, 'bold').click();

            expect(textarea.value).toBe('I accept the **AI policy**');
            expect(document.activeElement).toBe(textarea);
            expect(
                textarea.value.slice(
                    textarea.selectionStart,
                    textarea.selectionEnd
                )
            ).toBe('AI policy');
            expect(previewItems()[0].querySelector('strong').textContent).toBe(
                'AI policy'
            );
            expect(hasUnsavedChecklist()).toBe(true);
        });

        test('"Italic" without selection puts the cursor between the marks', () => {
            const form = renderPage(['Text']);
            const textarea = englishText(rows(form)[0]);
            textarea.setSelectionRange(4, 4);

            formatButton(textarea, 'italic').click();

            expect(textarea.value).toBe('Text**');
            expect(textarea.selectionStart).toBe(5);
            expect(textarea.selectionEnd).toBe(5);
        });

        test('"Insert a link" selects https:// so the URL can be typed', () => {
            const form = renderPage(['See our rules']);
            const textarea = englishText(rows(form)[0]);
            textarea.setSelectionRange(4, 13);

            formatButton(textarea, 'link').click();

            expect(textarea.value).toBe('See [our rules](https://)');
            expect(
                textarea.value.slice(
                    textarea.selectionStart,
                    textarea.selectionEnd
                )
            ).toBe('https://');
        });

        test('a button never makes the text longer than the limit: the browser shows why', () => {
            const form = renderPage(['12345678']);
            form.dataset.formatTooLong = 'Not enough room';
            const textarea = englishText(rows(form)[0]);
            textarea.dataset.maxLength = '10';
            textarea.setSelectionRange(0, 8);
            const invalid = jest.fn();
            textarea.addEventListener('invalid', invalid);

            formatButton(textarea, 'bold').click();

            expect(textarea.value).toBe('12345678');
            expect(invalid).toHaveBeenCalled();
            expect(textarea.validationMessage).toBe('Not enough room');
            expect(hasUnsavedChecklist()).toBe(false);

            // Cleared at the next change: "Save" is never blocked
            type(textarea, '1234');
            expect(textarea.validationMessage).toBe('');
        });

        test('each text has a character counter that follows typing and the buttons', () => {
            const form = renderPage(['Text']);
            const textarea = englishText(rows(form)[0]);
            const counter = () =>
                document.getElementById('submission-checklist-1-en-counter');

            expect(counter().textContent).toBe('4 / 2000 caractères');
            expect(
                document.getElementById('submission-checklist-1-fr-counter')
                    .textContent
            ).toBe('0 / 2000 caractères');

            textarea.setSelectionRange(0, 4);
            formatButton(textarea, 'bold').click();
            expect(counter().textContent).toBe('8 / 2000 caractères');
            expect(counter().classList.contains('is-near-limit')).toBe(false);

            type(textarea, 'x'.repeat(1800));
            expect(counter().textContent).toBe('1800 / 2000 caractères');
            expect(counter().classList.contains('is-near-limit')).toBe(true);

            // Line breaks not counted, as on the server
            type(textarea, 'ab\ncd\r\nef');
            expect(counter().textContent).toBe('6 / 2000 caractères');

            // Over the limit (no maxlength): red, refused by the server
            type(textarea, 'x'.repeat(2001));
            expect(counter().classList.contains('is-over-limit')).toBe(true);
        });

        test('a moved block keeps the shared ids of aria-describedby, its own ones are renumbered', () => {
            const form = renderPage(['A', 'B']);

            moveChecklistRowTo(form, rows(form)[0], 1);

            expect(
                englishText(rows(form)[1]).getAttribute('aria-describedby')
            ).toBe(
                'submission-checklist-format-help submission-checklist-2-en-counter'
            );
            expect(
                rows(form)[1].querySelector('.submission-checklist-counter').id
            ).toBe('submission-checklist-2-en-counter');
        });

        test('"Insert a link" without selection puts the cursor between the brackets', () => {
            const form = renderPage(['See ']);
            const textarea = englishText(rows(form)[0]);
            textarea.setSelectionRange(4, 4);

            formatButton(textarea, 'link').click();

            expect(textarea.value).toBe('See [](https://)');
            expect(textarea.selectionStart).toBe(5);
        });
    });

    describe('folded blocks (Bootstrap 3 collapse)', () => {
        /**
         * What the data-api of Bootstrap 3.2.0 does on a click on [data-toggle="collapse"],
         * without the animation: "collapsed" on the button, "in" on the body. jsdom has neither
         * jQuery nor Bootstrap.
         */
        function fakeBootstrapCollapse(event) {
            const button = event.target.closest('[data-toggle="collapse"]');
            const target =
                button && document.querySelector(button.dataset.target);
            if (target) {
                button.classList.toggle(
                    'collapsed',
                    target.classList.contains('in')
                );
                target.classList.toggle('in');
            }
        }

        beforeEach(() =>
            document.addEventListener('click', fakeBootstrapCollapse)
        );
        afterEach(() =>
            document.removeEventListener('click', fakeBootstrapCollapse)
        );

        // The MutationObserver that syncs aria-expanded runs after the current task
        const observed = () => new Promise(resolve => setTimeout(resolve, 0));

        function body(row) {
            return row.querySelector('.panel-body');
        }

        function toggle(row) {
            return row.querySelector('.js-submission-checklist-toggle');
        }

        function isOpen(row) {
            return body(row).classList.contains('in');
        }

        test('blocks start folded, the bar shows the title and the start of the text', () => {
            const form = renderPage(['First text', 'Second text']);
            const [first] = rows(form);

            expect(
                first.querySelector('.submission-checklist-row-bar').hidden
            ).toBe(false);
            expect(
                first.querySelector('legend').classList.contains('sr-only')
            ).toBe(true);
            // Bootstrap classes: folded body, button marked "collapsed" (chevron turned by the CSS)
            expect(body(first).classList.contains('collapse')).toBe(true);
            expect(isOpen(first)).toBe(false);
            expect(toggle(first).classList.contains('collapsed')).toBe(true);
            expect(toggle(first).getAttribute('aria-expanded')).toBe('false');
            expect(first.classList.contains('is-collapsed')).toBe(true);
            expect(toggle(first).textContent.replace(/\s+/g, ' ').trim()).toBe(
                'Déclaration 1 — First text'
            );
            // Folding changes nothing to save
            expect(hasUnsavedChecklist()).toBe(false);
        });

        test('Bootstrap opens and closes the block, aria-expanded follows', async () => {
            const form = renderPage(['A']);
            const [row] = rows(form);

            toggle(row).click();
            await observed();
            expect(isOpen(row)).toBe(true);
            expect(toggle(row).getAttribute('aria-expanded')).toBe('true');
            expect(row.classList.contains('is-collapsed')).toBe(false);

            toggle(row).click();
            await observed();
            expect(isOpen(row)).toBe(false);
            expect(toggle(row).getAttribute('aria-expanded')).toBe('false');
            expect(hasUnsavedChecklist()).toBe(false);
        });

        test('a block with errors starts open, the others folded', () => {
            const form = renderPage(['A', 'B'], {
                invalid: [1],
                refused: true,
            });

            expect(rows(form).map(isOpen)).toEqual([false, true]);
            expect(toggle(rows(form)[1]).getAttribute('aria-expanded')).toBe(
                'true'
            );
        });

        test('a list refused without row error opens every block', () => {
            const form = renderPage(['A', 'B'], { refused: true });

            expect(rows(form).map(isOpen)).toEqual([true, true]);
        });

        test('a block added with "+" is open, focused on its text', () => {
            const form = renderPage(['A']);

            const added = addChecklistRow(form);

            expect(isOpen(added)).toBe(true);
            expect(toggle(added).classList.contains('collapsed')).toBe(false);
            expect(document.activeElement).toBe(
                added.querySelector('textarea')
            );
        });

        test('typing updates the start of the text in the bar', () => {
            const form = renderPage(['A']);
            const [row] = rows(form);
            const textarea = row.querySelector('textarea');

            textarea.value = 'New text';
            textarea.dispatchEvent(new Event('input', { bubbles: true }));

            expect(
                row.querySelector('.submission-checklist-row-excerpt')
                    .textContent
            ).toBe('— New text');
        });

        test('a click on a statement of the preview opens its block through Bootstrap and focuses its text', async () => {
            const form = renderPage(['A', 'B']);
            const second = rows(form)[1];

            previewItems()[1]
                .querySelector('.js-submission-checklist-edit')
                .click();
            await observed();

            expect(isOpen(second)).toBe(true);
            expect(toggle(second).getAttribute('aria-expanded')).toBe('true');
            expect(document.activeElement).toBe(
                second.querySelector('textarea[name$="[en]"]')
            );
        });

        test('a click on the statement of an open block leaves it open', () => {
            const form = renderPage(['A'], { refused: true });
            const [row] = rows(form);

            previewItems()[0]
                .querySelector('.js-submission-checklist-edit')
                .click();

            expect(isOpen(row)).toBe(true);
        });

        test('a moved block keeps its state, its button points to its renumbered body', () => {
            const form = renderPage(['A', 'B']);
            toggle(rows(form)[0]).click();

            moveChecklistRowTo(form, rows(form)[0], 1);

            const moved = rows(form)[1];
            expect(isOpen(moved)).toBe(true);
            expect(body(moved).id).toBe('submission-checklist-2-body');
            expect(toggle(moved).getAttribute('aria-controls')).toBe(
                'submission-checklist-2-body'
            );
            // Bootstrap finds the body through data-target
            expect(toggle(moved).dataset.target).toBe(
                '#submission-checklist-2-body'
            );
            expect(
                toggle(moved).querySelector('.submission-checklist-row-title')
                    .textContent
            ).toBe('Déclaration 2');
            expect(moved.querySelector('legend').textContent).toBe(
                'Déclaration 2'
            );
        });
    });
});

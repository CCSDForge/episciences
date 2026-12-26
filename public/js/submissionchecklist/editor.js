/**
 * Submission checklist editor (/submissionchecklist): "+" adds a checkbox block, "Delete" removes
 * one, even the last one: a list saved empty makes the journal use the default list again
 * (SubmissionchecklistController). Nothing is saved before the form is submitted.
 *
 * The form (.submission-checklist-editor) holds the blocks (.submission-checklist-row) and a
 * <template> whose placeholders __INDEX__ (field names) and __POSITION__ (legend, ids) are
 * replaced here. data-max-items: limit of blocks; data-legend / data-remove-label: translated
 * texts with __POSITION__, used to renumber the blocks after a deletion.
 * Unsaved changes (typing, "+", "Delete", a move, or a list refused with errors: data-unsaved)
 * make the browser ask before leaving the page; "Save" and "Cancel" leave without asking.
 *
 * Folding: each block has a bar (shown here) with a fold / unfold button, holding the title and the
 * start of the text, and "Delete". Blocks start folded, except those with errors (or every block
 * of a list refused without row error); a block added with "+" starts open. Folding changes
 * nothing to save: folded fields stay in the form. Without JavaScript every block stays open.
 *
 * Preview (data-preview: id of the list of index.phtml): while the editor is open, the list is
 * rebuilt from the blocks at each change, with a drag handle and up / down arrows on each
 * statement ("Statement N (empty)" for a block without text, so that it can still be placed).
 * Moving a statement there moves its block in the form: the order of the blocks is the
 * order posted, so the order saved. data-first-movable (default 0): statements before this
 * position cannot move.
 * Vanilla JS, no dependency.
 */

const SUBMISSION_CHECKLIST_ROW = '.submission-checklist-row';
// Position part of the ids of a block ("submission-checklist-3-en"), not the ids shared by every
// block ("submission-checklist-format-help")
const SUBMISSION_CHECKLIST_ID = /^submission-checklist-(?:\d+|__POSITION__)-/;

/** Unsaved changes: typed text, added, removed or moved block, list refused with errors */
function markChecklistUnsaved(form) {
    form.dataset.unsaved = '1';
    getChecklistRows(form).forEach(row => updateChecklistRowExcerpt(form, row));
    renderChecklistPreview(form);
}

function hasUnsavedChecklist(root = document) {
    return Array.from(
        root.querySelectorAll('.submission-checklist-editor')
    ).some(form => form.dataset.unsaved === '1');
}

/**
 * beforeunload: the browser shows its own "Leave page?" dialog (its text cannot be changed).
 */
function onChecklistBeforeUnload(event, root = document) {
    if (!hasUnsavedChecklist(root)) {
        return;
    }
    event.preventDefault();
    // Older browsers need returnValue set
    event.returnValue = '';
}

function getChecklistRows(form) {
    return Array.from(
        form.querySelectorAll(
            `.submission-checklist-rows > ${SUBMISSION_CHECKLIST_ROW}`
        )
    );
}

function canAddChecklistRow(form) {
    const max = parseInt(form.dataset.maxItems || '0', 10);
    return getChecklistRows(form).length < max;
}

/**
 * Next free index of the field names (items[i][...]): an index is never reused, so two blocks
 * never share their fields.
 */
function nextChecklistIndex(form) {
    let next = 0;
    form.querySelectorAll('input[name$="[key]"]').forEach(input => {
        const match = /^items\[(\d+)\]/.exec(input.name);
        if (match) {
            next = Math.max(next, parseInt(match[1], 10) + 1);
        }
    });
    return next;
}

/**
 * "+" disabled at the limit. "Delete" is always available: removing every block, then saving,
 * goes back to the default list.
 */
function updateChecklistButtons(form) {
    const addButton = form.querySelector('.js-submission-checklist-add');
    if (addButton) {
        addButton.disabled = !canAddChecklistRow(form);
    }

    getChecklistRows(form).forEach(row => {
        const removeButton = row.querySelector(
            '.js-submission-checklist-remove'
        );
        if (removeButton) {
            removeButton.hidden = false;
        }
    });
}

/**
 * Position-dependent texts and ids of one block: legend, ids of the fields and their labels,
 * aria references, label of the "Delete" button.
 */
function renumberChecklistRow(form, row, position) {
    const newPrefix = `submission-checklist-${position}-`;
    // The titles only (legend and fold button), not what is around them
    const titles = row.querySelectorAll('.submission-checklist-row-title');
    const targets = titles.length ? titles : row.querySelectorAll('legend');
    if (form.dataset.legend) {
        targets.forEach(title => {
            title.textContent = form.dataset.legend.replace(
                '__POSITION__',
                position
            );
        });
    }

    const attributes = ['id', 'for', 'aria-describedby', 'aria-controls'];
    row.querySelectorAll(
        attributes.map(attribute => `[${attribute}]`).join(', ')
    ).forEach(element => {
        attributes.forEach(attribute => {
            const value = element.getAttribute(attribute);
            if (value) {
                // aria-describedby is a list of ids: each one renumbered on its own
                element.setAttribute(
                    attribute,
                    value
                        .split(' ')
                        .map(id =>
                            id.replace(SUBMISSION_CHECKLIST_ID, newPrefix)
                        )
                        .join(' ')
                );
            }
        });
    });

    // Bootstrap finds the body of the fold button through data-target
    const toggle = row.querySelector('.js-submission-checklist-toggle');
    if (toggle?.hasAttribute('aria-controls')) {
        toggle.dataset.target = `#${toggle.getAttribute('aria-controls')}`;
    }

    const removeButton = row.querySelector('.js-submission-checklist-remove');
    if (removeButton && form.dataset.removeLabel) {
        removeButton.setAttribute(
            'aria-label',
            form.dataset.removeLabel.replace('__POSITION__', position)
        );
    }
}

function renumberChecklistRows(form) {
    getChecklistRows(form).forEach((row, index) =>
        renumberChecklistRow(form, row, index + 1)
    );
}

/**
 * Adds an empty block at the end and focuses its English text.
 * @returns {HTMLElement|null} the new block, null at the limit
 */
function addChecklistRow(form) {
    const template = form.querySelector('.submission-checklist-row-template');
    const container = form.querySelector('.submission-checklist-rows');
    if (!template || !container || !canAddChecklistRow(form)) {
        return null;
    }

    // Placeholders are numbers: no user text goes through innerHTML
    const html = template.innerHTML
        .replace(/__INDEX__/g, String(nextChecklistIndex(form)))
        .replace(/__POSITION__/g, String(getChecklistRows(form).length + 1));
    container.insertAdjacentHTML('beforeend', html);

    const row = container.lastElementChild;
    showChecklistFormatButtons(row);
    updateChecklistCounters(form, row);
    // A new block is there to be filled: open
    enableChecklistRowFolding(form, row, true);
    markChecklistUnsaved(form);
    updateChecklistButtons(form);
    row.querySelector('textarea')?.focus();
    return row;
}

/**
 * Removes a block, renumbers the others and moves the focus to the "+" button.
 * @returns {boolean} whether the block was removed
 */
function removeChecklistRow(form, row) {
    if (!row || !getChecklistRows(form).includes(row)) {
        return false;
    }

    row.remove();
    markChecklistUnsaved(form);
    renumberChecklistRows(form);
    updateChecklistButtons(form);
    form.querySelector('.js-submission-checklist-add')?.focus();
    return true;
}

/** Pending action of each confirmation dialog: what to do on confirm, where to put the focus back */
const pendingChecklistConfirmations = new WeakMap();

function checklistRowHasText(row) {
    return Array.from(row.querySelectorAll('textarea')).some(
        textarea => textarea.value.trim() !== ''
    );
}

/**
 * Opens the confirmation dialog of the page; calls onConfirm when the manager confirms.
 * Uses window.confirm() without <dialog> support.
 */
function askChecklistConfirmation(
    dialog,
    { message, onConfirm, returnFocus = null }
) {
    if (!dialog || typeof dialog.showModal !== 'function') {
        if (window.confirm(message)) {
            onConfirm();
        }
        return;
    }

    dialog.querySelector('.submission-checklist-confirm-message').textContent =
        message;
    pendingChecklistConfirmations.set(dialog, { onConfirm, returnFocus });
    dialog.returnValue = '';
    dialog.showModal();
    // Safer default: Enter on the focused button cancels
    dialog.querySelector('.js-submission-checklist-confirm-cancel')?.focus();
}

/**
 * Asks before removing a block; calls onConfirm when the manager confirms.
 */
// Start of the text in the confirmation message: about the excerpt of a folded block
const CHECKLIST_CONFIRM_TEXT_LENGTH = 60;

/** Start of the text of a block, without marks, cut at a word with "…" ("I acknowledge that…") */
function checklistRowStart(form, row) {
    const text = checklistMarkdownText(checklistPreviewText(form, row))
        .replace(/\s+/g, ' ')
        .trim();
    const chars = Array.from(text);
    if (chars.length <= CHECKLIST_CONFIRM_TEXT_LENGTH) {
        return text;
    }
    const cut = chars.slice(0, CHECKLIST_CONFIRM_TEXT_LENGTH).join('');
    const space = cut.lastIndexOf(' ');
    return `${(space > 0 ? cut.slice(0, space) : cut).replace(/[\s,;:.]+$/, '')}…`;
}

/**
 * Asks before removing a block: its position and the start of its text, so the manager knows which
 * statement goes (the block itself is behind the dialog). Shown with textContent: never HTML.
 */
function askChecklistRowRemoval(form, row, onConfirm, returnFocus = null) {
    const position = getChecklistRows(form).indexOf(row) + 1;
    const message = (form.dataset.removeConfirm || '')
        .replace('__POSITION__', String(position))
        // replacer function: "$" sequences of the manager's text ($$, $&, $') are not patterns
        .replace('__TEXT__', () => checklistRowStart(form, row));
    askChecklistConfirmation(
        document.getElementById(form.dataset.confirmDialog || ''),
        { message, onConfirm, returnFocus }
    );
}

/**
 * Buttons of the confirmation dialog, bound once. Closing it (buttons, Escape) runs the pending
 * action only after the confirm button; otherwise the focus goes back to the button that opened it.
 */
function initChecklistConfirmDialog(dialog) {
    if (!dialog || dialog.dataset.checklistConfirmReady) {
        return;
    }
    dialog.dataset.checklistConfirmReady = '1';

    dialog
        .querySelector('.js-submission-checklist-confirm-ok')
        ?.addEventListener('click', () => dialog.close('confirm'));
    dialog
        .querySelector('.js-submission-checklist-confirm-cancel')
        ?.addEventListener('click', () => dialog.close('cancel'));

    dialog.addEventListener('close', () => {
        const pending = pendingChecklistConfirmations.get(dialog);
        pendingChecklistConfirmations.delete(dialog);
        if (!pending) {
            return;
        }
        if (dialog.returnValue === 'confirm') {
            pending.onConfirm();
        } else {
            pending.returnFocus?.focus();
        }
    });
}

/**
 * Click on a "Delete" button: a block holding text is removed after confirmation, an empty block
 * (e.g. added by mistake with "+") at once.
 */
function onChecklistRemoveClick(form, removeButton) {
    const row = removeButton.closest(SUBMISSION_CHECKLIST_ROW);
    if (!row) {
        return;
    }

    const remove = () => removeChecklistRow(form, row);
    if (!checklistRowHasText(row) || !form.dataset.removeConfirm) {
        remove();
        return;
    }
    askChecklistRowRemoval(form, row, remove, removeButton);
}

// ---------------------------------------------------------------------------------------------
// Folding of the blocks: Bootstrap 3 collapse, as the other collapsible panels of the site
// (data-toggle="collapse" on the fold button, classes "collapse" / "in" on the body; Bootstrap
// opens, closes and animates). Here only what Bootstrap 3.2.0 does not do: the first state (open
// when the block has errors), aria-expanded and the "is-collapsed" class of the block.
// ---------------------------------------------------------------------------------------------

function checklistRowBody(row) {
    return row.querySelector('.panel-body');
}

function checklistRowToggle(row) {
    return row.querySelector('.js-submission-checklist-toggle');
}

function isChecklistRowOpen(row) {
    return checklistRowBody(row)?.classList.contains('in') ?? true;
}

/**
 * Button state from the "collapsed" class that Bootstrap puts on it (aria-expanded is not
 * handled by Bootstrap 3.2.0), and class of the block (style of a folded block)
 */
function syncChecklistToggle(toggle) {
    const open = !toggle.classList.contains('collapsed');
    toggle.setAttribute('aria-expanded', String(open));
    toggle
        .closest(SUBMISSION_CHECKLIST_ROW)
        ?.classList.toggle('is-collapsed', !open);
}

/** First state of a block, set without animation (page load, block added with "+") */
function setChecklistRowOpen(row, open) {
    const toggle = checklistRowToggle(row);
    const body = checklistRowBody(row);
    if (!toggle || !body) {
        return;
    }
    body.classList.add('collapse');
    body.classList.toggle('in', open);
    toggle.classList.toggle('collapsed', !open);
    syncChecklistToggle(toggle);
}

/** Start of the text in the fold button ("— I confirm…"), cut by the CSS */
function updateChecklistRowExcerpt(form, row) {
    const excerpt = row.querySelector('.submission-checklist-row-excerpt');
    if (!excerpt) {
        return;
    }
    const text = checklistMarkdownText(checklistPreviewText(form, row));
    excerpt.textContent = text ? `— ${text}` : '';
}

/**
 * Shows the bar of a block (JavaScript is there): the legend is kept for screen readers only, the
 * fold button shows the title instead. Without JavaScript the body has no "collapse" class: every
 * block stays open.
 */
function enableChecklistRowFolding(form, row, open) {
    const bar = row.querySelector('.submission-checklist-row-bar');
    if (!bar) {
        return;
    }
    bar.hidden = false;
    const legend = row.querySelector('legend');
    if (legend) {
        legend.classList.add('sr-only');
    }
    updateChecklistRowExcerpt(form, row);
    setChecklistRowOpen(row, open);
}

function checklistRowHasError(row) {
    return row.querySelector('[aria-invalid="true"]') !== null;
}

/**
 * Bootstrap toggles the "collapsed" class of the fold buttons: one observer per form keeps
 * aria-expanded in step (also for the blocks added later)
 */
function observeChecklistToggles(form) {
    if (typeof MutationObserver !== 'function') {
        return;
    }
    new MutationObserver(mutations =>
        mutations
            .map(mutation => mutation.target)
            .filter(target =>
                target.classList?.contains('js-submission-checklist-toggle')
            )
            .forEach(syncChecklistToggle)
    ).observe(form, {
        subtree: true,
        attributes: true,
        attributeFilter: ['class'],
    });
}

/**
 * First state: folded, except the blocks with errors. A list refused with errors about the whole
 * list only (e.g. expired page): every block open, the manager is asked to check the texts.
 */
function initChecklistRowFolding(form) {
    const rows = getChecklistRows(form);
    const openAll =
        form.dataset.unsaved === '1' && !rows.some(checklistRowHasError);
    rows.forEach(row =>
        enableChecklistRowFolding(
            form,
            row,
            openAll || checklistRowHasError(row)
        )
    );
    observeChecklistToggles(form);
}

/**
 * Click on a statement of the preview: its block opens (click on its Bootstrap fold button, the
 * way the site opens a rating panel from the URL hash), the cursor goes to its text
 */
function openChecklistRowForEditing(form, row) {
    if (!isChecklistRowOpen(row)) {
        checklistRowToggle(row)?.click();
    }
    const locale = form.dataset.locale === 'fr' ? 'fr' : 'en';
    const textarea =
        row.querySelector(`textarea[name$="[${locale}]"]`) ||
        row.querySelector('textarea');
    if (textarea) {
        textarea.focus();
    }
}

// ---------------------------------------------------------------------------------------------
// Formatting: the texts are a Markdown subset (**bold**, *italic*, [link](https://...)), rendered
// on the server by ChecklistLabelRenderer. Here: the buttons above each text, and a small parser of
// the same subset for the preview and the excerpts. The parser builds DOM nodes: what the manager
// typed is never parsed as HTML.
// ---------------------------------------------------------------------------------------------

const CHECKLIST_MARKDOWN_MAX_DEPTH = 5;
// "\*" keeps a "*": escaped punctuation is hidden in the private use area while parsing
const CHECKLIST_ESCAPE_OFFSET = 0xe000;
const CHECKLIST_MARKDOWN_RULES = [
    {
        type: 'link',
        // URL: balanced parentheses allowed, as in CommonMark ("javascript:alert(1)")
        pattern:
            /\[([^\]]+)\]\(\s*<?((?:[^\s<>()]|\([^\s<>()]*\))+)>?(?:\s+"[^"]*")?\s*\)/,
    },
    { type: 'strongEm', pattern: /\*\*\*(?=\S)([\s\S]+?)\*\*\*/ },
    { type: 'strong', pattern: /\*\*(?=\S)([\s\S]+?)\*\*/ },
    { type: 'strong', pattern: /__(?=\S)([\s\S]+?)__/ },
    { type: 'em', pattern: /\*(?=[^\s*])([^*]+?)\*/ },
    { type: 'em', pattern: /(?<![\w])_(?=\S)([^_]+?)_(?![\w])/ },
];

function hideChecklistEscapes(text) {
    return text.replace(/\\([!-/:-@[-`{-~])/g, (match, char) =>
        String.fromCharCode(CHECKLIST_ESCAPE_OFFSET + char.charCodeAt(0))
    );
}

function restoreChecklistEscapes(text) {
    return text.replace(/[\uE000-\uE07F]/g, char =>
        String.fromCharCode(char.charCodeAt(0) - CHECKLIST_ESCAPE_OFFSET)
    );
}

/** First mark of the text: {rule, match}, null when there is none */
function firstChecklistMark(text) {
    let first = null;
    CHECKLIST_MARKDOWN_RULES.forEach(rule => {
        const match = rule.pattern.exec(text);
        if (match && (!first || match.index < first.match.index)) {
            first = { rule, match };
        }
    });
    return first;
}

function checklistMarkNode(rule, match, depth) {
    if (rule.type === 'link') {
        return {
            type: 'link',
            url: restoreChecklistEscapes(match[2]),
            children: parseChecklistMarks(match[1], depth + 1),
        };
    }
    const children = parseChecklistMarks(match[1], depth + 1);
    if (rule.type === 'strongEm') {
        return {
            type: 'em',
            children: [{ type: 'strong', children }],
        };
    }
    return { type: rule.type, children };
}

/** Tree of the text: [{type: 'text', text} | {type: 'strong' | 'em', children} | {type: 'link', url, children}] */
function parseChecklistMarks(text, depth) {
    const nodes = [];
    let rest = text;
    let mark =
        depth < CHECKLIST_MARKDOWN_MAX_DEPTH ? firstChecklistMark(rest) : null;
    while (mark) {
        if (mark.match.index > 0) {
            nodes.push({ type: 'text', text: rest.slice(0, mark.match.index) });
        }
        nodes.push(checklistMarkNode(mark.rule, mark.match, depth));
        rest = rest.slice(mark.match.index + mark.match[0].length);
        mark = firstChecklistMark(rest);
    }
    if (rest !== '') {
        nodes.push({ type: 'text', text: rest });
    }
    return nodes.map(node =>
        node.type === 'text'
            ? { type: 'text', text: restoreChecklistEscapes(node.text) }
            : node
    );
}

function parseChecklistMarkdown(markdown) {
    return parseChecklistMarks(hideChecklistEscapes(markdown), 0);
}

/** Same rule as ChecklistLabelRenderer::isAllowedUrl(): absolute http(s) URL */
function isAllowedChecklistUrl(url) {
    return /^https?:\/\/[^\s/?#]+/i.test(url);
}

/**
 * Appends the formatted text to an element. Links are shown (underlined) but not clickable: the
 * statements of the preview are buttons, and a link cannot be inside a button.
 */
function appendChecklistMarkdown(parent, nodes) {
    nodes.forEach(node => {
        if (node.type === 'text') {
            parent.append(document.createTextNode(node.text));
            return;
        }
        if (node.type === 'link' && !isAllowedChecklistUrl(node.url)) {
            // Refused by the server: shown as text
            appendChecklistMarkdown(parent, node.children);
            return;
        }
        const element = document.createElement(
            node.type === 'link' ? 'span' : node.type
        );
        if (node.type === 'link') {
            element.className = 'submission-checklist-link';
        }
        appendChecklistMarkdown(element, node.children);
        parent.append(element);
    });
}

/** Text without its marks ("**AI policy**" => "AI policy"), for the excerpts */
function checklistMarkdownText(markdown) {
    const flatten = nodes =>
        nodes
            .map(node =>
                node.type === 'text' ? node.text : flatten(node.children)
            )
            .join('');
    return flatten(parseChecklistMarkdown(markdown));
}

/** Marks put around the selection by each button; the link one selects "https://" to type the URL */
function checklistFormatEdit(format, selected) {
    if (format === 'link') {
        const replacement = `[${selected}](https://)`;
        // Nothing selected: the cursor goes between the brackets, to type the text of the link
        const from = selected ? selected.length + 3 : 1;
        const to = selected ? from + 'https://'.length : 1;
        return { replacement, from, to };
    }
    const mark = format === 'bold' ? '**' : '*';
    return {
        replacement: `${mark}${selected}${mark}`,
        from: mark.length,
        to: mark.length + selected.length,
    };
}

/**
 * Click on a formatting button: marks around the selection of its text, focus back in the text,
 * "input" sent (preview, excerpt and unsaved state follow).
 */
function applyChecklistFormat(button) {
    const textarea = document.getElementById(
        button.getAttribute('aria-controls') || ''
    );
    if (
        !textarea ||
        !['bold', 'italic', 'link'].includes(button.dataset.format)
    ) {
        return;
    }
    const start = textarea.selectionStart;
    const end = textarea.selectionEnd;
    const edit = checklistFormatEdit(
        button.dataset.format,
        textarea.value.slice(start, end)
    );
    textarea.focus();
    const max = checklistMaxLength(textarea);
    const value =
        textarea.value.slice(0, start) +
        edit.replacement +
        textarea.value.slice(end);
    if (max > 0 && checklistTextLength(value) > max) {
        reportChecklistTextTooLong(
            textarea,
            textarea.closest('form')?.dataset.formatTooLong
        );
        return;
    }
    textarea.setRangeText(edit.replacement, start, end, 'end');
    textarea.setSelectionRange(start + edit.from, start + edit.to);
    textarea.dispatchEvent(new Event('input', { bubbles: true }));
}

/**
 * No room left for the marks of a button: the browser shows the message next to the text (and
 * screen readers read it); cleared as soon as the text changes or loses the focus, so it never
 * blocks "Save". Typing and pasting are not stopped at the limit: the counter turns red and the
 * server refuses the text.
 */
function reportChecklistTextTooLong(textarea, message) {
    textarea.setCustomValidity(message || '');
    textarea.reportValidity();
    const clear = () => textarea.setCustomValidity('');
    textarea.addEventListener('input', clear, { once: true });
    textarea.addEventListener('blur', clear, { once: true });
}

// Counter turns to a warning from this share of the limit
const CHECKLIST_COUNTER_WARNING = 0.9;

/**
 * Length checked by the server (ChecklistValidator::textLength()): characters (code points, as
 * mb_strlen), marks included, line breaks not counted.
 */
function checklistTextLength(text) {
    return Array.from(text.replace(/\r\n|\r|\n/g, '')).length;
}

/** Limit of a text (data-max-length; no maxlength attribute, it would count line breaks) */
function checklistMaxLength(textarea) {
    return Number(textarea.dataset.maxLength) || 0;
}

/**
 * Character counter under a text, for example "452 / 2000 characters". Not a live region (it would be
 * read at each key); read with the text (aria-describedby) when it gets the focus. From 90% of the
 * limit it turns orange; over the limit it turns red: the server refuses the text ("The English text
 * is too long" / "The French text is too long").
 */
function updateChecklistCounter(form, textarea) {
    const counter = document.getElementById(`${textarea.id}-counter`);
    const max = checklistMaxLength(textarea);
    if (!counter || !form.dataset.counter || max <= 0) {
        return;
    }
    const count = checklistTextLength(textarea.value);
    counter.textContent = form.dataset.counter
        .replace('__COUNT__', String(count))
        .replace('__MAX__', String(max));
    counter.classList.toggle(
        'is-near-limit',
        count >= max * CHECKLIST_COUNTER_WARNING && count <= max
    );
    counter.classList.toggle('is-over-limit', count > max);
}

/**
 * The text grows with its content (up to the max-height of the CSS, then it scrolls). Browsers
 * with CSS "field-sizing: content" do it alone; the others get the height of the content here.
 * A folded block has no height: computed again when its text gets the focus.
 */
function autosizeChecklistText(textarea) {
    if (
        window.CSS?.supports?.('field-sizing', 'content') ||
        textarea.offsetParent === null
    ) {
        return;
    }
    textarea.style.height = 'auto';
    const border = textarea.offsetHeight - textarea.clientHeight;
    textarea.style.height = `${textarea.scrollHeight + border}px`;
}

function updateChecklistCounters(form, row) {
    row.querySelectorAll('textarea').forEach(textarea => {
        updateChecklistCounter(form, textarea);
        autosizeChecklistText(textarea);
    });
}

/** The buttons need JavaScript: hidden in the HTML */
function showChecklistFormatButtons(row) {
    row.querySelectorAll('.submission-checklist-format').forEach(group => {
        group.hidden = false;
    });
}

// ---------------------------------------------------------------------------------------------
// Preview list: what authors will see, and where the order is changed
// ---------------------------------------------------------------------------------------------

const SUBMISSION_CHECKLIST_PREVIEW_ITEM = 'submission-checklist-preview-item';

/** Server-rendered items of each preview list, put back when the editor closes without change */
const savedChecklistPreviews = new WeakMap();

function getChecklistPreview(form) {
    return document.getElementById(form.dataset.preview || '');
}

function firstMovableChecklistIndex(form) {
    return parseInt(form.dataset.firstMovable || '0', 10) || 0;
}

/** Index of the field names of a block (items[i]): stable while the blocks move */
function checklistFieldIndex(row) {
    const input = row.querySelector('input[name$="[key]"]');
    const match = /^items\[(\d+)\]/.exec(input ? input.name : '');
    return match ? match[1] : '';
}

function checklistRowByFieldIndex(form, fieldIndex) {
    return (
        getChecklistRows(form).find(
            row => checklistFieldIndex(row) === fieldIndex
        ) || null
    );
}

function isChecklistEditorOpen(form) {
    const details = form.closest('details');
    return !details || details.open;
}

/**
 * Text authors will see: the UI language, else the other one ('' for a block without text).
 */
function checklistPreviewText(form, row) {
    const locale = form.dataset.locale === 'fr' ? 'fr' : 'en';
    const other = locale === 'fr' ? 'en' : 'fr';
    const text = language => {
        const textarea = row.querySelector(`textarea[name$="[${language}]"]`);
        return textarea ? textarea.value.trim() : '';
    };
    return text(locale) || text(other);
}

function createChecklistMoveButton(form, direction, position, disabled) {
    const button = document.createElement('button');
    button.type = 'button';
    button.className = `btn btn-default btn-sm submission-checklist-move js-submission-checklist-${direction}`;
    button.disabled = disabled;
    const label =
        direction === 'up' ? form.dataset.upLabel : form.dataset.downLabel;
    button.setAttribute(
        'aria-label',
        (label || '').replace('__POSITION__', String(position))
    );
    const icon = document.createElement('i');
    icon.className = `fa-solid fa-chevron-${direction}`;
    icon.setAttribute('aria-hidden', 'true');
    button.append(icon);
    return button;
}

/** Drag handle: mouse and touch only (aria-hidden); the keyboard uses the arrows */
function createChecklistDragHandle() {
    const handle = document.createElement('span');
    handle.className = 'submission-checklist-drag js-submission-checklist-drag';
    handle.setAttribute('aria-hidden', 'true');
    // Same icon as the other reorderable lists (volumes, sections, review grids, website menu)
    const icon = document.createElement('span');
    icon.className = 'glyphicon glyphicon-move';
    handle.append(icon);
    return handle;
}

/**
 * Box drawn before each statement, as on the authors' form. An icon, not an input: nothing to
 * tick here, and no extra tab stop or "checkbox" announced by screen readers.
 */
function createChecklistPreviewBox() {
    const box = document.createElement('span');
    box.className = 'submission-checklist-preview-box';
    box.setAttribute('aria-hidden', 'true');
    return box;
}

/**
 * Text of a statement in the preview. Editor open: a button opening its block, named "Edit
 * statement N: <text>" (the visible text is part of the name, WCAG 2.5.3).
 */
function createChecklistPreviewText(form, row, position, interactive) {
    const text = document.createElement('span');
    text.className = 'submission-checklist-preview-text';
    const markdown = checklistPreviewText(form, row);
    if (markdown) {
        appendChecklistMarkdown(text, parseChecklistMarkdown(markdown));
    } else {
        text.textContent = (form.dataset.emptyLabel || '').replace(
            '__POSITION__',
            String(position)
        );
    }
    if (!interactive) {
        return text;
    }

    const button = document.createElement('button');
    button.type = 'button';
    button.className =
        'submission-checklist-preview-edit js-submission-checklist-edit';
    const hint = document.createElement('span');
    hint.className = 'sr-only';
    hint.textContent = `${(form.dataset.editLabel || '').replace('__POSITION__', String(position))} `;
    button.append(hint, text);
    return button;
}

/**
 * One statement of the preview. Text built as DOM nodes (appendChecklistMarkdown()): what the
 * manager typed is never parsed as HTML.
 */
function createChecklistPreviewItem(form, row, index, total, interactive) {
    const position = index + 1;
    const item = document.createElement('li');
    item.className = SUBMISSION_CHECKLIST_PREVIEW_ITEM;
    item.dataset.index = checklistFieldIndex(row);

    const text = createChecklistPreviewText(form, row, position, interactive);
    if (checklistPreviewText(form, row) === '') {
        item.classList.add('is-empty');
    }

    const first = firstMovableChecklistIndex(form);
    if (!interactive || index < first) {
        item.append(createChecklistPreviewBox(), text);
        return item;
    }

    item.append(
        createChecklistDragHandle(),
        createChecklistPreviewBox(),
        text,
        createChecklistMoveButton(form, 'up', position, index <= first),
        createChecklistMoveButton(form, 'down', position, position >= total)
    );
    return item;
}

/** Intro of the list: "Preview of your changes (not saved yet)" while something is unsaved */
function updateChecklistPreviewIntro(form, preview) {
    const intro = document.getElementById(preview.dataset.intro || '');
    if (!intro || !intro.dataset.previewText) {
        return;
    }
    if (intro.dataset.savedText === undefined) {
        intro.dataset.savedText = intro.textContent;
    }
    intro.textContent =
        form.dataset.unsaved === '1'
            ? intro.dataset.previewText
            : intro.dataset.savedText;
}

/**
 * Editor closed and nothing changed: the saved list of the page. Otherwise the list rebuilt from
 * the blocks, with the move controls while the editor is open.
 */
function renderChecklistPreview(form) {
    const preview = getChecklistPreview(form);
    if (!preview) {
        return;
    }
    if (!savedChecklistPreviews.has(preview)) {
        savedChecklistPreviews.set(preview, Array.from(preview.children));
    }

    const interactive = isChecklistEditorOpen(form);
    const changed = form.dataset.unsaved === '1';
    const rows = getChecklistRows(form);
    const items =
        interactive || changed
            ? rows.map((row, index) =>
                  createChecklistPreviewItem(
                      form,
                      row,
                      index,
                      rows.length,
                      interactive
                  )
              )
            : savedChecklistPreviews.get(preview);

    preview.replaceChildren(...items);
    preview.classList.toggle('is-interactive', interactive);
    const help = document.getElementById(preview.dataset.orderHelp || '');
    if (help) {
        help.hidden = !interactive;
    }
    updateChecklistPreviewIntro(form, preview);
}

function announceChecklistMove(form, position, total) {
    const region = form.querySelector('[aria-live]');
    if (region && form.dataset.movedMessage) {
        region.textContent = form.dataset.movedMessage
            .replace('__POSITION__', String(position))
            .replace('__TOTAL__', String(total));
    }
}

/**
 * Puts the block at the 0-based position `to` (kept between the first movable position and the
 * end), then renumbers, marks unsaved (which rebuilds the preview) and announces the move.
 * @returns {number} the position given to the block
 */
function moveChecklistRowTo(form, row, to) {
    const others = getChecklistRows(form).filter(other => other !== row);
    const target = Math.max(
        firstMovableChecklistIndex(form),
        Math.min(to, others.length)
    );
    form.querySelector('.submission-checklist-rows').insertBefore(
        row,
        others[target] || null
    );

    renumberChecklistRows(form);
    updateChecklistButtons(form);
    markChecklistUnsaved(form);
    announceChecklistMove(form, target + 1, others.length + 1);
    return target;
}

/**
 * After a move with an arrow, the preview is rebuilt: the focus goes to the same arrow of the
 * moved statement, or to the other one when it reached an end (disabled).
 */
function focusChecklistMoveButton(form, fieldIndex, direction) {
    const preview = getChecklistPreview(form);
    const item = preview
        ? preview.querySelector(`li[data-index="${fieldIndex}"]`)
        : null;
    if (!item) {
        return;
    }
    const other = direction === 'up' ? 'down' : 'up';
    const same = item.querySelector(`.js-submission-checklist-${direction}`);
    const target =
        same && !same.disabled
            ? same
            : item.querySelector(`.js-submission-checklist-${other}`);
    if (target) {
        target.focus();
    }
}

function onChecklistPreviewClick(form, event) {
    const edit = event.target.closest('.js-submission-checklist-edit');
    if (edit) {
        const row = checklistRowByFieldIndex(
            form,
            edit.closest('li').dataset.index
        );
        if (row) {
            openChecklistRowForEditing(form, row);
        }
        return;
    }

    const button = event.target.closest(
        '.js-submission-checklist-up, .js-submission-checklist-down'
    );
    if (!button || button.disabled) {
        return;
    }
    const fieldIndex = button.closest('li').dataset.index;
    const row = checklistRowByFieldIndex(form, fieldIndex);
    if (!row) {
        return;
    }
    const direction = button.classList.contains('js-submission-checklist-up')
        ? 'up'
        : 'down';
    const position = getChecklistRows(form).indexOf(row);
    moveChecklistRowTo(form, row, position + (direction === 'up' ? -1 : 1));
    focusChecklistMoveButton(form, fieldIndex, direction);
}

function getChecklistPreviewItems(preview) {
    return Array.from(preview.children).filter(child =>
        child.classList.contains(SUBMISSION_CHECKLIST_PREVIEW_ITEM)
    );
}

/**
 * Drop position: number of the other statements whose middle is above the pointer, never before
 * the first movable position.
 */
function checklistDropIndex(form, preview, item, clientY) {
    const above = getChecklistPreviewItems(preview)
        .filter(other => other !== item)
        .filter(other => {
            const box = other.getBoundingClientRect();
            return box.top + box.height / 2 < clientY;
        }).length;
    return Math.max(firstMovableChecklistIndex(form), above);
}

/** Dashed line shown where the statement will be dropped */
function showChecklistDropLine(preview, item, line, target) {
    const others = getChecklistPreviewItems(preview).filter(
        other => other !== item
    );
    preview.insertBefore(line, others[target] || null);
}

/**
 * Drag from the handle (mouse, touch, pen: Pointer Events, so that touch screens work too). The
 * statement follows the pointer; on release its block is moved; a cancelled gesture
 * (pointercancel) moves nothing.
 */
function startChecklistDrag(form, preview, handle, event) {
    const item = handle.closest('li');
    const row = item
        ? checklistRowByFieldIndex(form, item.dataset.index)
        : null;
    if (!row) {
        return;
    }

    const line = document.createElement('li');
    line.className = 'submission-checklist-drop-line';
    line.setAttribute('aria-hidden', 'true');
    const startY = event.clientY;
    const start = getChecklistRows(form).indexOf(row);
    let target = start;
    item.classList.add('is-dragging');

    const onMove = moveEvent => {
        item.style.transform = `translateY(${moveEvent.clientY - startY}px)`;
        target = checklistDropIndex(form, preview, item, moveEvent.clientY);
        showChecklistDropLine(preview, item, line, target);
    };
    const stop = drop => {
        document.removeEventListener('pointermove', onMove);
        document.removeEventListener('pointerup', onUp);
        document.removeEventListener('pointercancel', onCancel);
        item.classList.remove('is-dragging');
        item.style.transform = '';
        line.remove();
        // A click on the handle without moving changes nothing (no "unsaved" warning)
        if (drop && target !== start) {
            moveChecklistRowTo(form, row, target);
        }
    };
    const onUp = () => stop(true);
    const onCancel = () => stop(false);

    document.addEventListener('pointermove', onMove);
    document.addEventListener('pointerup', onUp);
    document.addEventListener('pointercancel', onCancel);
}

/**
 * Listeners of the preview list, bound once: arrows (click) and drag handle (pointerdown, main
 * button only). The list is rebuilt after each change: delegated listeners on the list itself.
 */
function bindChecklistPreview(form) {
    const preview = getChecklistPreview(form);
    if (!preview || preview.dataset.checklistPreviewReady) {
        return;
    }
    preview.dataset.checklistPreviewReady = '1';

    preview.addEventListener('click', event =>
        onChecklistPreviewClick(form, event)
    );
    preview.addEventListener('pointerdown', event => {
        const handle = event.target.closest('.js-submission-checklist-drag');
        if (handle && event.button === 0) {
            // No text selection while dragging
            event.preventDefault();
            startChecklistDrag(form, preview, handle, event);
        }
    });

    const details = form.closest('details');
    if (details) {
        // "toggle" is sent later (also when an open <details> is created): the form may have been
        // removed from the page in the meantime
        details.addEventListener('toggle', () => {
            if (form.isConnected) {
                renderChecklistPreview(form);
            }
        });
    }
    renderChecklistPreview(form);
}

/**
 * Typing marks the list unsaved; "Save" (submit) and "Cancel" leave the page without warning:
 * the manager chose to save, or to drop the changes.
 */
function bindChecklistUnsavedState(form) {
    const clear = () => delete form.dataset.unsaved;
    form.addEventListener('input', event => {
        if (event.target instanceof HTMLTextAreaElement) {
            updateChecklistCounter(form, event.target);
            autosizeChecklistText(event.target);
        }
        markChecklistUnsaved(form);
    });
    // A block opened after the page load: its text gets its height when it gets the focus
    form.addEventListener('focusin', event => {
        if (event.target instanceof HTMLTextAreaElement) {
            autosizeChecklistText(event.target);
        }
    });
    form.addEventListener('submit', clear);
    form.querySelector('.js-submission-checklist-cancel')?.addEventListener(
        'click',
        clear
    );
}

function initChecklistEditor(root = document) {
    root.querySelectorAll('.submission-checklist-editor').forEach(form => {
        // Script loaded twice: bind the buttons once only
        if (form.dataset.checklistEditorReady) {
            return;
        }
        form.dataset.checklistEditorReady = '1';

        const addButton = form.querySelector('.js-submission-checklist-add');
        if (addButton) {
            addButton.hidden = false;
            addButton.addEventListener('click', () => addChecklistRow(form));
        }

        // One listener for the saved blocks and the added ones
        form.addEventListener('click', event => {
            const removeButton = event.target.closest(
                '.js-submission-checklist-remove'
            );
            if (removeButton) {
                onChecklistRemoveClick(form, removeButton);
            }
            const formatButton = event.target.closest(
                '.js-submission-checklist-format'
            );
            if (formatButton) {
                applyChecklistFormat(formatButton);
            }
        });

        getChecklistRows(form).forEach(row => {
            showChecklistFormatButtons(row);
            updateChecklistCounters(form, row);
        });
        initChecklistRowFolding(form);

        bindChecklistUnsavedState(form);
        bindChecklistPreview(form);
        initChecklistConfirmDialog(
            document.getElementById(form.dataset.confirmDialog || '')
        );
        updateChecklistButtons(form);
    });

    // One listener for the page, whatever the number of editors
    if (!window.checklistBeforeUnloadReady) {
        window.checklistBeforeUnloadReady = true;
        window.addEventListener('beforeunload', event =>
            onChecklistBeforeUnload(event, root)
        );
    }
}

if (typeof module !== 'undefined' && module.exports) {
    module.exports = {
        addChecklistRow,
        applyChecklistFormat,
        canAddChecklistRow,
        checklistMarkdownText,
        askChecklistConfirmation,
        askChecklistRowRemoval,
        hasUnsavedChecklist,
        initChecklistEditor,
        moveChecklistRowTo,
        nextChecklistIndex,
        onChecklistBeforeUnload,
        parseChecklistMarkdown,
        removeChecklistRow,
    };
} else {
    document.addEventListener('DOMContentLoaded', () => initChecklistEditor());
}

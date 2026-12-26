/**
 * Form of a mail template, loaded in the shared modal of the templates page: language tabs, name of the editors
 * and copy of the tags.
 */

const LANGUAGE_TAB_SELECTOR = '#languages_tabs [role="tab"]';

function showLanguageTab(tab) {
    for (const other of document.querySelectorAll(LANGUAGE_TAB_SELECTOR)) {
        const isShown = other === tab;
        other.setAttribute('aria-selected', String(isShown));
        // The arrow keys move between the tabs, the Tab key goes to the fields
        other.tabIndex = isShown ? 0 : -1;
        other.parentElement.classList.toggle('active', isShown);
        document
            .getElementById(other.getAttribute('aria-controls'))
            ?.classList.toggle('active', isShown);
    }
}

/**
 * @param {string} key pressed key
 * @param {number} current position of the focused tab
 * @param {number} count
 * @returns {number|null} position of the tab to show, null if the key does not move between tabs
 */
function getNextTabIndex(key, current, count) {
    switch (key) {
        case 'ArrowRight':
            return (current + 1) % count;
        case 'ArrowLeft':
            return (current - 1 + count) % count;
        case 'Home':
            return 0;
        case 'End':
            return count - 1;
        default:
            return null;
    }
}

/**
 * The editor is an iframe: gives it the label of its field, and the language of the text for its pronunciation and spelling
 * @param {Object} editor TinyMCE editor
 */
function nameTemplateEditor(editor) {
    const field = editor.getElement();
    const label = field.labels[0];

    editor.getBody().lang = field.lang;
    if (label) {
        editor.iframeElement.title = label.textContent.trim();
        label.addEventListener('click', () => editor.focus());
    }
}

// The form is loaded after this script
document.addEventListener('click', event => {
    const tab = event.target.closest(LANGUAGE_TAB_SELECTOR);

    if (tab) {
        event.preventDefault();
        showLanguageTab(tab);
    }
});

document.addEventListener('keydown', event => {
    const tab = event.target.closest(LANGUAGE_TAB_SELECTOR);

    if (!tab) {
        return;
    }

    const tabs = Array.from(document.querySelectorAll(LANGUAGE_TAB_SELECTOR));
    const next = getNextTabIndex(event.key, tabs.indexOf(tab), tabs.length);

    if (next !== null) {
        event.preventDefault();
        showLanguageTab(tabs[next]);
        tabs[next].focus();
    }
});

function initTemplateTags() {
    CopyToClipboard.init(document.getElementById('modal-box'));
}

// The script may be loaded after the document has been parsed
if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initTemplateTags);
} else {
    initTemplateTags();
}

if (typeof module !== 'undefined' && module.exports) {
    module.exports = { nameTemplateEditor };
}

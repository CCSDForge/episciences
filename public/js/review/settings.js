/**
 * Journal settings pages (review/settings, review/licenses, doi/settings): forms with a data-unsaved-warning attribute.
 * - warn about unsaved changes (all of them): changes from the saved values, given in the
 *   data-saved-values attribute after a refused save;
 * - show the first field in error (all of them);
 * Journal settings page only:
 * - dim the settings that have no effect with the current value of the setting they depend on
 *   (data-depends-on attribute); they stay editable and are always saved;
 * - show the first field in error;
 * - highlight the current section in the table of contents.
 */

/**
 * Whether the setting controlling a dependent setting is enabled:
 * a checked checkbox, or a select whose value is not "0".
 * @param {HTMLInputElement|HTMLSelectElement|null} control
 * @returns {boolean}
 */
function journalSettingsIsEnabled(control) {
    if (!control) {
        return true;
    }

    if (control.type === 'checkbox') {
        return control.checked;
    }

    return control.value !== '' && control.value !== '0';
}

/**
 * Dim the dependent settings whose controlling setting is disabled.
 * @param {HTMLFormElement} form
 * @returns {number} number of dimmed settings
 */
function journalSettingsUpdateDependencies(form) {
    let inactive = 0;

    form.querySelectorAll('[data-depends-on]').forEach(dependent => {
        const name = dependent.getAttribute('data-depends-on');
        const control = form.querySelector(
            `input[type="checkbox"][name="${name}"], select[name="${name}"]`
        );
        const enabled = journalSettingsIsEnabled(control);
        const group = dependent.closest('.form-group') || dependent;

        group.classList.toggle('journal-settings-inactive', !enabled);

        if (!enabled) {
            inactive++;
        }
    });

    return inactive;
}

/**
 * Serialized values of the form, to know whether it has been changed.
 * @param {HTMLFormElement} form
 * @returns {string}
 */
function journalSettingsSnapshot(form) {
    return new URLSearchParams(new FormData(form)).toString();
}

/**
 * Give a field of the form the wanted values.
 * @param {HTMLInputElement|HTMLSelectElement|HTMLTextAreaElement} field
 * @param {string[]} wanted
 */
function journalSettingsSetField(field, wanted) {
    if (['hidden', 'submit', 'button'].includes(field.type)) {
        return;
    }

    if (field.tagName === 'SELECT') {
        Array.from(field.options).forEach(option => {
            option.selected = wanted.includes(option.value);
        });
        return;
    }

    if (field.type === 'checkbox' || field.type === 'radio') {
        field.checked = wanted.includes(field.value);
        return;
    }

    field.value = wanted[0] ?? '';
}

/**
 * Serialized values the form would have with the given values, the other fields keeping theirs.
 * The form itself is left untouched.
 * @param {HTMLFormElement} form
 * @param {Object<string, string|string[]>} values value(s) of each field, by name
 * @returns {string}
 */
function journalSettingsSnapshotWith(form, values) {
    const copy = form.cloneNode(true);

    Object.entries(values).forEach(([name, value]) => {
        const wanted = (Array.isArray(value) ? value : [value]).map(String);
        const escaped = CSS.escape(name);

        copy.querySelectorAll(
            `[name="${escaped}"], [name="${escaped}[]"]`
        ).forEach(field => journalSettingsSetField(field, wanted));
    });

    return journalSettingsSnapshot(copy);
}

/**
 * Serialized values of the last saved version of the form.
 *
 * After a refused save, the form shows the refused values so that they can be fixed, and gives
 * the saved ones in its data-saved-values attribute (JSON): the form is compared with them.
 * Otherwise the form shows the saved values.
 * @param {HTMLFormElement} form
 * @returns {string}
 */
function journalSettingsSavedSnapshot(form) {
    const saved = form.getAttribute('data-saved-values');

    if (saved !== null) {
        try {
            const values = JSON.parse(saved);

            if (values !== null && typeof values === 'object') {
                return journalSettingsSnapshotWith(form, values);
            }
        } catch (e) {
            // unreadable: compare with the values shown
        }
    }

    return journalSettingsSnapshot(form);
}

/**
 * @param {Document|HTMLElement} root
 * @param {Window|null} win
 * @returns {{isDirty: function(): boolean}|null}
 */
function initJournalSettings(
    root = document,
    win = typeof window !== 'undefined' ? window : null
) {
    const form = root.querySelector('form[data-unsaved-warning]');

    if (!form) {
        return null;
    }

    const warning = root.querySelector('.journal-settings-unsaved');
    const actions = form.querySelector('.form-actions');

    // next to the save button, which stays on screen
    if (warning && actions) {
        actions.prepend(warning);
    }

    const initial = journalSettingsSavedSnapshot(form);
    let submitting = false;

    const isDirty = () =>
        !submitting && journalSettingsSnapshot(form) !== initial;

    const updateWarning = () => {
        if (warning) {
            warning.hidden = !isDirty();
        }
    };

    const onChange = () => {
        journalSettingsUpdateDependencies(form);
        updateWarning();
    };

    form.addEventListener('input', onChange);
    form.addEventListener('change', onChange);
    form.addEventListener('submit', () => {
        submitting = true;
    });

    if (win) {
        win.addEventListener('beforeunload', event => {
            if (isDirty()) {
                event.preventDefault();
                // required by some browsers to show the confirmation
                event.returnValue = '';
            }
        });
    }

    journalSettingsUpdateDependencies(form);
    // after a refused save, the values shown are not the saved ones
    updateWarning();

    // after a failed save, go to the first field in error
    const firstError = form.querySelector('.errors, .help-block.error');

    if (firstError) {
        const group = firstError.closest('.form-group') || firstError;
        const field = group.querySelector(
            'input:not([type="hidden"]), select, textarea'
        );

        if (typeof group.scrollIntoView === 'function') {
            group.scrollIntoView({ block: 'center' });
        }

        if (field) {
            field.focus({ preventScroll: true });
        }
    }

    initJournalSettingsToc(root, win);

    return { isDirty };
}

/**
 * The section to highlight: the first one, in the order of the page, that is in the observed area.
 * @param {string[]} ids ids of the sections, in the order of the page
 * @param {Map<string, boolean>} visible whether each section is in the observed area
 * @returns {string|null} null when none is: the highlighted section is kept
 */
function journalSettingsCurrentSection(ids, visible) {
    return ids.find(id => visible.get(id) === true) ?? null;
}

/**
 * Highlight the link of the section shown on screen.
 *
 * The observer only reports the sections whose state changes: the state of each section is kept,
 * and the current section is computed again from all of them, so that a section leaving the
 * observed area (when scrolling up) is no longer highlighted.
 * @param {Document|HTMLElement} root
 * @param {Window|null} win
 */
function initJournalSettingsToc(root, win) {
    const links = Array.from(
        root.querySelectorAll('.journal-settings-toc a[href^="#"]')
    );

    if (
        links.length === 0 ||
        !win ||
        typeof win.IntersectionObserver !== 'function'
    ) {
        return;
    }

    const byId = new Map(
        links.map(link => [link.getAttribute('href').slice(1), link])
    );
    const sections = Array.from(byId.keys())
        .map(id => root.querySelector(`#${CSS.escape(id)}`))
        .filter(section => section !== null);
    const ids = sections.map(section => section.id);
    const visible = new Map();

    const observer = new win.IntersectionObserver(
        entries => {
            entries.forEach(entry =>
                visible.set(entry.target.id, entry.isIntersecting)
            );

            const current = journalSettingsCurrentSection(ids, visible);

            if (current === null) {
                return;
            }

            links.forEach(link => link.removeAttribute('aria-current'));
            byId.get(current).setAttribute('aria-current', 'true');
        },
        { rootMargin: '0px 0px -70% 0px' }
    );

    sections.forEach(section => observer.observe(section));
}

if (typeof document !== 'undefined') {
    document.addEventListener('DOMContentLoaded', () => initJournalSettings());
}

if (typeof module !== 'undefined') {
    module.exports = {
        journalSettingsIsEnabled,
        journalSettingsUpdateDependencies,
        journalSettingsSnapshot,
        journalSettingsSnapshotWith,
        journalSettingsSavedSnapshot,
        journalSettingsCurrentSection,
        initJournalSettings,
    };
}

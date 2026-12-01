/**
 * Tests for the journal settings page (review/settings)
 */

const {
    journalSettingsIsEnabled,
    journalSettingsUpdateDependencies,
    journalSettingsSnapshot,
    journalSettingsSnapshotWith,
    journalSettingsCurrentSection,
    initJournalSettings,
} = require('../../../public/js/review/settings');

function render({ coi = false, canPickEditors = '0', withError = false } = {}) {
    document.body.innerHTML = `
        <p class="journal-settings-unsaved" hidden>Unsaved</p>
        <form id="journal-settings-form" data-unsaved-warning="1">
            <div class="form-group" id="canPickEditors-element">
                <select name="canPickEditors" id="canPickEditors">
                    <option value="0"${canPickEditors === '0' ? ' selected' : ''}>No</option>
                    <option value="1"${canPickEditors === '1' ? ' selected' : ''}>Yes</option>
                </select>
            </div>
            <div class="form-group" id="doNotAllowEditorInChiefSelection-element">
                <input type="hidden" name="doNotAllowEditorInChiefSelection" value="0">
                <input type="checkbox" name="doNotAllowEditorInChiefSelection" id="doNotAllowEditorInChiefSelection" value="1" data-depends-on="canPickEditors">
            </div>
            <div class="form-group" id="isCoiEnabled-element">
                <input type="hidden" name="isCoiEnabled" value="0">
                <input type="checkbox" name="isCoiEnabled" id="isCoiEnabled" value="1"${coi ? ' checked' : ''}>
            </div>
            <div class="form-group" id="coiCommentsToEditorsEnabled-element">
                <input type="checkbox" name="coiCommentsToEditorsEnabled" id="coiCommentsToEditorsEnabled" value="1" data-depends-on="isCoiEnabled">
            </div>
            <div class="form-actions"><button type="submit">Save</button></div>
            <div class="form-group" id="ISSN-element">
                <input type="text" name="ISSN" id="ISSN" value="1234-5678">
                ${withError ? '<ul class="errors"><li>Error</li></ul>' : ''}
            </div>
        </form>`;

    return document.getElementById('journal-settings-form');
}

const isInactive = id =>
    document
        .getElementById(`${id}-element`)
        .classList.contains('journal-settings-inactive');

describe('journalSettingsIsEnabled', () => {
    test('a checked checkbox is enabled', () => {
        render({ coi: true });
        expect(
            journalSettingsIsEnabled(document.getElementById('isCoiEnabled'))
        ).toBe(true);
    });

    test('an unchecked checkbox is disabled', () => {
        render();
        expect(
            journalSettingsIsEnabled(document.getElementById('isCoiEnabled'))
        ).toBe(false);
    });

    test('a select set to "0" is disabled, another value is enabled', () => {
        render();
        const select = document.getElementById('canPickEditors');
        expect(journalSettingsIsEnabled(select)).toBe(false);
        select.value = '1';
        expect(journalSettingsIsEnabled(select)).toBe(true);
    });

    test('without the controlling setting, the setting is enabled', () => {
        expect(journalSettingsIsEnabled(null)).toBe(true);
    });
});

describe('journalSettingsUpdateDependencies', () => {
    test('dims the settings whose controlling setting is disabled', () => {
        const form = render();

        expect(journalSettingsUpdateDependencies(form)).toBe(2);
        expect(isInactive('doNotAllowEditorInChiefSelection')).toBe(true);
        expect(isInactive('coiCommentsToEditorsEnabled')).toBe(true);
    });

    test('does not dim the settings whose controlling setting is enabled', () => {
        const form = render({ coi: true, canPickEditors: '1' });

        expect(journalSettingsUpdateDependencies(form)).toBe(0);
        expect(isInactive('doNotAllowEditorInChiefSelection')).toBe(false);
        expect(isInactive('coiCommentsToEditorsEnabled')).toBe(false);
    });

    test('dimmed settings stay editable', () => {
        const form = render();
        journalSettingsUpdateDependencies(form);

        expect(
            document.getElementById('coiCommentsToEditorsEnabled').disabled
        ).toBe(false);
    });
});

describe('initJournalSettings', () => {
    test('warns about unsaved changes on the other settings pages (licenses, DOI)', () => {
        document.body.innerHTML = `
            <p class="journal-settings-unsaved" hidden>Unsaved</p>
            <form id="doi-settings-form" data-unsaved-warning="1">
                <input type="text" name="doiPrefix" id="doiPrefix" value="10.12345">
                <div class="form-actions"><button type="submit">Save</button></div>
            </form>`;
        const page = initJournalSettings(document, null);
        const warning = document.querySelector('.journal-settings-unsaved');
        const prefix = document.getElementById('doiPrefix');

        expect(warning.parentElement.className).toBe('form-actions');
        prefix.value = '10.46298';
        prefix.dispatchEvent(new Event('input', { bubbles: true }));
        expect(page.isDirty()).toBe(true);
        expect(warning.hidden).toBe(false);
    });

    test('ignores a form without the data-unsaved-warning attribute', () => {
        document.body.innerHTML = '<form id="other"><input name="x"></form>';
        expect(initJournalSettings(document, null)).toBeNull();
    });

    test('does nothing without the form', () => {
        document.body.innerHTML = '<p>Nothing</p>';
        expect(initJournalSettings(document, null)).toBeNull();
    });

    test('follows the changes of the controlling settings', () => {
        render();
        initJournalSettings(document, null);
        const coi = document.getElementById('isCoiEnabled');

        expect(isInactive('coiCommentsToEditorsEnabled')).toBe(true);
        coi.checked = true;
        coi.dispatchEvent(new Event('change', { bubbles: true }));
        expect(isInactive('coiCommentsToEditorsEnabled')).toBe(false);
    });

    test('shows the unsaved changes warning until the changes are undone', () => {
        render();
        const page = initJournalSettings(document, null);
        const warning = document.querySelector('.journal-settings-unsaved');
        const issn = document.getElementById('ISSN');

        expect(page.isDirty()).toBe(false);
        expect(warning.hidden).toBe(true);

        issn.value = '1234-0000';
        issn.dispatchEvent(new Event('input', { bubbles: true }));
        expect(page.isDirty()).toBe(true);
        expect(warning.hidden).toBe(false);

        issn.value = '1234-5678';
        issn.dispatchEvent(new Event('input', { bubbles: true }));
        expect(page.isDirty()).toBe(false);
        expect(warning.hidden).toBe(true);
    });

    test('moves the unsaved changes warning next to the save button', () => {
        render();
        initJournalSettings(document, null);

        expect(
            document.querySelector('.form-actions .journal-settings-unsaved')
        ).not.toBeNull();
    });

    test('asks for a confirmation before leaving with unsaved changes', () => {
        render();
        initJournalSettings(document, window);
        const issn = document.getElementById('ISSN');
        issn.value = '1234-0000';
        issn.dispatchEvent(new Event('input', { bubbles: true }));

        const event = new Event('beforeunload', { cancelable: true });
        window.dispatchEvent(event);

        expect(event.defaultPrevented).toBe(true);
    });

    test('does not ask for a confirmation when the form is submitted', () => {
        const form = render();
        const page = initJournalSettings(document, null);
        const issn = document.getElementById('ISSN');
        issn.value = '1234-0000';
        issn.dispatchEvent(new Event('input', { bubbles: true }));

        form.dispatchEvent(new Event('submit', { cancelable: true }));

        expect(page.isDirty()).toBe(false);
    });

    test('moves the focus to the first field in error', () => {
        render({ withError: true });
        initJournalSettings(document, null);

        expect(document.activeElement).toBe(document.getElementById('ISSN'));
    });
});

describe('unsaved changes after a refused save', () => {
    /**
     * DOI settings form shown again with the refused values; the saved ones in data-saved-values.
     */
    function renderRefused(saved) {
        document.body.innerHTML = `
            <p class="journal-settings-unsaved" hidden>Unsaved</p>
            <form id="doi-settings-form" data-unsaved-warning="1" data-saved-values='${JSON.stringify(saved)}'>
                <select name="doiAssignMode" id="doiAssignMode">
                    <option value="automatic">Automatic</option>
                    <option value="manual" selected>Manual</option>
                </select>
                <input type="text" name="doiPrefix" id="doiPrefix" value="11.bad">
                <select name="licensesAllowed[]" id="licensesAllowed" multiple>
                    <option value="CC-BY-4.0" selected>CC BY</option>
                    <option value="CC0-1.0" selected>CC0</option>
                    <option value="MIT">MIT</option>
                </select>
                <div class="form-actions"><button type="submit">Save</button></div>
            </form>`;

        return document.getElementById('doi-settings-form');
    }

    const saved = {
        doiAssignMode: 'automatic',
        doiPrefix: '10.12345',
        licensesAllowed: ['CC-BY-4.0'],
    };

    test('the form is compared with the saved values, not with the refused ones', () => {
        renderRefused(saved);
        const page = initJournalSettings(document, window);

        expect(page.isDirty()).toBe(true);
        expect(document.querySelector('.journal-settings-unsaved').hidden).toBe(
            false
        );

        const event = new Event('beforeunload', { cancelable: true });
        window.dispatchEvent(event);
        expect(event.defaultPrevented).toBe(true);
    });

    test('the refused values are kept in the form', () => {
        renderRefused(saved);
        initJournalSettings(document, null);

        expect(document.getElementById('doiPrefix').value).toBe('11.bad');
        expect(document.getElementById('doiAssignMode').value).toBe('manual');
        expect(
            Array.from(
                document.getElementById('licensesAllowed').selectedOptions,
                option => option.value
            )
        ).toEqual(['CC-BY-4.0', 'CC0-1.0']);
    });

    test('going back to the saved values removes the warning', () => {
        renderRefused(saved);
        const page = initJournalSettings(document, null);

        document.getElementById('doiAssignMode').value = 'automatic';
        const prefix = document.getElementById('doiPrefix');
        prefix.value = '10.12345';
        document.getElementById('licensesAllowed').options[1].selected = false;
        prefix.dispatchEvent(new Event('input', { bubbles: true }));

        expect(page.isDirty()).toBe(false);
        expect(document.querySelector('.journal-settings-unsaved').hidden).toBe(
            true
        );
    });

    test('unreadable saved values: the form is compared with the values shown', () => {
        renderRefused(saved).setAttribute('data-saved-values', '{oops');

        expect(initJournalSettings(document, null).isDirty()).toBe(false);
    });

    test('the snapshot with other values leaves the form untouched', () => {
        const form = renderRefused(saved);
        const before = journalSettingsSnapshot(form);

        expect(journalSettingsSnapshotWith(form, saved)).toBe(
            'doiAssignMode=automatic&doiPrefix=10.12345&licensesAllowed%5B%5D=CC-BY-4.0'
        );
        expect(journalSettingsSnapshot(form)).toBe(before);
    });

    test('a checkbox is checked when the saved value is its value', () => {
        render();
        const form = document.getElementById('journal-settings-form');

        expect(
            journalSettingsSnapshotWith(form, { isCoiEnabled: '1' })
        ).toContain('isCoiEnabled=0&isCoiEnabled=1');
        expect(
            journalSettingsSnapshotWith(form, { isCoiEnabled: '0' })
        ).not.toContain('isCoiEnabled=1');
    });
});

describe('unsaved changes after a refused save of the settings page', () => {
    test('a deadline is compared with its saved number and unit', () => {
        document.body.innerHTML = `
            <p class="journal-settings-unsaved" hidden>Unsaved</p>
            <form data-unsaved-warning="1" data-saved-values='{"rating_deadline":"3","rating_deadline_unit":"week","submit":""}'>
                <input type="number" name="rating_deadline" id="rating_deadline" value="0">
                <select name="rating_deadline_unit" id="rating_deadline_unit">
                    <option value="day">day</option>
                    <option value="week">week</option>
                    <option value="month" selected>month</option>
                </select>
                <div class="form-actions"><button type="submit" name="submit" value="submit">Save</button></div>
            </form>`;
        const page = initJournalSettings(document, null);

        expect(page.isDirty()).toBe(true);

        document.getElementById('rating_deadline').value = '3';
        document.getElementById('rating_deadline_unit').value = 'week';

        expect(page.isDirty()).toBe(false);
        expect(document.querySelector('button[name="submit"]').value).toBe(
            'submit'
        );
    });
});

describe('table of contents', () => {
    /**
     * IntersectionObserver whose notifications are sent by the test.
     */
    class FakeIntersectionObserver {
        constructor(callback) {
            this.callback = callback;
            FakeIntersectionObserver.instance = this;
        }

        observe() {}

        notify(changes) {
            this.callback(
                Object.entries(changes).map(([id, isIntersecting]) => ({
                    target: document.getElementById(id),
                    isIntersecting,
                }))
            );
        }
    }

    function renderToc() {
        document.body.innerHTML = `
            <nav class="journal-settings-toc">
                <a href="#fieldset-a">A</a>
                <a href="#fieldset-b">B</a>
                <a href="#fieldset-c">C</a>
            </nav>
            <form data-unsaved-warning="1">
                <fieldset id="fieldset-a"></fieldset>
                <fieldset id="fieldset-b"></fieldset>
                <fieldset id="fieldset-c"></fieldset>
            </form>`;
        initJournalSettings(document, {
            IntersectionObserver: FakeIntersectionObserver,
            addEventListener() {},
        });

        return FakeIntersectionObserver.instance;
    }

    const current = () =>
        Array.from(
            document.querySelectorAll('.journal-settings-toc a[aria-current]'),
            link => link.getAttribute('href')
        );

    test('highlights the first section in the observed area', () => {
        const observer = renderToc();

        observer.notify({ 'fieldset-b': true, 'fieldset-c': true });

        expect(current()).toEqual(['#fieldset-b']);
    });

    test('when scrolling up, the section leaving the area is no longer highlighted', () => {
        const observer = renderToc();
        // scrolling down: A, then B come into the area
        observer.notify({ 'fieldset-a': true });
        observer.notify({ 'fieldset-b': true });

        // scrolling up: B leaves the area, A is still in it
        observer.notify({ 'fieldset-b': false });

        expect(current()).toEqual(['#fieldset-a']);
    });

    test('a section leaving the area gives way to the next one still in it', () => {
        const observer = renderToc();
        observer.notify({ 'fieldset-b': true, 'fieldset-c': true });

        observer.notify({ 'fieldset-b': false });

        expect(current()).toEqual(['#fieldset-c']);
    });

    test('keeps the highlighted section while no section is in the area', () => {
        const observer = renderToc();
        observer.notify({ 'fieldset-b': true });

        observer.notify({ 'fieldset-b': false });

        expect(current()).toEqual(['#fieldset-b']);
    });

    test('journalSettingsCurrentSection follows the order of the page', () => {
        const visible = new Map([
            ['c', true],
            ['a', false],
            ['b', true],
        ]);

        expect(journalSettingsCurrentSection(['a', 'b', 'c'], visible)).toBe(
            'b'
        );
        expect(journalSettingsCurrentSection(['a'], visible)).toBeNull();
    });
});

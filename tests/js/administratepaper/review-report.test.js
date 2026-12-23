'use strict';

const {
    createSearchCombobox,
} = require('../../../public/js/components/search-combobox.js');
global.createSearchCombobox = createSearchCombobox;

const {
    buildAurehalQuery,
    createReviewReportForm,
    formatReviewReportText,
    searchDomains,
    searchStructures,
} = require('../../../public/js/administratepaper/review-report.js');

const messages = {
    authorLegend: 'Author %s: %s',
    moveUp: 'Up %s',
    moveDown: 'Down %s',
    remove: 'Remove %s',
    moved: '%s moved to %s',
    removed: '%s removed',
    added: '%s added',
    unnamed: 'someone',
    results: '%s results',
    noResult: 'none',
    unavailable: 'down',
    invalidDomain: 'bad domain',
    summary: 'errors',
    fileRequired: 'no file',
    fileType: 'not a PDF',
    fileSize: 'too big',
    fileAgain: 'kept',
    authorsRequired: 'no author',
    familyRequired: 'no family name',
    consentRequired: 'no consent',
    domainsRequired: 'no domain',
    dateRequired: 'no date',
    anonymityRequired: 'not checked',
    noReviewer: 'nobody',
    sending: 'sending',
    network: 'lost',
};

const field = name => `
    <label data-for="${name}"></label><input data-field="${name}">
    <p class="review-report-error" data-error="${name}" hidden></p>`;

const byId = id => document.getElementById(id);
const row = index => byId('rr-author-list').children[index];
const action = (index, name) =>
    row(index).querySelector(`[data-action="${name}"]`);
const errorText = key =>
    byId(`rr-${key}-error`).hidden ? null : byId(`rr-${key}-error`).textContent;
const flush = () => new Promise(resolve => setTimeout(resolve, 0));

function person(given, family) {
    return {
        given,
        family,
        role: 'author',
        orcid: null,
        idHal: null,
        affiliations: [],
    };
}

function render(
    authors = [person('Ada', 'Lovelace'), person('Alan', 'Turing')]
) {
    const error = key =>
        `<p class="review-report-error" id="rr-${key}-error" hidden></p>`;
    document.head.innerHTML = '<meta name="csrf-token" content="tok">';
    document.body.innerHTML = `
    <form id="review-report-form" action="/administratereviewreport/save" data-aurehal="https://ref.example.org/" data-max-size="100">
        <div id="rr-summary" tabindex="-1" hidden><h2 id="rr-summary-title"></h2><p id="rr-summary-detail"></p><ul id="rr-summary-list"></ul></div>
        <input type="file" id="rr-report" name="report">${error('report')}
        <input type="checkbox" id="rr-anonymity" name="anonymity" value="1">${error('anonymity')}
        <legend id="rr-authors" tabindex="-1"></legend>${error('authors')}
        <ol id="rr-author-list"></ol>
        <select id="rr-person"><option value=""></option><option value="editor-0"></option><option value="reviewer-0"></option></select>
        <button type="button" id="rr-add-author"></button>
        <legend id="rr-domains" tabindex="-1"></legend>${error('domains')}
        <ul id="rr-domain-list"></ul><input id="rr-domain-search"><ul id="rr-domain-options" hidden></ul>
        <button type="button" id="rr-add-domain"></button><p id="rr-domain-status"></p>
        <select id="rr-licence" name="licence"><option value="by">CC BY</option></select>
        <input type="date" id="rr-report_date" name="report_date" value="2026-01-02">${error('report_date')}
        <p id="rr-status"></p><button type="submit" id="rr-submit"></button>
    </form>
    <template id="rr-author-template"><li><fieldset>
        <legend data-part="legend"></legend>
        ${field('given')}${field('family')}
        <label data-for="role"></label><select data-field="role"><option value="author"></option><option value="editor"></option><option value="reviewer"></option></select>
        ${field('orcid')}
        <div data-part="consent" hidden><label data-for="consent"></label><input type="checkbox" data-field="consent"><p class="review-report-error" data-error="consent" hidden></p></div>
        <ul data-part="affiliations"></ul>
        <label data-for="affiliation"></label><input data-field="affiliation"><ul data-part="options" hidden></ul>
        <button type="button" data-action="add-affiliation"></button><p data-part="search-status"></p>
        <button type="button" data-action="up"></button><button type="button" data-action="down"></button><button type="button" data-action="remove"></button>
    </fieldset></li></template>
    <dialog id="rr-confirm"><p id="rr-confirm-authors"></p><p id="rr-confirm-licence"></p><p id="rr-confirm-reviewers"></p>
        <button type="button" id="rr-confirm-cancel"></button><button type="button" id="rr-confirm-send"></button></dialog>`;

    const form = byId('review-report-form');
    form.dataset.authors = JSON.stringify(authors);
    form.dataset.domains = '["math"]';
    form.dataset.messages = JSON.stringify(messages);
    form.dataset.people = JSON.stringify({
        editor: [{ given: 'Edith', family: 'Clarke' }],
        reviewer: [{ given: 'Grace', family: 'Hopper' }],
    });
    byId('rr-confirm').showModal = jest.fn();
    byId('rr-confirm').close = jest.fn();
    const navigate = jest.fn();

    return { ...createReviewReportForm(form, { navigate }), navigate };
}

function chooseFile(name = 'report.pdf', content = '%PDF') {
    Object.defineProperty(byId('rr-report'), 'files', {
        configurable: true,
        value: [new File([content], name)],
    });
}

function submit() {
    byId('review-report-form').dispatchEvent(
        new Event('submit', { cancelable: true })
    );
}

function fillValidForm() {
    chooseFile();
    byId('rr-anonymity').checked = true;
}

describe('texts and searches', () => {
    test('each placeholder is replaced once, whatever the value holds', () => {
        expect(formatReviewReportText('%s to %s', '%s $&', 2)).toBe(
            '%s $& to 2'
        );
    });

    test('the characters and operators of Solr are removed from a search', () => {
        expect(buildAurehalQuery('Lab:(3S) OR *é')).toBe(
            'text:(lab* AND 3s* AND or* AND é*)'
        );
    });

    test('the structures and the domains are read from AuréHAL', async () => {
        const docs = [
            {
                docid: '12',
                valid_s: 'OLD',
                label_s: 'Lab',
                code_s: 'math',
                en_domain_s: 'Maths',
            },
        ];
        global.fetch = jest.fn(() =>
            Promise.resolve({
                ok: true,
                json: () => Promise.resolve({ response: { docs } }),
            })
        );

        expect(await searchStructures('https://r/', 'lab', 'closed')).toEqual([
            { name: 'Lab', label: 'Lab (closed, AuréHAL 12)', structureId: 12 },
        ]);
        expect(await searchDomains('https://r/', 'ma', 'en')).toEqual([
            { code: 'math', label: 'Maths (math)' },
        ]);
    });

    test('an error of AuréHAL is a failed search', async () => {
        global.fetch = jest.fn(() =>
            Promise.resolve({ ok: false, status: 500 })
        );

        await expect(searchStructures('https://r/', 'lab')).rejects.toThrow();
    });
});

describe('authors', () => {
    test('each field has its own label and each button names the person', () => {
        render();

        expect(row(1).querySelector('[data-for="family"]').htmlFor).toBe(
            'rr-author-1-family'
        );
        expect(row(0).querySelector('legend').textContent).toBe(
            'Author 1: Ada Lovelace'
        );
        expect(action(0, 'remove').getAttribute('aria-label')).toBe(
            'Remove Ada Lovelace'
        );
    });

    test('moving an author keeps the focus on a usable button', () => {
        const { state } = render();
        action(1, 'up').click();

        expect(state.authors.map(({ family }) => family)).toEqual([
            'Turing',
            'Lovelace',
        ]);
        expect(document.activeElement).toBe(action(0, 'down'));
        expect(byId('rr-status').textContent).toBe('Alan Turing moved to 1');
    });

    test('removing an author moves the focus to the next one, then to the list of people', () => {
        render();
        action(0, 'remove').click();
        expect(document.activeElement.id).toBe('rr-author-0-given');
        action(0, 'remove').click();
        expect(document.activeElement.id).toBe('rr-person');
    });

    test('no reviewer is in the list at first, and adding one asks for their consent', () => {
        const { state } = render();
        expect(state.authors).toHaveLength(2);

        byId('rr-person').value = 'reviewer-0';
        byId('rr-add-author').click();

        expect(state.authors[2]).toMatchObject({
            family: 'Hopper',
            role: 'reviewer',
            consent: false,
        });
        expect(document.activeElement.id).toBe('rr-author-2-consent');
    });

    test('the consent of a reviewer is still asked when their role is changed', () => {
        render();
        byId('rr-person').value = 'reviewer-0';
        byId('rr-add-author').click();
        const role = byId('rr-author-2-role');
        role.value = 'author';
        role.dispatchEvent(new Event('input'));

        expect(row(2).querySelector('[data-part="consent"]').hidden).toBe(
            false
        );
    });

    test('an affiliation can be typed when AuréHAL is down', () => {
        const { state } = render();
        byId('rr-author-0-affiliation').value = 'Analytical Society';
        action(0, 'add-affiliation').click();

        expect(state.authors[0].affiliations).toEqual([
            { name: 'Analytical Society' },
        ]);
        expect(document.activeElement.id).toBe('rr-author-0-affiliation');
    });
});

describe('domains', () => {
    test('a typed code is checked', () => {
        const { state } = render();
        byId('rr-domain-search').value = 'not a code';
        byId('rr-add-domain').click();
        expect(errorText('domains')).toBe('bad domain');

        byId('rr-domain-search').value = 'spi.meca';
        byId('rr-add-domain').click();
        expect(errorText('domains')).toBeNull();
        expect(state.domains.map(({ code }) => code)).toEqual([
            'math',
            'spi.meca',
        ]);
    });
});

describe('deposit', () => {
    test('leaving the page asks for a confirmation once something was changed', () => {
        const listen = jest.spyOn(window, 'addEventListener');
        render();
        const [, onLeave] = listen.mock.calls.find(
            ([type]) => type === 'beforeunload'
        );
        listen.mockRestore();
        const leave = () => {
            const event = new Event('beforeunload', { cancelable: true });
            onLeave(event);
            return event.defaultPrevented;
        };
        expect(leave()).toBe(false);
        byId('rr-anonymity').dispatchEvent(
            new Event('input', { bubbles: true })
        );
        expect(leave()).toBe(true);
    });

    test('the errors are listed in a summary that gets the focus and leads to the fields', () => {
        render([person('Ada', '')]);
        chooseFile('report.docx');
        submit();

        expect(document.activeElement.id).toBe('rr-summary');
        expect(errorText('report')).toBe('not a PDF');
        expect(errorText('anonymity')).toBe('not checked');
        expect(errorText('author-0-family')).toBe('no family name');
        expect(byId('rr-author-0-family').getAttribute('aria-invalid')).toBe(
            'true'
        );

        byId('rr-summary-list')
            .querySelector('a[href="#rr-author-0-family"]')
            .click();
        expect(document.activeElement.id).toBe('rr-author-0-family');
        expect(byId('rr-confirm').showModal).not.toHaveBeenCalled();
    });

    test('a file that is too big is refused before it is sent', () => {
        render();
        fillValidForm();
        chooseFile('report.pdf', 'x'.repeat(101));
        submit();

        expect(errorText('report')).toBe('too big');
    });

    test('the names made public are shown before sending', () => {
        render();
        fillValidForm();
        submit();

        expect(byId('rr-confirm').showModal).toHaveBeenCalled();
        expect(byId('rr-confirm-authors').textContent).toBe(
            'Ada Lovelace, Alan Turing'
        );
        expect(byId('rr-confirm-reviewers').textContent).toBe('nobody');
    });

    test('the deposit sends the request token and the answers, then goes to the page of the paper', async () => {
        const { navigate } = render();
        fillValidForm();
        global.fetch = jest.fn(() =>
            Promise.resolve({ json: () => Promise.resolve({ redirect: '/p' }) })
        );
        byId('rr-confirm-send').click();

        expect(byId('rr-submit').disabled).toBe(true);
        expect(byId('rr-status').textContent).toBe('sending');
        await flush();

        const [, { headers, body }] = global.fetch.mock.calls[0];
        expect(headers['X-CSRF-Token']).toBe('tok');
        expect(JSON.parse(body.get('authors'))).toHaveLength(2);
        expect(body.getAll('domains[]')).toEqual(['math']);
        expect(navigate).toHaveBeenCalledWith('/p');
    });

    test('the errors of the server are shown on their fields, and the form can be sent again', async () => {
        render();
        global.fetch = jest.fn(() =>
            Promise.resolve({
                json: () =>
                    Promise.resolve({
                        message: 'refused',
                        detail: '<b>why</b>',
                        errors: { 'author-1-consent': 'ask them' },
                    }),
            })
        );
        byId('rr-confirm-send').click();
        await flush();

        expect(byId('rr-summary-title').textContent).toBe('refused');
        expect(byId('rr-summary-detail').textContent).toBe('<b>why</b> kept');
        expect(row(1).querySelector('[data-part="consent"]').hidden).toBe(
            false
        );
        expect(byId('rr-submit').disabled).toBe(false);
    });

    test('a lost connection does not invite to send again blindly', async () => {
        render();
        global.fetch = jest.fn(() => Promise.reject(new Error('lost')));
        byId('rr-confirm-send').click();
        await flush();

        expect(byId('rr-summary-title').textContent).toBe('lost');
    });
});

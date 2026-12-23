/**
 * Deposit form of a review report (administratereviewreport/form.phtml): list of the authors and of
 * the HAL domains, search in AuréHAL, checks, summary to confirm, and deposit.
 *
 * The authors and the domains are kept in a state object; their lists are drawn again after each
 * addition, removal or move. The texts come from the data-messages attribute of the form.
 * The keys of the errors are the ids of the fields without "rr-": "author-0-family", "domains"...
 *
 * Requires: public/js/components/search-combobox.js (createSearchCombobox global)
 */

const REVIEW_REPORT_DOMAIN = /^[a-z][a-z0-9_-]*(\.[a-z0-9_-]+)*$/;
const REVIEW_REPORT_MAX_RESULTS = 20;

/** Replaces each %s of a text, in order */
function formatReviewReportText(text, ...values) {
    let next = 0;
    return text.replace(/%s/g, () => String(values[next++] ?? ''));
}

/** Solr query made of the typed words, without the characters that have a meaning in Solr */
function buildAurehalQuery(text) {
    const words = text
        .replace(/[^\p{L}\p{N}]+/gu, ' ')
        .trim()
        .split(' ')
        // "OR", "AND" and "NOT" are Solr operators in upper case only
        .map(word => `${word.toLowerCase()}*`);
    return `text:(${words.join(' AND ')})`;
}

async function searchAurehal(url, parameters, signal) {
    const query = new URLSearchParams({
        wt: 'json',
        rows: String(REVIEW_REPORT_MAX_RESULTS),
        ...parameters,
    });
    const response = await fetch(`${url}?${query}`, { signal });
    if (!response.ok) {
        throw new Error(`AuréHAL answered ${response.status}`);
    }
    const answer = await response.json();
    return answer.response.docs;
}

async function searchStructures(baseUrl, text, closedLabel, signal) {
    const docs = await searchAurehal(
        `${baseUrl}structure/`,
        {
            q: buildAurehalQuery(text),
            fq: 'valid_s:(VALID OR OLD)',
            sort: 'valid_s desc',
            fl: 'docid,label_s,valid_s',
        },
        signal
    );
    // Several structures can share a name: the number and the mark of the closed ones tell them apart
    return docs.map(doc => ({
        name: doc.label_s,
        label: `${doc.label_s} (${doc.valid_s === 'OLD' ? `${closedLabel}, ` : ''}AuréHAL ${doc.docid})`,
        structureId: Number(doc.docid),
    }));
}

async function searchDomains(baseUrl, text, language, signal) {
    const label = language === 'fr' ? 'fr_domain_s' : 'en_domain_s';
    const docs = await searchAurehal(
        `${baseUrl}domain/`,
        { q: buildAurehalQuery(text), fl: `code_s,${label}` },
        signal
    );
    return docs.map(doc => ({
        code: doc.code_s,
        label: `${doc[label] ?? doc.code_s} (${doc.code_s})`,
    }));
}

function authorFullName(author) {
    return `${author.given} ${author.family}`.trim();
}

function needsReviewReportConsent(author) {
    return author.role === 'reviewer' || author.isReviewer === true;
}

/**
 * Checks made before sending; the server makes them again
 * @returns {Object<string, string>} field => message
 */
function findReviewReportErrors(state, answers, messages, maxSize) {
    const errors = {};
    const file = answers.file;

    if (!file) {
        errors.report = messages.fileRequired;
    } else if (!/\.pdf$/i.test(file.name)) {
        errors.report = messages.fileType;
    } else if (file.size > maxSize) {
        errors.report = messages.fileSize;
    }
    if (!answers.anonymity) {
        errors.anonymity = messages.anonymityRequired;
    }
    if (state.authors.length === 0) {
        errors.authors = messages.authorsRequired;
    }
    state.authors.forEach((author, index) => {
        if (author.family.trim() === '') {
            errors[`author-${index}-family`] = messages.familyRequired;
        }
        if (needsReviewReportConsent(author) && !author.consent) {
            errors[`author-${index}-consent`] = messages.consentRequired;
        }
    });
    if (state.domains.length === 0) {
        errors.domains = messages.domainsRequired;
    }
    if (!answers.isDateValid) {
        errors.report_date = messages.dateRequired;
    }
    return errors;
}

function createReviewReportForm(form, dependencies = {}) {
    const navigate =
        dependencies.navigate ?? (url => window.location.assign(url));
    const messages = JSON.parse(form.dataset.messages);
    const people = JSON.parse(form.dataset.people);
    const byId = id => document.getElementById(id);
    const status = byId('rr-status');
    const authorList = byId('rr-author-list');
    const dialog = byId('rr-confirm');
    const state = {
        authors: JSON.parse(form.dataset.authors).map(author => ({
            ...author,
            consent: false,
        })),
        domains: JSON.parse(form.dataset.domains).map(code => ({
            code,
            label: code,
        })),
    };

    let isUnsaved = false;

    const announce = message => {
        status.textContent = message;
    };
    const nameOf = author => authorFullName(author) || messages.unnamed;

    /** Item of a list of values (affiliation, domain) with its removal button */
    function buildValue(label, onRemove) {
        const item = document.createElement('li');
        const text = document.createElement('span');
        const button = document.createElement('button');
        text.textContent = label;
        button.type = 'button';
        button.className = 'btn btn-default btn-xs review-report-remove';
        button.textContent = '×';
        button.setAttribute(
            'aria-label',
            formatReviewReportText(messages.remove, label)
        );
        button.addEventListener('click', onRemove);
        item.append(text, button);
        return item;
    }

    // --- Domains ---

    function renderDomains() {
        byId('rr-domain-list').replaceChildren(
            ...state.domains.map((domain, index) =>
                buildValue(domain.label, () => {
                    state.domains.splice(index, 1);
                    renderDomains();
                    announce(
                        formatReviewReportText(messages.removed, domain.label)
                    );
                    byId('rr-domain-search').focus();
                })
            )
        );
    }

    function addDomain(domain) {
        if (!state.domains.some(({ code }) => code === domain.code)) {
            state.domains.push(domain);
        }
        clearError('domains');
        renderDomains();
        announce(formatReviewReportText(messages.added, domain.label));
    }

    function addTypedDomain() {
        const input = byId('rr-domain-search');
        const code = input.value.trim();
        if (!REVIEW_REPORT_DOMAIN.test(code)) {
            showError('domains', messages.invalidDomain);
            input.focus();
            return;
        }
        input.value = '';
        addDomain({ code, label: code });
    }

    // --- Authors ---

    function authorField(index, field) {
        return byId(`rr-author-${index}-${field}`);
    }

    function updateAuthorNames(row, author, index) {
        const name = nameOf(author);
        row.querySelector('[data-part="legend"]').textContent =
            formatReviewReportText(messages.authorLegend, index + 1, name);
        const labels = {
            up: messages.moveUp,
            down: messages.moveDown,
            remove: messages.remove,
        };
        Object.entries(labels).forEach(([action, label]) => {
            row.querySelector(`[data-action="${action}"]`).setAttribute(
                'aria-label',
                formatReviewReportText(label, name)
            );
        });
    }

    function addAffiliation(index, affiliation) {
        if (affiliation.name === '') {
            return;
        }
        state.authors[index].affiliations.push(affiliation);
        renderAuthors();
        announce(formatReviewReportText(messages.added, affiliation.name));
        authorField(index, 'affiliation').focus();
    }

    function renderAffiliations(row, author, index) {
        row.querySelector('[data-part="affiliations"]').replaceChildren(
            ...author.affiliations.map((affiliation, position) => {
                const label =
                    affiliation.name || `AuréHAL ${affiliation.structureId}`;
                return buildValue(label, () => {
                    author.affiliations.splice(position, 1);
                    renderAuthors();
                    announce(formatReviewReportText(messages.removed, label));
                    authorField(index, 'affiliation').focus();
                });
            })
        );
    }

    function bindAffiliationSearch(row, index) {
        const input = row.querySelector('[data-field="affiliation"]');
        const listbox = row.querySelector('[data-part="options"]');
        listbox.id = `rr-author-${index}-options`;
        input.setAttribute('aria-controls', listbox.id);
        const addTyped = () =>
            addAffiliation(index, { name: input.value.trim() });

        createSearchCombobox({
            input,
            listbox,
            messages,
            announce: message => {
                row.querySelector('[data-part="search-status"]').textContent =
                    message;
            },
            search: (text, signal) =>
                searchStructures(
                    form.dataset.aurehal,
                    text,
                    messages.closed,
                    signal
                ),
            onSelect: ({ name, structureId }) =>
                addAffiliation(index, { name, structureId }),
            onManual: addTyped,
        });
        row.querySelector('[data-action="add-affiliation"]').addEventListener(
            'click',
            addTyped
        );
    }

    function toggleConsent(row, author) {
        row.querySelector('[data-part="consent"]').hidden =
            !needsReviewReportConsent(author);
    }

    function bindAuthorFields(row, author, index) {
        row.querySelectorAll('[data-field]').forEach(field => {
            const name = field.dataset.field;
            field.id = `rr-author-${index}-${name}`;
            row.querySelector(`[data-for="${name}"]`).htmlFor = field.id;
            const error = row.querySelector(`[data-error="${name}"]`);
            if (error) {
                error.id = `${field.id}-error`;
                field.setAttribute('aria-describedby', error.id);
            }
            if (name === 'affiliation') {
                return;
            }
            const isCheckbox = field.type === 'checkbox';
            if (isCheckbox) {
                field.checked = author[name] === true;
            } else {
                field.value = author[name] ?? '';
            }
            field.addEventListener(isCheckbox ? 'change' : 'input', () => {
                author[name] = isCheckbox ? field.checked : field.value;
                clearError(`author-${index}-${name}`);
                updateAuthorNames(row, author, index);
                toggleConsent(row, author);
            });
        });
    }

    function moveAuthor(index, step, action) {
        const target = index + step;
        const [author] = state.authors.splice(index, 1);
        state.authors.splice(target, 0, author);
        renderAuthors();
        announce(
            formatReviewReportText(messages.moved, nameOf(author), target + 1)
        );
        // The button that was used may now be disabled (first or last position)
        const row = authorList.children[target];
        const button = row.querySelector(`[data-action="${action}"]`);
        (button.disabled
            ? row.querySelector(
                  `[data-action="${action === 'up' ? 'down' : 'up'}"]`
              )
            : button
        ).focus();
    }

    function removeAuthor(index) {
        const [author] = state.authors.splice(index, 1);
        renderAuthors();
        announce(formatReviewReportText(messages.removed, nameOf(author)));
        const next = Math.min(index, state.authors.length - 1);
        (next >= 0 ? authorField(next, 'given') : byId('rr-person')).focus();
    }

    function bindAuthorActions(row, index) {
        const button = action => row.querySelector(`[data-action="${action}"]`);
        button('up').disabled = index === 0;
        button('down').disabled = index === state.authors.length - 1;
        button('up').addEventListener('click', () =>
            moveAuthor(index, -1, 'up')
        );
        button('down').addEventListener('click', () =>
            moveAuthor(index, 1, 'down')
        );
        button('remove').addEventListener('click', () => removeAuthor(index));
    }

    function renderAuthors() {
        const template = byId('rr-author-template');
        authorList.replaceChildren(
            ...state.authors.map((author, index) => {
                const row = template.content.firstElementChild.cloneNode(true);
                bindAuthorFields(row, author, index);
                bindAuthorActions(row, index);
                bindAffiliationSearch(row, index);
                renderAffiliations(row, author, index);
                updateAuthorNames(row, author, index);
                toggleConsent(row, author);
                return row;
            })
        );
    }

    function addAuthor() {
        const [role, position] = byId('rr-person').value.split('-');
        const person = people[role]?.[Number(position)];
        state.authors.push({
            given: person?.given ?? '',
            family: person?.family ?? '',
            role: person ? role : 'author',
            isReviewer: role === 'reviewer',
            orcid: '',
            idHal: null,
            affiliations: [],
            consent: false,
        });
        clearError('authors');
        renderAuthors();
        byId('rr-person').value = '';
        const index = state.authors.length - 1;
        authorField(index, role === 'reviewer' ? 'consent' : 'given').focus();
    }

    // --- Errors ---

    function showError(key, message) {
        const error = byId(`rr-${key}-error`);
        const field = byId(`rr-${key}`);
        if (!error || !field) {
            return;
        }
        // Consent asked by the server for a person whose role is not "reviewer"
        error.closest('[data-part="consent"]')?.removeAttribute('hidden');
        error.textContent = message;
        error.hidden = false;
        if (field.matches('input, select')) {
            field.setAttribute('aria-invalid', 'true');
        }
    }

    function clearError(key) {
        const error = byId(`rr-${key}-error`);
        if (error) {
            error.hidden = true;
            error.textContent = '';
        }
        byId(`rr-${key}`)?.removeAttribute('aria-invalid');
    }

    function clearErrors() {
        byId('rr-summary').hidden = true;
        form.querySelectorAll('.review-report-error').forEach(error => {
            clearError(error.id.replace(/^rr-|-error$/g, ''));
        });
    }

    function buildSummaryItem([key, message]) {
        const item = document.createElement('li');
        const link = document.createElement('a');
        link.href = `#rr-${key}`;
        link.textContent = message;
        link.addEventListener('click', event => {
            event.preventDefault();
            byId(`rr-${key}`)?.focus();
        });
        item.append(link);
        return item;
    }

    function showSummary(title, detail, errors) {
        const entries = Object.entries(errors);
        entries.forEach(([key, message]) => showError(key, message));
        byId('rr-summary-title').textContent = title;
        byId('rr-summary-detail').textContent = detail;
        byId('rr-summary-list').replaceChildren(
            ...entries.map(buildSummaryItem)
        );
        byId('rr-summary').hidden = false;
        byId('rr-summary').focus();
    }

    // --- Deposit ---

    function readAnswers() {
        const date = byId('rr-report_date');
        return {
            file: byId('rr-report').files[0],
            anonymity: byId('rr-anonymity').checked,
            isDateValid: date.value !== '' && date.checkValidity(),
        };
    }

    function openConfirmation() {
        const licence = byId('rr-licence');
        const reviewers = state.authors.filter(needsReviewReportConsent);
        byId('rr-confirm-authors').textContent = state.authors
            .map(authorFullName)
            .join(', ');
        byId('rr-confirm-licence').textContent =
            licence.options[licence.selectedIndex].text;
        byId('rr-confirm-reviewers').textContent =
            reviewers.map(authorFullName).join(', ') || messages.noReviewer;
        dialog.showModal();
    }

    function onSubmit(event) {
        event.preventDefault();
        clearErrors();
        const errors = findReviewReportErrors(
            state,
            readAnswers(),
            messages,
            Number(form.dataset.maxSize)
        );
        if (Object.keys(errors).length > 0) {
            showSummary(messages.summary, '', errors);
            return;
        }
        openConfirmation();
    }

    function buildBody() {
        const body = new FormData(form);
        body.set('authors', JSON.stringify(state.authors));
        state.domains.forEach(({ code }) => body.append('domains[]', code));
        return body;
    }

    function setSending(isSending) {
        byId('rr-submit').disabled = isSending;
        form.setAttribute('aria-busy', String(isSending));
        announce(isSending ? messages.sending : '');
    }

    async function send() {
        const response = await fetch(form.action, {
            method: 'POST',
            headers: {
                'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-Token':
                    document.querySelector('meta[name="csrf-token"]')
                        ?.content ?? '',
            },
            body: buildBody(),
        });
        return response.json();
    }

    async function deposit() {
        dialog.close();
        setSending(true);
        try {
            const answer = await send();
            if (answer.redirect) {
                isUnsaved = false;
                navigate(answer.redirect);
                return;
            }
            setSending(false);
            const detail = [answer.detail, messages.fileAgain];
            showSummary(
                answer.message,
                detail.filter(Boolean).join(' '),
                answer.errors ?? {}
            );
        } catch (_error) {
            // The report may have been sent: nothing tells whether the deposit went on
            setSending(false);
            showSummary(messages.network, '', {});
        }
    }

    /** The browser asks before leaving a form that was changed, or while the report is being sent */
    function onBeforeUnload(event) {
        if (isUnsaved) {
            event.preventDefault();
        }
    }

    function init() {
        const domainInput = byId('rr-domain-search');
        createSearchCombobox({
            input: domainInput,
            listbox: byId('rr-domain-options'),
            messages,
            announce: message => {
                byId('rr-domain-status').textContent = message;
            },
            search: (text, signal) =>
                searchDomains(
                    form.dataset.aurehal,
                    text,
                    document.documentElement.lang.slice(0, 2),
                    signal
                ),
            onSelect: ({ code, label }) => addDomain({ code, label }),
            onManual: addTypedDomain,
        });
        byId('rr-add-domain').addEventListener('click', addTypedDomain);
        byId('rr-add-author').addEventListener('click', addAuthor);
        byId('rr-confirm-cancel').addEventListener('click', () =>
            dialog.close()
        );
        byId('rr-confirm-send').addEventListener('click', deposit);
        form.addEventListener('submit', onSubmit);
        // Typing, and the buttons that add, move or remove
        ['input', 'click'].forEach(type =>
            form.addEventListener(type, event => {
                isUnsaved ||= event.target.matches(
                    'input, select, button[type="button"]'
                );
            })
        );
        window.addEventListener('beforeunload', onBeforeUnload);
        renderDomains();
        renderAuthors();
    }

    init();

    return { state, deposit };
}

document.addEventListener('DOMContentLoaded', () => {
    const form = document.getElementById('review-report-form');
    if (form) {
        createReviewReportForm(form);
    }
});

if (typeof module !== 'undefined' && module.exports) {
    module.exports = {
        buildAurehalQuery,
        createReviewReportForm,
        findReviewReportErrors,
        formatReviewReportText,
        searchDomains,
        searchStructures,
    };
}

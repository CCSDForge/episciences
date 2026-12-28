/**
 * List of the mail templates (public/js/administratemail/templates.js): search, filters and edition.
 */

// functions.js sets the page up once the document is ready: skipped here
const previous$ = global.$;
global.$ = () => ({ ready: () => {} });
global.stripAccents = require('../../../public/js/functions.js').stripAccents;
global.$ = previous$;
global.translate = text => text;
global.locale = 'en';

const {
    initTemplates,
    matchesFilters,
    normalizeText,
    readFilters,
    writeFilters,
} = require('../../../public/js/administratemail/templates.js');

const NO_FILTER = { q: '', recipient: '', custom: false };

describe('normalizeText', () => {
    it('ignores the case, the accents and the typographic apostrophes', () => {
        expect(normalizeText('Réponse de l’AUTEUR')).toBe(
            "reponse de l'auteur"
        );
    });
});

describe('matchesFilters', () => {
    const item = {
        text: normalizeText('Relecture Invitation à relire %%ARTICLE_ID%%'),
        audiences: ['reviewer', 'editorial-team'],
        custom: false,
    };

    it.each([
        ['no filter', {}, true],
        ['words in any order', { q: '  relire  INVITATION ' }, true],
        ['a tag', { q: '%%article_id%%' }, true],
        ['a missing word', { q: 'invitation auteur' }, false],
        ['one of the recipients', { recipient: 'editorial-team' }, true],
        ['another recipient', { recipient: 'author' }, false],
        ['customised only', { custom: true }, false],
        [
            'all filters together',
            { q: 'invitation', recipient: 'author' },
            false,
        ],
    ])('%s', (_label, filters, expected) => {
        expect(matchesFilters(item, { ...NO_FILTER, ...filters })).toBe(
            expected
        );
    });
});

describe('filters in the URL', () => {
    it('are read back as written', () => {
        const filters = { q: 'été & co', recipient: 'author', custom: true };

        expect(readFilters(writeFilters(filters))).toEqual(filters);
    });

    it('leave the URL without query string when empty', () => {
        expect(writeFilters({ ...NO_FILTER, q: '  ' })).toBe('');
        expect(readFilters('')).toEqual(NO_FILTER);
    });
});

describe('list', () => {
    const row = (key, search, audiences, custom) => `
        <li class="mail-template" data-key="${key}" data-search="${search}" data-audiences="${audiences}" data-custom="${custom}">
            <button type="button" data-edit-url="/administratemail/edittemplate?id=1" aria-label="Edit - ${key}">Edit</button>
            <form class="delete-template-form" data-name="<b>${key}</b>"><button type="submit">Revert</button></form>
            <div class="mail-template-tag">%%ID%% Identifiant</div><div class="mail-template-tag">%%TITLE%% Titre</div>
        </li>`;
    let jQueryHandlers;

    const visibleKeys = () =>
        Array.from(
            document.querySelectorAll('.mail-template:not([hidden])'),
            element => element.dataset.key
        );
    const type = text => {
        const input = document.getElementById('templates-query');
        input.value = text;
        input.dispatchEvent(new Event('input', { bubbles: true }));
    };
    const text = id => document.getElementById(id).textContent;

    beforeEach(() => {
        jest.useFakeTimers();
        sessionStorage.clear();
        window.history.replaceState(null, '', '/administratemail/templates');
        jQueryHandlers = {};
        const chain = {
            on(name, _selector, handler) {
                jQueryHandlers[name] = handler;
                return chain;
            },
        };
        global.$ = () => chain;
        global.openModal = jest.fn();
        global.bootbox = { setDefaults: jest.fn(), confirm: jest.fn() };
        Element.prototype.scrollIntoView = jest.fn();
        document.body.innerHTML = `
            <div id="templates" data-page="tagslist">
                <form id="templates-filters" hidden>
                    <input type="search" id="templates-query" name="q">
                    <select name="recipient"><option value=""></option><option value="author"></option><option value="reviewer"></option></select>
                    <input type="checkbox" name="custom" value="1">
                    <button type="reset">Clear</button>
                </form>
                <p id="templates-count"></p><p id="templates-status"></p><p id="templates-empty" hidden>None</p>
                <nav class="mail-templates-nav"><ul>
                    <li><a href="#category-a"><span class="badge">2</span></a></li>
                    <li><a href="#category-b"><span class="badge">1</span></a></li>
                </ul></nav>
                <section id="category-a" class="mail-templates-category"><ul>
                    ${row('accepted', 'Article accepté', 'author', '1')}
                    ${row('refused', 'Article refusé', 'author reviewer', '0')}
                </ul></section>
                <section id="category-b" class="mail-templates-category"><ul>
                    ${row('invitation', 'Invitation à relire', 'reviewer', '0')}
                </ul></section>
                <a href="/administratemail/tagslist#refused" data-keep-filters>Tags</a>
            </div>`;
    });

    afterEach(() => jest.useRealTimers());

    it('shows the search form and all templates', () => {
        initTemplates();

        expect(document.getElementById('templates-filters').hidden).toBe(false);
        expect(visibleKeys()).toEqual(['accepted', 'refused', 'invitation']);
        expect(window.location.search).toBe('');
        expect(text('templates-count')).toBe('3 template(s)');
        expect(document.querySelector('[type="reset"]').hidden).toBe(true);
    });

    it('hides the other templates, the empty categories and updates the counters and the URL', () => {
        initTemplates();
        type('ACCEPTE');

        expect(visibleKeys()).toEqual(['accepted']);
        expect(document.getElementById('category-b').hidden).toBe(true);
        expect(document.querySelector('[href="#category-a"]').textContent).toBe(
            '1'
        );
        expect(
            document.querySelector('[href="#category-b"]').parentElement.hidden
        ).toBe(true);
        expect(window.location.search).toBe('?q=ACCEPTE');
        expect(text('templates-count')).toBe('1 template(s) sur 3');
        expect(document.querySelector('[type="reset"]').hidden).toBe(false);
    });

    it('keeps the filters in the links to the other page', () => {
        initTemplates();
        const link = document.querySelector('a[data-keep-filters]');
        type('refusé');
        expect(link.href).toBe(
            'http://localhost/administratemail/tagslist?q=refus%C3%A9#refused'
        );
        type('');
        expect(link.href).toBe(
            'http://localhost/administratemail/tagslist#refused'
        );
    });

    it('points out the tags matching the search', () => {
        initTemplates();
        const marked = () =>
            Array.from(
                document.querySelectorAll('.is-match'),
                tag => tag.textContent
            );

        type('TITRE');
        expect(new Set(marked())).toEqual(new Set(['%%TITLE%% Titre']));
        type(' ');
        expect(marked()).toEqual([]);
    });

    it.each([
        ['kept when they show the template', 'refuse', ['refused']],
        [
            'cleared when they hide the template',
            'accepte',
            ['accepted', 'refused', 'invitation'],
        ],
    ])('filters are %s asked by the URL', (_label, q, expected) => {
        window.history.replaceState(null, '', `?q=${q}#refused`);
        initTemplates();

        expect(visibleKeys()).toEqual(expected);
        expect(Element.prototype.scrollIntoView.mock.contexts[0]).toBe(
            document.querySelector('[data-key="refused"]')
        );
        expect(window.location.hash).toBe('#refused');

        jest.runAllTimers();
        expect(document.activeElement).toBe(document.body);
    });

    it('keeps a new search after a reload, whatever the template asked before', () => {
        window.history.replaceState(null, '', '#refused');
        initTemplates();
        type('accepte');
        expect(window.location.hash).toBe('');

        initTemplates();
        expect(visibleKeys()).toEqual(['accepted']);
        expect(window.location.search).toBe('?q=accepte');
    });

    it('announces the result once the user stops typing', () => {
        initTemplates();
        type('art');
        type('zzz');

        expect(document.getElementById('templates-empty').hidden).toBe(false);
        expect(text('templates-status')).toBe('');
        jest.runAllTimers();
        expect(text('templates-status')).toBe('None');
    });

    it('clears the filters and gives the focus back to the search field', () => {
        window.history.replaceState(null, '', '?q=zzz&custom=1');
        initTemplates();
        expect(visibleKeys()).toEqual([]);

        document.querySelector('[type="reset"]').click();
        jest.runAllTimers();

        expect(visibleKeys()).toHaveLength(3);
        expect(document.activeElement.id).toBe('templates-query');
        expect(window.location.search).toBe('');
    });

    it('ignores an unknown recipient in the URL', () => {
        window.history.replaceState(null, '', '?recipient=unknown');
        initTemplates();

        expect(visibleKeys()).toHaveLength(3);
    });

    it('opens the edition, then gives the focus back to its button', () => {
        initTemplates();
        const button = document.querySelector('[data-edit-url]');
        button.click();

        expect(openModal).toHaveBeenCalledWith(
            '/administratemail/edittemplate?id=1',
            'Edit - accepted',
            {},
            expect.any(Event)
        );
        jQueryHandlers['hidden.bs.modal']();
        expect(document.activeElement).toBe(button);
    });

    it('finds the filters and the template again after a save', () => {
        window.history.replaceState(null, '', '?q=article');
        initTemplates();
        document.querySelectorAll('[data-edit-url]')[1].click();
        const form = document.createElement('form');
        form.setAttribute('action', '/administratemail/savetemplate?id=1');
        jQueryHandlers.submit({ target: form });
        expect(form.getAttribute('action')).toBe(
            '/administratemail/savetemplate?id=1&page=tagslist'
        );

        document.activeElement.blur();
        window.history.replaceState(null, '', '/administratemail/templates');
        initTemplates();

        expect(visibleKeys()).toEqual(['accepted', 'refused']);
        expect(document.activeElement.getAttribute('aria-label')).toBe(
            'Edit - refused'
        );
        expect(sessionStorage).toHaveLength(0);
    });

    it.each([
        ['hidden by the filters', 'refused'],
        ['no longer listed', 'unknown'],
    ])(
        'gives the focus to the search field when the template is %s',
        (_label, key) => {
            sessionStorage.setItem(
                'mailTemplates.return',
                JSON.stringify({ search: '?custom=1', key })
            );
            initTemplates();

            expect(visibleKeys()).toEqual(['accepted']);
            expect(document.activeElement.id).toBe('templates-query');
        }
    );

    it('names the deletion of a variant in its confirmation', () => {
        initTemplates();
        const form = document.querySelector('.delete-template-form');
        form.dataset.variant = '1';
        form.dispatchEvent(
            new Event('submit', { bubbles: true, cancelable: true })
        );

        expect(bootbox.confirm.mock.calls[0][0].textContent).toContain(
            'Supprimer la variante « <b>accepted</b> »'
        );
    });

    it('asks for a confirmation showing the name as text before a revert', () => {
        initTemplates();
        const form = document.querySelector('.delete-template-form');
        form.submit = jest.fn();
        form.dispatchEvent(
            new Event('submit', { bubbles: true, cancelable: true })
        );

        const [message, answer] = bootbox.confirm.mock.calls[0];
        expect(message.textContent).toContain('« <b>accepted</b> »');
        expect(message.children).toHaveLength(0);

        answer(false);
        expect(form.submit).not.toHaveBeenCalled();
        answer(true);
        expect(form.submit).toHaveBeenCalledTimes(1);
    });
});

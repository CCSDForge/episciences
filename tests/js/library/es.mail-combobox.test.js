global.JS_PREFIX_URL = '/dev/';
const EpMailCombobox = require('../../../public/js/library/es.mail-combobox.js');

const ADA = {
    uid: 1,
    fullname: 'Ada Lovelace',
    username: 'ada',
    mail: 'ada@example.org',
    roles: ['editor'],
    group: 'staff',
    paperRole: null,
};
const AUTHOR = {
    uid: 2,
    fullname: 'Alan Author',
    username: 'alan',
    mail: 'alan@example.org',
    roles: [],
    group: 'paper',
    paperRole: 'author',
};
const OTHER = {
    uid: 3,
    fullname: 'Grace Other',
    username: 'grace',
    mail: 'grace@example.org',
    roles: ['reviewer'],
    group: 'other',
    paperRole: null,
};

function setUp(fetcher, extra = {}) {
    document.body.innerHTML = `
        <form>
            <div class="col">
                <input type="text" id="cc" aria-describedby="cc-help">
                <span id="cc-help">help</span>
            </div>
        </form>`;
    const input = document.getElementById('cc');
    const callbacks = {
        onSelect: jest.fn(),
        onFreeEntry: jest.fn(() => true),
        onBackspaceEmpty: jest.fn(),
    };
    const combobox = EpMailCombobox.attach(
        input,
        Object.assign({ docId: 12, fetcher, debounceMs: 250 }, callbacks, extra)
    );
    return { input, combobox, callbacks };
}

function type(input, value) {
    input.value = value;
    input.dispatchEvent(new Event('input', { bubbles: true }));
}

function key(input, name) {
    const event = new KeyboardEvent('keydown', {
        key: name,
        bubbles: true,
        cancelable: true,
    });
    input.dispatchEvent(event);
    return event;
}

async function searchFor(input, value) {
    type(input, value);
    jest.advanceTimersByTime(250);
    // let the fetcher promise and the rendering settle
    await Promise.resolve();
    await Promise.resolve();
}

describe('es.mail-combobox', () => {
    beforeEach(() => {
        jest.useFakeTimers();
    });

    afterEach(() => {
        jest.useRealTimers();
    });

    describe('ARIA structure', () => {
        test('the input is a combobox controlling a listbox, with a status region from the start', () => {
            const { input, combobox } = setUp(jest.fn());

            expect(input.getAttribute('role')).toBe('combobox');
            expect(input.getAttribute('aria-autocomplete')).toBe('list');
            expect(input.getAttribute('aria-expanded')).toBe('false');
            expect(input.getAttribute('aria-controls')).toBe('cc-listbox');
            expect(input.getAttribute('autocomplete')).toBe('off');
            expect(combobox.listbox.getAttribute('role')).toBe('listbox');
            expect(combobox.listbox.hidden).toBe(true);
            expect(combobox.status.getAttribute('role')).toBe('status');
            expect(document.getElementById('cc-status')).not.toBeNull();
        });

        test('the suggestions share a container with the input only, so that they overlay the content below', () => {
            const { input, combobox } = setUp(jest.fn());

            const container = input.parentElement;
            expect(container.classList).toContain('ep-combobox');
            expect(Array.from(container.children)).toEqual([
                input,
                combobox.toggle,
                combobox.listbox,
            ]);
            expect(container.parentElement.classList).toContain('col');
        });

        test('attaching twice is ignored', () => {
            const { input } = setUp(jest.fn());

            expect(EpMailCombobox.attach(input, {})).toBeNull();
            expect(document.querySelectorAll('[role="listbox"]')).toHaveLength(
                1
            );
        });
    });

    describe('search', () => {
        test('waits for 2 characters and announces it', () => {
            const fetcher = jest.fn(() => Promise.resolve([]));
            const { input, combobox } = setUp(fetcher);

            type(input, ' a ');
            jest.advanceTimersByTime(1000);

            expect(fetcher).not.toHaveBeenCalled();
            expect(combobox.status.textContent).toBe(
                'Saisissez au moins 2 caractères.'
            );
        });

        test('is debounced and sent with the paper of the mail', () => {
            const fetcher = jest.fn(() => Promise.resolve([]));
            const { input } = setUp(fetcher);

            type(input, 'ad');
            type(input, 'ada');
            jest.advanceTimersByTime(249);
            expect(fetcher).not.toHaveBeenCalled();

            jest.advanceTimersByTime(1);
            expect(fetcher).toHaveBeenCalledTimes(1);
            expect(fetcher.mock.calls[0][0]).toMatchObject({
                query: 'ada',
                docId: 12,
            });
        });

        test('aborts the previous request', async () => {
            const signals = [];
            const fetcher = jest.fn(params => {
                signals.push(params.signal);
                return new Promise(() => {});
            });
            const { input } = setUp(fetcher);

            await searchFor(input, 'ad');
            await searchFor(input, 'ada');

            expect(signals[0].aborted).toBe(true);
            expect(signals[1].aborted).toBe(false);
        });

        test('groups the suggestions: paper participants, editorial staff, others', async () => {
            const { input, combobox } = setUp(() =>
                Promise.resolve([OTHER, ADA, AUTHOR])
            );

            await searchFor(input, 'a');
            await searchFor(input, 'al');

            const groups = combobox.listbox.querySelectorAll('[role="group"]');
            expect(groups).toHaveLength(3);
            const labels = Array.from(groups).map(
                group =>
                    document.getElementById(
                        group.getAttribute('aria-labelledby')
                    ).textContent
            );
            expect(labels).toEqual([
                "Intervenants de l'article",
                'Équipe éditoriale',
                'Autres utilisateurs',
            ]);
            const options =
                combobox.listbox.querySelectorAll('[role="option"]');
            expect(
                Array.from(options).map(
                    o => o.querySelector('.ep-recipient-email').textContent
                )
            ).toEqual([
                'alan@example.org',
                'ada@example.org',
                'grace@example.org',
            ]);
            expect(input.getAttribute('aria-expanded')).toBe('true');
            expect(combobox.status.textContent).toContain('3 suggestions');
        });

        test('shows the name, username, roles and email of a suggestion', async () => {
            const { input, combobox } = setUp(() => Promise.resolve([AUTHOR]));

            await searchFor(input, 'al');

            const option = combobox.listbox.querySelector('[role="option"]');
            expect(option.textContent).toContain('Alan Author');
            expect(option.textContent).toContain('(alan)');
            expect(option.querySelector('.ep-recipient-role').textContent).toBe(
                'author'
            );
            expect(option.textContent).toContain('alan@example.org');
        });

        test('the role badges have the colors of the users list, a co-author the color of the authors', async () => {
            const coauthor = Object.assign({}, AUTHOR, {
                paperRole: 'coauthor',
                roles: ['guest_editor', 'reviewer'],
            });
            const { input, combobox } = setUp(() =>
                Promise.resolve([coauthor])
            );

            await searchFor(input, 'al');

            const badges = Array.from(
                combobox.listbox.querySelectorAll('.ep-recipient-role')
            );
            expect(badges.map(badge => badge.className)).toEqual([
                'label ep-recipient-role role-author',
                'label ep-recipient-role role-guest_editor',
                'label ep-recipient-role role-reviewer',
            ]);
        });

        test('renders the values as text', async () => {
            const evil = Object.assign({}, ADA, {
                fullname: '<img src=x onerror=alert(1)>',
            });
            const { input, combobox } = setUp(() => Promise.resolve([evil]));

            await searchFor(input, 'ad');

            expect(combobox.listbox.querySelector('img')).toBeNull();
            expect(combobox.listbox.textContent).toContain(
                '<img src=x onerror=alert(1)>'
            );
        });

        test('announces when nothing is found', async () => {
            const { input, combobox } = setUp(() => Promise.resolve([]));

            await searchFor(input, 'zz');

            expect(input.getAttribute('aria-expanded')).toBe('false');
            expect(combobox.status.textContent).toBe(
                'Aucun résultat, vous pouvez saisir une adresse e-mail.'
            );
        });

        test('a refused or failed search still lets the user type an address', async () => {
            const error = new Error('Forbidden');
            error.status = 403;
            const { input, combobox, callbacks } = setUp(() =>
                Promise.reject(error)
            );

            await searchFor(input, 'ada@example.org');
            await Promise.resolve();

            expect(combobox.status.textContent).toBe(
                'Recherche indisponible, vous pouvez saisir une adresse e-mail.'
            );
            key(input, 'Enter');
            expect(callbacks.onFreeEntry).toHaveBeenCalledWith(
                'ada@example.org'
            );
        });
    });

    describe('browsable list', () => {
        const EDITOR = {
            uid: 4,
            fullname: 'Ed Itor',
            username: 'ed',
            mail: 'ed@example.org',
            roles: ['editor'],
            group: 'staff',
            paperRole: null,
        };
        const EDITOR_2 = Object.assign({}, EDITOR, {
            uid: 5,
            fullname: 'Ed Two',
            mail: 'ed2@example.org',
        });

        async function settle() {
            for (let i = 0; i < 5; i++) {
                await Promise.resolve();
            }
        }

        function fetcherFor(byRole) {
            return jest.fn(params =>
                Promise.resolve(
                    params.role ? byRole[params.role] || [] : [AUTHOR]
                )
            );
        }

        /** Text of an option as read by screen readers (without its aria-hidden arrow) */
        function spokenText(option) {
            const copy = option.cloneNode(true);
            copy.querySelectorAll('[aria-hidden="true"]').forEach(node =>
                node.remove()
            );
            return copy.textContent;
        }

        function optionTexts(combobox) {
            return Array.from(
                combobox.listbox.querySelectorAll('[role="option"]')
            ).map(spokenText);
        }

        function groupLabels(combobox) {
            return Array.from(
                combobox.listbox.querySelectorAll('.ep-mail-ac-group-label')
            ).map(label => label.textContent);
        }

        function clickOption(combobox, text) {
            const options = Array.from(
                combobox.listbox.querySelectorAll('[role="option"]')
            );
            (
                options.find(option => spokenText(option) === text) ||
                options.find(option => spokenText(option).includes(text))
            ).click();
        }

        test('a click in the empty input lists the participants of the paper, then the editorial groups', async () => {
            const fetcher = fetcherFor({});
            const { input, combobox } = setUp(fetcher);

            input.click();
            await settle();

            expect(fetcher).toHaveBeenCalledWith(
                expect.objectContaining({ docId: 12 })
            );
            expect(fetcher.mock.calls[0][0].query).toBeUndefined();
            expect(groupLabels(combobox)).toEqual([
                "Intervenants de l'article",
                'Équipe éditoriale',
            ]);
            expect(optionTexts(combobox)).toEqual(
                expect.arrayContaining(['Rédacteurs en chef', 'Webmasters'])
            );
            expect(input.getAttribute('aria-expanded')).toBe('true');
            expect(combobox.toggle.getAttribute('aria-expanded')).toBe('true');
        });

        test('without a paper, only the editorial groups are listed, without request', async () => {
            const fetcher = fetcherFor({});
            const { input, combobox } = setUp(fetcher, { docId: null });

            input.click();
            await settle();

            expect(fetcher).not.toHaveBeenCalled();
            expect(groupLabels(combobox)).toEqual(['Équipe éditoriale']);
        });

        test('Down arrow in the empty input opens the list on its first option', async () => {
            const { input, combobox } = setUp(fetcherFor({}));

            key(input, 'ArrowDown');
            await settle();

            const first = combobox.listbox.querySelector('[role="option"]');
            expect(first.textContent).toContain('Alan Author');
            expect(input.getAttribute('aria-activedescendant')).toBe(first.id);
        });

        test('the arrow button opens and closes the list, the focus staying in the input', async () => {
            const { input, combobox } = setUp(fetcherFor({}));

            combobox.toggle.click();
            await settle();
            expect(combobox.listbox.hidden).toBe(false);
            expect(document.activeElement).toBe(input);

            combobox.toggle.click();
            expect(combobox.listbox.hidden).toBe(true);
            expect(combobox.toggle.getAttribute('tabindex')).toBe('-1');
        });

        test('the list stays open after a choice, and shows the chosen recipients as such', async () => {
            const chosen = new Set();
            const { input, combobox, callbacks } = setUp(fetcherFor({}), {
                onSelect: jest.fn(recipient => chosen.add(recipient.uid)),
                isChosen: recipient => chosen.has(recipient.uid),
            });
            input.click();
            await settle();

            clickOption(combobox, 'Alan Author');

            expect(callbacks.onSelect).not.toHaveBeenCalled();
            expect(combobox.listbox.hidden).toBe(false);
            const option = combobox.listbox.querySelector('[role="option"]');
            expect(option.getAttribute('aria-disabled')).toBe('true');
            expect(option.textContent).toContain('Déjà destinataire');
        });

        test('a group lists its members, which can be added one by one or all at once', async () => {
            const chosen = new Set([4]);
            const onSelect = jest.fn(recipient => chosen.add(recipient.uid));
            const fetcher = fetcherFor({ editor: [EDITOR, EDITOR_2, OTHER] });
            const { input, combobox } = setUp(fetcher, {
                onSelect,
                isChosen: recipient => chosen.has(recipient.uid),
            });
            input.click();
            await settle();

            clickOption(combobox, 'Rédacteurs');
            await settle();

            expect(fetcher).toHaveBeenLastCalledWith(
                expect.objectContaining({ role: 'editor', docId: 12 })
            );
            expect(groupLabels(combobox)).toEqual(['Rédacteurs']);
            expect(optionTexts(combobox).slice(0, 2)).toEqual([
                'Retour aux groupes',
                'Ajouter tout le groupe (2)',
            ]);
            expect(combobox.status.textContent).toBe(
                'Rédacteurs : 3 utilisateurs'
            );

            clickOption(combobox, 'Ajouter tout le groupe');

            expect(onSelect.mock.calls).toEqual([
                [EDITOR_2, { silent: true }],
                [OTHER, { silent: true }],
            ]);
            expect(combobox.status.textContent).toBe(
                '2 destinataires ajoutés.'
            );
            expect(optionTexts(combobox)).not.toContain(
                'Ajouter tout le groupe (0)'
            );
            expect(combobox.listbox.hidden).toBe(false);
        });

        test('a group listed partially says so and is not offered whole', async () => {
            const partial = [EDITOR, EDITOR_2];
            partial.truncated = true;
            const fetcher = fetcherFor({ editor: partial });
            const { input, combobox } = setUp(fetcher);
            input.click();
            await settle();

            clickOption(combobox, 'Rédacteurs');
            await settle();

            expect(groupLabels(combobox)).toEqual([
                'Rédacteurs : les 2 premiers',
            ]);
            expect(optionTexts(combobox)).not.toContain(
                'Ajouter tout le groupe (2)'
            );
            expect(combobox.status.textContent).toBe(
                'Rédacteurs : les 2 premiers utilisateurs, saisissez un nom pour trouver les autres'
            );
        });

        test('"Back to the groups" shows the participants and the groups again', async () => {
            const fetcher = fetcherFor({ webmaster: [EDITOR] });
            const { input, combobox } = setUp(fetcher);
            input.click();
            await settle();
            clickOption(combobox, 'Webmasters');
            await settle();

            clickOption(combobox, 'Retour aux groupes');
            await settle();

            expect(groupLabels(combobox)).toEqual([
                "Intervenants de l'article",
                'Équipe éditoriale',
            ]);
            // The participants are asked once
            expect(fetcher.mock.calls.filter(c => !c[0].role)).toHaveLength(1);
        });

        test('typing switches from browsing to the search', async () => {
            const fetcher = jest.fn(params =>
                Promise.resolve(params.query ? [OTHER] : [AUTHOR])
            );
            const { input, combobox, callbacks } = setUp(fetcher);
            input.click();
            await settle();

            await searchFor(input, 'gr');
            await settle();
            key(input, 'Enter');

            expect(callbacks.onSelect).toHaveBeenCalledWith(OTHER);
            expect(combobox.listbox.hidden).toBe(true);
        });
    });

    describe('keyboard', () => {
        async function opened() {
            const context = setUp(() => Promise.resolve([AUTHOR, ADA, OTHER]));
            await searchFor(context.input, 'al');
            return context;
        }

        test('arrows move the active option', async () => {
            const { input, combobox } = await opened();
            const options =
                combobox.listbox.querySelectorAll('[role="option"]');

            expect(key(input, 'ArrowDown').defaultPrevented).toBe(true);
            expect(input.getAttribute('aria-activedescendant')).toBe(
                options[0].id
            );
            expect(options[0].getAttribute('aria-selected')).toBe('true');

            key(input, 'ArrowDown');
            expect(input.getAttribute('aria-activedescendant')).toBe(
                options[1].id
            );
            expect(options[0].getAttribute('aria-selected')).toBe('false');

            key(input, 'ArrowUp');
            expect(input.getAttribute('aria-activedescendant')).toBe(
                options[0].id
            );
        });

        test('a new search leaves no option active', async () => {
            const { input, combobox } = await opened();
            key(input, 'ArrowDown');
            key(input, 'ArrowDown');

            await searchFor(input, 'ala');

            expect(input.hasAttribute('aria-activedescendant')).toBe(false);
            expect(
                combobox.listbox.querySelector('[aria-selected="true"]')
            ).toBeNull();
        });

        test('Home and End go to the first and last options', async () => {
            const { input, combobox } = await opened();
            const options =
                combobox.listbox.querySelectorAll('[role="option"]');

            key(input, 'ArrowDown');
            key(input, 'End');
            expect(input.getAttribute('aria-activedescendant')).toBe(
                options[2].id
            );
            key(input, 'Home');
            expect(input.getAttribute('aria-activedescendant')).toBe(
                options[0].id
            );
        });

        test('Enter chooses the active option', async () => {
            const { input, callbacks } = await opened();

            key(input, 'ArrowDown');
            key(input, 'ArrowDown');
            expect(key(input, 'Enter').defaultPrevented).toBe(true);

            expect(callbacks.onSelect).toHaveBeenCalledWith(ADA);
            expect(input.value).toBe('');
            expect(input.getAttribute('aria-expanded')).toBe('false');
            expect(input.hasAttribute('aria-activedescendant')).toBe(false);
        });

        test('Enter chooses the only suggestion', async () => {
            const { input, callbacks } = setUp(() => Promise.resolve([ADA]));
            await searchFor(input, 'Lovelace');

            expect(key(input, 'Enter').defaultPrevented).toBe(true);

            expect(callbacks.onSelect).toHaveBeenCalledWith(ADA);
        });

        test('a click on a suggestion chooses it', async () => {
            const { combobox, callbacks } = await opened();

            combobox.listbox.querySelectorAll('[role="option"]')[2].click();

            expect(callbacks.onSelect).toHaveBeenCalledWith(OTHER);
        });

        test('Escape closes the list, then clears the input, without closing the modal', async () => {
            const { input } = await opened();
            const modalHandler = jest.fn();
            document.body.addEventListener('keydown', modalHandler);

            key(input, 'Escape');
            expect(input.getAttribute('aria-expanded')).toBe('false');
            expect(input.value).toBe('al');

            key(input, 'Escape');
            expect(input.value).toBe('');
            expect(modalHandler).not.toHaveBeenCalled();

            key(input, 'Escape');
            expect(modalHandler).toHaveBeenCalledTimes(1);
        });

        test('Backspace in the empty input hands over to the recipients list, without removing', () => {
            const { input, callbacks } = setUp(jest.fn());

            expect(key(input, 'Backspace').defaultPrevented).toBe(true);
            expect(callbacks.onBackspaceEmpty).toHaveBeenCalledTimes(1);

            input.value = 'a';
            key(input, 'Backspace');
            expect(callbacks.onBackspaceEmpty).toHaveBeenCalledTimes(1);
        });
    });

    describe('typed addresses', () => {
        test.each([['Enter'], [','], [';']])(
            '%s adds the typed address',
            separator => {
                const { input, callbacks } = setUp(jest.fn());

                input.value = 'Some One <some.one@example.org>';
                expect(key(input, separator).defaultPrevented).toBe(true);

                expect(callbacks.onFreeEntry).toHaveBeenCalledWith(
                    'Some One <some.one@example.org>'
                );
                expect(input.value).toBe('');
            }
        );

        test('Tab adds the typed address without trapping the focus', () => {
            const { input, callbacks } = setUp(jest.fn());

            input.value = 'a@example.org';
            expect(key(input, 'Tab').defaultPrevented).toBe(false);
            expect(callbacks.onFreeEntry).toHaveBeenCalledWith('a@example.org');
        });

        test('an invalid address stays in the input with an error tied to it', () => {
            const { input, callbacks } = setUp(jest.fn());

            input.value = 'not an address';
            key(input, 'Enter');

            expect(callbacks.onFreeEntry).not.toHaveBeenCalled();
            expect(input.value).toBe('not an address');
            expect(input.getAttribute('aria-invalid')).toBe('true');
            const error = document.getElementById('cc-error');
            expect(error.hidden).toBe(false);
            expect(error.textContent).toBe(
                'Adresse e-mail invalide : not an address'
            );
            expect(input.getAttribute('aria-describedby')).toBe(
                'cc-help cc-error'
            );

            type(input, 'a@example.org');
            expect(input.hasAttribute('aria-invalid')).toBe(false);
            expect(input.getAttribute('aria-describedby')).toBe('cc-help');
        });

        test('pasting several addresses adds the valid ones and keeps the others', () => {
            const { input, callbacks } = setUp(jest.fn());
            const event = new Event('paste', {
                bubbles: true,
                cancelable: true,
            });
            event.clipboardData = {
                getData: () => 'a@example.org; wrong\nb@example.org',
            };

            input.dispatchEvent(event);

            expect(event.defaultPrevented).toBe(true);
            expect(callbacks.onFreeEntry.mock.calls).toEqual([
                ['a@example.org'],
                ['b@example.org'],
            ]);
            expect(input.value).toBe('wrong');
            expect(input.getAttribute('aria-invalid')).toBe('true');
        });

        test('a paste replaces the selection, at the caret', () => {
            const { input, callbacks } = setUp(jest.fn());
            input.value = 'a@example.org, XX';
            input.setSelectionRange(15, 17);
            const event = new Event('paste', {
                bubbles: true,
                cancelable: true,
            });
            event.clipboardData = { getData: () => 'b@example.org;' };

            input.dispatchEvent(event);

            expect(callbacks.onFreeEntry.mock.calls).toEqual([
                ['a@example.org'],
                ['b@example.org'],
            ]);
            expect(input.value).toBe('');
        });

        test('Enter during an input method composition is left to it', () => {
            const { input, callbacks } = setUp(jest.fn());
            input.value = 'a@example.org';
            const event = new KeyboardEvent('keydown', {
                key: 'Enter',
                isComposing: true,
                bubbles: true,
                cancelable: true,
            });

            input.dispatchEvent(event);

            expect(event.defaultPrevented).toBe(false);
            expect(callbacks.onFreeEntry).not.toHaveBeenCalled();
        });

        test.each([['blur'], ['Tab']])(
            'a name typed without choosing a suggestion stays, without error (%s)',
            way => {
                const { input, callbacks } = setUp(jest.fn());

                input.value = 'Dupont';
                if (way === 'Tab') {
                    key(input, 'Tab');
                } else {
                    input.dispatchEvent(new Event('blur'));
                }

                expect(callbacks.onFreeEntry).not.toHaveBeenCalled();
                expect(input.value).toBe('Dupont');
                expect(input.hasAttribute('aria-invalid')).toBe(false);
            }
        );

        test('leaving the input adds the typed address', () => {
            const { input, callbacks } = setUp(jest.fn());

            input.value = 'a@example.org';
            input.dispatchEvent(new Event('blur'));

            expect(callbacks.onFreeEntry).toHaveBeenCalledWith('a@example.org');
        });
    });

    describe('helpers', () => {
        test.each([
            ['a@example.org', 'a@example.org'],
            ['<a@example.org>', 'a@example.org'],
            ['Ada Lovelace <a@example.org>', 'a@example.org'],
            ['Ada Lovelace', ''],
        ])('extractEmail(%s)', (raw, email) => {
            expect(EpMailCombobox.extractEmail(raw)).toBe(email);
        });

        test('splitAddresses splits on commas, semicolons and new lines', () => {
            expect(
                EpMailCombobox.splitAddresses(' a@x.org,b@x.org;\nc@x.org ;; ')
            ).toEqual(['a@x.org', 'b@x.org', 'c@x.org']);
        });

        test('fetchRecipients sends a same-origin XHR GET and reads the results', async () => {
            global.fetch = jest.fn(() =>
                Promise.resolve({
                    ok: true,
                    json: () => Promise.resolve({ results: [ADA] }),
                })
            );

            const results = await EpMailCombobox.fetchRecipients({
                query: 'ad a',
                docId: 12,
                role: '',
            });

            expect([...results]).toEqual([ADA]);
            expect(results.truncated).toBe(false);
            const [url, options] = global.fetch.mock.calls[0];
            const parsed = new URL(url);
            expect(parsed.pathname).toBe('/dev/administratemail/getrecipients');
            expect(parsed.searchParams.get('q')).toBe('ad a');
            expect(parsed.searchParams.get('docid')).toBe('12');
            expect(parsed.searchParams.has('role')).toBe(false);
            expect(options.method).toBe('GET');
            expect(options.credentials).toBe('same-origin');
            expect(options.headers['X-Requested-With']).toBe('XMLHttpRequest');
        });

        test('fetchRecipients rejects a refused search', async () => {
            global.fetch = jest.fn(() =>
                Promise.resolve({ ok: false, status: 403 })
            );

            await expect(
                EpMailCombobox.fetchRecipients({ query: 'ad' })
            ).rejects.toMatchObject({
                status: 403,
            });
        });
    });
});

/**
 * Live strength meter of a new password field (marked with data-password-rules, see NewPasswordFields).
 *
 * It shows the rules of the password (length, no personal word, hard to guess and, on a password change, different
 * from the current password) with their state, a strength level
 * and advice, and tells screen readers the result once typing pauses. The server checks the same rules
 * (Episciences\User\PasswordPolicy): the meter only guides, it never blocks the submission.
 *
 * Security: the password stays in the page. The estimate is computed in the browser (zxcvbn, local dictionaries,
 * see assets/password-strength.js); nothing is sent, stored, logged nor written in the DOM, and the results of the
 * estimate (which hold the password) are not kept.
 */
(function () {
    'use strict';

    /**
     * Looked up at each call: /js/translation.php is added by the layout, after the scripts of the view
     * @param {string} text
     * @returns {string}
     */
    function translate(text) {
        return typeof window.translate === 'function'
            ? window.translate(text)
            : text;
    }

    /** Delay before the result is told to screen readers: not at every key */
    const ANNOUNCE_DELAY = 1200;

    /** Delay before a new estimate, while typing */
    const ESTIMATE_DELAY = 150;

    const LEVELS = [
        'Robustesse : très faible',
        'Robustesse : faible',
        'Robustesse : moyenne',
        'Robustesse : presque suffisante',
        'Robustesse : suffisante',
    ];

    const PERSONAL_WORD_LENGTH = 4;
    const PERSONAL_PART_LENGTH = 5;

    /**
     * Lower-case letters and digits of a text, without the separators (as PasswordPolicy::letters())
     * @param {string} value
     * @returns {string}
     */
    function letters(value) {
        return value.toLowerCase().replace(/[^\p{L}\p{N}]+/gu, '');
    }

    /**
     * Words a password must not contain (as PasswordPolicy::personalWords())
     * @param {string[]} identifiers
     * @param {string} siteName
     * @returns {string[]}
     */
    function personalWords(identifiers, siteName) {
        const words = [siteName];

        identifiers.forEach(function (identifier) {
            const local = String(identifier).trim().toLowerCase().split('@')[0];
            words.push(letters(local));
            local.split(/[^\p{L}\p{N}]+/u).forEach(function (part) {
                if (Array.from(part).length >= PERSONAL_PART_LENGTH) {
                    words.push(part);
                }
            });
        });

        return Array.from(new Set(words)).filter(
            word => Array.from(word).length >= PERSONAL_WORD_LENGTH
        );
    }

    /**
     * @param {string} password
     * @param {string[]} words
     * @returns {boolean}
     */
    function containsPersonalWord(password, words) {
        const normalized = letters(password);
        return words.some(word => normalized.includes(word));
    }

    /**
     * Words given to the estimate as guessable: the personal words and the parts of the identifiers
     * (as PasswordPolicy::guessableWords())
     * @param {string[]} identifiers
     * @param {string} siteName
     * @returns {string[]}
     */
    function guessableWords(identifiers, siteName) {
        const words = personalWords(identifiers, siteName);
        identifiers.forEach(function (identifier) {
            const value = String(identifier).trim().toLowerCase();
            value.split(/[^\p{L}\p{N}]+/u).forEach(function (part) {
                if (Array.from(part).length >= 3) {
                    words.push(part);
                }
            });
        });
        return Array.from(new Set(words));
    }

    /**
     * @param {string} json
     * @param {*} fallback
     */
    function parseJson(json, fallback) {
        try {
            return JSON.parse(json) ?? fallback;
        } catch (e) {
            return fallback;
        }
    }

    /**
     * Identifiers of the account: given by the page for a known account, typed in the form on account creation
     * @param {HTMLInputElement} input
     * @returns {string[]}
     */
    function identifiersOf(input) {
        const known = parseJson(input.dataset.passwordIdentifiers || '[]', []);
        const typed = ['USERNAME', 'EMAIL']
            .map(name => input.form?.elements.namedItem(name))
            .filter(field => field instanceof HTMLInputElement)
            .map(field => field.value);

        return known
            .concat(typed)
            .filter(value => typeof value === 'string' && value.trim() !== '');
    }

    /**
     * Current password field of a password change form, null elsewhere
     * @param {HTMLInputElement} input
     * @returns {?HTMLInputElement}
     */
    function previousOf(input) {
        const field = input.form?.elements.namedItem('PREVIOUS_PASSWORD');
        return field instanceof HTMLInputElement ? field : null;
    }

    /**
     * @param {string} tag
     * @param {string} className
     * @param {string} [text]
     */
    function element(tag, className, text) {
        const node = document.createElement(tag);
        if (className) {
            node.className = className;
        }
        if (text !== undefined) {
            node.textContent = text;
        }
        return node;
    }

    /**
     * A rule of the list: icon and state for everyone, state also in words for screen readers (WCAG 1.4.1)
     * @param {string} name
     * @param {string} label
     */
    function createRule(name, label) {
        const item = element('li', 'password-strength-rule');
        item.dataset.rule = name;
        const icon = element('span', 'glyphicon');
        icon.setAttribute('aria-hidden', 'true');
        const state = element('span', 'sr-only');
        item.append(
            icon,
            ' ',
            state,
            ' ',
            element('span', 'password-strength-rule-label', label)
        );
        setRule(item, null);
        return item;
    }

    /** Icon, colour and words of a rule state: not checked yet (empty field), met, not met */
    const RULE_STATES = {
        pending: ['glyphicon-minus text-muted', 'Critère à remplir :'],
        met: ['glyphicon-ok text-success', 'Critère rempli :'],
        missed: ['glyphicon-remove text-danger', 'Critère non rempli :'],
    };

    /**
     * @param {HTMLElement} item
     * @param {?boolean} met null while the field is empty
     */
    function setRule(item, met) {
        const name = met === null ? 'pending' : met ? 'met' : 'missed';
        item.dataset.state = name;
        item.querySelector('.glyphicon').className =
            'glyphicon ' + RULE_STATES[name][0];
        item.querySelector('.sr-only').textContent = translate(
            RULE_STATES[name][1]
        );
    }

    /**
     * Builds the meter after the field (or its input group)
     * @param {HTMLInputElement} input
     * @param {object} rules
     */
    function createMeter(input, rules) {
        const id = (input.id || input.name) + '-strength';
        const meter = element('div', 'password-strength');
        meter.id = id;

        const progress = element('div', 'progress');
        progress.setAttribute('aria-hidden', 'true');
        progress.style.height = '6px';
        progress.style.marginBottom = '4px';
        const bar = element('div', 'progress-bar');
        bar.style.width = '0%';
        if (window.matchMedia?.('(prefers-reduced-motion: reduce)').matches) {
            bar.style.transition = 'none';
        }
        progress.append(bar);

        const level = element('p', 'password-strength-level help-block');
        level.id = id + '-level';

        const list = element('ul', 'list-unstyled password-strength-rules');
        const lengthLabel = translate('Au moins %d caractères').replace(
            '%d',
            rules.minLength
        );
        list.append(
            createRule('length', lengthLabel),
            createRule(
                'personal',
                translate(
                    "Sans votre nom d'utilisateur, votre adresse e-mail ni le nom du site"
                )
            ),
            createRule('guess', translate('Difficile à deviner'))
        );
        if (previousOf(input)) {
            list.append(
                createRule(
                    'different',
                    translate('Différent du mot de passe actuel')
                )
            );
        }

        const advice = element('p', 'password-strength-advice help-block');
        const live = element('div', 'sr-only');
        live.setAttribute('aria-live', 'polite');
        live.setAttribute('aria-atomic', 'true');

        meter.append(progress, level, list, advice, live);
        (input.closest('.input-group') || input).after(meter);

        // the level is read with the field
        const describedBy = (input.getAttribute('aria-describedby') || '')
            .split(' ')
            .filter(Boolean);
        input.setAttribute(
            'aria-describedby',
            describedBy.concat(level.id).join(' ')
        );

        return { meter, bar, level, list, advice, live };
    }

    /**
     * State of the rules for a password and its estimate. "different" is only set on a password change form
     * (previous is the current password, null elsewhere), as the server check of changepasswordAction.
     * @param {string} password
     * @param {string[]} words
     * @param {?object} estimate
     * @param {object} rules
     * @param {?string} previous
     * @returns {{length: boolean, personal: boolean, guess: boolean, different?: boolean, score: number}}
     */
    function evaluate(password, words, estimate, rules, previous) {
        const length = Array.from(password).length >= rules.minLength;
        const personal =
            password !== '' && !containsPersonalWord(password, words);
        const score = estimate ? estimate.score : 0;
        const state = {
            length,
            personal,
            guess: score >= rules.minScore,
            score,
        };
        if (previous !== null) {
            state.different = password !== previous;
        }

        return state;
    }

    /**
     * Rules that cap the level whatever the estimate ("different" is absent outside a password change)
     */
    function rulesMet(state) {
        return state.length && state.personal && state.different !== false;
    }

    /**
     * Level shown: a password that breaks a rule is at most "weak", whatever its estimate
     */
    function levelOf(state) {
        return rulesMet(state) ? state.score : Math.min(state.score, 1);
    }

    function barClass(state, rules) {
        if (rulesMet(state) && state.guess) {
            return 'progress-bar progress-bar-success';
        }
        return levelOf(state) >= rules.minScore - 1
            ? 'progress-bar progress-bar-warning'
            : 'progress-bar progress-bar-danger';
    }

    /**
     * Advice of the estimate (translated by zxcvbn), or the first rule not met
     */
    function adviceOf(state, estimate) {
        if (!state.personal) {
            return translate(
                "Retirez votre nom d'utilisateur, votre adresse e-mail ou le nom du site."
            );
        }
        if (state.different === false) {
            return translate(
                'Le nouveau mot de passe doit être différent du mot de passe actuel.'
            );
        }
        if (estimate && !state.guess) {
            return (
                estimate.warning ||
                estimate.suggestions[0] ||
                translate('Ajoutez des mots peu courants.')
            );
        }
        if (!state.length) {
            return translate(
                'Une phrase de plusieurs mots est longue et facile à retenir.'
            );
        }
        return '';
    }

    function summaryOf(state, levelText) {
        const checked = [state.length, state.personal, state.guess];
        if (state.different !== undefined) {
            checked.push(state.different);
        }
        const met = checked.filter(Boolean).length;
        return (
            levelText +
            '. ' +
            translate('%1$d critères sur %2$d remplis.')
                .replace('%1$d', met)
                .replace('%2$d', checked.length)
        );
    }

    /**
     * @param {object} parts the meter elements
     * @param {object} state
     * @param {?object} estimate
     * @param {object} rules
     * @returns {string} what screen readers are told
     */
    function render(parts, state, estimate, rules) {
        const level = levelOf(state);
        const levelText = translate(LEVELS[level]);

        parts.bar.style.width = (level + 1) * 20 + '%';
        parts.bar.className = barClass(state, rules);
        parts.level.textContent = levelText;
        parts.list.querySelectorAll('li').forEach(function (item) {
            setRule(item, state[item.dataset.rule]);
        });
        parts.advice.textContent = adviceOf(state, estimate);

        return summaryOf(state, levelText);
    }

    /**
     * Empty field: the rules stay shown, not met, without level
     */
    function renderEmpty(parts) {
        parts.bar.style.width = '0%';
        parts.level.textContent = '';
        parts.advice.textContent = '';
        parts.list.querySelectorAll('li').forEach(item => setRule(item, null));
    }

    /**
     * @param {HTMLInputElement} input
     * @param {function(string, string[]): Promise<{score: number, warning: string, suggestions: string[]}>} estimate
     */
    function attach(input, estimate) {
        if (input.dataset.passwordStrengthReady === '1') {
            return;
        }
        input.dataset.passwordStrengthReady = '1';

        const rules = parseJson(input.dataset.passwordRules || '{}', {});
        const parts = createMeter(input, rules);
        let sequence = 0;
        let estimateTimer = null;
        let announceTimer = null;
        let lastAnnounce = '';

        function announce(text) {
            clearTimeout(announceTimer);
            announceTimer = setTimeout(function () {
                if (text !== lastAnnounce) {
                    lastAnnounce = text;
                    parts.live.textContent = text;
                }
            }, ANNOUNCE_DELAY);
        }

        function update() {
            const password = input.value;
            const current = ++sequence;

            if (password === '') {
                // the result of the previous password must not be told once the field is empty
                clearTimeout(announceTimer);
                lastAnnounce = '';
                parts.live.textContent = '';
                renderEmpty(parts);
                return;
            }

            const identifiers = identifiersOf(input);
            const siteName = rules.siteName || '';
            const words = personalWords(identifiers, siteName);
            const scored = Array.from(password)
                .slice(0, rules.scoredLength)
                .join('');

            estimate(scored, guessableWords(identifiers, siteName)).then(
                function (result) {
                    // a later keystroke has its own estimate
                    if (current === sequence && input.value === password) {
                        announce(
                            render(
                                parts,
                                evaluate(
                                    password,
                                    words,
                                    result,
                                    rules,
                                    previousOf(input)?.value ?? null
                                ),
                                result,
                                rules
                            )
                        );
                    }
                },
                function () {
                    // the estimator could not be loaded: the server still checks the password on submission
                }
            );
        }

        function scheduleUpdate() {
            clearTimeout(estimateTimer);
            estimateTimer = setTimeout(update, ESTIMATE_DELAY);
        }

        input.addEventListener('input', scheduleUpdate);
        watchIdentifiers(input, scheduleUpdate);
    }

    /**
     * On account creation, the login and the e-mail address typed after the password change its personal words;
     * on a password change, the current password typed after the new one changes the "different" rule
     * @param {HTMLInputElement} input
     * @param {function(): void} scheduleUpdate
     */
    function watchIdentifiers(input, scheduleUpdate) {
        const watched = ['USERNAME', 'EMAIL', 'PREVIOUS_PASSWORD'];
        // listened on the form: the fields may be added after the meter
        input.form?.addEventListener('input', function (event) {
            if (watched.includes(event.target?.name) && input.value !== '') {
                scheduleUpdate();
            }
        });
    }

    /**
     * Tells whether the confirmation matches, once something has been typed in it
     * @param {HTMLInputElement} verify
     * @param {HTMLInputElement} password
     */
    function attachConfirmation(verify, password) {
        if (verify.dataset.passwordMatchReady === '1') {
            return;
        }
        verify.dataset.passwordMatchReady = '1';

        const status = element('p', 'password-match help-block');
        status.id = (verify.id || verify.name) + '-match';
        status.setAttribute('aria-live', 'polite');
        (verify.closest('.input-group') || verify).after(status);
        let timer = null;

        function check() {
            clearTimeout(timer);
            timer = setTimeout(function () {
                if (verify.value === '') {
                    status.textContent = '';
                    return;
                }
                const same = verify.value === password.value;
                status.className =
                    'password-match help-block ' +
                    (same ? 'text-success' : 'text-danger');
                status.textContent = translate(
                    same
                        ? 'Les deux mots de passe sont identiques.'
                        : 'Les deux mots de passe sont différents.'
                );
            }, ANNOUNCE_DELAY);
        }

        verify.addEventListener('input', check);
        password.addEventListener('input', check);
    }

    /**
     * @param {ParentNode} root
     * @param {function(string, string[]): Promise<object>} estimate
     */
    function init(root, estimate) {
        (root || document)
            .querySelectorAll('input[type="password"][data-password-rules]')
            .forEach(function (input) {
                attach(input, estimate);
                const verify =
                    input.form?.elements.namedItem('PASSWORD_VERIFY');
                if (verify instanceof HTMLInputElement) {
                    attachConfirmation(verify, input);
                }
            });
    }

    const api = { init, personalWords, containsPersonalWord, guessableWords };

    if (typeof module !== 'undefined' && module.exports) {
        module.exports = api;
    } else {
        window.EpisciencesPasswordStrength = api;
    }
})();

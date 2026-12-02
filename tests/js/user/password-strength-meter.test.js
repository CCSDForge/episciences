/**
 * Live strength meter of a new password field (public/js/user/password-strength-meter.js)
 */
global.translate = jest.fn(key => key);

const meter = require('../../../public/js/user/password-strength-meter.js');

const RULES = {
    minLength: 12,
    minScore: 4,
    scoredLength: 100,
    siteName: 'episciences',
};

/** Estimate stub: the score is given by the test, the password is recorded to check what is estimated */
let estimated = [];
let nextScore = 4;
function estimate(password, userInputs) {
    estimated.push({ password, userInputs });
    return Promise.resolve({
        score: nextScore,
        warning: nextScore < 4 ? 'Avertissement zxcvbn' : '',
        suggestions: [],
    });
}

function renderForm(identifiers = ['jdupont', 'jean.dupont@example.org']) {
    document.body.innerHTML = `
        <form>
            <div class="input-group">
                <input type="password" id="PASSWORD" name="PASSWORD" aria-describedby="PASSWORD-help"
                    data-password-rules='${JSON.stringify(RULES)}'
                    data-password-identifiers='${JSON.stringify(identifiers)}'>
            </div>
            <span id="PASSWORD-help"></span>
            <input type="password" id="PASSWORD_VERIFY" name="PASSWORD_VERIFY">
        </form>`;
    meter.init(document, estimate);
}

async function type(id, value) {
    const input =
        document.getElementById(id) ?? document.querySelector(`[name="${id}"]`);
    input.value = value;
    input.dispatchEvent(new Event('input', { bubbles: true }));
    jest.advanceTimersByTime(200);
    await Promise.resolve();
    await Promise.resolve();
}

function ruleState(name) {
    return document.querySelector(`[data-rule="${name}"]`).dataset.state;
}

describe('password strength meter', function () {
    beforeEach(function () {
        jest.useFakeTimers();
        estimated = [];
        nextScore = 4;
        renderForm();
    });

    afterEach(function () {
        jest.useRealTimers();
    });

    test('shows the rules, not checked yet, and reads the level with the field', function () {
        expect(['length', 'personal', 'guess'].map(ruleState)).toEqual([
            'pending',
            'pending',
            'pending',
        ]);
        expect(
            document.getElementById('PASSWORD').getAttribute('aria-describedby')
        ).toBe('PASSWORD-help PASSWORD-strength-level');
        expect(
            document
                .querySelector('.password-strength .progress')
                .getAttribute('aria-hidden')
        ).toBe('true');
    });

    test('a strong password meets every rule', async function () {
        await type('PASSWORD', 'le chat mange 3 pommes');

        expect(['length', 'personal', 'guess'].map(ruleState)).toEqual([
            'met',
            'met',
            'met',
        ]);
        expect(
            document.getElementById('PASSWORD-strength-level').textContent
        ).toBe('Robustesse : suffisante');
        expect(document.querySelector('.progress-bar').className).toContain(
            'progress-bar-success'
        );
    });

    test('each rule state is also given in words, not only by colour', async function () {
        await type('PASSWORD', 'short');

        const lengthRule = document.querySelector('[data-rule="length"]');
        expect(lengthRule.querySelector('.sr-only').textContent).toBe(
            'Critère non rempli :'
        );
        expect(lengthRule.querySelector('.glyphicon').className).toContain(
            'glyphicon-remove'
        );
        expect(
            lengthRule.querySelector('.glyphicon').getAttribute('aria-hidden')
        ).toBe('true');
    });

    test('a password with a personal word is at most weak, whatever its estimate', async function () {
        await type('PASSWORD', 'Jean.Dupont-75 forever and ever');

        expect(ruleState('personal')).toBe('missed');
        expect(
            document.getElementById('PASSWORD-strength-level').textContent
        ).toBe('Robustesse : faible');
        expect(
            document.querySelector('.password-strength-advice').textContent
        ).toContain("Retirez votre nom d'utilisateur");
    });

    test('a guessable password gets the advice of the estimate', async function () {
        nextScore = 3;
        await type('PASSWORD', 'Password2024!!');

        expect(ruleState('guess')).toBe('missed');
        expect(
            document.querySelector('.password-strength-advice').textContent
        ).toBe('Avertissement zxcvbn');
    });

    test('screen readers are told the result once typing pauses, not at every key', async function () {
        const live = document.querySelector(
            '.password-strength [aria-live="polite"]'
        );
        await type('PASSWORD', 'le chat mange');
        await type('PASSWORD', 'le chat mange 3 pommes');
        expect(live.textContent).toBe('');

        jest.advanceTimersByTime(1200);

        expect(live.textContent).toBe(
            'Robustesse : suffisante. 3 critères sur 3 remplis.'
        );
    });

    test('only the first characters are estimated, with the account identifiers', async function () {
        await type('PASSWORD', 'x'.repeat(150));

        expect(estimated[0].password).toHaveLength(100);
        expect(estimated[0].userInputs).toEqual(
            expect.arrayContaining(['jdupont', 'dupont'])
        );
    });

    test('the password is never written in the page', async function () {
        await type('PASSWORD', 'my secret phrase 42');

        expect(document.body.innerHTML).not.toContain('my secret phrase 42');
    });

    test('on account creation, the typed login is a personal word', async function () {
        renderForm([]);
        document
            .querySelector('form')
            .insertAdjacentHTML(
                'afterbegin',
                '<input name="USERNAME" value="zorglub">'
            );
        await type('PASSWORD', 'zorglub and 3 green apples');

        expect(ruleState('personal')).toBe('missed');
    });

    test('tells whether the confirmation matches', async function () {
        await type('PASSWORD', 'le chat mange 3 pommes');
        await type('PASSWORD_VERIFY', 'le chat mange 3 poires');
        jest.advanceTimersByTime(1200);

        const status = document.getElementById('PASSWORD_VERIFY-match');
        expect(status.getAttribute('aria-live')).toBe('polite');
        expect(status.textContent).toBe(
            'Les deux mots de passe sont différents.'
        );

        await type('PASSWORD_VERIFY', 'le chat mange 3 pommes');
        jest.advanceTimersByTime(1200);
        expect(status.textContent).toBe(
            'Les deux mots de passe sont identiques.'
        );
    });

    test('an emptied field goes back to the rules not checked yet', async function () {
        await type('PASSWORD', 'short');
        await type('PASSWORD', '');

        expect(ruleState('length')).toBe('pending');
        expect(
            document.getElementById('PASSWORD-strength-level').textContent
        ).toBe('');
    });

    test('the guessable words are those of the server, with the site name', async function () {
        await type('PASSWORD', 'a long enough password');

        expect(estimated[0].userInputs).toEqual(
            expect.arrayContaining([
                'episciences',
                'jeandupont',
                'jean',
                'dupont',
                'example',
            ])
        );
        expect(estimated[0].userInputs).not.toContain(
            'jean.dupont@example.org'
        );
    });

    test('an emptied field cancels the pending announce of the previous password', async function () {
        const live = document.querySelector(
            '.password-strength [aria-live="polite"]'
        );
        await type('PASSWORD', 'le chat mange 3 pommes');
        await type('PASSWORD', '');

        jest.advanceTimersByTime(1200);

        expect(live.textContent).toBe('');
    });

    test('an estimator that fails to load leaves the form usable', async function () {
        const failing = jest.fn(() => Promise.reject(new Error('chunk')));
        const unhandled = jest.fn();
        process.on('unhandledRejection', unhandled);
        document.body.innerHTML = `
            <form>
                <input type="password" id="PASSWORD" name="PASSWORD"
                    data-password-rules='${JSON.stringify(RULES)}'>
            </form>`;
        meter.init(document, failing);

        await type('PASSWORD', 'le chat mange 3 pommes');
        await new Promise(resolve =>
            jest.requireActual('timers').setImmediate(resolve)
        );
        process.off('unhandledRejection', unhandled);

        expect(failing).toHaveBeenCalled();
        expect(unhandled).not.toHaveBeenCalled();
    });

    test('on account creation, a login typed after the password is checked again', async function () {
        renderForm([]);
        document
            .querySelector('form')
            .insertAdjacentHTML(
                'afterbegin',
                '<input name="USERNAME" value="">'
            );
        await type('PASSWORD', 'zorglub and 3 green apples');
        expect(ruleState('personal')).toBe('met');

        await type('USERNAME', 'zorglub');

        expect(ruleState('personal')).toBe('missed');
    });

    test('the "different from the current password" rule is only shown on a password change', function () {
        expect(document.querySelector('[data-rule="different"]')).toBeNull();
    });

    test('on a password change, the new password must differ from the current one', async function () {
        document.body.innerHTML = `
            <form>
                <input type="password" id="PREVIOUS_PASSWORD" name="PREVIOUS_PASSWORD">
                <input type="password" id="PASSWORD" name="PASSWORD"
                    data-password-rules='${JSON.stringify(RULES)}'>
            </form>`;
        meter.init(document, estimate);
        const live = document.querySelector(
            '.password-strength [aria-live="polite"]'
        );

        await type('PREVIOUS_PASSWORD', 'le chat mange 3 pommes');
        await type('PASSWORD', 'le chat mange 3 pommes');

        expect(ruleState('different')).toBe('missed');
        expect(
            document.getElementById('PASSWORD-strength-level').textContent
        ).toBe('Robustesse : faible');
        expect(
            document.querySelector('.password-strength-advice').textContent
        ).toBe(
            'Le nouveau mot de passe doit être différent du mot de passe actuel.'
        );
        jest.advanceTimersByTime(1200);
        expect(live.textContent).toBe(
            'Robustesse : faible. 3 critères sur 4 remplis.'
        );

        // the current password typed after the new one is checked again
        await type('PREVIOUS_PASSWORD', 'an old password');

        expect(ruleState('different')).toBe('met');
        expect(document.querySelector('.progress-bar').className).toContain(
            'progress-bar-success'
        );
    });

    test('adds a single meter when initialised twice', function () {
        meter.init(document, estimate);

        expect(document.querySelectorAll('.password-strength')).toHaveLength(1);
    });
});

describe('personal words', function () {
    test('match the server rule', function () {
        expect(
            meter.personalWords(
                ['jdupont', ' Jean.Dupont@Example.org '],
                'episciences'
            )
        ).toEqual(['episciences', 'jdupont', 'jeandupont', 'dupont']);
        expect(
            meter.containsPersonalWord(
                'Jean.Dupont-75',
                meter.personalWords(['jean.dupont@example.org'], 'episciences')
            )
        ).toBe(true);
    });
});

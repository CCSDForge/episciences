/**
 * Live strength meter of the new password fields (see public/js/user/password-strength-meter.js).
 *
 * The estimate is zxcvbn, bundled here with its dictionaries: nothing about the password leaves the browser.
 * The dictionaries are loaded from this site the first time a password field is used, so that the page itself stays
 * light. They are English and language-neutral ones, whatever the language of the user; the advice is in the language
 * of the page. This estimate (zxcvbn-ts) is close to the one of the server (zxcvbn-php) but not identical, as their
 * word lists differ: the meter only guides, the server decides (Episciences\User\PasswordPolicy).
 */
const meter = require('../public/js/user/password-strength-meter.js');

let factory = null;

function loadFactory() {
    const french = String(
        window.locale || document.documentElement.lang || 'en'
    ).startsWith('fr');

    factory ??= Promise.all([
        import('@zxcvbn-ts/core'),
        import('@zxcvbn-ts/language-common'),
        import('@zxcvbn-ts/language-en'),
        // the French advice only, not the French dictionaries
        french ? import('@zxcvbn-ts/language-fr/dist/translations.mjs') : null,
    ])
        .then(function ([core, common, en, frTranslations]) {
            return new core.ZxcvbnFactory({
                dictionary: { ...common.dictionary, ...en.dictionary },
                graphs: common.adjacencyGraphs,
                translations: frTranslations
                    ? frTranslations.default
                    : en.translations,
            });
        })
        .catch(function (error) {
            // a failed load (network, assets replaced by a deployment) is tried again on the next keystroke
            factory = null;
            throw error;
        });

    return factory;
}

/**
 * Only the score and the advice are returned: the full result holds the password and its parts
 */
function estimate(password, userInputs) {
    return loadFactory().then(function (zxcvbn) {
        const result = zxcvbn.check(password, userInputs);
        return {
            score: result.score,
            warning: result.feedback.warning || '',
            suggestions: result.feedback.suggestions.slice(),
        };
    });
}

function start() {
    meter.init(document, estimate);
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', start);
} else {
    start();
}

/**
 * DOI settings page (doi/settings): preview of a DOI built with the format being typed,
 * with example values. Same rules as Episciences_Review_DoiSettings::createDoiWithTemplate().
 */

/**
 * The numbers of a volume or section name, separated with a character
 * (Episciences_Review_DoiSettings::keepOnlyIntegersInTag()).
 * @param {string} name
 * @param {string} separator
 * @returns {string}
 */
function doiKeepOnlyIntegers(name, separator = '.') {
    const escaped = separator.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    const trimSeparator = new RegExp(`^(${escaped})+|(${escaped})+$`, 'g');

    return String(name)
        .trim()
        .replace(/\D+/g, separator)
        .replace(trimSeparator, '')
        .replace(/^\.+|\.+$/g, '');
}

const DOI_AUTOINCREMENT_TAG = '%AUTOINCREMENT%';

/**
 * Replace the tags one after the other, in the order of the values (str_replace() with arrays).
 * @param {string} doi
 * @param {Object<string, string>} values
 * @returns {string}
 */
function doiReplaceTags(doi, values) {
    return Object.keys(values).reduce(
        (result, tag) => result.split(tag).join(values[tag]),
        doi
    );
}

/**
 * DOI built from a prefix and a format.
 *
 * As on the server: "%V_INT%" ("%S_INT%") is empty when the format uses "%V_INT[c]%" ("%S_INT[c]%");
 * "%AUTOINCREMENT%" is replaced in a second pass, which replaces the other tags again; only the
 * ASCII letters are put in lower case (strtolower()).
 * @param {string} prefix
 * @param {string} format
 * @param {Object<string, string>} examples value of each tag, e.g. {'%R%': 'jcode', '%V%': 'Volume 12'}
 * @returns {string} '' without prefix
 */
function doiPreview(prefix, format, examples) {
    if (!prefix) {
        return '';
    }

    const originalFormat = String(format || '');
    let doi = originalFormat;
    const { [DOI_AUTOINCREMENT_TAG]: autoIncrement, ...tags } = examples;

    ['V', 'S'].forEach(letter => {
        const name = tags[`%${letter}%`] || '';
        let count = 0;

        doi = doi.replace(
            new RegExp(`%${letter}_INT\\[(.)\\]%`, 'g'),
            (match, separator) => {
                count++;
                return name ? doiKeepOnlyIntegers(name, separator) : '';
            }
        );

        if (count > 0 || !name) {
            tags[`%${letter}_INT%`] = '';
        }
    });

    // in the order of the examples (that of the server), "%%" first
    const values = { '%%': '%', ...tags };
    doi = doiReplaceTags(doi, values);

    if (originalFormat.includes(DOI_AUTOINCREMENT_TAG)) {
        doi = doiReplaceTags(doi, {
            ...values,
            [DOI_AUTOINCREMENT_TAG]: autoIncrement ?? '',
        });
    }

    doi = doi.replace(/ /g, '').replace(/\.\./g, '.').replace(/--/g, '-');

    return `${prefix}/${doi.replace(/[A-Z]+/g, letters => letters.toLowerCase())}`;
}

/**
 * @param {Document|HTMLElement} root
 */
function initDoiSettings(root = document) {
    const formatInput = root.querySelector('.doi-format-input');
    const prefixInput = root.querySelector('#doiPrefix');
    const output = root.querySelector('.doi-format-preview-value');

    if (!formatInput || !prefixInput || !output) {
        return;
    }

    let examples = {};
    try {
        examples = JSON.parse(
            formatInput.getAttribute('data-doi-examples') || '{}'
        );
    } catch (e) {
        examples = {};
    }

    const update = () => {
        const prefix =
            prefixInput.value.trim() ||
            prefixInput.getAttribute('placeholder') ||
            '10.12345';
        output.textContent = doiPreview(
            prefix,
            formatInput.value.trim(),
            examples
        );
    };

    formatInput.addEventListener('input', update);
    prefixInput.addEventListener('input', update);
    update();
}

if (typeof document !== 'undefined') {
    document.addEventListener('DOMContentLoaded', () => initDoiSettings());
}

if (typeof module !== 'undefined') {
    module.exports = {
        doiKeepOnlyIntegers,
        doiReplaceTags,
        doiPreview,
        initDoiSettings,
    };
}

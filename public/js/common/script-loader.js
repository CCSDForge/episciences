/**
 * Script loader, loaded on every page by the layout (before public/js/functions.js).
 * Replaces jQuery $.getScript(): the script is added as a <script src> element, so it
 * runs without eval (compatible with a strict Content Security Policy) and only from
 * the origin of the page.
 *
 * - loadScript(url, options): loads one script, once per URL unless options.reload.
 * - loadScripts(urls, options): loads scripts one after the other, in order.
 *
 * A script of a modal content is run again each time the modal is opened
 * (options.reload): it must not declare top-level const, let or class.
 */

/** @type {Map<string, Promise<HTMLScriptElement>>} */
const loadedScripts = new Map();

/**
 * @param {string} url
 * @returns {string|null} absolute URL, or null if it is not on the origin of the page
 */
function resolveSameOriginScriptUrl(url) {
    try {
        const resolved = new URL(url, window.location.href);
        return resolved.origin === window.location.origin
            ? resolved.href
            : null;
    } catch (e) {
        return null;
    }
}

/**
 * @param {string} src
 * @returns {Promise<HTMLScriptElement>}
 */
function injectScript(src) {
    return new Promise((resolve, reject) => {
        const script = document.createElement('script');
        script.src = src;
        // Dynamic scripts are async by default: keep the insertion order
        script.async = false;
        script.addEventListener('load', () => resolve(script), { once: true });
        script.addEventListener(
            'error',
            () => {
                script.remove();
                reject(new Error('Failed to load script: ' + src));
            },
            { once: true }
        );
        document.head.appendChild(script);
    });
}

/**
 * Loads a script of the origin of the page.
 *
 * @param {string} url
 * @param {{reload?: boolean}} [options] reload: run the script again even if it was already loaded
 * @returns {Promise<HTMLScriptElement>} rejected if the script cannot be loaded or is on another origin
 */
function loadScript(url, options = {}) {
    const src = resolveSameOriginScriptUrl(url);

    if (src === null) {
        return Promise.reject(
            new Error('Refused to load a script of another origin: ' + url)
        );
    }

    if (!options.reload && loadedScripts.has(src)) {
        return loadedScripts.get(src);
    }

    const promise = injectScript(src).catch(error => {
        // A failed load can be tried again
        if (loadedScripts.get(src) === promise) {
            loadedScripts.delete(src);
        }
        throw error;
    });

    loadedScripts.set(src, promise);
    return promise;
}

/**
 * Loads scripts one after the other: a script runs after the previous one.
 * Stops at the first script that cannot be loaded.
 *
 * @param {string[]} urls
 * @param {{reload?: boolean}} [options]
 * @returns {Promise<HTMLScriptElement[]>}
 */
async function loadScripts(urls, options = {}) {
    const scripts = [];
    for (const url of urls) {
        scripts.push(await loadScript(url, options));
    }
    return scripts;
}

if (typeof module !== 'undefined' && module.exports) {
    module.exports = { loadScript, loadScripts };
}

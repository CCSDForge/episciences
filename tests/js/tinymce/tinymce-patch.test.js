'use strict';

/**
 * URL of the "inserttag" TinyMCE plugin (public/js/tinymce/tinymce_patch.js): it gets the application version of
 * the script that defines it, so that a new version of the plugin is not read from the browser cache
 */

const PLUGIN_PATH = '/js/tinymce/plugins/es_tags/plugin.min.js';

/**
 * ES_TAGS_PLUGIN_URL of tinymce_patch.js, loaded from the given script URL (none: loaded without a script element)
 * @param {string|null} scriptSrc
 * @returns {string}
 */
function pluginUrlLoadedFrom(scriptSrc) {
    Object.defineProperty(document, 'currentScript', {
        configurable: true,
        get: () => (scriptSrc === null ? null : { src: scriptSrc }),
    });
    let url;
    try {
        jest.isolateModules(() => {
            ({
                ES_TAGS_PLUGIN_URL: url,
            } = require('../../../public/js/tinymce/tinymce_patch'));
        });
    } finally {
        delete document.currentScript;
    }
    return url;
}

describe('ES_TAGS_PLUGIN_URL', () => {
    test('the plugin gets the application version added to the URL of the script', () => {
        expect(
            pluginUrlLoadedFrom('/js/tinymce/tinymce_patch.js?1a2b3c4')
        ).toBe(`${PLUGIN_PATH}?1a2b3c4`);
    });

    test('an absolute script URL gives the same version', () => {
        expect(
            pluginUrlLoadedFrom(
                'https://journal.example.org/js/tinymce/tinymce_patch.js?1a2b3c4'
            )
        ).toBe(`${PLUGIN_PATH}?1a2b3c4`);
    });

    test('a script without version gives the plugin path alone', () => {
        expect(pluginUrlLoadedFrom('/js/tinymce/tinymce_patch.js')).toBe(
            PLUGIN_PATH
        );
        expect(pluginUrlLoadedFrom(null)).toBe(PLUGIN_PATH);
    });
});

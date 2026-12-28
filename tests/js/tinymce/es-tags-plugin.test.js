'use strict';

/**
 * "inserttag" TinyMCE plugin (public/js/tinymce/plugins/es_tags/plugin.min.js): inserts the value of a tag
 * (name, title, address…) in the mail editor of a window
 */

let pluginFactory;
global.tinymce = {
    PluginManager: {
        add: (name, factory) => {
            pluginFactory = factory;
        },
    },
};
require('../../../public/js/tinymce/plugins/es_tags/plugin.min.js');

/**
 * Editor whose inserted content is kept, with the text encoding of TinyMCE (DOMUtils.encode())
 * @param {object[]} tags
 */
function editorWith(tags) {
    let menuButton;
    const editor = {
        inserted: [],
        getParam: () => tags,
        insertContent: html => editor.inserted.push(html),
        dom: {
            encode: text => {
                const element = document.createElement('div');
                element.textContent = text;
                return element.innerHTML;
            },
        },
        ui: {
            registry: {
                addMenuButton: (name, config) => {
                    menuButton = config;
                },
            },
        },
    };
    pluginFactory(editor);
    editor.menuItems = () => {
        let items = [];
        menuButton.fetch(fetched => {
            items = fetched;
        });
        return items;
    };
    return editor;
}

describe('inserttag plugin', () => {
    test('a value is inserted as text', () => {
        const editor = editorWith([
            { text: 'Name', value: '<img src=x onerror=alert(1)> & Co' },
        ]);

        editor.menuItems()[0].onAction();

        expect(editor.inserted).toEqual([
            '&lt;img src=x onerror=alert(1)&gt; &amp; Co',
        ]);
        const container = document.createElement('div');
        container.innerHTML = editor.inserted[0];
        expect(container.children).toHaveLength(0);
        expect(container.textContent).toBe('<img src=x onerror=alert(1)> & Co');
    });

    test('a value marked as HTML is inserted as is', () => {
        const editor = editorWith([
            { text: 'Reports', value: '<p><b>report</b></p>', html: true },
        ]);

        editor.menuItems()[0].onAction();

        expect(editor.inserted).toEqual(['<p><b>report</b></p>']);
    });

    test('a number is inserted as text', () => {
        const editor = editorWith([{ text: 'Id', value: 42 }]);

        editor.menuItems()[0].onAction();

        expect(editor.inserted).toEqual(['42']);
    });

    test('editors sharing the same tags insert in the editor whose menu is used', () => {
        const tags = [{ text: 'Name', value: 'Ada' }];
        const first = editorWith(tags);
        const second = editorWith(tags);

        first.menuItems()[0].onAction();

        expect(first.inserted).toEqual(['Ada']);
        expect(second.inserted).toEqual([]);
        expect(tags[0]).toEqual({ text: 'Name', value: 'Ada' });
    });
});

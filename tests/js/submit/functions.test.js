const {
    createSuggestEditorOptions,
    createSuggestEditorsElement,
    createVolumeMenu,
    createVolumeOptions,
} = require('../../../public/js/submit/functions');

// Names keep their characters, < > & and quotes included
const NAME = 'Lovelace & "Byron" <Ada>';

describe('submission form menus', () => {
    test('volume options display the names as written', () => {
        const select = document.createElement('select');
        select.append(createVolumeOptions({ 3: NAME, 5: 'Volume 5' }));
        expect(
            [...select.options].map(option => [option.value, option.text])
        ).toEqual([
            ['3', NAME],
            ['5', 'Volume 5'],
        ]);
    });

    test('volume ids are kept as option values', () => {
        const select = document.createElement('select');
        select.append(createVolumeOptions({ [NAME]: 'Volume' }));
        expect(select.options[0].value).toBe(NAME);
    });

    test('the volume menu is a labelled select', () => {
        document.body.append(createVolumeMenu({ 3: 'Volume 3' }));

        const select = document.getElementById('volumes');
        expect(document.getElementById('volumes-element')).not.toBeNull();
        expect(select.name).toBe('volumes');
        expect(select.multiple).toBe(false);
        expect(document.querySelector('label[for="volumes"]').textContent).toBe(
            'Proposer dans le volume :'
        );
    });

    test('editor options display the names as written and skip incomplete editors', () => {
        const select = document.createElement('select');
        select.multiple = true;
        select.append(
            createSuggestEditorOptions(
                {
                    a: { uid: 7, fullname: NAME },
                    b: { uid: 8, fullname: '' },
                    c: { uid: null, fullname: 'No uid' },
                },
                true
            )
        );
        expect(select.options).toHaveLength(1);
        expect(select.options[0].text).toBe(NAME);
        expect(select.options[0].value).toBe('7');
        expect(select.options[0].selected).toBe(true);
    });

    test('editor options are not selected by default', () => {
        const options = createSuggestEditorOptions(
            [{ uid: 7, fullname: 'Ada Lovelace' }],
            false
        );

        expect(options.firstChild.selected).toBe(false);
    });

    test('the editor menu is a labelled multiple select', () => {
        document.body.append(
            createSuggestEditorsElement(
                NAME,
                createSuggestEditorOptions(
                    [{ uid: 7, fullname: 'Ada Lovelace' }],
                    false
                )
            )
        );

        const select = document.getElementById('suggestEditors');
        const label = document.querySelector('label[for="suggestEditors"]');
        expect(select.name).toBe('suggestEditors[]');
        expect(select.multiple).toBe(true);
        expect(label.textContent).toBe(NAME);
    });
});

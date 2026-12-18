const { axe } = require('../helpers/axe');
const {
    initReorderableList,
} = require('../../../public/js/components/reorderable-list');

function render() {
    document.body.innerHTML = `
        <ul id="criteria">
            <li id="c1"><span class="name">Originality</span></li>
            <li id="c2"><span class="name">Clarity</span></li>
            <li id="c3"><span class="name">Rigour</span></li>
        </ul>`;
    return document.getElementById('criteria');
}

function ids(list) {
    return Array.from(list.children, item => item.id);
}

function button(itemId, direction) {
    return document.querySelector(`#${itemId} .reorder-move-${direction}`);
}

describe('initReorderableList', () => {
    let onReorder;

    beforeEach(() => {
        delete window.Sortable;
        window.toast = { announce: jest.fn() };
        onReorder = jest.fn();
    });

    function init(container) {
        return initReorderableList(container, {
            itemSelector: 'li',
            getItemName: item => item.querySelector('.name').textContent,
            onReorder,
        });
    }

    test('names the move buttons after their item', () => {
        init(render());

        expect(button('c2', 'up').getAttribute('aria-label')).toBe(
            'Monter : Clarity'
        );
        expect(button('c2', 'down').getAttribute('aria-label')).toBe(
            'Descendre : Clarity'
        );
    });

    test('disables, without hiding them, the buttons at the ends of the list', () => {
        init(render());

        expect(button('c1', 'up').getAttribute('aria-disabled')).toBe('true');
        expect(button('c1', 'down').hasAttribute('aria-disabled')).toBe(false);
        expect(button('c3', 'down').getAttribute('aria-disabled')).toBe('true');
        expect(button('c3', 'down').hidden).toBe(false);
    });

    test('moves an item down, keeps the focus on the button and announces the position', () => {
        const container = render();
        init(container);

        button('c1', 'down').focus();
        button('c1', 'down').click();

        expect(ids(container)).toEqual(['c2', 'c1', 'c3']);
        expect(document.activeElement).toBe(button('c1', 'down'));
        expect(window.toast.announce).toHaveBeenCalledWith(
            'Originality déplacé en position 2 sur 3'
        );
        expect(onReorder).toHaveBeenCalledWith(
            [
                document.getElementById('c2'),
                document.getElementById('c1'),
                document.getElementById('c3'),
            ],
            document.getElementById('c1')
        );
    });

    test('moves the focus to the other button when the item reaches an end', () => {
        const container = render();
        init(container);

        button('c2', 'up').click();

        expect(ids(container)).toEqual(['c2', 'c1', 'c3']);
        expect(button('c2', 'up').getAttribute('aria-disabled')).toBe('true');
        expect(document.activeElement).toBe(button('c2', 'down'));
    });

    test('ignores a disabled button', () => {
        const container = render();
        init(container);

        button('c1', 'up').click();

        expect(ids(container)).toEqual(['c1', 'c2', 'c3']);
        expect(onReorder).not.toHaveBeenCalled();
    });

    test('adds the buttons to the items added later on refresh()', () => {
        const container = render();
        const list = init(container);
        const item = document.createElement('li');
        item.id = 'c4';
        item.innerHTML = '<span class="name">Impact</span>';
        container.appendChild(item);

        list.refresh();

        expect(button('c4', 'up').getAttribute('aria-label')).toBe(
            'Monter : Impact'
        );
        expect(button('c3', 'down').hasAttribute('aria-disabled')).toBe(false);
    });

    test('setDisabled() disables every button and the drag and drop', () => {
        const option = jest.fn();
        window.Sortable = { create: jest.fn(() => ({ option })) };
        const container = render();
        const list = init(container);

        list.setDisabled(true);
        button('c2', 'down').click();

        expect(option).toHaveBeenCalledWith('disabled', true);
        expect(button('c2', 'down').getAttribute('aria-disabled')).toBe('true');
        expect(ids(container)).toEqual(['c1', 'c2', 'c3']);
    });

    test('drag and drop: no animation under prefers-reduced-motion, reorder reported', () => {
        window.matchMedia = jest.fn(() => ({ matches: true }));
        window.Sortable = { create: jest.fn(() => ({ option: jest.fn() })) };
        const container = render();
        init(container);

        const options = window.Sortable.create.mock.calls[0][1];
        expect(options.animation).toBe(0);
        expect(options.draggable).toBe('li');

        container.insertBefore(
            document.getElementById('c3'),
            container.firstChild
        );
        options.onEnd({
            oldIndex: 2,
            newIndex: 0,
            item: document.getElementById('c3'),
        });

        expect(onReorder).toHaveBeenCalledTimes(1);
        expect(button('c3', 'up').getAttribute('aria-disabled')).toBe('true');
        delete window.matchMedia;
    });

    test('has no accessibility violation', async () => {
        init(render());

        expect(await axe(document.body)).toHaveNoViolations();
    });
});

describe('drag handle', () => {
    test('adds the same hidden move icon to each item, used as the drag handle', () => {
        window.Sortable = { create: jest.fn(() => ({ option: jest.fn() })) };
        document.body.innerHTML =
            '<ul id="l"><li id="x"><span class="name">X</span></li></ul>';
        const list = initReorderableList(document.getElementById('l'), {
            getItemName: item => item.textContent,
        });
        list.refresh();

        const handles = document.querySelectorAll('#x .reorder-handle');
        expect(handles).toHaveLength(1);
        expect(handles[0].className).toContain('glyphicon-move');
        expect(handles[0].getAttribute('aria-hidden')).toBe('true');
        expect(document.getElementById('x').firstElementChild).toBe(handles[0]);
        expect(window.Sortable.create.mock.calls[0][1].handle).toBe(
            '.reorder-handle'
        );
        delete window.Sortable;
    });
});

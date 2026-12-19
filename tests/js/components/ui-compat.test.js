/**
 * Bootstrap data attributes without jQuery (public/js/components/ui-compat.js)
 */
const { axe } = require('../helpers/axe');

let uiCompat;

beforeAll(() => {
    delete window.uiCompatInitialised;
    uiCompat = require('../../../public/js/components/ui-compat');
});

afterEach(() => {
    uiCompat.hideTooltip();
    document.body.innerHTML = '';
    jest.useRealTimers();
});

function click(element) {
    element.dispatchEvent(
        new MouseEvent('click', { bubbles: true, cancelable: true })
    );
}

function key(element, name) {
    const event = new KeyboardEvent('keydown', {
        key: name,
        bubbles: true,
        cancelable: true,
    });
    element.dispatchEvent(event);
    return event;
}

describe('dropdown', () => {
    beforeEach(() => {
        document.body.innerHTML = `
            <ul class="nav">
                <li class="dropdown" id="menu">
                    <a href="#" class="dropdown-toggle" data-toggle="dropdown" aria-expanded="false">Menu</a>
                    <ul class="dropdown-menu"><li><a href="/a" id="first">A</a></li><li><a href="/b" id="second">B</a></li></ul>
                </li>
                <li class="dropdown" id="other">
                    <a href="#" data-toggle="dropdown">Other</a>
                    <ul class="dropdown-menu"><li><a href="/c">C</a></li></ul>
                </li>
            </ul>
            <p id="outside">Text</p>`;
        // jsdom lays nothing out: every link of the menu is displayed
        jest.spyOn(Element.prototype, 'getClientRects').mockReturnValue([{}]);
    });

    afterEach(() => {
        jest.restoreAllMocks();
    });

    test('opens on a click on the toggle, without following its link', () => {
        const toggle = document.querySelector('#menu [data-toggle]');
        const event = new MouseEvent('click', {
            bubbles: true,
            cancelable: true,
        });
        toggle.dispatchEvent(event);

        expect(event.defaultPrevented).toBe(true);
        expect(document.getElementById('menu').classList.contains('open')).toBe(
            true
        );
        expect(toggle.getAttribute('aria-expanded')).toBe('true');
    });

    test('opening a menu closes the other one', () => {
        click(document.querySelector('#menu [data-toggle]'));
        click(document.querySelector('#other [data-toggle]'));

        expect(document.getElementById('menu').classList.contains('open')).toBe(
            false
        );
        expect(
            document.getElementById('other').classList.contains('open')
        ).toBe(true);
    });

    test('closes on a click outside', () => {
        click(document.querySelector('#menu [data-toggle]'));
        click(document.getElementById('outside'));

        expect(document.getElementById('menu').classList.contains('open')).toBe(
            false
        );
    });

    test('Escape closes the menu and gives the focus back to the toggle', () => {
        const toggle = document.querySelector('#menu [data-toggle]');
        click(toggle);
        document.getElementById('first').focus();
        key(document.getElementById('first'), 'Escape');

        expect(document.getElementById('menu').classList.contains('open')).toBe(
            false
        );
        expect(document.activeElement).toBe(toggle);
    });

    test('the arrow keys move the focus in the menu', () => {
        const toggle = document.querySelector('#menu [data-toggle]');
        click(toggle);
        key(toggle, 'ArrowDown');
        expect(document.activeElement.id).toBe('first');

        key(document.activeElement, 'ArrowDown');
        expect(document.activeElement.id).toBe('second');

        key(document.activeElement, 'ArrowDown');
        expect(document.activeElement.id).toBe('first');
    });
});

describe('collapse', () => {
    beforeEach(() => {
        document.body.innerHTML = `
            <a href="#facet" data-toggle="collapse" aria-expanded="true">Toggle</a>
            <div id="facet" class="collapse in">Content</div>`;
    });

    test('folds and unfolds the target, with aria-expanded and the "collapsed" class on the toggle', () => {
        const toggle = document.querySelector('[data-toggle]');
        const target = document.getElementById('facet');

        click(toggle);
        expect(target.classList.contains('in')).toBe(false);
        expect(toggle.getAttribute('aria-expanded')).toBe('false');
        expect(toggle.classList.contains('collapsed')).toBe(true);

        click(toggle);
        expect(target.classList.contains('in')).toBe(true);
        expect(toggle.getAttribute('aria-expanded')).toBe('true');
        expect(toggle.classList.contains('collapsed')).toBe(false);
    });

    test('fires the Bootstrap events, and a cancelled "hide" keeps the target open', () => {
        const target = document.getElementById('facet');
        const events = [];
        ['hide.bs.collapse', 'hidden.bs.collapse'].forEach(name =>
            target.addEventListener(name, () => events.push(name))
        );
        click(document.querySelector('[data-toggle]'));
        expect(events).toEqual(['hide.bs.collapse', 'hidden.bs.collapse']);

        click(document.querySelector('[data-toggle]'));
        target.addEventListener('hide.bs.collapse', e => e.preventDefault());
        click(document.querySelector('[data-toggle]'));
        expect(target.classList.contains('in')).toBe(true);
    });

    test('data-parent closes the other open panel of the accordion', () => {
        document.body.innerHTML = `
            <div id="accordion">
                <div class="panel"><a href="#one" data-toggle="collapse" data-parent="#accordion">1</a><div id="one" class="collapse in">1</div></div>
                <div class="panel"><a href="#two" data-toggle="collapse" data-parent="#accordion">2</a><div id="two" class="collapse">2</div></div>
            </div>`;
        click(document.querySelector('[href="#two"]'));

        expect(document.getElementById('two').classList.contains('in')).toBe(
            true
        );
        expect(document.getElementById('one').classList.contains('in')).toBe(
            false
        );
    });

    test('an invalid target selector is ignored', () => {
        document.body.innerHTML =
            '<a href="#1bad[" data-toggle="collapse">x</a>';
        expect(() => click(document.querySelector('a'))).not.toThrow();
    });
});

test('tab: activates the tab and its pane', () => {
    document.body.innerHTML = `
        <ul class="nav nav-tabs">
            <li class="active"><a href="#fr" data-toggle="tab">fr</a></li>
            <li><a href="#en" data-toggle="tab">en</a></li>
        </ul>
        <div class="tab-content">
            <div class="tab-pane active in" id="fr">fr</div>
            <div class="tab-pane" id="en">en</div>
        </div>`;
    const shown = jest.fn();
    document.addEventListener('shown.bs.tab', shown);
    click(document.querySelector('[href="#en"]'));
    document.removeEventListener('shown.bs.tab', shown);

    expect(
        document
            .querySelector('[href="#en"]')
            .parentElement.classList.contains('active')
    ).toBe(true);
    expect(
        document
            .querySelector('[href="#fr"]')
            .parentElement.classList.contains('active')
    ).toBe(false);
    expect(document.getElementById('en').classList.contains('active')).toBe(
        true
    );
    expect(document.getElementById('fr').classList.contains('active')).toBe(
        false
    );
    expect(shown).toHaveBeenCalledTimes(1);
});

test('data-dismiss="alert" removes the alert', () => {
    document.body.innerHTML =
        '<div class="alert alert-info"><button type="button" class="close" data-dismiss="alert" aria-label="Close">×</button>Saved</div>';
    click(document.querySelector('button'));

    expect(document.querySelector('.alert')).toBeNull();
});

describe('tooltip', () => {
    const PAYLOAD = '<img src="x" onerror="window.tooltipXss = true">';

    function hover(element) {
        element.dispatchEvent(new MouseEvent('mouseover', { bubbles: true }));
    }

    function leave(element, relatedTarget = null) {
        element.dispatchEvent(
            new MouseEvent('mouseout', { bubbles: true, relatedTarget })
        );
    }

    test('is shown on hover as text, and describes its trigger', () => {
        document.body.innerHTML = `<button type="button" data-toggle="tooltip" title='${PAYLOAD}'>Edit</button>`;
        const button = document.querySelector('button');
        hover(button);

        const tip = document.querySelector('.tooltip[role="tooltip"]');
        expect(tip.querySelector('.tooltip-inner').textContent).toBe(PAYLOAD);
        expect(tip.querySelector('img')).toBeNull();
        expect(button.getAttribute('aria-describedby')).toBe(tip.id);
        // no native tooltip on top of it
        expect(button.hasAttribute('title')).toBe(false);
    });

    test('an icon-only trigger keeps its title as accessible name', () => {
        document.body.innerHTML =
            '<a href="/x" data-toggle="tooltip" title="Edit"><span class="glyphicon"></span></a>';
        const link = document.querySelector('a');
        link.dispatchEvent(new FocusEvent('focusin', { bubbles: true }));

        expect(link.getAttribute('aria-label')).toBe('Edit');
        expect(document.querySelector('.tooltip')).not.toBeNull();
    });

    test('stays while the pointer moves onto it, hidden once the pointer has left both', () => {
        jest.useFakeTimers();
        document.body.innerHTML =
            '<button type="button" data-toggle="tooltip" title="Help">?</button>';
        const button = document.querySelector('button');
        hover(button);
        const tip = document.querySelector('.tooltip');

        leave(button, tip.querySelector('.tooltip-inner'));
        hover(tip.querySelector('.tooltip-inner'));
        jest.advanceTimersByTime(500);
        expect(document.querySelector('.tooltip')).not.toBeNull();

        leave(tip, document.body);
        jest.advanceTimersByTime(500);
        expect(document.querySelector('.tooltip')).toBeNull();
        expect(button.hasAttribute('aria-describedby')).toBe(false);
    });

    test('Escape hides it without moving the focus', () => {
        document.body.innerHTML =
            '<button type="button" data-toggle="tooltip" title="Help">?</button>';
        const button = document.querySelector('button');
        button.focus();
        button.dispatchEvent(new FocusEvent('focusin', { bubbles: true }));
        key(button, 'Escape');

        expect(document.querySelector('.tooltip')).toBeNull();
        expect(document.activeElement).toBe(button);
    });

    test('has no accessibility violation', async () => {
        document.body.innerHTML =
            '<main><button type="button" data-toggle="tooltip" title="Help">?</button></main>';
        hover(document.querySelector('button'));

        expect(await axe(document.body)).toHaveNoViolations();
    });
});

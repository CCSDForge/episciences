'use strict';

const {
    createSearchCombobox,
    SEARCH_COMBOBOX_DELAY,
} = require('../../../public/js/components/search-combobox.js');

const messages = {
    results: '%s results',
    noResult: 'none',
    unavailable: 'down',
};

let input;
let listbox;
let options;

beforeEach(() => {
    jest.useFakeTimers();
    document.body.innerHTML =
        '<input id="i" role="combobox" aria-expanded="false" aria-controls="l"><ul id="l" role="listbox" hidden></ul>';
    input = document.getElementById('i');
    listbox = document.getElementById('l');
    options = {
        input,
        listbox,
        messages,
        search: jest.fn(() =>
            Promise.resolve([{ label: 'A' }, { label: 'B' }])
        ),
        onSelect: jest.fn(),
        onManual: jest.fn(),
        announce: jest.fn(),
    };
    createSearchCombobox(options);
});

afterEach(() => jest.useRealTimers());

async function type(text) {
    input.value = text;
    input.dispatchEvent(new Event('input'));
    await jest.advanceTimersByTimeAsync(SEARCH_COMBOBOX_DELAY);
}

function press(key) {
    const event = new KeyboardEvent('keydown', { key, cancelable: true });
    input.dispatchEvent(event);
    return event;
}

test('the results are listed and their number is announced', async () => {
    await type('ab');

    expect(listbox.hidden).toBe(false);
    expect(input.getAttribute('aria-expanded')).toBe('true');
    expect(options.announce).toHaveBeenCalledWith('2 results');
});

test('the arrows move the active option and Enter chooses it', async () => {
    await type('ab');
    press('ArrowDown');
    press('ArrowDown');

    expect(input.getAttribute('aria-activedescendant')).toBe('l-1');
    expect(listbox.children[1].getAttribute('aria-selected')).toBe('true');
    expect(press('Enter').defaultPrevented).toBe(true);
    expect(options.onSelect).toHaveBeenCalledWith({ label: 'B' });
    expect(listbox.hidden).toBe(true);
});

test('the up arrow starts from the last option', async () => {
    await type('ab');
    press('ArrowUp');

    expect(input.getAttribute('aria-activedescendant')).toBe('l-1');
});

test('Escape closes the list and keeps the text', async () => {
    await type('ab');
    press('Escape');

    expect(listbox.hidden).toBe(true);
    expect(input.value).toBe('ab');
});

test('Enter without active option uses the typed text, without sending the form', () => {
    input.value = ' My lab ';

    expect(press('Enter').defaultPrevented).toBe(true);
    expect(options.onManual).toHaveBeenCalledWith('My lab');
});

test('a click chooses an option', async () => {
    await type('ab');
    listbox.children[0].click();

    expect(options.onSelect).toHaveBeenCalledWith({ label: 'A' });
});

test('a new search cancels the previous one, whose late answer is ignored', async () => {
    let answerFirst;
    options.search.mockImplementationOnce(
        () => new Promise(resolve => (answerFirst = resolve))
    );
    await type('ab');
    const signal = options.search.mock.calls[0][1];
    await type('abc');
    answerFirst([{ label: 'late' }]);
    await Promise.resolve();

    expect(signal.aborted).toBe(true);
    expect(listbox.textContent).toBe('AB');
});

test('a short text is not searched', async () => {
    await type('a');

    expect(options.search).not.toHaveBeenCalled();
});

test('a failed search is announced', async () => {
    options.search.mockRejectedValueOnce(new Error('down'));
    await type('ab');

    expect(options.announce).toHaveBeenCalledWith('down');
    expect(listbox.hidden).toBe(true);
});

test('a label is never read as HTML', async () => {
    options.search.mockResolvedValueOnce([{ label: '<img src=x>' }]);
    await type('ab');

    expect(listbox.querySelector('img')).toBeNull();
});

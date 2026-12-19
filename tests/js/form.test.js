/**
 * Conditional fields of public/js/form.js
 */
let form;

beforeAll(() => {
    form = require('../../public/js/form');
});

beforeEach(() => {
    // jsdom lays nothing out: every element is displayed
    jest.spyOn(Element.prototype, 'getClientRects').mockReturnValue([{}]);
    document.body.innerHTML = `
        <form>
            <div class="form-group">
                <select class="elem-link" elem="type" aria-label="Type">
                    <option value="none">None</option>
                    <option value="url">URL</option>
                </select>
            </div>
            <div class="form-group" id="url-group">
                <input elem-link="type" elem-value="url" required aria-label="URL">
            </div>
        </form>`;
});

afterEach(() => {
    jest.restoreAllMocks();
});

test('hides the linked field and makes it optional while the value does not match', () => {
    form.setDisplayElements(document.body);
    const input = document.querySelector('[elem-link]');

    expect(document.getElementById('url-group').style.display).toBe('none');
    expect(input.required).toBe(false);
    expect(input.getAttribute('data-was-required')).toBe('true');
});

test('shows the field and makes it required again when the value matches', () => {
    form.setDisplayElements(document.body);
    const select = document.querySelector('select');
    select.value = 'url';
    select.dispatchEvent(new Event('change'));
    const input = document.querySelector('[elem-link]');

    expect(document.getElementById('url-group').style.display).toBe('');
    expect(input.required).toBe(true);
    expect(input.hasAttribute('data-was-required')).toBe(false);
});

test('a second set-up adds no second change handler', () => {
    form.setDisplayElements(document.body);
    form.setDisplayElements('body');
    const spy = jest.spyOn(document.querySelector('select'), 'closest');
    document.querySelector('select').dispatchEvent(new Event('change'));

    // one displayElements() call: closest('.div-form') then closest('form')
    expect(spy).toHaveBeenCalledTimes(2);
});

const { axe } = require('../helpers/axe');
const { findDateRange } = require('../../../public/js/datepicker/datepicker');

function render() {
    document.body.innerHTML = `
        <form>
            <label for="period_start">From</label>
            <input type="date" id="period_start" min="2026-01-01">
            <label for="period_end">To</label>
            <input type="date" id="period_end" max="2026-12-31">
        </form>`;
    return {
        start: document.getElementById('period_start'),
        end: document.getElementById('period_end'),
    };
}

function change(input, value) {
    input.value = value;
    input.dispatchEvent(new Event('change', { bubbles: true }));
}

describe('date ranges', () => {
    test('pairs the _start and _end fields', () => {
        const { start, end } = render();

        expect(findDateRange(start)).toEqual({ start, end });
        expect(findDateRange(end)).toEqual({ start, end });
    });

    test('pairs the fields of the same popover, not those of its hidden template', () => {
        document.body.innerHTML = `
            <div hidden><input type="date" id="history-filter-start"><input type="date" id="history-filter-end"></div>
            <div class="popover"><input type="date" id="history-filter-start"><input type="date" id="history-filter-end"></div>`;
        const [, start] = document.querySelectorAll('#history-filter-start');
        const [, end] = document.querySelectorAll('#history-filter-end');

        expect(findDateRange(start)).toEqual({ start, end });
    });

    test('the start date becomes the minimum of the end date, within the initial bounds', () => {
        const { start, end } = render();

        change(start, '2026-03-10');
        expect(end.min).toBe('2026-03-10');

        change(start, '');
        expect(end.hasAttribute('min')).toBe(false);
    });

    test('the end date becomes the maximum of the start date, never beyond its initial maximum', () => {
        const { start, end } = render();

        change(end, '2026-06-30');
        expect(start.max).toBe('2026-06-30');
        expect(start.min).toBe('2026-01-01');
    });

    test('keeps a value out of the new bounds and links a message to the field', () => {
        const { start, end } = render();
        change(end, '2026-02-01');

        change(start, '2026-03-10');

        expect(end.value).toBe('2026-02-01');
        expect(end.getAttribute('aria-invalid')).toBe('true');
        const message = document.getElementById(
            end.getAttribute('aria-describedby')
        );
        expect(message.textContent).toContain(
            'La date doit être postérieure ou égale au'
        );
    });

    test('removes the message once the range is valid again', () => {
        const { start, end } = render();
        change(end, '2026-02-01');
        change(start, '2026-03-10');

        change(end, '2026-04-01');

        expect(end.hasAttribute('aria-invalid')).toBe(false);
        expect(end.hasAttribute('aria-describedby')).toBe(false);
        expect(document.getElementById('period_end-range-error')).toBeNull();
    });

    test('has no accessibility violation with a message', async () => {
        const { start, end } = render();
        change(end, '2026-02-01');
        change(start, '2026-03-10');

        expect(await axe(document.body)).toHaveNoViolations();
    });
});

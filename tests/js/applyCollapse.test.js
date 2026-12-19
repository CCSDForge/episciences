/**
 * Foldable panels (applyCollapse() and the page set-up of public/js/functions.js), without jQuery
 */
const { axe } = require('./helpers/axe');

let functions;

beforeAll(() => {
    global.translate = text => text;
    functions = require('../../public/js/functions');
});

afterEach(() => {
    document.body.innerHTML = '';
    delete document.body.onbeforematch;
    window.history.replaceState(null, '', '/');
});

function panelHtml(expanded = true, id = 'files') {
    return `
        <main>
        <div class="panel panel-default collapsable" id="${id}">
            <div class="panel-heading"><h2 class="panel-title">Files</h2></div>
            <div class="panel-body${expanded ? ' in' : ''}">Content</div>
        </div>
        </main>`;
}

function headingClick(panel) {
    panel
        .querySelector('.panel-heading')
        .dispatchEvent(new MouseEvent('click', { bubbles: true }));
}

test('adds a button named by the panel title, controlling its body', () => {
    document.body.innerHTML = panelHtml(true);
    const panel = document.querySelector('.panel');
    functions.applyCollapse(panel);

    const button = panel.querySelector('.panel-title button.collapseButton');
    const body = panel.querySelector('.panel-body');
    expect(button.type).toBe('button');
    expect(button.getAttribute('aria-label')).toBe('Files');
    expect(button.getAttribute('aria-expanded')).toBe('true');
    expect(button.getAttribute('aria-controls')).toBe(body.id);
    expect(body.hidden).toBe(false);
});

test('a click on the heading folds and unfolds the panel', () => {
    document.body.innerHTML = panelHtml(true);
    const panel = document.querySelector('.panel');
    functions.applyCollapse(panel);
    const button = panel.querySelector('.collapseButton');

    headingClick(panel);
    expect(panel.querySelector('.panel-body').hidden).toBe(true);
    expect(button.getAttribute('aria-expanded')).toBe('false');
    expect(button.getAttribute('title')).toBe('Déplier');

    button.click();
    expect(panel.querySelector('.panel-body').hidden).toBe(false);
    expect(button.getAttribute('aria-expanded')).toBe('true');
});

test('a panel without the "in" class starts folded, with hidden="until-found" where supported', () => {
    document.body.onbeforematch = null;
    document.body.innerHTML = panelHtml(false);
    const panel = document.querySelector('.panel');
    functions.applyCollapse(panel);
    const body = panel.querySelector('.panel-body');

    expect(body.getAttribute('hidden')).toBe('until-found');

    // unfolded by the browser (search in the page)
    body.removeAttribute('hidden');
    body.dispatchEvent(new Event('beforematch'));
    expect(
        panel.querySelector('.collapseButton').getAttribute('aria-expanded')
    ).toBe('true');
});

test('a click in the dashboard search box of the heading does not fold the panel', () => {
    document.body.innerHTML = panelHtml(true);
    const panel = document.querySelector('.panel');
    panel
        .querySelector('.panel-heading')
        .insertAdjacentHTML(
            'beforeend',
            '<div data-component="dashboard-paper-search"><input aria-label="Search"></div>'
        );
    functions.applyCollapse(panel);
    panel
        .querySelector('input')
        .dispatchEvent(new MouseEvent('click', { bubbles: true }));

    expect(panel.querySelector('.panel-body').hidden).toBe(false);
});

test('applied once only', () => {
    document.body.innerHTML = panelHtml(true);
    const panel = document.querySelector('.panel');
    functions.applyCollapse(panel);
    functions.applyCollapse(panel);

    expect(panel.querySelectorAll('.collapseButton')).toHaveLength(1);
});

test('the page set-up unfolds the panel targeted by the URL hash', () => {
    window.history.replaceState(null, '', '/#files');
    document.body.innerHTML = panelHtml(false);
    Element.prototype.scrollIntoView = jest.fn();
    functions.initGlobalUi();

    const panel = document.getElementById('files');
    expect(panel.querySelector('.panel-body').hidden).toBe(false);
    expect(panel.scrollIntoView).toHaveBeenCalled();
});

test('has no accessibility violation', async () => {
    document.body.innerHTML = panelHtml(false);
    functions.applyCollapse(document.querySelector('.panel'));

    expect(await axe(document.body)).toHaveNoViolations();
});

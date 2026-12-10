'use strict';

// public/js/common/utils.js is a plain global script loaded alongside jQuery
// in the browser; it is required again before each test so that its
// `openedPopover` state starts empty.
const {
    loadGetLoadingErrorAlert,
    findLoadingErrorAlert,
} = require('../helpers/loading-error-alert');

const getLoadingErrorAlert = loadGetLoadingErrorAlert();

let getCommonForm;

function makeJQueryMock() {
    const jqObj = {};
    jqObj.popover = jest.fn(() => jqObj);
    const $ = jest.fn(() => jqObj);
    return { $, jqObj };
}

let $mock;
let ajaxRequestMock;
let ajaxResult;

beforeEach(() => {
    const mock = makeJQueryMock();
    $mock = mock.$;
    global.$ = mock.$;

    global.getLoader = jest.fn(() => '<div class="loader"></div>');

    ajaxResult = { done: jest.fn(), fail: jest.fn() };
    ajaxResult.done.mockReturnValue(ajaxResult);
    ajaxResult.fail.mockReturnValue(ajaxResult);
    ajaxRequestMock = jest.fn(() => ajaxResult);
    global.ajaxRequest = ajaxRequestMock;

    global.getLoadingErrorAlert = getLoadingErrorAlert;

    jest.isolateModules(() => {
        ({ getCommonForm } = require('../../../public/js/common/utils'));
    });
});

describe('getCommonForm', () => {
    test('wraps the button with $() before doing anything else', () => {
        const button = { id: 'btn-1' };
        getCommonForm(button, 1, '/some/form');

        expect($mock).toHaveBeenCalledWith(button);
    });

    test('destroys any previous popover on the button', () => {
        const button = {};
        getCommonForm(button, 1, '/some/form');

        expect($mock.mock.results[0].value.popover).toHaveBeenCalledWith('destroy');
    });

    test('opens the popover and fetches the form on first click for a docId', () => {
        const button = {};
        const result = getCommonForm(button, 7, '/paper/getmasterfileform');

        expect(ajaxRequestMock).toHaveBeenCalledWith('/paper/getmasterfileform', { docid: 7 });
        expect(result).toBe(ajaxResult);
    });

    test('shows the popover with merged default and custom params', () => {
        const button = {};
        getCommonForm(button, 7, '/url', { placement: 'top' });

        const showCall = $mock.mock.results[0].value.popover.mock.calls.find(
            (call) => typeof call[0] === 'object'
        );

        expect(showCall[0]).toMatchObject({
            placement: 'top', // overridden
            container: 'body', // default kept
            html: true, // default kept
        });
    });

    test('defaults the url to "#" when not provided', () => {
        const button = {};
        getCommonForm(button, 3);

        expect(ajaxRequestMock).toHaveBeenCalledWith('#', { docid: 3 });
    });

    test('a second call for the same docId closes the popover instead of reopening it', () => {
        const button = {};
        getCommonForm(button, 5, '/url'); // opens

        ajaxRequestMock.mockClear();
        const result = getCommonForm(button, 5, '/url'); // toggled closed

        expect(result).toBe(false);
        expect(ajaxRequestMock).not.toHaveBeenCalled();
    });

    test('a third call for the same docId re-opens it (toggle flips back)', () => {
        const button = {};
        getCommonForm(button, 5, '/url'); // open
        getCommonForm(button, 5, '/url'); // close
        ajaxRequestMock.mockClear();

        const result = getCommonForm(button, 5, '/url'); // open again

        expect(result).toBe(ajaxResult);
        expect(ajaxRequestMock).toHaveBeenCalledWith('/url', { docid: 5 });
    });

    test('opening a different docId while one is open does not close the first one first', () => {
        const button = {};
        getCommonForm(button, 1, '/url'); // openedPopover = 1

        ajaxRequestMock.mockClear();
        const result = getCommonForm(button, 2, '/url'); // openedPopover moves to 2

        expect(result).toBe(ajaxResult);
        expect(ajaxRequestMock).toHaveBeenCalledWith('/url', { docid: 2 });
    });
});

describe('getCommonForm when the form cannot be loaded', () => {
    function openPopoverTip() {
        const tip = document.createElement('div');
        tip.innerHTML = '<div class="popover-content"><div class="loader"></div></div>';
        return tip;
    }

    function mockPopover(tip) {
        const jqObj = $mock();
        $mock.mockClear();
        jqObj.data = jest.fn(key =>
            key === 'bs.popover' && tip
                ? {
                      tip: () => ({
                          find: selector => ({
                              html: html => {
                                  tip.querySelector(selector).innerHTML = html;
                              },
                          }),
                      }),
                  }
                : undefined
        );
    }

    function failLoading(status = 500) {
        ajaxResult.fail.mock.calls.forEach(([callback]) => callback({ status }, 'error'));
    }

    test('shows an error alert in place of the loader', () => {
        const tip = openPopoverTip();
        mockPopover(tip);

        getCommonForm({}, 9, '/url');
        failLoading();

        expect(findLoadingErrorAlert(tip)).not.toBeNull();
        expect(tip.querySelector('.loader')).toBeNull();
    });

    test('tells that the form is not allowed when the server refuses it', () => {
        const tip = openPopoverTip();
        mockPopover(tip);

        getCommonForm({}, 9, '/url');
        failLoading(403);

        expect(findLoadingErrorAlert(tip).textContent).toContain("vous n'avez pas l'autorisation");
    });

    test('loads the form again on the next click for the same paper', () => {
        mockPopover(openPopoverTip());

        getCommonForm({}, 9, '/url');
        failLoading();
        ajaxRequestMock.mockClear();

        const result = getCommonForm({}, 9, '/url');

        expect(result).toBe(ajaxResult);
        expect(ajaxRequestMock).toHaveBeenCalledWith('/url', { docid: 9 });
    });

    test('does nothing when the popover was closed meanwhile', () => {
        mockPopover(null);

        getCommonForm({}, 9, '/url');

        expect(failLoading).not.toThrow();
    });
});

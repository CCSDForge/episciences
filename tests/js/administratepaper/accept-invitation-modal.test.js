'use strict';

/**
 * Refresh of the reviewers block and of the paper history after a review
 * invitation is accepted on behalf of the reviewer
 * (public/js/administratepaper/accept-invitation-modal.js).
 */

const {
    loadGetLoadingErrorAlert,
    findLoadingErrorAlert,
} = require('../helpers/loading-error-alert');

const getLoadingErrorAlert = loadGetLoadingErrorAlert();

global.closeModal = jest.fn();
global.setModalSubmitHandler = jest.fn();
global.getLoader = jest.fn(() => '<div class="loader"></div>');

const {
    submitInvitationAcceptance: submit,
    readLoadedContent,
} = require('../../../public/js/administratepaper/accept-invitation-modal');

// handlers set when the script ran (the mocks are cleared before each test)
const submitHandlers = global.setModalSubmitHandler.mock.calls.map(
    call => call[0]
);

function flushPromises() {
    return new Promise(resolve => setTimeout(resolve, 0));
}

function answer(ok, body) {
    return {
        ok,
        status: ok ? 200 : 404,
        text: () => Promise.resolve(body),
        json: () => Promise.resolve(body),
    };
}

/**
 * Accepts the invitation, then answers the refresh of the reviewers block and of the history
 * @param {object} reviewers
 * @param {object} logs
 */
async function acceptWithRefresh(reviewers, logs) {
    global.fetch = jest
        .fn()
        .mockResolvedValueOnce(answer(true, { status: 1 }))
        .mockResolvedValueOnce(reviewers)
        .mockResolvedValueOnce(logs);
    submit();
    await flushPromises();
}

beforeEach(() => {
    global.closeModal.mockClear();
    global.getLoadingErrorAlert = getLoadingErrorAlert;
    document.body.innerHTML = `
        <div id="modal-box">
            <form id="accept-invitation-form" action="/administratepaper/acceptreviewerinvitation?docid=12"></form>
            <div class="accept-invitation-errors" style="display: none"><span class="errors-message"></span></div>
        </div>
        <div id="reviewers">Previous reviewers</div>
        <div id="history"><div class="panel-body">Previous history</div></div>`;
});

describe('accepting a review invitation', () => {
    test('refreshes the reviewers block and the history', async () => {
        await acceptWithRefresh(
            answer(true, '<div id="reviewers">Reviewers</div>'),
            answer(true, '<p>History</p>')
        );

        expect(global.fetch.mock.calls[1][0]).toBe(
            '/administratepaper/displayinvitations'
        );
        expect(document.getElementById('reviewers').textContent).toBe(
            'Reviewers'
        );
        expect(document.querySelector('#history .panel-body').innerHTML).toBe(
            '<p>History</p>'
        );
        expect(global.closeModal).toHaveBeenCalled();
    });

    test('shows an error alert when the reviewers block cannot be refreshed', async () => {
        await acceptWithRefresh(
            answer(false, 'Not found'),
            answer(true, '<p>History</p>')
        );

        const reviewers = document.getElementById('reviewers');
        expect(findLoadingErrorAlert(reviewers)).not.toBeNull();
        expect(reviewers.textContent).not.toContain('Not found');
        expect(document.querySelector('#history .panel-body').innerHTML).toBe(
            '<p>History</p>'
        );
    });

    test('shows an error alert when the history cannot be refreshed', async () => {
        await acceptWithRefresh(
            answer(true, '<div id="reviewers">Reviewers</div>'),
            answer(false, 'Not found')
        );

        const history = document.querySelector('#history .panel-body');
        expect(findLoadingErrorAlert(history)).not.toBeNull();
        expect(history.textContent).not.toContain('Not found');
        expect(document.getElementById('reviewers').textContent).toBe(
            'Reviewers'
        );
    });

    test('shows an error alert when the reviewers block request fails, and still refreshes the history', async () => {
        global.fetch = jest
            .fn()
            .mockResolvedValueOnce(answer(true, { status: 1 }))
            .mockRejectedValueOnce(new TypeError('Failed to fetch'))
            .mockResolvedValueOnce(answer(true, '<p>History</p>'));
        submit();
        await flushPromises();

        expect(
            findLoadingErrorAlert(document.getElementById('reviewers'))
        ).not.toBeNull();
        expect(document.querySelector('#history .panel-body').innerHTML).toBe(
            '<p>History</p>'
        );
    });

    test('shows the message of the server when the invitation is not accepted', async () => {
        global.fetch = jest
            .fn()
            .mockResolvedValueOnce(
                answer(true, { status: 0, message: 'Already answered' })
            );

        submit();
        await flushPromises();

        expect(document.querySelector('.errors-message').textContent).toBe(
            '* Already answered'
        );
        expect(
            document.querySelector('.accept-invitation-errors').style.display
        ).toBe('block');
        expect(global.fetch).toHaveBeenCalledTimes(1);
        expect(global.closeModal).not.toHaveBeenCalled();
    });

    test('is the handler of the "Valider" button of the modal', () => {
        expect(submitHandlers).toEqual([submit]);
    });
});

describe('readLoadedContent', () => {
    test('gives the body of a loaded block', async () => {
        await expect(
            readLoadedContent(answer(true, '<p>Block</p>'))
        ).resolves.toBe('<p>Block</p>');
    });

    test('gives the HTTP status of a block that cannot be loaded', () => {
        expect(readLoadedContent(answer(false, 'Not found'))).toBe(404);
    });
});

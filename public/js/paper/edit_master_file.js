/**
 * Files panel of a paper (paper/paper_files.phtml): designate the main file, or the manuscript of a
 * temporary version, in one click.
 */

/**
 * @param {string} docId
 * @param {string} file key of the file
 * @returns {Promise<void>} rejected with the message to display when nothing was saved
 */
async function saveMainFile(docId, file) {
    const genericMessage = translate('Une erreur est survenue.');
    let response;

    try {
        response = await fetch(JS_PREFIX_URL + 'paper/savemasterfile', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-Token':
                    document.querySelector('meta[name="csrf-token"]')
                        ?.content || '',
            },
            body: new URLSearchParams({ docid: docId, 'master-file': file }),
        });
    } catch (error) {
        throw new Error(genericMessage);
    }

    const result = await response.json().catch(() => ({}));

    if (!response.ok || !result.success) {
        throw new Error(result.message || genericMessage);
    }
}

/**
 * Move the label to the chosen file, and give the other files their button back
 * @param {HTMLElement} panel
 * @param {HTMLButtonElement} chosenButton
 */
function showMainFile(panel, chosenButton) {
    const chosenRow = chosenButton.closest('.paper-file');

    panel.querySelectorAll('.paper-file').forEach(row => {
        const isChosen = row === chosenRow;
        row.querySelector('.main-file-label')?.classList.toggle(
            'hidden',
            !isChosen
        );
        row.querySelector('.main-file-choice')?.classList.toggle(
            'hidden',
            isChosen
        );
    });

    panel.querySelector('.main-file-missing')?.remove();
    // The clicked button is gone: keep the keyboard focus on its row
    chosenRow.querySelector('.main-file-label').focus();
}

/**
 * The download button of the paper header leads to the chosen file
 * @param {string} url
 */
function updateDownloadButton(url) {
    const link = document.querySelector('a.main-file-download');

    if (link) {
        link.href = url;
        link.classList.remove('hidden');
    }
}

/**
 * @param {HTMLElement} panel
 * @param {HTMLButtonElement} button
 * @returns {Promise<void>}
 */
async function chooseMainFile(panel, button) {
    if (panel.getAttribute('aria-busy') === 'true') {
        return;
    }

    const status = panel.querySelector('.main-file-status');
    const error = panel.querySelector('.main-file-error');
    status.textContent = '';
    error.textContent = '';
    panel.setAttribute('aria-busy', 'true');

    try {
        await saveMainFile(panel.dataset.docid, button.dataset.file);
        showMainFile(panel, button);
        updateDownloadButton(button.dataset.url);
        // Before the message: a live region is not announced while its container is busy
        panel.removeAttribute('aria-busy');
        status.textContent = panel.dataset.successMessage.replace(
            '%s',
            () => button.dataset.name
        );
    } catch (e) {
        panel.removeAttribute('aria-busy');
        error.textContent = e.message;
    }
}

document.addEventListener('DOMContentLoaded', () => {
    const panel = document.getElementById('paper-files');

    panel?.addEventListener('click', event => {
        const button = event.target.closest('.main-file-choice');

        if (button) {
            chooseMainFile(panel, button);
        }
    });
});

if (typeof module !== 'undefined' && module.exports) {
    module.exports = { chooseMainFile };
}

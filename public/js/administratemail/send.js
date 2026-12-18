/* global addRecipient, removeRecipient, epInitRecipientFields, updateModalButton, refreshPaperHistory, tinyMCE, message, translate */

/*
 * Mail form (administratemail/send.phtml), in the shared modal (#modal-box) or on its own page.
 * Loaded by the "mail-send" initializer (public/js/components/app-modal.js), which sets
 * window.sender, window.recipient and window.in_modal. Run again at each opening of the modal:
 * no top-level let, const or class, and the handlers of the former opening are removed.
 */

function initMailSendForm() {
    const sendForm = document.getElementById('send_form');
    const docIdInput = document.getElementById('docid');
    const docId = docIdInput ? docIdInput.value : undefined;

    mailSendBindCopy(sendForm);

    if (window.in_modal === true && sendForm) {
        mailSendBindModal(sendForm, docId);
    }

    setDefaultRecipient(sendForm);
    if (sendForm) {
        epInitRecipientFields(sendForm);
    }
    mailSendKeepTypedContent(docId);
}

/**
 * "Send me a copy" checkbox: the logged user in Bcc.
 * @param {HTMLFormElement|null} sendForm
 */
function mailSendBindCopy(sendForm) {
    const copy = document.getElementById('copy');
    if (!copy) {
        return;
    }
    copy.addEventListener('click', () => {
        if (!window.sender || !window.sender.uid) {
            return;
        }
        if (copy.checked) {
            // Refused (limit of recipients reached): the box must not claim a copy is sent
            if (
                !addRecipient('bcc', window.sender, 'known', { form: sendForm })
            ) {
                copy.checked = false;
            }
            return;
        }
        const tag = sendForm
            ? sendForm.querySelector(
                  '.recipient-tags[data-recipient-target="bcc"] .recipient-tag[data-uid="' +
                      String(window.sender.uid) +
                      '"]'
              )
            : null;
        removeRecipient(tag);
    });
}

/**
 * The form in the shared modal: its "Valider" button sends the mail, closing asks first when
 * something was typed, a sent mail closes the modal.
 * @param {HTMLFormElement} sendForm
 * @param {string|undefined} docId
 */
function mailSendBindModal(sendForm, docId) {
    const dialog = document.getElementById('modal-box');
    if (!dialog) {
        return;
    }
    // The script runs again at each opening: the handlers of the former form are removed
    // (AbortController of the listeners kept on window, a top-level variable would be reset)
    if (window.epMailSendListeners) {
        window.epMailSendListeners.abort();
    }
    const listeners = new AbortController();
    window.epMailSendListeners = listeners;
    const { signal } = listeners;
    const status = { isSent: false, isDirty: false };

    updateModalButton('send_mail');

    sendForm.addEventListener(
        'change',
        () => {
            status.isDirty = true;
        },
        { signal }
    );
    sendForm.addEventListener(
        'input',
        () => {
            status.isDirty = true;
        },
        { signal }
    );

    // Sent: the modal closes without asking, the confirmation is a toast
    sendForm.addEventListener(
        'ep:mail-sent',
        event => {
            status.isSent = true;
            window.closeModal();
            message(
                (event.detail && event.detail.message) ||
                    translate('Votre e-mail a bien été envoyé.'),
                'alert-success'
            );
        },
        { signal }
    );

    dialog.addEventListener(
        'modal:beforeclose',
        event => {
            if (
                !status.isSent &&
                mailSendMustConfirmClosing(sendForm, status)
            ) {
                if (!confirm(translate('Fermer sans envoyer ce message ?'))) {
                    event.preventDefault();
                }
            }
        },
        { signal }
    );

    // #modal-box is shared with the other contents of the page: they must not run these handlers
    dialog.addEventListener(
        'close',
        () => {
            listeners.abort();
            if (window.epMailSendListeners === listeners) {
                window.epMailSendListeners = null;
            }
            if (
                status.isSent &&
                docId &&
                typeof refreshPaperHistory === 'function'
            ) {
                refreshPaperHistory(docId);
            }
        },
        { signal }
    );
}

/**
 * @param {HTMLFormElement} sendForm
 * @param {{isDirty: boolean}} status
 * @returns {boolean} true when closing would lose a typed text or chosen recipients
 */
function mailSendMustConfirmClosing(sendForm, status) {
    // Another content may be shown in the shared modal: only the mail form asks for a confirmation
    if (!sendForm.isConnected) {
        return false;
    }
    const editor = typeof tinyMCE !== 'undefined' ? tinyMCE.activeEditor : null;
    const editorContent = editor ? editor.getContent() : '';
    const hasRecipients =
        sendForm.querySelector(
            '.recipient-tags[data-recipient-target="cc"] .recipient-tag, .recipient-tags[data-recipient-target="bcc"] .recipient-tag'
        ) !== null;
    return status.isDirty || hasRecipients || editorContent !== '';
}

/**
 * The text typed in the editor is kept for 2 hours, and given back when the form is opened again.
 * @param {string|undefined} docId
 */
function mailSendKeepTypedContent(docId) {
    if (typeof tinyMCE === 'undefined' || tinyMCE.activeEditor === null) {
        return;
    }
    const key = 'mailContent' + docId;
    tinyMCE.activeEditor.on('keyup', function () {
        setWithExpiry(key, this.getContent(), 7200000);
    });

    tinyMCE.activeEditor.on('init', function () {
        const content = getWithExpiry(key);
        if (content !== null) {
            tinyMCE.activeEditor.setContent(content);
        }
    });
}

function setDefaultRecipient(sendForm) {
    if (window.recipient) {
        addRecipient('to', window.recipient, 'known', {
            silent: true,
            form: sendForm,
        });
    }
}

function setWithExpiry(key, value, ttl) {
    const now = new Date();

    // `item` is an object which contains the original value
    // as well as the time when it's supposed to expire
    const item = {
        value: value,
        expiry: now.getTime() + ttl,
    };
    localStorage.setItem(key, JSON.stringify(item));
}
function getWithExpiry(key) {
    const itemStr = localStorage.getItem(key);
    // if the item doesn't exist, return null
    if (!itemStr) {
        return null;
    }
    const item = JSON.parse(itemStr);
    const now = new Date();
    // compare the expiry time of the item with the current time
    if (now.getTime() > item.expiry) {
        // If the item is expired, delete the item from storage
        // and return null
        localStorage.removeItem(key);
        return null;
    }
    return item.value;
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initMailSendForm);
} else {
    initMailSendForm();
}

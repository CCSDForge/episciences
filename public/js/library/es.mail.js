/* global EpMailCombobox, ajaxRequest, getLoader, tinyMCE, message, refreshPaperHistory */
var in_modal;

/*
 * Recipients of the mail forms (To, Cc, Bcc).
 *
 * Each field has a list of the chosen recipients (<ul class="recipient-tags">, see
 * Episciences\Mail\RecipientFieldDecorator) and a hidden input holding them as JSON
 * ([{key, value, uid}]), read by the server. Recipients are searched and browsed with
 * es.mail-combobox.js. Every value is rendered as text.
 */

const EP_AUTHOR_ROLES = ['author', 'coauthor'];
const EP_REVIEWER_ROLE = 'reviewer';
let epRecipientTagCount = 0;

function epT(key) {
    return EpMailCombobox.t(key);
}

function epFormat(message, ...args) {
    return EpMailCombobox.format(message, ...args);
}

/** UID of the logged user (see var sender in the views), null if unknown */
function epSenderUid() {
    return typeof window.sender !== 'undefined' &&
        window.sender &&
        window.sender.uid
        ? String(window.sender.uid)
        : null;
}

/** List of the chosen recipients of a field */
function epTagsContainer(formEl, target) {
    const scope = formEl || document;
    const byData = scope.querySelector(
        '.recipient-tags[data-recipient-target="' + target + '"]'
    );
    if (byData) {
        return byData;
    }
    if (formEl && formEl.id) {
        const prefixed = document.getElementById(
            formEl.id + '-' + target + '-tags'
        );
        if (prefixed) {
            return prefixed;
        }
    }
    return document.getElementById(target + '_tags');
}

/** Hidden input holding the recipients of a field (JSON) */
function epHiddenInput(formEl, target, container) {
    const scope = formEl || document;
    const id =
        container && container.dataset ? container.dataset.hiddenInput : '';
    if (id) {
        const byData =
            scope.querySelector('#' + CSS.escape(id)) ||
            document.getElementById(id);
        if (byData) {
            return byData;
        }
    }
    if (formEl && formEl.id) {
        const prefixed = scope.querySelector(
            '#' + CSS.escape(formEl.id + '-hidden_' + target)
        );
        if (prefixed) {
            return prefixed;
        }
    }
    return (
        scope.querySelector('input[name="hidden_' + target + '"]') ||
        document.getElementById('hidden_' + target)
    );
}

/** Text input of a field: name "cc", subform "x[cc]", or id "{formId}-cc" */
function epRecipientInput(formEl, target) {
    const scope = formEl || document;
    const byData = scope.querySelector(
        'input[data-recipient-target="' + target + '"]'
    );
    if (byData) {
        return byData;
    }
    if (formEl && formEl.id) {
        const prefixed = document.getElementById(formEl.id + '-' + target);
        if (prefixed && prefixed.tagName === 'INPUT') {
            return prefixed;
        }
    }
    return (
        Array.from(scope.querySelectorAll('input')).find(input => {
            const name = input.getAttribute('name') || '';
            return name === target || name.endsWith('[' + target + ']');
        }) || null
    );
}

function epReadRecipients(hidden) {
    if (!hidden || !hidden.value) {
        return [];
    }
    try {
        const parsed = JSON.parse(hidden.value);
        return Array.isArray(parsed) ? parsed : [];
    } catch (e) {
        return [];
    }
}

function epWriteRecipients(hidden, recipients) {
    if (hidden) {
        hidden.value = JSON.stringify(recipients);
    }
}

// add recipient to recipients hidden input ($field: element, selector string or jQuery)
function addUser($field, key, value, uid, paperRole) {
    let input = $field;
    if (typeof $field === 'string') {
        input = document.querySelector($field);
    } else if ($field && $field.jquery) {
        input = $field[0];
    }
    if (!input) {
        return;
    }
    const recipients = epReadRecipients(input);
    const recipient = { key: key, value: value, uid: uid || null };
    // Kept to show the recipient again as such when the form comes back (validation error)
    if (paperRole) {
        recipient.paperRole = paperRole;
    }
    recipients.push(recipient);
    epWriteRecipients(input, recipients);
}

/**
 * Normalizes a recipient: a known user ({uid, fullname, mail...}) or a typed address ("Name <a@b>", "a@b")
 * @returns {{uid: (string|null), name: string, mail: string, username: string, paperRole: (string|null), value: string, known: boolean}}
 */
function epNormalizeRecipient(recipient, type) {
    if (recipient && typeof recipient === 'object' && recipient.mail) {
        const uid =
            type === 'known' && recipient.uid ? String(recipient.uid) : null;
        const name = recipient.fullname || recipient.screen_name || '';
        return {
            uid,
            name,
            mail: String(recipient.mail),
            username: recipient.username || '',
            paperRole: recipient.paperRole || null,
            value: name
                ? name + ' <' + recipient.mail + '>'
                : String(recipient.mail),
            known: uid !== null,
        };
    }

    const raw = String(recipient ?? '').trim();
    const mail = EpMailCombobox.extractEmail(raw) || raw;
    const name = raw
        .replace(/<[^<>]*>\s*$/, '')
        .trim()
        .replace(/^"(.*)"$/, '$1');
    return {
        uid: null,
        name: name !== mail ? name : '',
        mail,
        username: '',
        paperRole: null,
        value: name && name !== mail ? name + ' <' + mail + '>' : mail,
        known: false,
    };
}

function epFieldLabel(target) {
    return EpMailCombobox.fieldLabel(target);
}

function epUpdateListLabel(container) {
    const target = container.dataset.recipientTarget;
    if (!target) {
        return;
    }
    const count = container.querySelectorAll('.recipient-tag').length;
    container.setAttribute(
        'aria-label',
        epFormat(epT('Destinataires (%s), %d'), epFieldLabel(target), count)
    );
}

/** Delay before a live region created on the fly is filled: screen readers miss a message set at creation */
const EP_LIVE_REGION_DELAY_MS = 100;

/**
 * Live region of the page (fields without combobox, e.g. the disabled To): created in advance by
 * epInitRecipientFields(), so that it is known to screen readers before its first message
 * @returns {{region: HTMLElement, isNew: boolean}}
 */
function epPageLiveRegion() {
    const existing = document.getElementById('ep-mail-live');
    if (existing) {
        return { region: existing, isNew: false };
    }
    const region = document.createElement('div');
    region.id = 'ep-mail-live';
    region.className = 'sr-only';
    region.setAttribute('role', 'status');
    region.setAttribute('aria-live', 'polite');
    document.body.appendChild(region);
    return { region, isNew: true };
}

/** Live region of a field (created by the combobox), or of the page */
function epAnnounce(formEl, target, message) {
    const input = epRecipientInput(formEl, target);
    const fieldRegion = input
        ? document.getElementById(input.id + '-status')
        : null;
    if (fieldRegion) {
        fieldRegion.textContent = message;
        return;
    }
    const { region, isNew } = epPageLiveRegion();
    if (!isNew) {
        region.textContent = message;
        return;
    }
    setTimeout(() => {
        region.textContent = message;
    }, EP_LIVE_REGION_DELAY_MS);
}

/**
 * Fixed To of a form (field without recipients list, e.g. the disabled "To" of the modals): its recipients in
 * hidden_to, else its plain value
 */
function epFixedToCount(formEl) {
    if (!formEl || epTagsContainer(formEl, 'to')) {
        return 0;
    }
    const fromHidden = epReadRecipients(
        formEl.querySelector('input[name="hidden_to"]')
    ).length;
    if (fromHidden) {
        return fromHidden;
    }
    const toInput = epRecipientInput(formEl, 'to');
    return toInput && (toInput.value || '').trim() !== '' ? 1 : 0;
}

/** Recipients of a form, as counted by the server: the lists, and the fixed To */
function epRecipientCount(formEl) {
    const scope = formEl || document;
    return (
        scope.querySelectorAll('.recipient-tags .recipient-tag').length +
        epFixedToCount(formEl)
    );
}

/**
 * Limits checked when the mail is sent (Episciences\Mail\RecipientListValidator, data-max-* of the list):
 * message when the field, or the form, cannot take another recipient, '' otherwise
 * @param {boolean} [isExceededOnly] message only when the limits are already exceeded (not just reached)
 */
function epRecipientLimitError(formEl, container, isExceededOnly) {
    const max = Number(container.dataset.maxRecipients) || 0;
    const maxTotal = Number(container.dataset.maxTotal) || 0;
    const tooMany = epT('Trop de destinataires (%d au maximum).');
    const margin = isExceededOnly ? 1 : 0;
    if (
        max &&
        container.querySelectorAll('.recipient-tag').length >= max + margin
    ) {
        return epFormat(tooMany, max);
    }
    if (maxTotal && epRecipientCount(formEl) >= maxTotal + margin) {
        return epFormat(tooMany, maxTotal);
    }
    return '';
}

/** Adds (or removes) an id in the aria-describedby of an element */
function epToggleDescribedBy(element, id, isAdded) {
    if (!element) {
        return;
    }
    const ids = (element.getAttribute('aria-describedby') || '')
        .split(/\s+/)
        .filter(value => value && value !== id);
    if (isAdded) {
        ids.push(id);
    }
    if (ids.length) {
        element.setAttribute('aria-describedby', ids.join(' '));
    } else {
        element.removeAttribute('aria-describedby');
    }
}

/**
 * Visible message under the recipients of a field, read at once by screen readers and describing the input
 * of the field
 */
function epShowLimitError(container, text) {
    const id = container.id + '-limit';
    let error = document.getElementById(id);
    if (!error) {
        error = document.createElement('p');
        error.id = id;
        error.className = 'text-danger recipient-limit';
        error.setAttribute('role', 'alert');
        error.dataset.recipientTarget = container.dataset.recipientTarget || '';
        container.insertAdjacentElement('afterend', error);
    }
    error.textContent = text;
    epToggleDescribedBy(
        epRecipientInput(
            container.closest('form'),
            container.dataset.recipientTarget
        ),
        id,
        true
    );
}

/** A recipient less: the limits are no longer reached */
function epClearLimitErrors(formEl) {
    (formEl || document).querySelectorAll('.recipient-limit').forEach(error => {
        epToggleDescribedBy(
            epRecipientInput(formEl, error.dataset.recipientTarget),
            error.id,
            false
        );
        error.remove();
    });
}

/** Field (to, cc, bcc) where this address is already chosen in the form, null if none */
function epFindRecipientField(formEl, recipient) {
    for (const target of ['to', 'cc', 'bcc']) {
        const container = epTagsContainer(formEl, target);
        if (!container) {
            continue;
        }
        const tags = Array.from(container.querySelectorAll('.recipient-tag'));
        const found = tags.find(
            tag =>
                (recipient.uid && tag.dataset.uid === recipient.uid) ||
                (tag.dataset.email || '').toLowerCase() ===
                    recipient.mail.toLowerCase()
        );
        if (found) {
            return { target, tag: found };
        }
    }
    return null;
}

/** Recipient tag: name, address for screen readers and a real button to remove it */
function epBuildTag(container, recipient) {
    const tag = document.createElement(
        container.tagName === 'UL' ? 'li' : 'span'
    );
    epRecipientTagCount += 1;
    tag.id = 'ep-recipient-' + epRecipientTagCount;
    tag.className =
        'recipient-tag' + (recipient.known ? '' : ' recipient-tag-manual');
    if (recipient.uid) {
        tag.dataset.uid = recipient.uid;
    }
    tag.dataset.email = recipient.mail;
    tag.dataset.value = recipient.value;
    if (recipient.paperRole) {
        tag.dataset.paperRole = recipient.paperRole;
    }

    const shownName = recipient.name || recipient.mail;
    const name = document.createElement('span');
    name.className = 'recipient-name';
    name.textContent = shownName;
    name.title = recipient.mail;
    tag.appendChild(name);

    const details = document.createElement('span');
    details.className = 'sr-only';
    details.textContent = recipient.name ? ' <' + recipient.mail + '>' : '';
    if (!recipient.known) {
        details.textContent += ' ' + epT('(adresse saisie)');
    }
    tag.appendChild(details);

    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'remove-recipient';
    const icon = document.createElement('span');
    icon.className = 'glyphicon glyphicon-remove';
    icon.setAttribute('aria-hidden', 'true');
    const label = document.createElement('span');
    label.className = 'sr-only';
    label.textContent = epFormat(epT('Retirer %s'), shownName);
    button.appendChild(icon);
    button.appendChild(label);
    tag.appendChild(button);

    return tag;
}

/** Field without recipients list (e.g. the disabled "To" of the modals): plain text + hidden JSON */
function epAddToPlainField(formEl, target, recipient) {
    const scope = formEl || document;
    const input = epRecipientInput(formEl, target);
    // The server may already have filled the field with this recipient
    if (
        input &&
        !(input.value || '')
            .toLowerCase()
            .includes(recipient.mail.toLowerCase())
    ) {
        const current = (input.value || '').replace(/\s*;+\s*$/, '').trimEnd();
        input.value = current
            ? current + '; ' + recipient.value
            : recipient.value;
    }
    const hidden =
        scope.querySelector('#hidden_' + target) ||
        epHiddenInput(formEl, target, null);
    if (hidden) {
        const recipients = epReadRecipients(hidden);
        const exists =
            recipient.uid &&
            recipients.some(r => r && String(r.uid) === recipient.uid);
        if (!exists) {
            recipients.push({
                key:
                    'fallback-' +
                    target +
                    '-' +
                    (recipient.uid || Date.now().toString()),
                value: recipient.value,
                uid: recipient.uid,
                paperRole: recipient.paperRole,
            });
            epWriteRecipients(hidden, recipients);
        }
    }
    return '';
}

function epSyncCopyCheckbox(formEl, target, recipient, isAdded) {
    const copy = (formEl || document).querySelector('#copy');
    const senderUid = epSenderUid();
    if (
        !copy ||
        target !== 'bcc' ||
        !senderUid ||
        recipient.uid !== senderUid
    ) {
        return;
    }
    copy.checked = isAdded;
}

/**
 * Form of a recipient: the given one; without it, the page must have a single list for this field (several mail
 * forms may share a page: guessing would add the recipient to another mail)
 * @returns {{formEl: (HTMLFormElement|null), isAmbiguous: boolean}}
 */
function epRecipientForm(target, options) {
    const formEl =
        options && options.form instanceof HTMLElement ? options.form : null;
    if (formEl) {
        return { formEl, isAmbiguous: false };
    }
    const lists = document.querySelectorAll(
        '.recipient-tags[data-recipient-target="' + target + '"]'
    );
    return { formEl: null, isAmbiguous: lists.length > 1 };
}

/**
 * add a recipient: tag + hidden input
 * @param {string} target to, cc, bcc
 * @param {Object|string} recipient known user or typed address
 * @param {string} type 'known' for a user of the journal, anything else for a typed address
 * @param {{silent?: boolean, form?: HTMLFormElement, ignoreLimit?: boolean}} [options] form: the mail form of the
 *     recipient; ignoreLimit: recipients given back by the server, shown even above the limits
 * @returns {string} id of the tag ('' when the field has no recipients list)
 */
function addRecipient(target, recipient, type, options) {
    const { formEl, isAmbiguous } = epRecipientForm(target, options);
    const normalized = epNormalizeRecipient(recipient, type);
    if (!normalized.mail || isAmbiguous) {
        return '';
    }
    const container = epTagsContainer(formEl, target);

    if (!container) {
        return epAddToPlainField(formEl, target, normalized);
    }

    const scope = formEl || container.closest('form');
    const existing = epFindRecipientField(scope, normalized);
    if (existing) {
        if (!(options && options.silent)) {
            epAnnounce(
                scope,
                target,
                existing.target === target
                    ? epFormat(
                          epT('%s est déjà destinataire.'),
                          normalized.name || normalized.mail
                      )
                    : epFormat(
                          epT('%s est déjà destinataire en %s.'),
                          normalized.name || normalized.mail,
                          epFieldLabel(existing.target)
                      )
            );
        }
        return existing.tag.id;
    }

    // Recipients given back by the server are all shown, even above the limits: the user chooses whom to remove
    const limitError =
        options && options.ignoreLimit
            ? ''
            : epRecipientLimitError(scope, container);
    if (limitError) {
        epShowLimitError(container, limitError);
        return '';
    }

    const tag = epBuildTag(container, normalized);
    container.appendChild(tag);
    addUser(
        epHiddenInput(scope, target, container),
        tag.id,
        normalized.value,
        normalized.uid,
        normalized.paperRole
    );
    epUpdateListLabel(container);
    epSyncCopyCheckbox(scope, target, normalized, true);
    epCheckAnonymity(scope);
    epCheckLargeMailing(scope);

    if (!(options && options.silent)) {
        epAnnounce(
            scope,
            target,
            epFormat(
                epT('%s ajouté aux destinataires (%s).'),
                normalized.name || normalized.mail,
                epFieldLabel(target)
            )
        );
    }

    return tag.id;
}

/**
 * Remove a recipient tag and update the hidden input
 * @param {(HTMLElement|jQuery)} tagOrJquery
 * @param {{moveFocus?: boolean, silent?: boolean}} [options]
 */
function removeRecipient(tagOrJquery, options) {
    const tag =
        tagOrJquery && tagOrJquery.jquery ? tagOrJquery[0] : tagOrJquery;
    if (!tag || !tag.parentElement) {
        return;
    }
    const container = tag.parentElement;
    const target =
        container.dataset.recipientTarget ||
        epTargetFromContainerId(container.id);
    if (!target) {
        return;
    }
    const formEl = container.closest('form');
    const hidden = epHiddenInput(formEl, target, container);
    epWriteRecipients(
        hidden,
        epReadRecipients(hidden).filter(r => r && r.key !== tag.id)
    );

    const moveFocus = options && options.moveFocus;
    const nextFocus = moveFocus
        ? epFocusAfterRemoval(tag, formEl, target)
        : null;
    const name = tag.querySelector('.recipient-name');
    const recipient = { uid: tag.dataset.uid || null };

    tag.remove();
    epClearLimitErrors(formEl);
    // Still above the limits (recipients given back by the server): the reason stays shown
    const exceeded = epRecipientLimitError(formEl, container, true);
    if (exceeded) {
        epShowLimitError(container, exceeded);
    }
    epUpdateListLabel(container);
    epSyncCopyCheckbox(formEl, target, recipient, false);
    epCheckAnonymity(formEl);
    epCheckLargeMailing(formEl);

    if (nextFocus) {
        nextFocus.focus();
    }
    if (!(options && options.silent)) {
        epAnnounce(
            formEl,
            target,
            epFormat(
                epT('%s retiré des destinataires (%s).'),
                name ? name.textContent : '',
                epFieldLabel(target)
            )
        );
    }
}

/** Legacy ids: cc_tags, {formId}-bcc-tags */
function epTargetFromContainerId(id) {
    const match = (id || '').match(/(?:^|-)(to|cc|bcc)(?:_tags|-tags)$/);
    return match ? match[1] : null;
}

/** Focus after a removal: next tag, else previous tag, else the input of the field */
function epFocusAfterRemoval(tag, formEl, target) {
    const sibling = tag.nextElementSibling || tag.previousElementSibling;
    if (sibling && sibling.querySelector('.remove-recipient')) {
        return sibling.querySelector('.remove-recipient');
    }
    return epRecipientInput(formEl, target);
}

/** Removes the tag of an address in a form (e.g. co-authors copy unchecked) */
function epRemoveRecipientByEmail(formEl, email) {
    const found = epFindRecipientField(formEl, {
        uid: null,
        mail: String(email || ''),
    });
    if (found) {
        removeRecipient(found.tag);
    }
}

/** Tags of the given lists of a form (to, cc, bcc) */
function epTagsOf(formEl, targets) {
    return targets
        .map(target => epTagsContainer(formEl, target))
        .filter(Boolean)
        .flatMap(container =>
            Array.from(container.querySelectorAll('.recipient-tag'))
        );
}

/** Roles in the paper of the recipients of the given lists of a form */
function epTagRoles(formEl, targets) {
    return epTagsOf(formEl, targets).map(tag => tag.dataset.paperRole || '');
}

/** Roles in the paper of the fixed To recipient (disabled plain field), who cannot be moved */
function epFixedToRoles(formEl) {
    const roles = [];
    const toInput = epRecipientInput(formEl, 'to');
    if (toInput && toInput.dataset.paperRole) {
        roles.push(toInput.dataset.paperRole);
    }
    if (!epTagsContainer(formEl, 'to')) {
        // This form only: other mail forms of the page have their own hidden_to
        epReadRecipients(
            formEl.querySelector('input[name="hidden_to"]')
        ).forEach(r => roles.push((r && r.paperRole) || ''));
    }
    return roles;
}

/**
 * A reviewer of the paper in To/Cc would be seen by an author of the paper receiving the mail, even in Bcc
 * (every recipient sees the To and Cc of the mail): warning with a button resolving it. The server refuses such
 * a mail (Episciences\Mail\RecipientListValidator). A reviewer in Bcc is seen by nobody.
 * - usually, the reviewers are moved to Bcc;
 * - when the fixed To is a reviewer, it cannot move: the authors are removed from the recipients.
 */
function epCheckAnonymity(formEl) {
    if (!formEl) {
        return false;
    }
    const fixedToRoles = epFixedToRoles(formEl);
    const visibleRoles = epTagRoles(formEl, ['to', 'cc']).concat(fixedToRoles);
    const allRoles = visibleRoles.concat(epTagRoles(formEl, ['bcc']));
    const isBroken =
        visibleRoles.includes(EP_REVIEWER_ROLE) &&
        allRoles.some(role => EP_AUTHOR_ROLES.includes(role));

    let warning = formEl.querySelector('.ep-anonymity-warning');
    const mode = fixedToRoles.includes(EP_REVIEWER_ROLE)
        ? 'remove-authors'
        : 'move-reviewers';
    if (warning && (!isBroken || warning.dataset.mode !== mode)) {
        warning.remove();
        warning = null;
    }
    if (!isBroken) {
        return false;
    }
    if (!warning) {
        warning = epBuildAnonymityWarning(formEl, mode);
        const ccContainer = epTagsContainer(formEl, 'cc');
        const anchor = ccContainer ? ccContainer.closest('.form-group') : null;
        if (anchor) {
            anchor.insertAdjacentElement('afterend', warning);
        } else {
            formEl.prepend(warning);
        }
    }
    return true;
}

/**
 * Warns that the mail goes to many people at once, above the number of recipients given by the lists
 * (data-warning-above, see Episciences\Mail\RecipientListValidator::WARNING_ABOVE). The text does not change
 * with the number: it is read once, when the warning appears.
 */
function epCheckLargeMailing(formEl) {
    const list = formEl ? formEl.querySelector('.recipient-tags') : null;
    const threshold = list ? Number(list.dataset.warningAbove) || 0 : 0;
    if (!threshold) {
        return;
    }
    const count = epRecipientCount(formEl);
    let warning = formEl.querySelector('.ep-large-mailing-warning');
    if (count <= threshold) {
        if (warning) {
            warning.remove();
        }
        return;
    }
    if (warning) {
        return;
    }
    warning = document.createElement('div');
    warning.className = 'alert alert-warning ep-large-mailing-warning';
    warning.setAttribute('role', 'alert');
    warning.textContent = epFormat(
        epT(
            "Vous allez écrire à plus de %d personnes en même temps. Vérifiez les destinataires avant d'envoyer le message."
        ),
        threshold
    );
    const bccList = epTagsContainer(formEl, 'bcc');
    const anchor = bccList ? bccList.closest('.form-group') : null;
    if (anchor) {
        anchor.insertAdjacentElement('afterend', warning);
    } else {
        formEl.prepend(warning);
    }
}

/**
 * @param {HTMLFormElement} formEl
 * @param {string} mode 'move-reviewers' (to Bcc) or 'remove-authors' (the fixed To is a reviewer)
 */
function epBuildAnonymityWarning(formEl, mode) {
    const isRemovingAuthors = mode === 'remove-authors';
    const warning = document.createElement('div');
    warning.className = 'alert alert-warning ep-anonymity-warning';
    warning.setAttribute('role', 'alert');
    warning.dataset.mode = mode;

    // Focused when a sending is refused (see epOnSubmitAttempt)
    warning.tabIndex = -1;

    const text = document.createElement('p');
    text.textContent =
        epT(
            "Un relecteur de l'article est en À ou Cc alors qu'un de ses auteurs est destinataire : même en Cci, l'auteur verrait le relecteur."
        ) +
        ' ' +
        epT(
            isRemovingAuthors
                ? 'Le relecteur destinataire de ce message ne peut pas être retiré : retirez les auteurs des destinataires.'
                : 'Le message ne peut pas être envoyé tant que les relecteurs restent en À ou Cc.'
        );
    warning.appendChild(text);

    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'btn btn-default btn-sm';
    button.textContent = isRemovingAuthors
        ? epT('Retirer les auteurs des destinataires')
        : epT('Déplacer les relecteurs en Cci');
    button.addEventListener('click', () =>
        isRemovingAuthors
            ? epRemoveVisibleAuthors(formEl)
            : epMoveReviewersToBcc(formEl)
    );
    warning.appendChild(button);

    return warning;
}

/** Tags of the given roles in the given lists of a form */
function epTagsWithRoles(formEl, targets, roles) {
    return epTagsOf(formEl, targets).filter(tag =>
        roles.includes(tag.dataset.paperRole || '')
    );
}

function epMoveReviewersToBcc(formEl) {
    const bccInput = epRecipientInput(formEl, 'bcc');
    epTagsWithRoles(formEl, ['to', 'cc'], [EP_REVIEWER_ROLE]).forEach(tag => {
        const recipient = {
            uid: tag.dataset.uid,
            fullname: tag.querySelector('.recipient-name').textContent,
            mail: tag.dataset.email,
            paperRole: tag.dataset.paperRole,
        };
        removeRecipient(tag, { silent: true });
        addRecipient('bcc', recipient, recipient.uid ? 'known' : 'manual', {
            silent: true,
            form: formEl,
        });
    });
    epAnnounce(formEl, 'bcc', epT('Les relecteurs ont été déplacés en Cci.'));
    if (bccInput) {
        bccInput.focus();
    }
}

/** The fixed To is a reviewer: the authors are removed from every field (in Bcc, they would see the To) */
function epRemoveVisibleAuthors(formEl) {
    const ccInput = epRecipientInput(formEl, 'cc');
    epTagsWithRoles(formEl, ['to', 'cc', 'bcc'], EP_AUTHOR_ROLES).forEach(tag =>
        removeRecipient(tag, { silent: true })
    );
    epAnnounce(
        formEl,
        'cc',
        epT('Les auteurs ont été retirés des destinataires.')
    );
    if (ccInput) {
        ccInput.focus();
    }
}

/** Paper of the mail, for the suggestions (participants first) */
function epContextDocId(formEl) {
    const field = formEl ? formEl.querySelector('input[name="docid"]') : null;
    if (field && field.value) {
        return field.value;
    }
    return typeof window.paper !== 'undefined' &&
        window.paper &&
        window.paper.id
        ? window.paper.id
        : null;
}

/** Keyboard on the remove buttons of the tags */
function epOnTagKeyDown(event) {
    const button = event.target.closest
        ? event.target.closest('.remove-recipient')
        : null;
    if (!button) {
        return;
    }
    const tag = button.closest('.recipient-tag');
    if (event.key === 'Backspace' || event.key === 'Delete') {
        event.preventDefault();
        removeRecipient(tag, { moveFocus: true });
    } else if (event.key === 'ArrowLeft' || event.key === 'ArrowRight') {
        epMoveTagFocus(event, tag);
    }
}

/** ArrowLeft / ArrowRight between the tags of a list; ArrowRight on the last one goes to the input */
function epMoveTagFocus(event, tag) {
    const sibling =
        event.key === 'ArrowLeft'
            ? tag.previousElementSibling
            : tag.nextElementSibling;
    const siblingButton = sibling
        ? sibling.querySelector('.remove-recipient')
        : null;
    const container = tag.parentElement;
    const next =
        siblingButton ||
        (event.key === 'ArrowRight'
            ? epRecipientInput(
                  container.closest('form'),
                  container.dataset.recipientTarget
              )
            : null);
    if (next) {
        event.preventDefault();
        next.focus();
    }
}

function epOnTagClick(event) {
    const button = event.target.closest
        ? event.target.closest('.remove-recipient')
        : null;
    if (button) {
        event.preventDefault();
        removeRecipient(button.closest('.recipient-tag'), { moveFocus: true });
    }
}

/**
 * Search and typed addresses on the recipient inputs of a scope (document, loaded form)
 * @param {(Document|HTMLElement)} [scope]
 */
function epInitRecipientFields(scope) {
    epPageLiveRegion();
    if (typeof EpMailCombobox === 'undefined') {
        return;
    }
    (scope || document)
        .querySelectorAll('input.recipient-input')
        .forEach(input => {
            if (input.disabled) {
                return;
            }
            const formEl = input.closest('form');
            const target = input.dataset.recipientTarget;
            EpMailCombobox.attach(input, {
                docId: epContextDocId(formEl),
                onSelect: (recipient, options) =>
                    addRecipient(
                        target,
                        recipient,
                        'known',
                        Object.assign({}, options, { form: formEl })
                    ),
                // Already in To, Cc or Bcc: shown as such in the browsable list
                isChosen: recipient =>
                    epFindRecipientField(
                        formEl,
                        epNormalizeRecipient(recipient, 'known')
                    ) !== null,
                onFreeEntry: text =>
                    addRecipient(target, text, 'manual', { form: formEl }),
                onBackspaceEmpty: () => {
                    // Focus the last recipient, without removing it: a second Backspace removes it
                    const container = epTagsContainer(formEl, target);
                    const buttons = container
                        ? container.querySelectorAll('.remove-recipient')
                        : [];
                    if (buttons.length) {
                        buttons[buttons.length - 1].focus();
                    }
                },
            });
        });
}

/**
 * Recipients set server-side in the hidden_* JSON (paper modals defaults, form shown again after a validation
 * error): rendered as tags, known users staying known.
 */
function initPaperModalRecipientTagsFromHidden() {
    document.querySelectorAll('form[id]').forEach(form => {
        ['to', 'cc', 'bcc'].forEach(target => {
            const container = epTagsContainer(form, target);
            if (!container || container.querySelector('.recipient-tag')) {
                return;
            }
            const hidden = epHiddenInput(form, target, container);
            const recipients = epReadRecipients(hidden);
            if (!recipients.length) {
                return;
            }
            epWriteRecipients(hidden, []);
            recipients.forEach(r => epRestoreRecipient(form, target, r));
            // Above the limits (the server refused the mail): every recipient is shown, with the reason
            const limitError = epRecipientLimitError(form, container, true);
            if (limitError) {
                epShowLimitError(container, limitError);
            }
        });
    });
}

/** A recipient of the hidden_* JSON as a tag, a known user staying known */
function epRestoreRecipient(form, target, r) {
    if (!r || !r.value) {
        return;
    }
    const options = { silent: true, form, ignoreLimit: true };
    if (!r.uid) {
        addRecipient(target, r.value, 'manual', options);
        return;
    }
    const typed = epNormalizeRecipient(r.value, 'manual');
    addRecipient(
        target,
        {
            uid: r.uid,
            fullname: typed.name,
            mail: typed.mail,
            paperRole: r.paperRole,
        },
        'known',
        options
    );
}

/**
 * A mail breaking the anonymity of the reviewers is not sent: the submit button of its form, or the button of the
 * modal showing it (#submit-modal of the shared modal, .submit-modal of the paper status modals), is stopped before its own handlers run (capture phase), and the warning is focused
 */
function epOnSubmitAttempt(event) {
    const button = event.target.closest
        ? event.target.closest(
              '#submit-modal, .submit-modal, button[type="submit"], input[type="submit"]'
          )
        : null;
    if (!button) {
        return;
    }
    // .modal: paper status modals; dialog: the shared modal (#modal-box)
    const scope = button.form || button.closest('.modal, dialog');
    const warning = scope ? scope.querySelector('.ep-anonymity-warning') : null;
    if (!warning) {
        return;
    }
    event.preventDefault();
    event.stopPropagation();
    event.stopImmediatePropagation();
    warning.focus();
}

document.addEventListener('click', epOnSubmitAttempt, true);
document.addEventListener('click', epOnTagClick);
document.addEventListener('keydown', epOnTagKeyDown);

if (typeof $ === 'function') {
    $(function () {
        initPaperModalRecipientTagsFromHidden();
        epInitRecipientFields(document);
    });
}

document.addEventListener('click', event => {
    if (
        event.target instanceof Element &&
        event.target.closest('a#modal-contributor')
    ) {
        epAddCoAuthorsOnNextLoad();
    }
});

/**
 * The link "contact the contributor" opens the mail form in the shared modal: once loaded, the
 * co-authors of the paper (hidden coAuthorsInfo inputs of the form) are added in Cc. Nothing is
 * added when the modal is closed before.
 */
function epAddCoAuthorsOnNextLoad() {
    if (typeof window.getModal !== 'function') {
        return;
    }
    const dialog = window.getModal();
    const stop = () => {
        dialog.removeEventListener('modal:loaded', onLoaded);
        dialog.removeEventListener('close', stop);
    };
    const onLoaded = () => {
        stop();
        dialog.querySelectorAll('input#coAuthorsInfo').forEach(input => {
            // The form of these hidden inputs: other mail forms of the page have a Cc field too
            addRecipient('cc', JSON.parse(input.value), 'known', {
                form: input.closest('form'),
            });
        });
    };
    dialog.addEventListener('modal:loaded', onLoaded);
    dialog.addEventListener('close', stop);
}

/** @param {boolean} disabled */
function epSetModalButtonDisabled(disabled) {
    const button = document.getElementById('submit-modal');
    if (button) {
        button.disabled = disabled;
    }
}

/**
 * The "Valider" button of the shared modal (#submit-modal) for the current content.
 * @param {string} step 'send_mail': sends the mail form of the modal; otherwise no handler
 */
function updateModalButton(step) {
    if (step !== 'send_mail') {
        window.setModalSubmitHandler(null);
        return;
    }
    // A new mail form owns the shared button: a mail still being sent no longer changes it
    epActiveSend = null;
    epSetModalButtonDisabled(false);
    window.setModalSubmitHandler(() =>
        epSendModalMail(document.getElementById('send_form'))
    );
}

/** Longest server text shown as is, when it is not a message of the application */
const EP_SERVER_MESSAGE_MAX_LENGTH = 200;

/**
 * Message of the server (HTML built by AdministratemailController::sendMail()) as text:
 * its title and its lines, never inserted as HTML
 * @param {string} html
 * @returns {{title: string, lines: string[]}}
 */
function epServerMessage(html) {
    const doc = new DOMParser().parseFromString(
        String(html || ''),
        'text/html'
    );
    const title = doc.body.querySelector('p');
    if (!title) {
        // A short message (success), or a page not built by the application (proxy error...): never shown
        // whole, the caller falls back to its own message
        doc.body
            .querySelectorAll('script, style, noscript, template')
            .forEach(el => el.remove());
        const text = doc.body.textContent.replace(/\s+/g, ' ').trim();
        return {
            title: text.length <= EP_SERVER_MESSAGE_MAX_LENGTH ? text : '',
            lines: [],
        };
    }
    const lines = Array.from(doc.body.querySelectorAll('div'))
        .map(div => div.textContent.trim())
        .filter(Boolean);
    return { title: title.textContent.trim(), lines };
}

/** Error shown above the mail form of the modal, which stays filled */
function epShowSendError(form, html) {
    let alert = form.querySelector('.ep-send-error');
    if (!alert) {
        alert = document.createElement('div');
        alert.className = 'alert alert-danger ep-send-error';
        alert.setAttribute('role', 'alert');
        alert.tabIndex = -1;
        form.prepend(alert);
    }
    const message = epServerMessage(html);
    const title = document.createElement('strong');
    title.textContent =
        message.title || epT("Votre message n'a pas pu être envoyé :");
    alert.replaceChildren(title);
    if (message.lines.length) {
        const list = document.createElement('ul');
        message.lines.forEach(line => {
            const item = document.createElement('li');
            item.textContent = line;
            list.appendChild(item);
        });
        alert.appendChild(list);
    }
    alert.focus();
}

/** Fields of the form, as posted (the attachments are uploaded apart) */
function epFormQuery(form) {
    const params = new URLSearchParams();
    new FormData(form).forEach((value, name) => {
        if (typeof value === 'string') {
            params.append(name, value);
        }
    });
    return params.toString();
}

/** Sending in progress that owns the shared button of the modal (see epSendModalMail) */
let epActiveSend = null;

/**
 * A mail sent after its form left the modal (another content is shown): it is no longer the modal content, so
 * it neither closes the modal nor changes its button; the sender is still told the result
 */
function epNotifyDetachedSend(docId, isSent, text) {
    if (typeof message === 'function') {
        message(
            text ||
                (isSent
                    ? epT('Votre e-mail a bien été envoyé.')
                    : epT("Votre message n'a pas pu être envoyé :")),
            isSent ? 'alert-success' : 'alert-danger'
        );
    }
    if (isSent && docId && typeof refreshPaperHistory === 'function') {
        refreshPaperHistory(docId);
    }
}

/** The shared button is given back when this sending still owns it */
function epReleaseSend(token) {
    if (epActiveSend !== token) {
        return;
    }
    epActiveSend = null;
    epSetModalButtonDisabled(false);
}

/**
 * Sends the mail of the modal. The form is only hidden while sending: when the mail is refused, it is shown
 * again with the error above it, as typed. When it is sent, the form dispatches "ep:mail-sent" (detail.message:
 * text of the server message), the modal closing itself (see administratemail/send.js).
 * The answer of a sending whose form is no longer in the page (the modal shows another content) only tells the
 * result: the modal and its shared button belong to the new content.
 * @param {HTMLFormElement} form
 */
function epSendModalMail(form) {
    if (!form || (epActiveSend && epActiveSend.form === form)) {
        return;
    }
    tinyMCE.triggerSave();
    const docId = (form.querySelector('#docid') || {}).value;
    const loader = document.createElement('div');
    loader.innerHTML = getLoader();
    form.hidden = true;
    form.insertAdjacentElement('afterend', loader);
    const token = { form };
    epActiveSend = token;
    epSetModalButtonDisabled(true);

    const request = ajaxRequest('/administratemail/send', epFormQuery(form));
    request.done(function (result) {
        localStorage.removeItem('mailContent' + docId);
        loader.remove();
        epReleaseSend(token);
        const text = epServerMessage(result).title;
        if (!form.isConnected) {
            epNotifyDetachedSend(docId, true, text);
            return;
        }
        form.dispatchEvent(
            new CustomEvent('ep:mail-sent', {
                bubbles: true,
                detail: { message: text },
            })
        );
    });
    // Refused: the typed text and the recipients stay in the form
    request.fail(function (xhr) {
        loader.remove();
        epReleaseSend(token);
        if (!form.isConnected) {
            epNotifyDetachedSend(
                docId,
                false,
                epServerMessage(xhr.responseText).title
            );
            return;
        }
        form.hidden = false;
        epShowSendError(form, xhr.responseText);
    });
}

if (typeof module !== 'undefined' && module.exports) {
    module.exports = {
        addRecipient,
        removeRecipient,
        addUser,
        epAddCoAuthorsOnNextLoad,
        epAnnounce,
        epCheckAnonymity,
        epContextDocId,
        epInitRecipientFields,
        epNormalizeRecipient,
        epOnSubmitAttempt,
        epRemoveRecipientByEmail,
        epSendModalMail,
        epTagsContainer,
        initPaperModalRecipientTagsFromHidden,
        updateModalButton,
    };
}

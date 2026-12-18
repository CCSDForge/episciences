// Prefix expected by the server for the metadata fields (md_ui-id-N, Episciences_Volume::saveVolumeMetadata)
var METADATA_ID_PREFIX = 'ui-id-';
var metadataIdCounter = 0;
var metadataList = null;

/**
 * Gives the input a unique id if it has none (replaces jQuery UI .uniqueId()), and names it after it
 * @param {HTMLInputElement} input
 */
function setMetadataInputName(input) {
    if (!input.id) {
        do {
            metadataIdCounter++;
        } while (
            document.getElementById(METADATA_ID_PREFIX + metadataIdCounter)
        );
        input.id = METADATA_ID_PREFIX + metadataIdCounter;
    }
    input.name = 'md_' + input.id;
}

/**
 * @param {HTMLElement} item div.metadata
 * @returns {string}
 */
function getMetadataName(item) {
    var title = item.querySelector('.volume-metadata__title');
    return title ? title.textContent.trim() : '';
}

/**
 * @param {HTMLElement} item li.paper
 * @returns {string}
 */
function getVolumePaperName(item) {
    var title = item.querySelector('.paper-title');
    return (title || item).textContent.replace(/\s+/g, ' ').trim();
}

function refreshMetadataList() {
    if (metadataList) {
        metadataList.refresh();
    }
}

$(document).ready(function () {
    // Openers of the metadata form: data-init and data-callback (see app-modal.js)
    registerModalCallback('volume-metadata-init', initVolumeMetadataForm);
    registerModalCallback('volume-metadata-submit', submitVolumeMetadataForm);

    document
        .querySelectorAll('#metadatas div.metadata input[type="hidden"]')
        .forEach(setMetadataInputName);

    var metadatas = document.getElementById('metadatas');
    if (metadatas) {
        metadataList = initReorderableList(metadatas, {
            itemSelector: '.metadata',
            getItemName: getMetadataName,
        });

        // Edit / add: the metadata form is in the modal of the page (partials/modal.phtml)
        $(document).on('click', '#metadatas .metadata-edit', function (e) {
            openModal(undefined, translate('Modifier une métadonnée'), $(this).data(), e);
        });
        $(document).on('click', '#addmetadata', function (e) {
            openModal(
                undefined,
                translate('Ajouter un fichier (Édito, Erratum, Addendum, ...)'),
                $(this).data(),
                e
            );
        });
        $(document).on('click', '#metadatas .metadata-remove', function () {
            removeMetadata(this);
        });
    }

    // Cache cover selectors — each is referenced in both the change and click handlers
    var $coverFile = $('#cover-file');
    var $coverPreview = $('#cover-preview');
    var $coverPreviewContainer = $('#cover-preview-container');
    var $coverUploadZone = $('#cover-upload-zone');
    var $coverData = $('#cover_data');

    // Préparation des uploads
    $('#mFile').change(function (event) {
        var container = getContainer($(this));
        $(container).html(getLoader());

        uploadFileToServer(event.target.files[0], function (serverFile) {
            var $mTmpData = $('#mTmpData');
            var values = $mTmpData.val() ? JSON.parse($mTmpData.val()) : {};
            values.tmpfile = JSON.stringify(serverFile);
            $mTmpData.val(JSON.stringify(values));
            $('#mFile_content')
                .removeClass('text-danger')
                .removeAttr('role')
                .empty()
                .append(
                    formatFileLabel(
                        serverFile.name +
                            ' (' +
                            readableBytes(serverFile.size, lang) +
                            ')'
                    )
                );
            $('#value_mFile').val('');
        }, function (message) {
            // The server refused the file: show why, and forget the selection
            var feedback = document.getElementById('mFile_content');
            feedback.textContent =
                message || 'The file could not be uploaded, please try again.';
            feedback.setAttribute('role', 'alert');
            feedback.classList.add('text-danger');
            event.target.value = '';
        });
    });

    // Cover upload and preview
    $coverFile.on('change', function (event) {
        var file = event.target.files[0];
        if (!file) {
            return;
        }

        var coverFeedback = document.getElementById('cover-feedback');
        coverFeedback.hidden = true;
        coverFeedback.textContent = '';
        coverFeedback.removeAttribute('role');

        // Kept to restore the current cover if the new image is refused
        var previousSrc = $coverPreview.attr('src');
        var hadPreview = previousSrc !== undefined && previousSrc !== '';

        var reader = new FileReader();
        reader.onload = function (e) {
            $coverPreview.attr('src', e.target.result);
        };
        reader.readAsDataURL(file);
        $coverPreviewContainer.show();
        $coverUploadZone.hide();

        uploadFileToServer(file, function (serverFile) {
            $coverData.val(
                JSON.stringify({
                    action: 'save',
                    tmpfile: JSON.stringify(serverFile),
                })
            );
        }, function (message) {
            // The server refused the image: show why and go back to the previous state
            coverFeedback.textContent =
                message || 'The file could not be uploaded, please try again.';
            coverFeedback.setAttribute('role', 'alert');
            coverFeedback.hidden = false;
            $coverPreview.attr('src', hadPreview ? previousSrc : '');
            $coverPreviewContainer.toggle(hadPreview);
            $coverUploadZone.toggle(!hadPreview);
            $coverFile.val('');
        });
    });

    $('#remove-cover').on('click', function () {
        $coverData.val(JSON.stringify({ action: 'delete' }));
        $coverPreviewContainer.hide();
        $coverPreview.attr('src', '');
        $coverUploadZone.show();
        $coverFile.val('');
    });

    // Gestion des positions des articles au sein d'un volume
    var papers = document.getElementById('papers');
    if (papers) {
        initReorderableList(papers, {
            itemSelector: '.paper',
            ghostClass: 'volume-paper-placeholder',
            getItemName: getVolumePaperName,
            onReorder: function (items, movedItem) {
                // "paper-126,paper-38", read by Episciences_Volume::savePaperPositionsInVolume()
                document.getElementById('paper_positions').value = items
                    .map(function (item) {
                        return item.id;
                    })
                    .join(',');
                items.forEach(function (item, index) {
                    var position = item.querySelector('.volume-paper__position');
                    if (position) {
                        position.textContent = String(index + 1);
                    }
                });
                // Not saved yet: the order is saved with the volume
                movedItem.classList.add('volume-paper--moved');
            },
        });
    }
});

function uploadFileToServer(file, callback, onError) {
    var data = new FormData();
    data.append('0', file);
    var csrfMeta = document.querySelector('meta[name="csrf-token"]');
    $.ajax({
        url: '/volume/addfile',
        type: 'POST',
        headers: { 'X-CSRF-Token': csrfMeta ? csrfMeta.content : '' },
        data: data,
        cache: false,
        processData: false,
        contentType: false,
        success: function (response) {
            callback(JSON.parse(response).file);
        },
        error: function (xhr) {
            var message = '';
            try {
                message = JSON.parse(xhr.responseText).message || '';
            } catch (e) {
                // The response is not the JSON error of the server
            }
            if (typeof onError === 'function') {
                onError(message);
            }
        },
    });
}

function getContainer(element) {
    var container_id = 'mFile_content';
    if (!$('#' + container_id).length) {
        $(element)
            .parent('div')
            .append(
                '<div id="' +
                    container_id +
                    '" style="padding-top: 10px"></div>'
            );
    }
    return '#' + container_id;
}

function formatFileLabel(label) {
    // Create DOM elements securely instead of HTML string concatenation
    var $div = $('<div>').addClass('small grey');

    var $span = $('<span>')
        .addClass('glyphicon glyphicon-remove-circle remove-file')
        .attr('onclick', 'removeFile()')
        .css({
            'margin-right': '5px',
            cursor: 'pointer',
        });

    var $hiddenInput = $('<input>').attr('type', 'hidden').attr('name', '');

    // Safely add text content and append elements
    $div.append($span)
        .append(' ')
        .append(document.createTextNode(label))
        .append($hiddenInput);

    return $div;
}

function removeFile() {
    var $mTmpData = $('#mTmpData');
    var $mFileContent = $('#mFile_content');
    var values = JSON.parse($mTmpData.val());
    var deletelist = values.deletelist || [];

    if (values.tmpfile) {
        var tmp_file = JSON.parse(values.tmpfile);
        deletelist.push({ type: 'tmp_file', path: tmp_file.tmp_name });
        values.deletelist = deletelist;
        values.tmpfile = '';
        $mFileContent.empty();
        if (values.file) {
            $mFileContent.append(formatFileLabel(values.file));
        }
        $mTmpData.val(JSON.stringify(values));
    } else {
        deletelist.push({ type: 'current_file', name: values.file });
        values.deletelist = deletelist;
        values.file = '';
        $mTmpData.val(JSON.stringify(values));
        $mFileContent.empty();
    }
}

/**
 * Decode the five HTML entities produced by PHP's htmlspecialchars(ENT_QUOTES).
 * A targeted regex is safer than DOMParser (no HTML parsing sink) and complete
 * for this specific use case: we only need to undo what the server encoded.
 * Order matters: &amp; must be last to avoid double-decoding &amp;lt; → &lt; → <
 * @param {string|null|undefined} text
 * @returns {string}
 */
function decodeHtmlEntities(text) {
    if (text === null || text === undefined) return text;
    var str = String(text);
    if (!str.includes('&')) return str;
    return str
        .replace(/&quot;/g, '"')
        .replace(/&#0?39;/g, "'")
        .replace(/&lt;/g, '<')
        .replace(/&gt;/g, '>')
        .replace(/&amp;/g, '&');
}


/**
 * init form in modal (data-init="volume-metadata-init" of the openers)
 * @param source clicked opener (edit button of a metadata, or add button)
 */
function initVolumeMetadataForm(source) {
    reset();
    source = $(source).closest('div.metadata');
    if (source.length) {
        $('#mTmpData').val($(source).closest('div').find('input').val());
        var values = JSON.parse($('#mTmpData').val());

        for (var lang in values.title) {
            var decodedTitle = decodeHtmlEntities(values.title[lang]);

            // First, trigger language selection click (may overwrite input value from hidden field)
            $('#mTitle')
                .parent('div')
                .find('li a')
                .filter(function () {
                    return $(this).attr('val') === lang;
                })
                .trigger('click');

            // Set the decoded value after language click to ensure it is not overwritten
            $('#mTitle').val(decodedTitle);
            $('#mTitle').attr('lang', lang);
            $('#mTitle').next('span').find('button').attr('value', lang);

            // Then trigger the add button
            $('#mTitle')
                .parent('div')
                .find('span:last button')
                .trigger('click');
        }

        for (var lang in values.content) {
            $('#mContent').val(decodeHtmlEntities(values.content[lang]));
            $('#mContent').attr('lang', lang);
            $('#mContent').next('div').find('button').attr('value', lang);
            $('#mContent')
                .parent('div')
                .find('li a')
                .filter(function () {
                    return $(this).attr('val') === lang;
                })
                .trigger('click');
            $('#mContent')
                .parent('div')
                .find('span:last button')
                .trigger('click');
        }

        if (values.file || values.tmpfile) {
            if (values.tmpfile) {
                var tmpfile = JSON.parse(values.tmpfile);
                var filename = tmpfile.name;
            } else {
                var filename = values.file;
            }
            var container = getContainer($('#mFile'));
            $(container).empty().append(formatFileLabel(filename));
        }
    }
}

/**
 * "Valider" button of the modal (data-callback="volume-metadata-submit" of the openers)
 * @param source clicked opener (edit button of a metadata, or add button)
 * @returns {boolean}
 */
function submitVolumeMetadataForm(source) {
    source = $(source).closest('div.metadata');
    if (validate()) {
        if (source.length) {
            editMetadata(source);
        } else {
            addMetadata();
        }
        closeModal();
        return false;
    } else {
        return false;
    }
}

function getInput(id, mce) {
    var langs = [];
    var value = {};

    if (mce) {
        $('#' + id)
            .next('div')
            .find('li a')
            .each(function () {
                langs.push($(this).attr('val'));
            });
        for (var i in langs) {
            var fieldName = id + '[' + langs[i] + ']';
            var $field = $('#modal-box form textarea').filter(function () {
                return this.name === fieldName;
            });
            if ($field.val()) {
                value[langs[i]] = $field.val();
            } /*else if (tinyMCE.activeEditor.getContent() && $('#'+id+'-element').find('button[data-toggle="dropdown"]').val() == langs[i]) {
				value[langs[i]] = tinyMCE.activeEditor.getContent();
			}*/
        }
    } else {
        $('#' + id)
            .next('span')
            .find('li a')
            .each(function () {
                langs.push($(this).attr('val'));
            });
        for (i in langs) {
            var fieldName = id + '[' + langs[i] + ']';
            var $field = $('#modal-box form input').filter(function () {
                return this.name === fieldName;
            });
            // Decode HTML entities that may have been added by the multilang decorator
            value[langs[i]] = decodeHtmlEntities($field.val());
        }
    }

    return value;
}

function getMetadata() {
    var mTmpDataVal = $('#mTmpData').val();
    var tmpData = mTmpDataVal ? JSON.parse(mTmpDataVal) : {};
    var value = {};
    value.id = tmpData.id;
    value.title = getInput('mTitle');
    value.content = getInput('mContent', true);
    value.tmpfile = tmpData.tmpfile;
    value.file = tmpData.file;
    value.deletelist = tmpData.deletelist;

    var title = value.title[lang] ? value.title[lang] : getFirstOf(value.title);
    var content = value.content[lang]
        ? value.content[lang]
        : getFirstOf(value.content);

    var item = createMetadataItem(title || '');

    // Add hidden input
    var hiddenInput = document.createElement('input');
    hiddenInput.type = 'hidden';
    hiddenInput.value = JSON.stringify(value);
    item.appendChild(hiddenInput);
    setMetadataInputName(hiddenInput);

    return $(item);
}

/**
 * @param {string} className
 * @param {string} icon glyphicon name
 * @param {string} label accessible name
 * @returns {HTMLButtonElement}
 */
function createMetadataButton(className, icon, label) {
    var button = document.createElement('button');
    button.type = 'button';
    button.className = 'btn btn-default btn-sm ' + className;
    button.setAttribute('aria-label', label);
    var glyph = document.createElement('span');
    glyph.className = 'glyphicon glyphicon-' + icon;
    glyph.setAttribute('aria-hidden', 'true');
    button.appendChild(glyph);
    return button;
}

/**
 * Item of the metadata list, as rendered by volume/form.phtml (without its hidden input)
 * @param {string} title plain text
 * @returns {HTMLDivElement}
 */
function createMetadataItem(title) {
    var item = document.createElement('div');
    item.className = 'metadata volume-paper volume-metadata';
    item.setAttribute('role', 'listitem');

    var titleElement = document.createElement('span');
    titleElement.className = 'volume-metadata__title';
    titleElement.textContent = title;

    var edit = createMetadataButton(
        'metadata-edit',
        'pencil',
        translate('Modifier') + ' : ' + title
    );
    edit.dataset.width = '50%';
    edit.dataset.init = 'volume-metadata-init';
    edit.dataset.callback = 'volume-metadata-submit';

    var actions = document.createElement('span');
    actions.className = 'volume-metadata__actions';
    actions.append(
        edit,
        createMetadataButton(
            'metadata-remove',
            'trash',
            translate('Supprimer') + ' : ' + title
        )
    );

    item.append(titleElement, actions);
    return item;
}

function addMetadata() {
    var tag = getMetadata();
    $('#metadatas').append(tag);
    refreshMetadataList();
    announceMetadata(tag[0], 'Fichier ajouté :');
    return;
}

function editMetadata(source) {
    var tag = getMetadata();
    $(source).replaceWith(tag);
    refreshMetadataList();
    announceMetadata(tag[0], 'Fichier modifié :');
    return;
}

/**
 * @param {HTMLElement} item
 * @param {string} message translation key, followed by the title
 */
function announceMetadata(item, message) {
    if (window.toast && typeof window.toast.announce === 'function') {
        window.toast.announce(translate(message) + ' ' + getMetadataName(item));
    }
}

/**
 * Removes a metadata (saved with the volume), and moves the focus to the next one, else to the
 * previous one, else to the add button (WCAG 2.4.3)
 * @param {HTMLElement} button
 */
function removeMetadata(button) {
    var item = $(button).closest('div.metadata')[0];
    if (!item) {
        return;
    }
    var next = item.nextElementSibling || item.previousElementSibling;
    var name = getMetadataName(item);

    item.remove();
    refreshMetadataList();

    var target = next
        ? next.querySelector('.metadata-remove')
        : document.getElementById('addmetadata');
    if (target) {
        target.focus();
    }
    if (window.toast && typeof window.toast.announce === 'function') {
        window.toast.announce(translate('Fichier supprimé :') + ' ' + name);
    }
}

function validate() {
    var errors = [];

    if (!validMultilangInput('mTitle')) {
        errors.push(translate('Le champ Nom est obligatoire'));
    }
    /*
	if (!validMultilangInput('mContent', true)) {
		errors.push(translate("Le champ Contenu est obligatoire"));
	}
	*/

    if (errors.length) {
        // Create DOM elements securely instead of HTML string concatenation
        var $errorContainer = $('<div>')
            .addClass('col-md-offset-3')
            .css('padding-left', '15px');

        var $errorHeader = $('<div>')
            .css({
                'margin-bottom': '5px',
                color: 'red',
            })
            .append($('<strong>').text(translate('Erreurs :')));

        $errorContainer.append($errorHeader);

        for (var i in errors) {
            var $errorItem = $('<div>')
                .css({
                    'margin-left': '10px',
                    color: 'red',
                })
                .text(' * ' + errors[i]);
            $errorContainer.append($errorItem);
        }

        if (!$('.modal-body .errors').length) {
            $('.modal-body').append(
                $('<div>').addClass('errors').append($errorContainer)
            );
        } else {
            $('.modal-body .errors').empty().append($errorContainer);
        }
        return false;
    } else {
        return true;
    }
}

// Contrôle si toutes les langues d'un champ multilangue ont été remplies
function validMultilangInput(id, mce) {
    var errors = false;
    var langs = [];

    if (mce) {
        $('#' + id)
            .next('div')
            .find('li a')
            .each(function () {
                langs.push($(this).attr('val'));
            });
        for (var i in langs) {
            var fieldName = id + '[' + langs[i] + ']';
            var $field = $('#modal-box form textarea').filter(function () {
                return this.name === fieldName;
            });
            if (
                !$field.val() &&
                (!tinyMCE.activeEditor.getContent() ||
                    $('#' + id + '-element')
                        .find('button[data-toggle="dropdown"]')
                        .val() != langs[i])
            ) {
                return false;
            }
        }
    } else {
        $('#' + id)
            .next('span')
            .find('li a')
            .each(function () {
                langs.push($(this).attr('val'));
            });
        for (i in langs) {
            var fieldName = id + '[' + langs[i] + ']';
            var $field = $('#modal-box form input').filter(function () {
                return this.name === fieldName;
            });
            if (!$field.val()) {
                return false;
            }
        }
    }

    return true;
}

function reset() {
    $('#modal-box form').trigger('reset');

    // Title
    $('#mTitle').val('');
    $('#mTitle').prop('disabled', false);
    $('#modal-box input[name^="mTitle["]').each(function () {
        $(this).prev('button').trigger('click');
    });

    // Content
    //tinyMCE.get('mContent').setContent('');
    $('#modal-box textarea[name^="mContent["]').each(function () {
        $(this).prev('button').trigger('click');
    });

    // File
    $('#mTmpData').val('');
    $('#mFile_content').html('');

    // Errors
    $('.modal-body .errors').remove();
}

/**
 * Volume title editing protection
 * Prevents modification of volume titles when published papers are already associated
 * This provides frontend protection complementing the backend validation
 */
$(document).ready(function () {
    var form = $('form[data-library="ccsd"]');

    // Check if volume has published papers (data attribute from PHP)
    var hasPublishedArticles =
        form.data('volume-has-published-articles') === 'true';

    if (hasPublishedArticles) {
        // Store original values to prevent any modification attempts
        var originalTitles = {};
        var titleFields = $('[name^="title_"]');

        // Get translated readonly message from form data attribute
        var readonlyMessage =
            form.data('readonly-title-message') ||
            'Cannot modify volume name with published papers';

        titleFields.each(function () {
            var field = $(this);
            // Save original value
            originalTitles[field.attr('name')] = field.val();

            // Apply readonly protection (if not already done by PHP)
            if (!field.attr('readonly')) {
                field.attr('readonly', 'readonly');
                field.addClass('readonly-field');
                field.attr('title', readonlyMessage);
            }
        });

        // Additional protection: restore original values on form submit
        if (form.length) {
            form.on('submit', function (e) {
                // Restore all title fields to their original values
                titleFields.each(function () {
                    var field = $(this);
                    var fieldName = field.attr('name');
                    if (field.val() !== originalTitles[fieldName]) {
                        console.warn(
                            'Volume title modification attempt blocked (frontend)'
                        );
                        field.val(originalTitles[fieldName]);
                    }
                });
            });
        }
    }
});

if (typeof module !== 'undefined' && module.exports) {
    module.exports = { initVolumeMetadataForm, submitVolumeMetadataForm };
}

const DATATABLE_LANGUAGE = {
    lengthMenu: translate('Afficher') + ' _MENU_ ' + translate('lignes'),
    search: translate('Rechercher') + ' :',
    zeroRecords: translate('Aucun résultat'),
    info:
        translate('Lignes') +
        ' _START_ ' +
        translate('à') +
        ' _END_, ' +
        translate('sur') +
        ' _TOTAL_ ',
    infoEmpty: translate('Aucun résultat affiché'),
    infoFiltered: '(' + translate('filtrés sur les') + ' _MAX_)',
    paginate: { previous: '', next: '' },
};

/**
 * No spell checking in the search box of a DataTable (names, identifiers)
 * @param {{table: function(): {container: function(): Element}}} api DataTables API of the table
 */
function disableDataTableSearchSpellcheck(api) {
    api.table()
        .container()
        .querySelectorAll('input[type="search"]')
        .forEach(function (input) {
            input.spellcheck = false;
        });
}

var openedPopover;

/**
 * Page set-up run on every page, with or without jQuery (anonymous visitors do not load it).
 */
function initGlobalUi() {
    // fix for making TinyMCE dialog boxes work with Bootstrap modals: their focus trap must not take
    // the focus back from a TinyMCE dialog
    document.addEventListener('focusin', function (e) {
        if (e.target instanceof Element && e.target.closest('.tox-dialog')) {
            //https://stackoverflow.com/questions/18111582/tinymce-4-links-plugin-modal-in-not-editable
            e.stopImmediatePropagation();
        }
    });

    document.querySelectorAll('.collapsable').forEach(function (panel) {
        applyCollapse(panel);
    });

    expandPanelOfHash();

    // tooltips activation (Bootstrap pages; the other pages use js/components/ui-compat.js)
    activateTooltips();

    // close popovers when clicking somewhere in the page
    document.addEventListener('click', function (e) {
        if (!(e.target instanceof Element) || !hasBootstrapPlugin('popover')) {
            return;
        }
        // closest(): the click target may be a child of the trigger (e.g. its caret icon)
        let isPopover = e.target.closest('.popover-link') !== null;
        let inPopover = e.target.closest('.popover') !== null;
        if (!isPopover && !inPopover) {
            window.openedPopover = null;
            window.jQuery('.popover-link').popover('destroy');
        }
    });
}

/**
 * Expands the panel targeted by the URL hash
 */
function expandPanelOfHash() {
    // CSS IDs cannot start with a digit — skip numeric-only hashes (e.g. #0, #17539)
    const hash = window.location.hash;
    if (!hash || /^#\d/.test(hash) || !isValidCSSSelector(hash)) {
        return;
    }

    const targetPanel = document.querySelector(hash + '.collapsable');
    const targetButton = targetPanel
        ? targetPanel.querySelector('.panel-heading .collapseButton')
        : null;
    if (targetButton && targetButton.getAttribute('aria-expanded') !== 'true') {
        setCollapsableExpanded(targetPanel, true);
        targetPanel.scrollIntoView({
            behavior: prefersReducedMotion() ? 'auto' : 'smooth',
            block: 'start',
        });
    }

    // Same idea for a single reviewer's rating panel (Bootstrap collapse, see
    // partials/paper_reports.phtml) — e.g. linked from the activity timeline
    // when a review has been completed
    var ratingPanel = document.querySelector(hash + '.rating');
    if (ratingPanel && !ratingPanel.classList.contains('in')) {
        var ratingToggle = document.querySelector(
            '[data-target="' + hash + '"]'
        );
        if (ratingToggle) {
            ratingToggle.click();
        }
        var ratingPanelContainer = ratingPanel.closest('.panel');
        if (ratingPanelContainer) {
            ratingPanelContainer.scrollIntoView({
                behavior: 'smooth',
                block: 'start',
            });
        }
    }
}

/**
 * @returns {boolean}
 */
function prefersReducedMotion() {
    return (
        typeof window.matchMedia === 'function' &&
        window.matchMedia('(prefers-reduced-motion: reduce)').matches
    );
}

/**
 * The Bootstrap 3.2 jQuery plugin is loaded (pages of logged-in users)
 * @param {string} name e.g. "tooltip", "popover"
 * @returns {boolean}
 */
function hasBootstrapPlugin(name) {
    return (
        typeof window.jQuery === 'function' &&
        typeof window.jQuery.fn === 'object' &&
        typeof window.jQuery.fn[name] === 'function'
    );
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initGlobalUi);
} else {
    initGlobalUi();
}

/**
 * Get the first value from an object or array
 * @param {Object|Array} data - The object or array to get the first value from
 * @returns {*} The first value found, or undefined if data is empty/invalid
 */
function getFirstOf(data) {
    // Input validation
    if (!data || typeof data !== 'object') {
        return undefined;
    }

    // Handle arrays more efficiently
    if (Array.isArray(data)) {
        return data.length > 0 ? data[0] : undefined;
    }

    // Handle objects
    for (var key in data) {
        if (data.hasOwnProperty(key)) {
            return data[key];
        }
    }

    return undefined;
}

function readableBytes(bytes, locale) {
    // Convert string numbers to actual numbers
    if (typeof bytes === 'string' && !isNaN(bytes) && bytes.trim() !== '') {
        bytes = parseFloat(bytes);
    }

    // Input validation
    if (
        typeof bytes !== 'number' ||
        isNaN(bytes) ||
        bytes < 0 ||
        !isFinite(bytes)
    ) {
        return '0 bytes';
    }

    // Handle zero bytes
    if (bytes === 0) {
        return locale === 'fr' ? '0 octet' : '0 bytes';
    }

    // Define unit arrays with proper pluralization
    var units =
        locale === 'fr'
            ? ['octet', 'Ko', 'Mo', 'Go', 'To', 'Po']
            : ['byte', 'KB', 'MB', 'GB', 'TB', 'PB'];

    var pluralUnits =
        locale === 'fr'
            ? ['octets', 'Ko', 'Mo', 'Go', 'To', 'Po']
            : ['bytes', 'KB', 'MB', 'GB', 'TB', 'PB'];

    // Calculate the appropriate unit scale
    var unitIndex = Math.floor(Math.log(bytes) / Math.log(1024));

    // Clamp to available units (prevent array out of bounds)
    unitIndex = Math.min(unitIndex, units.length - 1);

    // Calculate the scaled value
    var scaledValue = bytes / Math.pow(1024, unitIndex);

    // Format with appropriate precision
    var formattedValue;
    if (scaledValue >= 100) {
        formattedValue = Math.round(scaledValue);
    } else if (scaledValue >= 10) {
        formattedValue = Math.round(scaledValue * 10) / 10;
    } else {
        formattedValue = Math.round(scaledValue * 100) / 100;
    }

    // Choose singular or plural unit
    var unit =
        formattedValue === 1 && unitIndex === 0
            ? units[unitIndex]
            : pluralUnits[unitIndex];

    return formattedValue + ' ' + unit;
}

function stripAccents(string) {
    try {
        // Test if Unicode property escapes are supported
        new RegExp('\\p{Diacritic}', 'u');
        // If no error, use the more robust method
        return string.normalize('NFD').replace(/\p{Diacritic}/gu, '');
    } catch (e) {
        // Fallback to the compatible method
        return string.normalize('NFD').replace(/[\u0300-\u036f]/g, '');
    }
}

/**
 * Alert shown in place of a content that could not be loaded.
 * An unknown or refused content (404, 403) and a failed load (server or network error) get different
 * messages, both telling the user what to do.
 * @param {number} [status] HTTP status of the answer, 0 or none when there was no answer
 * @returns {string}
 */
function getLoadingErrorAlert(status) {
    const isRefused = status === 403 || status === 404;
    const alert = document.createElement('div');
    alert.className = 'alert alert-danger';
    alert.setAttribute('role', 'alert');
    alert.textContent =
        translate(
            isRefused
                ? "Ce contenu n'existe pas ou vous n'avez pas l'autorisation de le consulter."
                : "Ce contenu n'a pas pu être chargé."
        ) +
        ' ' +
        translate('Rechargez la page et réessayez.');
    return alert.outerHTML;
}

function getLoader() {
    const loading = `
        <div class="loader">
            <div class="text-info text-center" style="font-size: 12px;">
                ${translate('Chargement en cours')}
            </div>
            <div class="progress progress-striped active" style="height: 7px;">
                <div class="progress-bar" role="progressbar" aria-valuenow="100"
                     aria-valuemin="0" aria-valuemax="100" style="width: 100%;">
                </div>
            </div>
        </div>
    `;
    return loading.trim();
}

function ucfirst(string) {
    return string.charAt(0).toUpperCase() + string.slice(1);
}

function isEmail(email) {
    // Simple, efficient email validation pattern that avoids backtracking issues
    var pattern =
        /^[a-zA-Z0-9.!#$%&'*+/=?^_`{|}~-]+@[a-zA-Z0-9](?:[a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?(?:\.[a-zA-Z0-9](?:[a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?)*$/;
    return pattern.test(email);
}

/**
 * Check if a string matches ISO date format (YYYY-MM-DD)
 * @param {string} input - The string to validate
 * @param {RegExp} [pattern] - Optional custom pattern (defaults to ISO date pattern)
 * @param {boolean} [strict=false] - If true, validates that the date actually exists
 * @returns {boolean} True if input matches the pattern and is a valid date (if strict)
 */
function isISOdate(input, pattern, strict = false) {
    // Input validation
    if (typeof input !== 'string' || input.trim() === '') {
        return false;
    }

    // Default pattern for ISO date format (YYYY-MM-DD)
    if (!pattern) {
        pattern = /^\d{4}-\d{2}-\d{2}$/;
    }

    // Check pattern match (reset global regex state)
    if (pattern.global) {
        pattern.lastIndex = 0; // Reset global regex state
    }
    if (!pattern.test(input)) {
        return false;
    }

    // If strict validation is requested, check if the date actually exists
    if (strict) {
        const date = new Date(input + 'T00:00:00.000Z'); // Add time to avoid timezone issues

        // Check if date is valid and matches the input
        if (isNaN(date.getTime())) {
            return false;
        }

        // Extract parts from input
        const parts = input.split('-');
        const year = parseInt(parts[0], 10);
        const month = parseInt(parts[1], 10);
        const day = parseInt(parts[2], 10);

        // Verify the date components match (handles invalid dates like 2023-02-30)
        return (
            date.getUTCFullYear() === year &&
            date.getUTCMonth() === month - 1 && // Month is 0-indexed
            date.getUTCDate() === day
        );
    }

    return true;
}

/**
 * Check if a date string in YYYY-MM-DD format represents a valid date
 * @param {string} input - The date string to validate
 * @param {string} [separator='-'] - The separator used in the date string
 * @returns {boolean} True if the date is valid and actually exists
 */
function isValidDate(input, separator) {
    // Input validation
    if (typeof input !== 'string' || input.trim() === '') {
        return false;
    }

    // Default separator
    if (!separator) separator = '-';

    // Trim whitespace from input
    input = input.trim();

    // If using default separator (-), leverage isISOdate function
    if (separator === '-') {
        return isISOdate(input, null, true); // Use strict validation
    }

    // For custom separators, convert to ISO format and validate
    const parts = input.trim().split(separator);

    // Must have exactly 3 parts
    if (parts.length !== 3) {
        return false;
    }

    // Check format: should be YYYY-MM-DD order
    const year = parts[0];
    const month = parts[1];
    const day = parts[2];

    // Basic format validation (4 digits for year, 2 digits for month/day)
    if (
        !/^\d{4}$/.test(year) ||
        !/^\d{2}$/.test(month) ||
        !/^\d{2}$/.test(day)
    ) {
        return false;
    }

    // Convert to ISO format and use isISOdate for validation
    const isoDate = `${year}-${month}-${day}`;
    return isISOdate(isoDate, null, true); // Use strict validation
}

/**
 * Check if a date is between two other dates (inclusive)
 * @param {string|Date} input - The date to check
 * @param {string|Date} min - The minimum date (inclusive)
 * @param {string|Date} max - The maximum date (inclusive)
 * @returns {boolean} True if date is between min and max, false otherwise
 */
function dateIsBetween(input, min, max) {
    // If either boundary is missing, return true (no constraints)
    if (!min || !max) return true;

    // Convert all inputs to Date objects
    const inputDate = new Date(input);
    const minDate = new Date(min);
    const maxDate = new Date(max);

    // Validate all dates are valid
    if (
        isNaN(inputDate.getTime()) ||
        isNaN(minDate.getTime()) ||
        isNaN(maxDate.getTime())
    ) {
        return false;
    }

    // Ensure min is not greater than max
    if (minDate > maxDate) {
        return false;
    }

    // Check if input date is between min and max (inclusive)
    return inputDate >= minDate && inputDate <= maxDate;
}

function nl2br(str) {
    if (str == null) return '';
    const breakTag = '<br>';
    return String(str).replace(
        /([^\r\n]*)(\r\n|\n\r|\r|\n)/g,
        `$1${breakTag}$2`
    );
}

/**
 * Body of a mail template as HTML. A default template is plain text: its line breaks become <br>.
 * A template customised by the journal is already HTML: converting its line breaks would add empty lines
 * and split its lists.
 * @param {?string} str
 * @returns {string}
 */
function templateBodyToHtml(str) {
    if (str == null) return '';
    const text = String(str);
    const isHtml =
        /<(?:p|div|br|ul|ol|li|table|h[1-6]|blockquote|pre|hr)[\s/>]/i.test(
            text
        );
    return isHtml ? text : nl2br(text);
}

function isPositiveInteger(s) {
    return typeof s === 'string' && /^[1-9][0-9]*$/.test(s.trim());
}

/**
 * Optimized filterList function with caching and reduced DOM manipulation
 * Performance improvements:
 * - Cache compiled RegExp objects
 * - Cache stripped text content
 * - Batch DOM updates using native methods
 * - Minimize jQuery overhead
 * - Use requestAnimationFrame for smooth filtering
 */
function filterList(input, elements) {
    // Get input value and early return if empty
    const inputEl = input.nodeType ? input : document.querySelector(input);
    const query = inputEl ? stripAccents(inputEl.value).trim() : '';

    // Get elements array (convert jQuery/selector to native elements)
    const elementsArray = elements.nodeType
        ? [elements]
        : typeof elements === 'string'
          ? Array.from(document.querySelectorAll(elements))
          : elements.length !== undefined
            ? Array.from(elements)
            : [];

    if (elementsArray.length === 0) return;

    // Cache for this filter operation
    const cacheKey = elements.toString ? elements.toString() : elements;
    if (!filterList._cache) filterList._cache = new Map();
    if (!filterList._textCache) filterList._textCache = new Map();

    // Use cached compiled regex or create new one
    let regex = null;
    if (query.length > 0) {
        const regexKey = query.toLowerCase();
        if (filterList._cache.has(regexKey)) {
            regex = filterList._cache.get(regexKey);
        } else {
            // Escape special regex characters for safety
            const escapedQuery = query.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
            regex = new RegExp(escapedQuery, 'gi');
            filterList._cache.set(regexKey, regex);

            // Limit cache size to prevent memory leaks
            if (filterList._cache.size > 100) {
                const firstKey = filterList._cache.keys().next().value;
                filterList._cache.delete(firstKey);
            }
        }
    }

    // Batch DOM updates for better performance
    const showElements = [];
    const hideElements = [];

    for (let i = 0; i < elementsArray.length; i++) {
        const element = elementsArray[i];
        const elementKey = `${cacheKey}_${i}`;

        // Get cached text content or compute and cache it
        let textContent;
        if (filterList._textCache.has(elementKey)) {
            textContent = filterList._textCache.get(elementKey);
        } else {
            textContent = stripAccents(
                element.textContent || element.innerText || ''
            );
            filterList._textCache.set(elementKey, textContent);

            // Limit text cache size
            if (filterList._textCache.size > 500) {
                const firstKey = filterList._textCache.keys().next().value;
                filterList._textCache.delete(firstKey);
            }
        }

        // Determine visibility
        const shouldShow =
            query.length === 0 || (regex && regex.test(textContent));

        if (shouldShow) {
            showElements.push(element);
        } else {
            hideElements.push(element);
        }

        // Reset regex lastIndex for global regex
        if (regex && regex.global) {
            regex.lastIndex = 0;
        }
    }

    // Batch DOM updates using requestAnimationFrame for smooth performance
    requestAnimationFrame(() => {
        // Hide elements
        hideElements.forEach(el => {
            el.style.display = 'none';
            const nextBr = el.nextElementSibling;
            if (nextBr && nextBr.tagName === 'BR') {
                nextBr.style.display = 'none';
            }
        });

        // Show elements
        showElements.forEach(el => {
            el.style.display = '';
            const nextBr = el.nextElementSibling;
            if (nextBr && nextBr.tagName === 'BR') {
                nextBr.style.display = '';
            }
        });
    });
}

// Clear caches when needed (useful for memory management)
filterList.clearCache = function () {
    if (filterList._cache) filterList._cache.clear();
    if (filterList._textCache) filterList._textCache.clear();
};

/**
 *
 * @param target jquery object or selector
 */

function scrollTo(target) {
    const element =
        typeof window.jQuery === 'function' && target instanceof window.jQuery
            ? target[0]
            : document.querySelector(target);
    if (!element) {
        return;
    }

    //Check whether the browser supports "scrollIntoView" with options
    if (element.scrollIntoView) {
        try {
            element.scrollIntoView({
                behavior: 'smooth',
                block: 'start',
            });
        } catch (e) {
            // Fallback for older browsers
            element.scrollIntoView();
        }
    } else {
        // fallback for very old browsers
        const top = element.getBoundingClientRect().top + window.pageYOffset;
        window.scrollTo(0, top);
    }
}

function htmlEntities(str) {
    if (str == null) return '';
    const entityMap = {
        '&': '&amp;',
        '<': '&lt;',
        '>': '&gt;',
        '"': '&quot;',
        "'": '&#39;',
    };
    return String(str).replace(/[&<>"']/g, match => entityMap[match]);
}

/**
 * create a permalink from a string
 * @param str
 * @returns string
 */
function permalink(str) {
    str = str.toLowerCase();
    var from = 'àáäâèéëêìíïîòóöôùúüûñç·_,:;';
    var to = 'aaaaeeeeiiiioooouuuunc-----';
    for (var i = 0, l = from.length; i < l; i++) {
        str = str.replace(new RegExp(from.charAt(i), 'g'), to.charAt(i));
    }
    str = str.replace(/\s/g, '-');
    str = str.replace(/[^a-zA-Z0-9\-]/g, '');
    str = str.toLowerCase();
    str = str.replace(/-+/g, '-');
    str = str.replace(/(^-)|(-$)/g, '');
    return str;
}

/**
 * Display a feedback message as a toast; falls back to a native alert
 * when the toast bundle is not loaded, so the message is never lost.
 * @param text plain text (escaped before rendering)
 * @param type Bootstrap alert class, e.g. 'alert-danger'
 */
function message(text, type) {
    if (window.toast && typeof window.toast.show === 'function') {
        window.toast.show(htmlEntities(text), type);
        return;
    }
    window.alert(text);
}

/**
 * Activates the tooltip of each element with data-toggle="tooltip".
 * The title is always shown as text, never as HTML (html: false also overrides a
 * data-html attribute): Bootstrap 3.2 does not sanitize the title of a tooltip.
 * @param {{container?: string, placement?: string, show?: number, hide?: number}} [params]
 */
function activateTooltips(params = {}) {
    if (!hasBootstrapPlugin('tooltip')) {
        // js/components/ui-compat.js shows the tooltips without any activation
        return;
    }
    window.jQuery("[data-toggle~='tooltip']").tooltip({
        container: params.container || 'body',
        placement: params.placement || 'bottom',
        html: false,
        delay: { show: params.show ?? 200, hide: params.hide ?? 100 },
    });
}

/**
 * Activates the tooltip of the given elements, title shown as text.
 * @param $target jQuery collection
 */
function activateTooltip($target) {
    $target.tooltip({
        delay: { show: 500 },
        html: false,
        placement: 'bottom',
    });
}

function addToggleButton(datatable, target) {
    var toggle_button = '';
    const toggleLabel = htmlEntities(translate('Afficher / Masquer'));
    toggle_button +=
        '<button type="button" class="dt-toggle-button btn btn-default btn-sm" ';
    toggle_button +=
        'title="' + toggleLabel + '" aria-label="' + toggleLabel + '">';
    toggle_button +=
        '<span class="glyphicon glyphicon-list-alt" aria-hidden="true"></span>';
    toggle_button += '</button>';
    $(target).prepend(toggle_button);

    var content = '<div class="dt-columns">';
    $(datatable)
        .DataTable()
        .columns()
        .every(function () {
            var th = this.header();
            var i = this.index();
            var label = $(th).data('name') ? $(th).data('name') : $(th).text();
            var checked = this.visible() ? 'checked' : '';
            content +=
                '<div><input id="col-' +
                i +
                '" name="col-' +
                i +
                '" type="checkbox" value="' +
                i +
                '" ' +
                checked +
                ' /> <label for="col-' +
                i +
                '">' +
                htmlEntities(label) +
                '</label></div>';
        });
    content += '</div>';

    $('.dt-toggle-button').popover({
        container: '#container',
        placement: 'bottom',
        html: true,
        content: content,
    });

    $('body').on('change', '.dt-columns :checkbox', function () {
        var column = $(datatable).DataTable().column($(this).val());
        column.visible($(this).is(':checked'));
    });

    $('.dt-toggle-button')
        .popover()
        .on('shown.bs.popover', function () {
            $(datatable)
                .DataTable()
                .columns()
                .every(function () {
                    $('#col-' + this.index()).prop('checked', this.visible());
                });
        });
}

/**
 * Makes a ".collapsable" panel foldable: a button with aria-expanded is added to its title, a click
 * on its heading folds or unfolds its bodies. Folded bodies are hidden with hidden="until-found"
 * where supported, so that the search in the page and the links to their content unfold them.
 * @param {Element|{0: Element}} object the panel (a jQuery collection is accepted)
 */
function applyCollapse(object) {
    const panel = object instanceof Element ? object : object && object[0];
    if (
        !(panel instanceof Element) ||
        panel.hasAttribute('data-collapse-applied')
    ) {
        return;
    }
    const heading = panel.querySelector('.panel-heading');
    const title = heading ? heading.querySelector('.panel-title') : null;
    const bodies = getCollapsableBodies(panel);
    if (!title || bodies.length === 0) {
        return;
    }
    panel.setAttribute('data-collapse-applied', '');

    const expanded = bodies[0].classList.contains('in');
    const button = createCollapseButton(title, bodies);
    title.appendChild(button);
    setCollapsableExpanded(panel, expanded);

    heading.addEventListener('click', function (e) {
        // A panel header may embed its own controls (e.g. the dashboard paper search box):
        // interacting with them must not collapse the panel.
        if (e.target.closest('[data-component="dashboard-paper-search"]')) {
            return;
        }
        setCollapsableExpanded(
            panel,
            button.getAttribute('aria-expanded') !== 'true'
        );
    });

    bodies.forEach(function (body) {
        // unfolded by the browser (search in the page, link to an element of the body)
        body.addEventListener('beforematch', function () {
            setCollapsableExpanded(panel, true);
        });
    });
}

/**
 * Bodies of a collapsable panel, without those of the collapsable panels it contains
 * @param {Element} panel
 * @returns {HTMLElement[]}
 */
function getCollapsableBodies(panel) {
    return Array.from(panel.querySelectorAll('.panel-body')).filter(
        function (body) {
            return body.parentElement.closest('.collapsable') === panel;
        }
    );
}

/**
 * @param {Element} title
 * @param {HTMLElement[]} bodies
 * @returns {HTMLButtonElement}
 */
function createCollapseButton(title, bodies) {
    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'collapseButton';
    button.setAttribute('data-toggle', 'tooltip');
    // named by the panel title, its state is given by aria-expanded
    button.setAttribute(
        'aria-label',
        title.textContent.replace(/\s+/g, ' ').trim()
    );
    button.setAttribute(
        'aria-controls',
        bodies
            .map(function (body, index) {
                if (!body.id) {
                    body.id = uniqueCollapseBodyId(index);
                }
                return body.id;
            })
            .join(' ')
    );
    const icon = document.createElement('span');
    icon.className = 'glyphicon';
    icon.setAttribute('aria-hidden', 'true');
    button.appendChild(icon);
    // the heading handles the click
    return button;
}

let collapseBodyCount = 0;

/**
 * @param {number} index
 * @returns {string}
 */
function uniqueCollapseBodyId(index) {
    collapseBodyCount += 1;
    return 'collapsable-body-' + collapseBodyCount + '-' + index;
}

/**
 * @returns {boolean} hidden="until-found" is supported
 */
function supportsHiddenUntilFound() {
    return 'onbeforematch' in document.body;
}

/**
 * Folds or unfolds a panel made foldable by applyCollapse()
 * @param {Element} panel
 * @param {boolean} expanded
 */
function setCollapsableExpanded(panel, expanded) {
    const button = panel.querySelector('.panel-heading .collapseButton');
    if (!button) {
        return;
    }
    const untilFound = supportsHiddenUntilFound();
    getCollapsableBodies(panel).forEach(function (body) {
        if (expanded) {
            body.removeAttribute('hidden');
        } else if (untilFound) {
            body.setAttribute('hidden', 'until-found');
        } else {
            body.hidden = true;
        }
    });

    button.setAttribute('aria-expanded', expanded ? 'true' : 'false');
    const icon = button.querySelector('.glyphicon');
    icon.classList.toggle('glyphicon-chevron-up', expanded);
    icon.classList.toggle('glyphicon-chevron-down', !expanded);
    setTooltipText(button, translate(expanded ? 'Replier' : 'Déplier'));
}

/**
 * Text of a tooltip, whether it is already shown by Bootstrap / ui-compat.js (data-original-title)
 * or not yet (title)
 * @param {Element} element
 * @param {string} text
 */
function setTooltipText(element, text) {
    if (element.hasAttribute('data-original-title')) {
        element.setAttribute('data-original-title', text);
        const tip = document.getElementById(
            element.getAttribute('aria-describedby') || ''
        );
        const inner = tip ? tip.querySelector('.tooltip-inner') : null;
        if (inner) {
            inner.textContent = text;
        }
    } else {
        element.setAttribute('title', text);
    }
}

/**
 * Envoie une chaine de caractères correspondant à la date exprimée selon une locale.
 * Les arguments locales et options permettent de définir le langage utilisé pour
 * les conventions de format et permettent de personnaliser le comportement de la fonction
 * @param date
 * @param oLocale
 * @param options
 * @returns {string}
 */

function getLocaleDate(
    date,
    oLocale = { language: 'en', country: 'br' },
    options = { year: 'numeric', month: 'long', day: 'numeric' }
) {
    let parseDate = Date.parse(date);

    if (isNaN(parseDate)) {
        return 'Invalid Date';
    }

    let lang = oLocale.language;
    let count = oLocale.country;

    let locale = lang + '-' + count.toUpperCase();

    return new Date(parseDate).toLocaleDateString(locale, options);
}

/**
 *
 * @param body
 * @param tagName
 * @param date
 * @param locale
 * @returns {*}
 */
function updateDeadlineTag(body, tagName, date, locale = 'en') {
    let search = new RegExp('<span class="' + tagName + '">(.*?)<\/span>');
    let content = body.getContent();
    let replace =
        '<span class="revision_deadline">' +
        translate('dès que possible', locale) +
        '</span>';

    if (isISOdate(date) && isValidDate(date) && !isBackDated(date)) {
        let localeDate = getLocaleDate(date, {
            language: locale,
            country: locale,
        });

        replace = '<span class="' + tagName + '">' + localeDate + '</span>';
    }

    content = content.replace(search, replace);
    body.setContent(content);

    return body;
}

/**
 * get content form tinymce object.
 * @returns {string}
 * @param {object} name
 */
function getObjectNameFromTinyMce(name) {
    let body = {};
    if (typeof tinymce !== 'undefined' && tinymce) {
        body = tinymce.get(name);
    }
    return body;
}

/**
 *
 * @param url
 * @param jData{*}
 * @param type
 * @param dataType
 * @returns {*}
 */
function ajaxRequest(url, jData, type = 'POST', dataType = null) {
    let params = {
        url: url,
        type: type,
        data: jData,
    };

    const csrfToken = getCsrfToken();
    if (csrfToken) {
        params.headers = { 'X-CSRF-Token': csrfToken };
    }

    if (dataType) {
        params.dataType = dataType;
    }
    return $.ajax(params);
}

function in_array(needle, haystack, strict = false) {
    // Input validation
    if (!Array.isArray(haystack)) {
        return -1;
    }

    // Handle empty array
    if (haystack.length === 0) {
        return -1;
    }

    // Use built-in methods for better performance when appropriate
    if (strict) {
        // For strict comparison, use indexOf which uses ===
        return haystack.indexOf(needle);
    } else {
        // For loose comparison, we need to check each element manually
        for (let i = 0; i < haystack.length; i++) {
            // Use == for loose comparison (mimics PHP in_array behavior)
            if (haystack[i] == needle) {
                return i;
            }
        }
        return -1;
    }
}

/**
 * Clear error messages
 * @param selector
 */
function clearErrors(selector = '.errors') {
    document.querySelectorAll(selector).forEach(block => {
        // fields linked to the messages by renderFormErrors() (public/js/common/form-errors.js)
        if (typeof unlinkFormErrors === 'function') {
            unlinkFormErrors(block);
        }
        block.replaceChildren();
    });
}

/**
 * Parses a URL string and exposes the subset of the jquery-url-parser (purl)
 * API still used across the codebase: path lookup and query param access.
 * @param {string} url
 * @returns {{attr: function(string): (string|undefined), param: function(string=): (Object|string|null)}}
 */
function parseUrl(url) {
    const parsed = new URL(url, window.location.origin);

    return {
        attr(name) {
            return name === 'path' ? parsed.pathname : undefined;
        },
        param(name) {
            if (name === undefined) {
                return Object.fromEntries(parsed.searchParams.entries());
            }
            return parsed.searchParams.get(name);
        },
    };
}

function isValidHttpUrl(string) {
    // Input validation
    if (typeof string !== 'string' || string.trim() === '') {
        return false;
    }

    // Trim whitespace
    string = string.trim();

    // Basic length check (URLs shouldn't be too long)
    if (string.length > 2048) {
        return false;
    }

    let url;

    try {
        url = new URL(string);
    } catch (_) {
        return false;
    }

    // Check protocol
    if (url.protocol !== 'http:' && url.protocol !== 'https:') {
        return false;
    }

    // Check hostname exists and is valid
    if (!url.hostname || url.hostname.trim() === '') {
        return false;
    }

    // Basic hostname validation - no spaces, basic format check
    if (/\s/.test(url.hostname) || url.hostname.includes('..')) {
        return false;
    }

    // Check for valid hostname format (allow localhost, IP addresses, and domains)
    const hostnamePattern =
        /^([a-zA-Z0-9]([a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?\.)*[a-zA-Z0-9]([a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?$|^localhost$|^(\d{1,3}\.){3}\d{1,3}$|^\[([0-9a-fA-F]{0,4}:){1,7}[0-9a-fA-F]*\]$/;

    return hostnamePattern.test(url.hostname);
}

/**
 * Disables the given button (jQuery), or the "Valider" button of the shared modal.
 * @param {jQuery|null} [$selector]
 */
function disableModalSubmitButton($selector = null) {
    setModalSubmitButtonDisabled($selector, true);
}

/**
 * Enables the given button (jQuery), or the "Valider" button of the shared modal.
 * @param {jQuery|null} [$selector]
 */
function enableModalSubmitButton($selector = null) {
    setModalSubmitButtonDisabled($selector, false);
}

/**
 * @param {jQuery|null} $selector
 * @param {boolean} disabled
 */
function setModalSubmitButtonDisabled($selector, disabled) {
    if ($selector) {
        $selector.prop('disabled', disabled);
        return;
    }
    const button = document.getElementById('submit-modal');
    if (button) {
        button.disabled = disabled;
    }
}

function isBackDated(input) {
    // Input validation
    if (input == null || input === '') {
        return false;
    }

    // Handle different input types
    let inputDate;
    if (input instanceof Date) {
        inputDate = input;
    } else if (typeof input === 'string' || typeof input === 'number') {
        inputDate = new Date(input);
    } else {
        return false; // Invalid input type
    }

    // Check if input date is valid
    if (isNaN(inputDate.getTime())) {
        return false;
    }

    // Get current date and time
    const now = new Date();

    // Compare dates - input is backdated if it's before now
    return inputDate < now;
}

/**
 *
 * @param $element
 * @param newTitle
 */
function updateTooltipTitle($element, newTitle = '') {
    $element
        .attr('title', translate(newTitle))
        .tooltip('fixTitle')
        .tooltip('show');
}
function isEmptyData(value, visited = new WeakSet()) {
    // Handle null and undefined
    if (value === null || value === undefined) {
        return true;
    }

    // Handle arrays
    if (Array.isArray(value)) {
        // Check for circular reference
        if (visited.has(value)) {
            return false; // Circular arrays are not considered empty
        }
        visited.add(value);

        const result =
            value.length === 0 ||
            value.every(item => isEmptyData(item, visited));
        visited.delete(value);
        return result;
    }

    // Handle objects (but not Date, RegExp, etc.)
    if (typeof value === 'object' && value.constructor === Object) {
        // Check for circular reference
        if (visited.has(value)) {
            return false; // Circular objects are not considered empty
        }
        visited.add(value);

        const result =
            Object.keys(value).length === 0 ||
            Object.values(value).every(val => isEmptyData(val, visited));
        visited.delete(value);
        return result;
    }

    // Handle strings (including whitespace-only strings)
    if (typeof value === 'string') {
        return value.trim() === '';
    }

    // Handle numbers (0 is considered empty for chart data)
    if (typeof value === 'number') {
        return value === 0;
    }

    // Handle booleans (false is not considered empty)
    if (typeof value === 'boolean') {
        return false;
    }

    // For other types (functions, symbols, etc.), consider them not empty
    return false;
}

function truncate(str, length, suffix = '...') {
    if (typeof str !== 'string') return '';
    return str.length <= length ? str : str.slice(0, length) + suffix;
}

function isValidCSSSelector(selector) {
    try {
        document.querySelectorAll(selector);
        return true;
    } catch (e) {
        console.log(e.toString()); // i.e. SyntaxError: Document.querySelectorAll: '#[object%20Object]' is not a valid selector
        return false;
    }
}

/**
 * Submit a state-changing navigation URL as a POST form carrying csrf_token.
 * Preserves server-side redirects and FlashMessenger feedback.
 * @param {string} url
 */
function submitPostWithCsrf(url) {
    const form = document.createElement('form');
    form.method = 'POST';
    form.action = url;
    form.style.display = 'none';

    const tokenInput = document.createElement('input');
    tokenInput.type = 'hidden';
    tokenInput.name = 'csrf_token';
    tokenInput.value = getCsrfToken();
    form.appendChild(tokenInput);

    document.body.appendChild(form);
    form.submit();
}

if (typeof module !== 'undefined' && module.exports) {
    module.exports = {
        submitPostWithCsrf,
        getLoadingErrorAlert,
        activateTooltips,
        activateTooltip,
        applyCollapse,
        setCollapsableExpanded,
        initGlobalUi,
    };
}

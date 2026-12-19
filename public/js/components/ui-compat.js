/**
 * Vanilla handling of the Bootstrap 3 data attributes, for the pages loaded without jQuery and
 * Bootstrap JS (anonymous visitors, see Episciences_View_Helper_JQuery_Container): the layout
 * renders this script instead of them.
 *
 * - data-toggle="dropdown": toggles the "open" class of the parent (or of data-target), closed by a
 *   click outside or Escape (focus back to the toggle); arrow keys move in the menu.
 * - data-toggle="collapse": toggles the "in" class of the target (data-target or href), updates
 *   aria-expanded and the "collapsed" class of the toggles; fires the Bootstrap events
 *   (show/shown/hide/hidden.bs.collapse) as DOM events. data-parent closes the other open panels.
 * - data-toggle="tab" / "pill": activates the tab and its pane; fires show/shown.bs.tab.
 * - data-toggle="tooltip": tooltip on hover and focus (WCAG 1.4.13: hidden with Escape, can be
 *   hovered, stays while hovered or focused). The title is shown as text, never as HTML.
 * - data-dismiss="alert": removes the alert.
 *
 * All handlers are delegated on the document, so content added later needs no initialisation.
 */
(function () {
    'use strict';

    const TOOLTIP_HIDE_DELAY = 100;
    const TOOLTIP_PLACEMENTS = ['top', 'bottom', 'left', 'right'];
    const TOOLTIP_OFFSET = 4;

    let tooltipId = 0;
    /** @type {{trigger: Element, tip: HTMLElement, hideTimer: number|null}|null} */
    let shownTooltip = null;

    /**
     * Element matched by a selector taken from the markup, null for an invalid selector
     * @param {string|null} selector
     * @returns {Element|null}
     */
    function safeQuery(selector) {
        if (!selector || selector === '#') {
            return null;
        }
        try {
            return document.querySelector(selector);
        } catch (e) {
            return null;
        }
    }

    /**
     * Target of a toggle: data-target, else the fragment of its href
     * @param {Element} toggle
     * @returns {Element|null}
     */
    function getTarget(toggle) {
        const selector = toggle.getAttribute('data-target');
        if (selector) {
            return safeQuery(selector);
        }
        const href = toggle.getAttribute('href') || '';
        const hashIndex = href.indexOf('#');
        return hashIndex === -1 ? null : safeQuery(href.slice(hashIndex));
    }

    /**
     * Fires a Bootstrap-like event (e.g. "shown.bs.collapse")
     * @param {Element} element
     * @param {string} name
     * @param {Element|null} [relatedTarget]
     * @returns {boolean} false when a listener cancelled it
     */
    function fire(element, name, relatedTarget = null) {
        const event = new CustomEvent(name, {
            bubbles: true,
            cancelable: true,
            detail: { relatedTarget },
        });
        return element.dispatchEvent(event);
    }

    /* ---------------------------------------------------------------- dropdown */

    /**
     * @param {Element} toggle
     * @returns {Element|null}
     */
    function getDropdownParent(toggle) {
        return getTarget(toggle) || toggle.parentElement;
    }

    /**
     * @param {Element|null} [except] parent kept open
     */
    function closeDropdowns(except = null) {
        document
            .querySelectorAll('[data-toggle="dropdown"]')
            .forEach(function (toggle) {
                const parent = getDropdownParent(toggle);
                if (
                    parent &&
                    parent !== except &&
                    parent.classList.contains('open')
                ) {
                    parent.classList.remove('open');
                    toggle.setAttribute('aria-expanded', 'false');
                }
            });
    }

    /**
     * @param {Element} toggle
     * @param {Event} event
     */
    function toggleDropdown(toggle, event) {
        if (toggle.classList.contains('disabled') || toggle.disabled) {
            return;
        }
        event.preventDefault();
        const parent = getDropdownParent(toggle);
        if (!parent) {
            return;
        }
        closeDropdowns(parent);
        const isOpen = parent.classList.toggle('open');
        toggle.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
        if (typeof toggle.focus === 'function') {
            toggle.focus();
        }
    }

    /**
     * Escape closes the menu, the arrow keys move the focus between its links
     * @param {KeyboardEvent} event
     */
    function onDropdownKeydown(event) {
        if (!['Escape', 'ArrowDown', 'ArrowUp'].includes(event.key)) {
            return;
        }
        const parent = event.target.closest('.open');
        const toggle = parent
            ? parent.querySelector('[data-toggle="dropdown"]')
            : null;
        if (!toggle) {
            return;
        }
        event.preventDefault();
        if (event.key === 'Escape') {
            closeDropdowns();
            toggle.focus();
            return;
        }
        moveInMenu(parent, event.target, event.key === 'ArrowDown' ? 1 : -1);
    }

    /**
     * @param {Element} parent
     * @param {Element} current
     * @param {number} step
     */
    function moveInMenu(parent, current, step) {
        const links = Array.from(
            parent.querySelectorAll(
                '.dropdown-menu li:not(.divider):not(.disabled) a'
            )
        ).filter(link => link.getClientRects().length > 0);
        if (links.length === 0) {
            return;
        }
        const index = links.indexOf(current);
        const next =
            index === -1 ? 0 : (index + step + links.length) % links.length;
        links[next].focus();
    }

    /* ---------------------------------------------------------------- collapse */

    /**
     * @param {Element} target
     * @param {boolean} expanded
     */
    function updateCollapseToggles(target, expanded) {
        if (!target.id) {
            return;
        }
        // Used in quoted attribute values: only quotes and backslashes need escaping
        const id = target.id.replace(/["\\]/g, '\\$&');
        document
            .querySelectorAll(
                '[data-toggle="collapse"][data-target="#' +
                    id +
                    '"],' +
                    '[data-toggle="collapse"][href$="#' +
                    id +
                    '"]'
            )
            .forEach(function (toggle) {
                toggle.classList.toggle('collapsed', !expanded);
                toggle.setAttribute(
                    'aria-expanded',
                    expanded ? 'true' : 'false'
                );
            });
    }

    /**
     * @param {Element} target
     * @param {boolean} show
     */
    function setCollapsed(target, show) {
        const prefix = show ? 'show' : 'hide';
        if (!fire(target, prefix + '.bs.collapse')) {
            return;
        }
        target.classList.toggle('in', show);
        updateCollapseToggles(target, show);
        fire(target, (show ? 'shown' : 'hidden') + '.bs.collapse');
    }

    /**
     * Closes the other open panels of the data-parent accordion
     * @param {Element} toggle
     * @param {Element} target
     */
    function closeSiblingPanels(toggle, target) {
        const accordion = safeQuery(toggle.getAttribute('data-parent'));
        if (!accordion) {
            return;
        }
        accordion
            .querySelectorAll('.panel > .in, .panel > .collapse.in')
            .forEach(function (panel) {
                if (panel !== target) {
                    setCollapsed(panel, false);
                }
            });
    }

    /**
     * @param {Element} toggle
     * @param {Event} event
     */
    function toggleCollapse(toggle, event) {
        if (!toggle.hasAttribute('data-target') || toggle.tagName === 'A') {
            event.preventDefault();
        }
        const target = getTarget(toggle);
        if (!target) {
            return;
        }
        const show = !target.classList.contains('in');
        if (show) {
            closeSiblingPanels(toggle, target);
        }
        setCollapsed(target, show);
    }

    /* ---------------------------------------------------------------- tab */

    /**
     * @param {Element} toggle
     * @param {Event} event
     */
    function showTab(toggle, event) {
        event.preventDefault();
        const item = toggle.closest('li');
        const list = toggle.closest('ul:not(.dropdown-menu)');
        const pane = getTarget(toggle);
        if (!item || !list || !pane || item.classList.contains('active')) {
            return;
        }
        const previous = list.querySelector(
            ':scope > li.active > a, :scope > li.active > [data-toggle]'
        );
        if (!fire(toggle, 'show.bs.tab', previous)) {
            return;
        }
        list.querySelectorAll(':scope > li.active').forEach(li =>
            li.classList.remove('active')
        );
        item.classList.add('active');
        if (pane.parentElement) {
            pane.parentElement
                .querySelectorAll(':scope > .tab-pane.active')
                .forEach(other => other.classList.remove('active', 'in'));
        }
        pane.classList.add('active', 'in');
        fire(toggle, 'shown.bs.tab', previous);
    }

    /* ---------------------------------------------------------------- tooltip */

    /**
     * Moves the title to data-original-title (no native tooltip on top of ours); an element
     * without any other name keeps its title as aria-label.
     * @param {Element} trigger
     * @returns {string} the tooltip text
     */
    function takeTitle(trigger) {
        const title = trigger.getAttribute('title');
        if (title) {
            trigger.setAttribute('data-original-title', title);
            trigger.removeAttribute('title');
            const hasName =
                trigger.hasAttribute('aria-label') ||
                trigger.hasAttribute('aria-labelledby') ||
                trigger.textContent.trim() !== '';
            if (!hasName) {
                trigger.setAttribute('aria-label', title);
            }
        }
        return trigger.getAttribute('data-original-title') || '';
    }

    /**
     * @param {Element} trigger
     * @returns {string}
     */
    function getPlacement(trigger) {
        const placement = trigger.getAttribute('data-placement') || 'bottom';
        return TOOLTIP_PLACEMENTS.includes(placement) ? placement : 'bottom';
    }

    /**
     * @param {HTMLElement} tip
     * @param {Element} trigger
     * @param {string} placement
     */
    function positionTooltip(tip, trigger, placement) {
        const rect = trigger.getBoundingClientRect();
        const width = tip.offsetWidth;
        const height = tip.offsetHeight;
        const centerX = rect.left + rect.width / 2 - width / 2;
        const centerY = rect.top + rect.height / 2 - height / 2;
        const positions = {
            top: [rect.top - height - TOOLTIP_OFFSET, centerX],
            bottom: [rect.bottom + TOOLTIP_OFFSET, centerX],
            left: [centerY, rect.left - width - TOOLTIP_OFFSET],
            right: [centerY, rect.right + TOOLTIP_OFFSET],
        };
        const [top, left] = positions[placement];
        tip.style.top = top + window.scrollY + 'px';
        tip.style.left = Math.max(0, left + window.scrollX) + 'px';
    }

    /**
     * @param {Element} trigger
     */
    function showTooltip(trigger) {
        if (shownTooltip && shownTooltip.trigger === trigger) {
            cancelTooltipHide();
            return;
        }
        hideTooltip();
        const text = takeTitle(trigger);
        if (text === '') {
            return;
        }
        const placement = getPlacement(trigger);
        const tip = document.createElement('div');
        tooltipId += 1;
        tip.id = 'ui-compat-tooltip-' + tooltipId;
        tip.className = 'tooltip fade in ' + placement;
        tip.setAttribute('role', 'tooltip');
        tip.style.position = 'absolute';
        const arrow = document.createElement('div');
        arrow.className = 'tooltip-arrow';
        const inner = document.createElement('div');
        inner.className = 'tooltip-inner';
        inner.textContent = text;
        tip.append(arrow, inner);
        document.body.appendChild(tip);
        positionTooltip(tip, trigger, placement);
        trigger.setAttribute('aria-describedby', tip.id);
        shownTooltip = { trigger, tip, hideTimer: null };
    }

    function cancelTooltipHide() {
        if (shownTooltip && shownTooltip.hideTimer !== null) {
            window.clearTimeout(shownTooltip.hideTimer);
            shownTooltip.hideTimer = null;
        }
    }

    function hideTooltip() {
        if (!shownTooltip) {
            return;
        }
        cancelTooltipHide();
        const { trigger, tip } = shownTooltip;
        if (trigger.getAttribute('aria-describedby') === tip.id) {
            trigger.removeAttribute('aria-describedby');
        }
        tip.remove();
        shownTooltip = null;
    }

    /**
     * Hidden a bit later, so that the pointer can move from the trigger to the tooltip
     */
    function scheduleTooltipHide() {
        if (!shownTooltip || shownTooltip.hideTimer !== null) {
            return;
        }
        shownTooltip.hideTimer = window.setTimeout(
            hideTooltip,
            TOOLTIP_HIDE_DELAY
        );
    }

    /**
     * @param {EventTarget|null} node
     * @returns {boolean} the node is in the trigger or in the tooltip shown
     */
    function isInShownTooltip(node) {
        return (
            shownTooltip !== null &&
            node instanceof Node &&
            (shownTooltip.trigger.contains(node) ||
                shownTooltip.tip.contains(node))
        );
    }

    /**
     * @param {MouseEvent|FocusEvent} event
     */
    function onTooltipEnter(event) {
        if (!(event.target instanceof Element)) {
            return;
        }
        const trigger = event.target.closest('[data-toggle~="tooltip"]');
        if (trigger) {
            showTooltip(trigger);
        } else if (isInShownTooltip(event.target)) {
            cancelTooltipHide();
        }
    }

    /**
     * @param {MouseEvent|FocusEvent} event
     */
    function onTooltipLeave(event) {
        if (shownTooltip && !isInShownTooltip(event.relatedTarget)) {
            scheduleTooltipHide();
        }
    }

    /* ---------------------------------------------------------------- wiring */

    /**
     * @param {MouseEvent} event
     */
    function onClick(event) {
        if (!(event.target instanceof Element)) {
            return;
        }
        const toggle = event.target.closest(
            '[data-toggle], [data-dismiss="alert"]'
        );
        const type = toggle
            ? toggle.getAttribute('data-toggle') || 'dismiss-alert'
            : '';
        if (type !== 'dropdown') {
            closeDropdowns();
        }
        const handlers = {
            dropdown: toggleDropdown,
            collapse: toggleCollapse,
            tab: showTab,
            pill: showTab,
            'dismiss-alert': dismissAlert,
        };
        if (handlers[type]) {
            handlers[type](toggle, event);
        }
    }

    /**
     * @param {Element} button
     * @param {Event} event
     */
    function dismissAlert(button, event) {
        event.preventDefault();
        const alert = button.closest('.alert');
        if (alert && fire(alert, 'close.bs.alert')) {
            alert.remove();
        }
    }

    /**
     * @param {KeyboardEvent} event
     */
    function onKeydown(event) {
        if (event.key === 'Escape' && shownTooltip) {
            hideTooltip();
        }
        onDropdownKeydown(event);
    }

    function init() {
        if (window.uiCompatInitialised) {
            return;
        }
        window.uiCompatInitialised = true;
        document.addEventListener('click', onClick);
        document.addEventListener('keydown', onKeydown);
        document.addEventListener('mouseover', onTooltipEnter);
        document.addEventListener('focusin', onTooltipEnter);
        document.addEventListener('mouseout', onTooltipLeave);
        document.addEventListener('focusout', onTooltipLeave);
    }

    init();

    if (typeof module !== 'undefined' && module.exports) {
        module.exports = { closeDropdowns, hideTooltip, init };
    }
})();

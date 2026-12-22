'use strict';

/**
 * Minimal jQuery stand-in backed by the jsdom tree, with the Bootstrap 3
 * popover and modal plugins, for the scripts that are loaded with jQuery in
 * the browser. Only the methods used by the tested scripts are implemented.
 */

/**
 * A jqXHR-like object settled by the test
 * @returns {{done: Function, fail: Function, abort: Function, resolve: Function, reject: Function}}
 */
function createDeferred() {
    const doneCallbacks = [];
    const failCallbacks = [];
    let state = 'pending';
    const deferred = {
        done(callback) {
            doneCallbacks.push(callback);
            return deferred;
        },
        fail(callback) {
            failCallbacks.push(callback);
            return deferred;
        },
        resolve(...args) {
            if (state !== 'pending') {
                return;
            }
            state = 'resolved';
            doneCallbacks.forEach(callback => callback(...args));
        },
        reject(...args) {
            if (state !== 'pending') {
                return;
            }
            state = 'rejected';
            failCallbacks.forEach(callback => callback(...args));
        },
        abort: jest.fn(() => deferred.reject({}, 'abort')),
    };
    return deferred;
}

function createJQueryStub() {
    const dataStore = new WeakMap();
    const listeners = new WeakMap();

    function getData(element) {
        if (!dataStore.has(element)) {
            dataStore.set(element, {});
        }
        return dataStore.get(element);
    }

    function toElements(selector) {
        if (selector instanceof Wrapper) {
            return selector.elements;
        }
        if (typeof selector === 'string') {
            const markup = selector.trim();
            if (markup.startsWith('<')) {
                const template = document.createElement('template');
                // Fixed markup of the scripts under test
                template.innerHTML = markup;
                return Array.from(template.content.children);
            }
            return Array.from(document.querySelectorAll(selector));
        }
        return selector ? [selector] : [];
    }

    function createPopover(element, options) {
        return {
            options,
            $tip: null,
            tip() {
                if (!this.$tip) {
                    const tip = document.createElement('div');
                    tip.className = 'popover';
                    const content = document.createElement('div');
                    content.className = 'popover-content';
                    // Content given by the scripts under test or by the test
                    content.innerHTML = options.content || '';
                    tip.appendChild(content);
                    this.$tip = new Wrapper([tip]);
                }
                return this.$tip;
            },
        };
    }

    class Wrapper {
        constructor(elements) {
            this.elements = elements;
            this.length = elements.length;
            elements.forEach((element, index) => {
                this[index] = element;
            });
        }

        each(callback) {
            this.elements.forEach((element, index) =>
                callback.call(element, index, element)
            );
            return this;
        }

        html(content) {
            if (content === undefined) {
                return this.elements[0] ? this.elements[0].innerHTML : '';
            }
            // Content given by the scripts under test or by the test
            this.elements.forEach(element => {
                element.innerHTML = content;
            });
            return this;
        }

        text(content) {
            if (content === undefined) {
                return this.elements[0] ? this.elements[0].textContent : '';
            }
            this.elements.forEach(element => {
                element.textContent = content;
            });
            return this;
        }

        after(content) {
            this.elements.forEach(element =>
                element.insertAdjacentHTML('afterend', content)
            );
            return this;
        }

        hide() {
            this.elements.forEach(element => {
                element.style.display = 'none';
            });
            return this;
        }

        show() {
            this.elements.forEach(element => {
                element.style.display = '';
            });
            return this;
        }

        fadeIn() {
            return this.show();
        }

        remove() {
            this.elements.forEach(element => element.remove());
            return this;
        }

        find(selector) {
            return new Wrapper(
                this.elements.flatMap(element =>
                    Array.from(element.querySelectorAll(selector))
                )
            );
        }

        closest(selector) {
            return new Wrapper(
                this.elements
                    .map(element => element.closest(selector))
                    .filter(Boolean)
            );
        }

        parent() {
            return new Wrapper(
                this.elements
                    .map(element => element.parentElement)
                    .filter(Boolean)
            );
        }

        attr(name) {
            return this.elements[0]
                ? this.elements[0].getAttribute(name)
                : undefined;
        }

        prop(name, value) {
            if (value === undefined) {
                return this.elements[0] ? this.elements[0][name] : undefined;
            }
            this.elements.forEach(element => {
                element[name] = value;
            });
            return this;
        }

        serialize() {
            const form = this.elements[0];
            return form
                ? new URLSearchParams(new FormData(form)).toString()
                : '';
        }

        data(key, value) {
            const element = this.elements[0];
            if (!element) {
                return undefined;
            }
            if (value === undefined) {
                return getData(element)[key];
            }
            this.elements.forEach(item => {
                getData(item)[key] = value;
            });
            return this;
        }

        removeData(key) {
            this.elements.forEach(element => {
                delete getData(element)[key];
            });
            return this;
        }

        on(event, ...args) {
            if (typeof event === 'object') {
                Object.keys(event).forEach(name => this.on(name, event[name]));
                return this;
            }
            const handler = args.find(arg => typeof arg === 'function');
            const delegate = typeof args[0] === 'string' ? args[0] : null;
            return this.listen(event, handler, delegate, false);
        }

        one(event, handler) {
            return this.listen(event, handler, null, true);
        }

        listen(event, handler, delegate, once) {
            this.elements.forEach(element => {
                const listener = function (e) {
                    const target = delegate
                        ? e.target.closest && e.target.closest(delegate)
                        : element;
                    if (target && handler.call(target, e) === false) {
                        e.preventDefault();
                    }
                };
                const known = listeners.get(element) || [];
                known.push({ event, handler, listener });
                listeners.set(element, known);
                element.addEventListener(event, listener, { once });
            });
            return this;
        }

        off(event, handler) {
            this.elements.forEach(element => {
                const known = listeners.get(element) || [];
                known
                    .filter(
                        item =>
                            item.event === event &&
                            (!handler || item.handler === handler)
                    )
                    .forEach(item =>
                        element.removeEventListener(event, item.listener)
                    );
                listeners.set(
                    element,
                    known.filter(
                        item =>
                            item.event !== event ||
                            (handler && item.handler !== handler)
                    )
                );
            });
            return this;
        }

        trigger(event) {
            this.elements.forEach(element =>
                element.dispatchEvent(new Event(event))
            );
            return this;
        }

        /**
         * Bootstrap 3 popover: an options object creates it, 'show' inserts its tip
         * in the page, 'destroy' hides it (event 'hide.bs.popover') and removes it
         */
        popover(action) {
            this.elements.forEach(element => {
                const popover = getData(element)['bs.popover'];
                if (typeof action === 'object') {
                    if (!popover) {
                        getData(element)['bs.popover'] = createPopover(
                            element,
                            action
                        );
                    }
                } else if (action === 'show' && popover) {
                    document.body.appendChild(popover.tip()[0]);
                } else if (action === 'destroy' && popover) {
                    element.dispatchEvent(new Event('hide.bs.popover'));
                    popover.tip().remove();
                    delete getData(element)['bs.popover'];
                }
            });
            return this;
        }

        modal() {
            return this;
        }

        css() {
            return this;
        }

        tooltip() {
            return this;
        }

        draggable() {
            return this;
        }

        ready(callback) {
            callback($);
            return this;
        }
    }

    const $ = jest.fn(selector => new Wrapper(toElements(selector)));
    $.ajax = jest.fn(() => createDeferred());
    return $;
}

module.exports = { createJQueryStub, createDeferred };

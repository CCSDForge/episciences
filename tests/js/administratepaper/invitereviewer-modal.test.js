'use strict';

const fs = require('fs');
const path = require('path');

// ---------------------------------------------------------------------------
// Globals and mocks required before requiring the module
// ---------------------------------------------------------------------------

global.translate = jest.fn((s) => s);
global.isEmail = jest.fn((val) => val && val.includes('@'));
global.isISOdate = jest.fn((val) => /^\d{4}-\d{2}-\d{2}$/.test(val));
global.isValidDate = jest.fn((val) => true);
global.dateIsBetween = jest.fn((val, min, max) => true);
global.getLocaleDate = jest.fn((val) => val);
global.getLoader = jest.fn().mockReturnValue('<span class="loader"></span>');
global.nl2br = jest.fn((val) => val);
global.templateBodyToHtml = jest.fn((val) => val);
// The real helper of public/js/functions.js, which the page loads before this script
const functionsJs = fs.readFileSync(path.join(__dirname, '../../../public/js/functions.js'), 'utf8');
const htmlEntitiesSource = functionsJs.match(/function htmlEntities\(str\) \{[\s\S]*?\n\}/)[0];
global.htmlEntities = new Function(`${htmlEntitiesSource} return htmlEntities;`)();
// The URL of the "inserttag" plugin, defined by public/js/tinymce/tinymce_patch.js, which the page loads before
global.ES_TAGS_PLUGIN_URL = require('../../../public/js/tinymce/tinymce_patch').ES_TAGS_PLUGIN_URL;
const {
    loadGetLoadingErrorAlert,
    findLoadingErrorAlert,
} = require('../helpers/loading-error-alert');
// The real helper of public/js/functions.js, which the page loads before this script
global.getLoadingErrorAlert = loadGetLoadingErrorAlert();
global.createUserAutocomplete = jest.fn().mockReturnValue({ inputId: 'autocomplete' });
global.clearErrors = jest.fn();

// Mock TinyMCE
const mockTinyMCEEditor = {
    getContent: jest.fn().mockReturnValue('Some content %%INVITATION_URL%%'),
    setContent: jest.fn(),
    remove: jest.fn(),
};
global.tinymce = {
    get: jest.fn().mockReturnValue(mockTinyMCEEditor),
};
global.tinyMCE = {
    triggerSave: jest.fn(),
};
global.__initMCE = jest.fn();

// Mock global variables expected by the script
global.uid = null;
global.reviewers = [];
global.allJsReviewers = {};
global.siteLocale = 'fr';
global.defaultLocale = 'fr';
global.locale = 'fr';
global.available_languages = { fr: 'Français', en: 'English' };
global.templates = {
    1: { subject: { fr: 'Sujet réinviter', en: 'Subject reinvite' }, body: { fr: 'Corps réinviter', en: 'Body reinvite' } },
    2: { subject: { fr: 'Sujet nouveau', en: 'Subject new' }, body: { fr: 'Corps nouveau', en: 'Body new' } },
    3: { subject: { fr: 'Sujet step1', en: 'Subject step1' }, body: { fr: 'Corps step1', en: 'Body step1' } }
};
global.paper = { id: 42, title: { fr: 'Titre de l\'article', en: 'Paper Title' }, paperId: '12345' };
global.review = { invitation_deadline: '7 days', rating_deadline: '2026-07-22', code: 'REV_CODE', name: 'Journal Name' };
global.allAuthors = 'Author A, Author B';
global.editor = { full_name: 'Editor Name', email: 'editor@example.com' };
global.contributor = { full_name: 'Contributor Name', email: 'contributor@example.com', user_name: 'contrib_user', screen_name: 'ContribScreen' };

// ---------------------------------------------------------------------------
// JQuery Mock linked to real JSDOM tree
// ---------------------------------------------------------------------------

let ajaxSuccessPayload = {};
let ajaxShouldSucceed = true;

const jQueryMock = (selector) => {
    if (typeof selector === 'function') {
        selector();
        return jQueryMock;
    }
    
    if (selector === document) {
        return {
            ready: (cb) => cb(),
        };
    }

    let elements = [];
    if (typeof selector === 'string') {
        if (selector.startsWith('#') && !selector.includes(' ') && !selector.includes('.') && !selector.includes('[') && !selector.includes(':')) {
            const el = document.getElementById(selector.substring(1));
            if (el) elements = [el];
        } else {
            try {
                elements = Array.from(document.querySelectorAll(selector));
            } catch (e) {
                elements = [];
            }
        }
    } else if (selector instanceof HTMLElement) {
        elements = [selector];
    } else if (selector && selector.jquery) {
        return selector;
    } else if (Array.isArray(selector)) {
        elements = selector;
    } else if (selector && typeof selector.toArray === 'function') {
        elements = selector.toArray();
    } else if (selector) {
        elements = [selector];
    }

    const wrap = (els) => jQueryMock(els);

    const jq = {
        jquery: '3.6.0',
        length: elements.length,
        val: function (newVal) {
            if (newVal !== undefined) {
                elements.forEach(el => { el.value = newVal; });
                return this;
            }
            return elements[0] ? elements[0].value : '';
        },
        attr: function (name, val) {
            if (val !== undefined) {
                elements.forEach(el => el.setAttribute(name, val));
                return this;
            }
            return elements[0] ? elements[0].getAttribute(name) : undefined;
        },
        prop: function (name, val) {
            if (val !== undefined) {
                elements.forEach(el => { el[name] = val; });
                return this;
            }
            return elements[0] ? elements[0][name] : undefined;
        },
        show: function () {
            elements.forEach(el => { el.style.display = ''; el.hidden = false; });
            return this;
        },
        hide: function () {
            elements.forEach(el => { el.style.display = 'none'; });
            return this;
        },
        fadeIn: function () {
            elements.forEach(el => { el.style.display = ''; el.hidden = false; });
            return this;
        },
        fadeOut: function () {
            elements.forEach(el => { el.style.display = 'none'; });
            return this;
        },
        empty: function () {
            elements.forEach(el => { el.innerHTML = ''; });
            return this;
        },
        append: function (content) {
            elements.forEach(el => {
                if (typeof content === 'string') {
                    el.insertAdjacentHTML('beforeend', content);
                } else if (content instanceof HTMLElement) {
                    el.appendChild(content);
                } else if (content && content.jquery) {
                    content.each((i, e) => el.appendChild(e));
                }
            });
            return this;
        },
        html: function (content) {
            if (content !== undefined) {
                elements.forEach(el => { el.innerHTML = content; });
                return this;
            }
            return elements[0] ? elements[0].innerHTML : '';
        },
        text: function (content) {
            if (content !== undefined) {
                elements.forEach(el => { el.textContent = content; });
                return this;
            }
            return elements[0] ? elements[0].textContent : '';
        },
        on: function (events, selector, handler) {
            const evts = events.split(' ');
            const actualHandler = typeof selector === 'function' ? selector : handler;
            const sel = typeof selector === 'string' ? selector : null;

            elements.forEach(el => {
                evts.forEach(evt => {
                    el.addEventListener(evt, (e) => {
                        if (sel) {
                            if (e.target.matches(sel)) {
                                actualHandler.call(e.target, e);
                            }
                        } else {
                            actualHandler.call(el, e);
                        }
                    });
                });
            });
            return this;
        },
        off: function (events) {
            return this;
        },
        click: function (handler) {
            if (typeof handler === 'function') {
                return this.on('click', handler);
            }
            elements.forEach(el => el.click());
            return this;
        },
        change: function (handler) {
            if (typeof handler === 'function') {
                return this.on('change', handler);
            }
            elements.forEach(el => {
                const event = new Event('change', { bubbles: true });
                el.dispatchEvent(event);
            });
            return this;
        },
        trigger: function (event) {
            const evtName = typeof event === 'string' ? event : event.type;
            elements.forEach(el => {
                const e = new Event(evtName, { bubbles: true });
                el.dispatchEvent(e);
            });
            return this;
        },
        serialize: function () {
            if (elements[0] && elements[0].tagName === 'FORM') {
                const formData = new FormData(elements[0]);
                const params = new URLSearchParams();
                for (const [key, value] of formData.entries()) {
                    params.append(key, value);
                }
                return params.toString();
            }
            return '';
        },
        url: function () {
            return {
                param: (name) => '42'
            };
        },
        dataTable: function (opts) {
            return this;
        },
        tooltip: function () {
            return this;
        },
        each: function (callback) {
            elements.forEach((el, index) => {
                callback.call(el, index, el);
            });
            return this;
        },
        hasClass: function (cls) {
            return elements[0] ? elements[0].classList.contains(cls) : false;
        },
        addClass: function (cls) {
            elements.forEach(el => el.classList.add(cls));
            return this;
        },
        removeClass: function (cls) {
            elements.forEach(el => el.classList.remove(cls));
            return this;
        },
        find: function (sel) {
            let found = [];
            elements.forEach(el => {
                found = found.concat(Array.from(el.querySelectorAll(sel)));
            });
            return wrap(found);
        },
        closest: function (sel) {
            let found = [];
            elements.forEach(el => {
                const c = el.closest(sel);
                if (c) found.push(c);
            });
            return wrap(found);
        },
        is: function (sel) {
            if (sel === ':visible') {
                return elements[0] ? (elements[0].style.display !== 'none' && !elements[0].hidden) : false;
            }
            return false;
        },
    };

    elements.forEach((el, i) => {
        jq[i] = el;
    });

    return jq;
};

jQueryMock.trim = (str) => (str || '').trim();
jQueryMock.type = (obj) => typeof obj;

jQueryMock.ajax = jest.fn().mockImplementation((options) => {
    jQueryMock.ajax.lastCall = options;
    const promise = {
        done: jest.fn().mockImplementation((cb) => {
            if (ajaxShouldSucceed) {
                cb(ajaxSuccessPayload);
            }
            return promise;
        }),
        fail: jest.fn().mockImplementation((cb) => {
            if (!ajaxShouldSucceed) {
                cb(null, 'error');
            }
            return promise;
        }),
    };
    return promise;
});

global.$ = jQueryMock;
global.jQuery = jQueryMock;

// ---------------------------------------------------------------------------
// JSDOM preparation function
// ---------------------------------------------------------------------------

function prepareDOM() {
    document.body.innerHTML = `
        <div id="step-1"></div>
        <div id="step-2">
            <div class="panel-title">Inviter ce relecteur</div>
        </div>
        <div id="alert_exist_login"></div>
        <input id="existing-reviewer" value="1" />
        <input id="autocomplete" />
        <form id="tmp-user-form"></form>
        <input id="deadline-id" attr-mindate="2026-06-01" attr-maxdate="2026-12-31" value="2026-07-22" />
        <input id="email" name="email" value="test@example.com" />
        <input id="firstname" name="firstname" value="John" />
        <input id="lastname" name="lastname" value="Doe" />
        <button id="next" class="btn btn-default"></button>
        <div id="homonym_users"></div>
        <button id="new_user_button"></button>
        <div id="new-user"></div>
        <div id="required_tmp_user"></div>
        <div id="known-reviewers-body"></div>
        <div id="invitereviewer_guideline"></div>
        <select id="user_lang">
            <option value="fr">French</option>
            <option value="en">English</option>
        </select>
        <div id="lastname-element"></div>
        <div id="firstname-element"></div>
        <div id="user_lang-element"></div>
        <div id="loading_container"></div>
        <table id="known-reviewers"></table>
        <button id="show-known-reviewers"></button>
        <button id="back-button"></button>
        <form id="invitation-form" action="/journal/administratepaper/savereviewerinvitation"></form>
        <div id="reviewers"></div>
        <div id="history"><div class="panel-body"></div></div>
        <input id="reviewer" type="hidden" />
        <input id="recipient" />
        <input id="subject" />
        <textarea id="body"></textarea>
        <div class="form-errors"></div>
    `;
}

// ---------------------------------------------------------------------------
// Unit tests
// ---------------------------------------------------------------------------

describe('invitereviewer-modal.js Test Suite', () => {
    let moduleUnderTest;

    beforeEach(() => {
        jest.resetModules();
        prepareDOM();
        ajaxShouldSucceed = true;
        ajaxSuccessPayload = {};
        jQueryMock.ajax.mockClear();
        global.translate.mockImplementation((s) => s);
        
        moduleUnderTest = require('../../../public/js/administratepaper/invitereviewer-modal');
    });

    afterEach(() => {
        jest.clearAllMocks();
    });

    describe('translateInvitationDeadline', () => {
        test('should format and translate the deadline string correctly', () => {
            global.translate.mockImplementation((str) => `[${str}]`);
            const translated = moduleUnderTest.translateInvitationDeadline('5 days', 'fr');
            expect(translated).toBe('5 [days]');
            expect(global.translate).toHaveBeenCalledWith('days', 'fr');
        });
    });

    describe('validateTmpFormInvitation', () => {
        test('should return true for valid fields', () => {
            $('#email').val('alice@example.com');
            $('#lastname').val('Doe');
            global.isEmail.mockReturnValue(true);

            expect(moduleUnderTest.validateTmpFormInvitation()).toBe(true);
        });

        test('should fail when email is invalid', () => {
            $('#email').val('invalid-email');
            $('#lastname').val('Doe');
            global.isEmail.mockReturnValue(false);

            expect(moduleUnderTest.validateTmpFormInvitation()).toBe(false);
            expect($('.form-errors .errors').text()).toContain('Veuillez entrer une adresse e-mail valide');
        });

        test('should fail when lastname is empty', () => {
            $('#email').val('alice@example.com');
            $('#lastname').val('   ');
            global.isEmail.mockReturnValue(true);

            expect(moduleUnderTest.validateTmpFormInvitation()).toBe(false);
            expect($('.form-errors .errors').text()).toContain('Veuillez entrer un nom');
        });

        test.each(['<b>Doe</b>', 'Doe &lt;', 'Doe\u0007x', '&#60b&#62Doe', '&#x3cb', '&ltb', '&LTb', 'Smith &amp Sons', 'Smith &copy Sons', 'Ren&eacutee'])('should refuse the name %j', name => {
            $('#email').val('alice@example.com');
            $('#lastname').val(name);
            global.isEmail.mockReturnValue(true);

            expect(moduleUnderTest.validateTmpFormInvitation()).toBe(false);
            expect($('.form-errors .errors').text()).toContain('les signes < et >');
        });

        test.each(["O'Brien", 'Smith & Sons', 'Q&A', 'Smith &Regan', 'Jean-François', '赵'])('should accept the name %s', name => {
            $('#email').val('alice@example.com');
            $('#lastname').val(name);
            global.isEmail.mockReturnValue(true);

            expect(moduleUnderTest.validateTmpFormInvitation()).toBe(true);
        });

        test('should refuse a first name that is not plain text', () => {
            $('#email').val('alice@example.com');
            $('#firstname').val('<b>Ada</b>');
            $('#lastname').val('Doe');
            global.isEmail.mockReturnValue(true);

            expect(moduleUnderTest.validateTmpFormInvitation()).toBe(false);
            expect($('.form-errors .errors').text()).toContain('les signes < et >');
        });

        test.each([
            ['empty', () => $('#firstname').val('')],
            ['absent from the form', () => document.getElementById('firstname').remove()],
        ])('should accept a first name that is %s', (_label, prepare) => {
            prepare();
            jest.resetModules();
            moduleUnderTest = require('../../../public/js/administratepaper/invitereviewer-modal');
            $('#email').val('alice@example.com');
            $('#lastname').val('Doe');
            global.isEmail.mockReturnValue(true);

            expect(moduleUnderTest.validateTmpFormInvitation()).toBe(true);
        });

        test('should aggregate errors when both are invalid', () => {
            $('#email').val('');
            $('#lastname').val('');
            global.isEmail.mockReturnValue(false);

            expect(moduleUnderTest.validateTmpFormInvitation()).toBe(false);
            expect($('.form-errors .errors').text()).toContain('Veuillez entrer une adresse e-mail valide et un nom');
        });
    });

    describe('validate_step1', () => {
        test.each([
            [' John ', 'Doe\t', 'John', 'Doe', 'John Doe'],
            ['', '\tDoe ', '', 'Doe', 'Doe'],
        ])('posts the names %j and %j trimmed', (first, last, firstname, lastname, fullName) => {
            $('#firstname').val(first);
            $('#lastname').val(last);

            moduleUnderTest.validate_step1();

            expect(JSON.parse($('#reviewer').val())).toMatchObject({
                firstname,
                lastname,
                full_name: fullName,
            });
        });
    });

    describe('validate_step2', () => {
        test('should validate successfully when all fields are correct', () => {
            document.getElementById('invitation-form').style.display = 'block';
            $('#deadline-id').val('2026-07-22');
            global.isISOdate.mockReturnValue(true);
            global.isValidDate.mockReturnValue(true);
            global.dateIsBetween.mockReturnValue(true);
            mockTinyMCEEditor.getContent.mockReturnValue('Hello, please review using %%INVITATION_URL%%. Thanks.');

            expect(moduleUnderTest.validate_step2()).toBe(true);
        });

        test('should fail if the invitation form is hidden', () => {
            document.getElementById('invitation-form').style.display = 'none';
            $('#deadline-id').val('2026-07-22');
            global.isISOdate.mockReturnValue(true);
            global.isValidDate.mockReturnValue(true);
            global.dateIsBetween.mockReturnValue(true);
            mockTinyMCEEditor.getContent.mockReturnValue('%%INVITATION_URL%%');

            expect(moduleUnderTest.validate_step2()).toBe(false);
            expect($('.form-errors .errors').text()).toContain('Veuillez choisir un relecteur');
        });

        test('should fail if deadline is not in ISO format', () => {
            document.getElementById('invitation-form').style.display = 'block';
            $('#deadline-id').val('22/07/2026');
            global.isISOdate.mockReturnValue(false);

            expect(moduleUnderTest.validate_step2()).toBe(false);
            expect($('.form-errors .errors').text()).toContain('AAAA-mm-jj');
        });

        test('should fail if deadline is invalid date', () => {
            document.getElementById('invitation-form').style.display = 'block';
            $('#deadline-id').val('2026-02-31');
            global.isISOdate.mockReturnValue(true);
            global.isValidDate.mockReturnValue(false);

            expect(moduleUnderTest.validate_step2()).toBe(false);
            expect($('.form-errors .errors').text()).toContain("La date limite de relecture n'est pas valide");
        });

        test('should fail if deadline is outside allowed range', () => {
            document.getElementById('invitation-form').style.display = 'block';
            $('#deadline-id').val('2026-05-15');
            global.isISOdate.mockReturnValue(true);
            global.isValidDate.mockReturnValue(true);
            global.dateIsBetween.mockReturnValue(false);

            expect(moduleUnderTest.validate_step2()).toBe(false);
            expect($('.form-errors .errors').text()).toContain('La date limite de relecture doit être comprise entre');
        });

        test('should fail if tinymce body is empty', () => {
            document.getElementById('invitation-form').style.display = 'block';
            $('#deadline-id').val('2026-07-22');
            global.isISOdate.mockReturnValue(true);
            global.isValidDate.mockReturnValue(true);
            global.dateIsBetween.mockReturnValue(true);
            mockTinyMCEEditor.getContent.mockReturnValue('');

            expect(moduleUnderTest.validate_step2()).toBe(false);
            expect($('.form-errors .errors').text()).toContain('Veuillez saisir un message à destination du relecteur');
        });

        test('should fail if tinymce body is missing %%INVITATION_URL%% placeholder', () => {
            document.getElementById('invitation-form').style.display = 'block';
            $('#deadline-id').val('2026-07-22');
            global.isISOdate.mockReturnValue(true);
            global.isValidDate.mockReturnValue(true);
            global.dateIsBetween.mockReturnValue(true);
            mockTinyMCEEditor.getContent.mockReturnValue('Review link here.');

            expect(moduleUnderTest.validate_step2()).toBe(false);
            expect($('.form-errors .errors').text()).toContain('%%INVITATION_URL%%');
        });
    });

    describe('replaceTags', () => {
        test('should replace all placeholders correctly with mock data', () => {
            const reviewer = {
                full_name: 'Rev FullName',
                screen_name: 'RevScreenName',
                user_name: 'rev_username'
            };
            const tpl = 'Deadline: %%RATING_DEADLINE%% | InviteDeadline: %%INVITATION_DEADLINE%% | Code: %%REVIEW_CODE%% | Name: %%REVIEW_NAME%% | Screen: %%RECIPIENT_SCREEN_NAME%% | User: %%RECIPIENT_USERNAME%% | Full: %%RECIPIENT_FULL_NAME%% | Sender: %%SENDER_FULL_NAME%% <%%SENDER_EMAIL%%> | ID: %%ARTICLE_ID%% | UUID: %%PERMANENT_ARTICLE_ID%% | Title: %%ARTICLE_TITLE%% | Contributor: %%CONTRIBUTOR_FULL_NAME%% <%%CONTRIBUTOR_EMAIL%%> | Authors: %%AUTHORS_NAMES%%';

            global.getLocaleDate.mockReturnValue('2026-07-22');

            const result = moduleUnderTest.replaceTags(tpl, reviewer, 'fr');

            expect(result).toBe('Deadline: 2026-07-22 | InviteDeadline: 7 days | Code: REV_CODE | Name: Journal Name | Screen: RevScreenName | User: rev_username | Full: Rev FullName | Sender: Editor Name <editor@example.com> | ID: 42 | UUID: 12345 | Title: Titre de l\'article | Contributor: Contributor Name <contributor@example.com> | Authors: Author A, Author B');
        });

        test('should use full_name if screen_name is not defined', () => {
            const reviewer = {
                full_name: 'Rev FullName',
                user_name: 'rev_username'
            };
            const tpl = '%%RECIPIENT_SCREEN_NAME%%';
            const result = moduleUnderTest.replaceTags(tpl, reviewer, 'fr');
            expect(result).toBe('Rev FullName');
        });

        test.each([[false], [true]])('keeps the "$" of the values (HTML template: %s)', asHtml => {
            const originalPaper = global.paper;
            // "$$", "$&" and "$`" are replacement patterns of String.replaceAll()
            const title = 'On $$x^2$$, $& and $`';
            global.paper = { ...originalPaper, title: { fr: title } };

            try {
                const result = moduleUnderTest.replaceTags(
                    'Title: %%ARTICLE_TITLE%% | %%ARTICLE_TITLE%% | %%RECIPIENT_FULL_NAME%%',
                    { full_name: 'Rev $$ Name' },
                    'fr',
                    asHtml
                );
                const container = document.createElement('div');
                container.innerHTML = result;

                expect(asHtml ? container.textContent : result).toBe(`Title: ${title} | ${title} | Rev $$ Name`);
            } finally {
                global.paper = originalPaper;
            }
        });

        describe('with a paper title containing markup', () => {
            const originalPaper = global.paper;
            const payload = '<img src=x onerror=alert(1)>';

            beforeEach(() => {
                global.paper = { ...originalPaper, title: { fr: payload } };
            });

            afterEach(() => {
                global.paper = originalPaper;
            });

            test('escapes the values of an HTML template', () => {
                const result = moduleUnderTest.replaceTags('<p>%%ARTICLE_TITLE%%</p>', { full_name: 'Rev' }, 'fr', true);
                expect(result).toBe('<p>&lt;img src=x onerror=alert(1)&gt;</p>');
            });

            test('keeps the values of a text template as they are', () => {
                const result = moduleUnderTest.replaceTags('%%ARTICLE_TITLE%%', { full_name: 'Rev' }, 'fr');
                expect(result).toBe(payload);
            });

            test('setInvitationValues escapes the title in the mail body only: the tags plugin inserts it as text', () => {
                const originalTemplates = global.templates;
                global.templates = { 2: { subject: { fr: '%%ARTICLE_TITLE%%' }, body: { fr: '%%ARTICLE_TITLE%%' } } };
                global.__initMCE.mockClear();

                try {
                    moduleUnderTest.setInvitationValues({ full_name: 'Rev', email: 'rev@example.com' }, 2);

                    const options = global.__initMCE.mock.calls[0][2];
                    const editor = { setContent: jest.fn() };
                    options.init_instance_callback(editor);

                    expect(document.getElementById('subject').value).toBe(payload);
                    expect(editor.setContent).toHaveBeenCalledWith('&lt;img src=x onerror=alert(1)&gt;');
                    // raw value: the "inserttag" plugin encodes it (tests/js/tinymce/es-tags-plugin.test.js)
                    const titleTag = options.tags.find(tag => tag.text === "Titre de l'article");
                    expect(titleTag.value).toBe(payload);
                    expect(titleTag.html).toBeUndefined();
                    expect(options.external_plugins.inserttag).toBe(global.ES_TAGS_PLUGIN_URL);
                } finally {
                    global.templates = originalTemplates;
                }
            });
        });
    });

    describe('restoreInvitationDraft', () => {
        test('shows the invitation e-mail with the subject and body written by the editor', () => {
            const originalTemplates = global.templates;
            global.templates = { 1: { subject: { fr: 'Template subject' }, body: { fr: 'Template body' } } };
            global.__initMCE.mockClear();

            try {
                moduleUnderTest.restoreInvitationDraft({
                    reviewer: { id: 77, invitation_type: 1, full_name: 'Ada Lovelace', email: 'ada@example.org', locale: 'fr' },
                    subject: 'Subject written by the editor',
                    body: '<p>Body written by the editor %%INVITATION_URL%%</p>',
                });

                const options = global.__initMCE.mock.calls[0][2];
                const editor = { setContent: jest.fn() };
                options.init_instance_callback(editor);

                expect(document.getElementById('subject').value).toBe('Subject written by the editor');
                expect(editor.setContent).toHaveBeenCalledWith('<p>Body written by the editor %%INVITATION_URL%%</p>');
                expect(JSON.parse(document.getElementById('reviewer').value)).toMatchObject({ id: 77, invitation_type: 1 });
                expect(document.getElementById('step-1').style.display).toBe('none');
                expect(document.getElementById('step-2').style.display).not.toBe('none');
            } finally {
                global.templates = originalTemplates;
            }
        });

        test('shows the invitation of a new temporary account without reading the templates', () => {
            const originalTemplates = global.templates;
            // The draft is used as written: no template is needed
            global.templates = {};
            global.__initMCE.mockClear();

            try {
                moduleUnderTest.restoreInvitationDraft({
                    reviewer: { id: null, invitation_type: 3, full_name: 'Ada Lovelace', email: 'ada@example.org', firstname: 'Ada', lastname: 'Lovelace', locale: 'en' },
                    subject: 'Subject written by the editor',
                    body: '<p>Body written by the editor</p>',
                });

                const editor = { setContent: jest.fn() };
                global.__initMCE.mock.calls[0][2].init_instance_callback(editor);

                expect(document.getElementById('subject').value).toBe('Subject written by the editor');
                expect(editor.setContent).toHaveBeenCalledWith('<p>Body written by the editor</p>');
                expect(document.getElementById('recipient').value).toBe('Ada Lovelace <ada@example.org>');
                expect(JSON.parse(document.getElementById('reviewer').value)).toMatchObject({ id: null, invitation_type: 3, email: 'ada@example.org' });
            } finally {
                global.templates = originalTemplates;
            }
        });

        test('the page opens on the invitation e-mail when it is given a draft', () => {
            global.invitationDraft = {
                reviewer: { id: 77, invitation_type: 1, full_name: 'Ada Lovelace', email: 'ada@example.org', locale: 'fr' },
                subject: 'Subject written by the editor',
                body: '<p>Body written by the editor</p>',
            };

            try {
                jest.resetModules();
                prepareDOM();
                require('../../../public/js/administratepaper/invitereviewer-modal');

                expect(document.getElementById('subject').value).toBe('Subject written by the editor');
                expect(document.getElementById('step-1').style.display).toBe('none');
                expect(document.getElementById('step-2').style.display).not.toBe('none');
            } finally {
                delete global.invitationDraft;
            }
        });
    });

    describe('step UI Transitions', () => {
        test('step1 shows first step and hides second', () => {
            const step1 = document.getElementById('step-1');
            const step2 = document.getElementById('step-2');
            step1.style.display = 'none';
            step2.style.display = 'block';

            moduleUnderTest.step1();

            expect(step1.style.display).not.toBe('none');
            expect(step2.style.display).toBe('none');
            expect(document.getElementById('invitereviewer_guideline').hidden).toBe(false);
        });

        test('step2 shows second step and hides first', () => {
            const step1 = document.getElementById('step-1');
            const step2 = document.getElementById('step-2');
            step1.style.display = 'block';
            step2.style.display = 'none';

            moduleUnderTest.step2();

            expect(step1.style.display).toBe('none');
            expect(step2.style.display).not.toBe('none');
            expect(document.getElementById('invitereviewer_guideline').style.display).toBe('none');
        });

        test('hideElements hides name and language fields', () => {
            const last = document.getElementById('lastname-element');
            const first = document.getElementById('firstname-element');
            const lang = document.getElementById('user_lang-element');

            moduleUnderTest.hideElements();

            expect(last.style.display).toBe('none');
            expect(first.style.display).toBe('none');
            expect(lang.style.display).toBe('none');
        });

        test('showElements shows name and language fields', () => {
            const last = document.getElementById('lastname-element');
            const first = document.getElementById('firstname-element');
            const lang = document.getElementById('user_lang-element');
            last.style.display = 'none';
            first.style.display = 'none';
            lang.style.display = 'none';

            moduleUnderTest.showElements();

            expect(last.style.display).not.toBe('none');
            expect(first.style.display).not.toBe('none');
            expect(lang.style.display).not.toBe('none');
        });
    });

    describe('replaceClass', () => {
        test('does not replace class when canReplaceClass is false', () => {
            const btn = document.getElementById('next');
            btn.className = 'btn-default';
            
            moduleUnderTest.replaceClass($(btn), 'btn-default', 'btn-success');
            expect(btn.classList.contains('btn-default')).toBe(true);
            expect(btn.classList.contains('btn-success')).toBe(false);
        });

        test('replaces class when canReplaceClass is true', () => {
            const btn = document.getElementById('next');
            btn.className = 'btn-default';
            
            // Set canReplaceClass = true
            moduleUnderTest.checkDuplicateUser([], []);

            moduleUnderTest.replaceClass($(btn), 'btn-default', 'btn-success');
            expect(btn.classList.contains('btn-default')).toBe(false);
            expect(btn.classList.contains('btn-success')).toBe(true);
        });
    });

    describe('account search', () => {
        const flush = () => new Promise(resolve => setTimeout(resolve, 0));

        const answer = (body, status = 200) =>
            Promise.resolve({
                ok: status >= 200 && status < 300,
                status,
                json: () => Promise.resolve(body),
            });

        beforeEach(() => {
            global.fetch = jest.fn();
            global.alert = jest.fn();
        });

        afterEach(() => {
            delete global.fetch;
            delete global.alert;
        });

        test('searchCcsdUsers posts the criterion, the paper and the language to the server', async () => {
            global.fetch.mockReturnValue(answer({ found: false, html: '' }));
            $('#user_lang').val('en');

            const result = await moduleUnderTest.searchCcsdUsers({
                email: 'ada@example.org',
            });

            expect(result).toEqual({ found: false, html: '' });
            const [url, options] = global.fetch.mock.calls[0];
            expect(url).toBe('/administratepaper/displayccsdusers');
            expect(options.method).toBe('POST');
            expect(options.headers['X-Requested-With']).toBe('XMLHttpRequest');
            expect(Object.fromEntries(options.body)).toEqual({
                email: 'ada@example.org',
                paper_id: '42',
                user_lang: 'en',
            });
        });

        test('a new search cancels the running one', () => {
            global.fetch.mockReturnValue(new Promise(() => {}));

            moduleUnderTest.searchCcsdUsers({ lastname: 'Lovelace' });
            moduleUnderTest.searchCcsdUsers({ lastname: 'Byron' });

            expect(global.fetch.mock.calls[0][1].signal.aborted).toBe(true);
            expect(global.fetch.mock.calls[1][1].signal.aborted).toBe(false);
        });

        test('a refused search rejects', async () => {
            global.fetch.mockReturnValue(answer({}, 403));

            await expect(
                moduleUnderTest.searchCcsdUsers({ email: 'ada@example.org' })
            ).rejects.toThrow('403');
        });

        test('a refused search is announced in the form, which keeps what was typed', () => {
            moduleUnderTest.searchCcsdUsersFailed(
                new Error('DISPLAY_CCSD_USERS: 404')
            );

            const message = document.querySelector(
                '#loading_container [role="alert"]'
            );
            expect(message).not.toBeNull();
            expect(message.textContent).toBe(
                "Une erreur interne s'est produite, veuillez recommencer."
            );
            expect(global.alert).not.toHaveBeenCalled();
            expect($('#email').val()).toBe('test@example.com');
            expect($('#next').prop('disabled')).toBe(false);
        });

        test('a cancelled search is ignored', () => {
            const error = new Error('aborted');
            error.name = 'AbortError';

            moduleUnderTest.searchCcsdUsersFailed(error);

            expect(
                document.querySelector('#loading_container [role="alert"]')
            ).toBeNull();
        });

        test('checkDuplicateUser lists the accounts of a known address and hides the new account fields', () => {
            moduleUnderTest.checkDuplicateUser({
                found: true,
                html: '<div>duplicate list</div>',
            });

            expect($('#alert_exist_login').html()).toBe(
                '<div>duplicate list</div>'
            );
            expect($('#next').is(':visible')).toBe(false);
            expect($('#lastname-element').is(':visible')).toBe(false);
        });

        test('checkDuplicateUser keeps the new account form for an unknown address', () => {
            moduleUnderTest.checkDuplicateUser({ found: false, html: '' });

            expect($('#alert_exist_login').html()).toBe('');
            expect($('#next').is(':visible')).toBe(true);
            expect($('#lastname-element').is(':visible')).toBe(true);
        });

        test('checkHomonyms lists the homonyms found', async () => {
            global.fetch.mockReturnValue(
                answer({ found: true, html: '<div>homonyms</div>' })
            );
            $('#lastname').val(' Lovelace ');

            moduleUnderTest.checkHomonyms();
            await flush();

            expect(
                Object.fromEntries(global.fetch.mock.calls[0][1].body).lastname
            ).toBe('Lovelace');
            expect($('#homonym_users').html()).toBe('<div>homonyms</div>');
            expect($('#step-2').is(':visible')).toBe(false);
            expect($('#next').prop('disabled')).toBe(false);
        });

        test('checkHomonyms goes on with a new temporary account without homonym', async () => {
            global.fetch.mockReturnValue(answer({ found: false, html: '' }));

            moduleUnderTest.checkHomonyms();
            await flush();

            expect($('#homonym_users').html()).toBe('');
            expect($('#recipient').val()).toBe('John Doe <test@example.com>');
            expect($('#next').prop('disabled')).toBe(false);
        });

        test('checkHomonyms resets the form when the search is refused', async () => {
            global.fetch.mockReturnValue(answer({}, 400));

            moduleUnderTest.checkHomonyms();
            await flush();

            expect(
                document.querySelector('#loading_container [role="alert"]')
            ).not.toBeNull();
            expect($('#next').prop('disabled')).toBe(false);
        });
    });

    describe('new reviewer form', () => {
        let searches;

        // Longer than the delay of the click handler
        const settle = () => new Promise(resolve => setTimeout(resolve, 20));

        const type = (id, value) => {
            const field = document.getElementById(id);
            field.value = value;
            field.dispatchEvent(new Event('input', { bubbles: true }));
        };

        const clickInvite = async () => {
            document.getElementById('next').click();
            await settle();
        };

        const reply = async (index, body, status = 200) => {
            searches[index].resolve({
                ok: status === 200,
                status,
                json: () => Promise.resolve(body),
            });
            await settle();
        };

        const unknown = { found: false, html: '' };
        const recipient = () => document.getElementById('recipient').value;

        beforeEach(() => {
            global.isEmail.mockReturnValue(true);
            searches = [];
            // As the browser does, a cancelled request rejects
            global.fetch = jest.fn(
                (url, { body, signal }) =>
                    new Promise((resolve, reject) => {
                        searches.push({
                            criterion: Object.fromEntries(body),
                            signal,
                            resolve,
                        });
                        signal.addEventListener('abort', () => {
                            const error = new Error('aborted');
                            error.name = 'AbortError';
                            reject(error);
                        });
                    })
            );
        });

        afterEach(() => {
            delete global.fetch;
        });

        test('searches the homonyms once the address has no account', async () => {
            type('email', 'ada@example.org');
            await reply(0, unknown);
            await clickInvite();

            expect(searches).toHaveLength(2);
            expect(searches[1].criterion.lastname).toBe('Doe');

            await reply(1, unknown);
            expect(recipient()).toBe('John Doe <ada@example.org>');
        });

        test('a name changed during the search of its homonyms cancels the search', async () => {
            type('email', 'ada@example.org');
            await reply(0, unknown);
            await clickInvite();

            type('lastname', 'Byron');
            expect(searches[1].signal.aborted).toBe(true);
            await reply(1, unknown);

            expect(recipient()).toBe('');
            expect(document.getElementById('next').disabled).toBe(false);

            await clickInvite();
            expect(searches[2].criterion.lastname).toBe('Byron');
        });

        test('a name typed during the search of the address does not skip that search', async () => {
            type('email', 'ada@example.org');
            type('lastname', 'Lovelace');
            await clickInvite();

            expect(searches).toHaveLength(2);
            expect(searches[1].criterion.email).toBe('ada@example.org');

            await reply(1, { found: true, html: '<div>known account</div>' });
            expect(searches).toHaveLength(2);
            expect(recipient()).toBe('');
            expect(document.getElementById('alert_exist_login').innerHTML).toBe(
                '<div>known account</div>'
            );
        });

        test('the address is searched again after a failed search', async () => {
            const log = jest.spyOn(console, 'log').mockImplementation(() => {});
            type('email', 'ada@example.org');
            await reply(0, {}, 500);
            log.mockRestore();

            await clickInvite();
            expect(searches[1].criterion.email).toBe('ada@example.org');

            await reply(1, unknown);
            expect(searches[2].criterion.lastname).toBe('Doe');
        });

        test('a reviewer chosen during the search of the homonyms is kept', async () => {
            type('email', 'ada@example.org');
            await reply(0, unknown);
            await clickInvite();

            moduleUnderTest.setInvitationValues(
                {
                    id: 7,
                    email: 'grace@example.org',
                    full_name: 'Chosen Reviewer',
                    locale: 'fr',
                },
                1
            );
            moduleUnderTest.step2();
            expect(searches[1].signal.aborted).toBe(true);
            await reply(1, unknown);

            expect(recipient()).toBe('Chosen Reviewer <grace@example.org>');
        });

        test('a second click goes on in spite of the homonyms, after an address searched again', async () => {
            await clickInvite();
            await reply(0, unknown);
            await reply(1, { found: true, html: '<div>homonyms</div>' });
            expect(recipient()).toBe('');

            await clickInvite();
            expect(searches).toHaveLength(2);
            expect(recipient()).toBe('John Doe <test@example.com>');
        });
    });

    describe('reviewers_init', () => {
        const listOf = (tableId, uid) => {
            const table = document.createElement('table');
            table.id = tableId;
            table.innerHTML = `<thead><tr><th>Name</th></tr></thead><tbody><tr id="ccsduser_${uid}"><td>Ada</td></tr></tbody>`;
            document.body.appendChild(table);
            return table.querySelector('tbody tr');
        };
        const accounts = {
            7: {
                full_name: 'Ada Lovelace',
                email: 'ada@example.org',
                locale: 'fr',
            },
        };

        test('a row is reachable with the keyboard and selects its reviewer with Enter', () => {
            const row = listOf('ccsd_user_invitation', 7);

            moduleUnderTest.reviewers_init(accounts, 'ccsd_user_invitation');
            row.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter' }));

            expect(row.tabIndex).toBe(0);
            expect($('#recipient').val()).toBe(
                'Ada Lovelace <ada@example.org>'
            );
        });

        test('a row selects its reviewer with Space or a click', () => {
            const row = listOf('ccsd_user_invitation', 7);
            moduleUnderTest.reviewers_init(accounts, 'ccsd_user_invitation');

            row.dispatchEvent(new KeyboardEvent('keydown', { key: ' ' }));
            expect($('#recipient').val()).toBe(
                'Ada Lovelace <ada@example.org>'
            );

            $('#recipient').val('');
            row.click();
            expect($('#recipient').val()).toBe(
                'Ada Lovelace <ada@example.org>'
            );
        });

        test('the rows of another list keep their own reviewers', () => {
            const knownRow = listOf('known-reviewers-list', 8);
            moduleUnderTest.reviewers_init(
                {
                    8: {
                        full_name: 'Known Reviewer',
                        email: 'known@example.org',
                        locale: 'fr',
                    },
                },
                'known-reviewers-list'
            );
            listOf('ccsd_user_invitation', 7);

            moduleUnderTest.reviewers_init(accounts, 'ccsd_user_invitation');
            knownRow.click();

            expect($('#recipient').val()).toBe(
                'Known Reviewer <known@example.org>'
            );
        });
    });

    describe('submit', () => {
        test('should send serialized form data when step 2 validation passes', () => {
            document.getElementById('invitation-form').style.display = 'block';
            $('#deadline-id').val('2026-07-22');
            global.isISOdate.mockReturnValue(true);
            global.isValidDate.mockReturnValue(true);
            global.dateIsBetween.mockReturnValue(true);
            mockTinyMCEEditor.getContent.mockReturnValue('%%INVITATION_URL%%');

            moduleUnderTest.submit();

            expect(jQueryMock.ajax).toHaveBeenCalled();
            expect(jQueryMock.ajax.lastCall.type).toBe('POST');
        });

        test('shows an error alert in the blocks that cannot be refreshed after the invitation', () => {
            document.getElementById('invitation-form').style.display = 'block';
            global.isISOdate.mockReturnValue(true);
            global.isValidDate.mockReturnValue(true);
            global.dateIsBetween.mockReturnValue(true);

            moduleUnderTest.submit();
            jQueryMock.ajax.mock.calls[0][0].success();
            jQueryMock.ajax.mock.calls
                .slice(1)
                .forEach(([options]) => options.error({ status: 404 }, 'error'));

            const reviewers = document.getElementById('reviewers');
            const history = document.querySelector('#history .panel-body');
            expect(findLoadingErrorAlert(reviewers)).not.toBeNull();
            expect(findLoadingErrorAlert(history)).not.toBeNull();
            expect(reviewers.querySelector('.loader')).toBeNull();
            expect(history.querySelector('.loader')).toBeNull();
        });
    });
});

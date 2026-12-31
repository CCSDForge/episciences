'use strict';

const {
    hasAttachedFile,
} = require('../../../public/js/paper/tmp-version-file-required.js');

describe('temporary version: required file', function () {
    let sendForm;

    function render(attribute = 'data-file-required="1"') {
        document.body.innerHTML = `
            <div id="modal-box">
                <form ${attribute}>
                    <textarea name="comment">My answer</textarea>
                    <button type="button" class="upload_button">Add files</button>
                    <input type="file" class="upload_input">
                    <p class="file-required-error" role="alert" data-message="Attach a file"></p>
                    <div class="uploads_container"></div>
                </form>
                <button id="submit-modal">OK</button>
            </div>`;
        sendForm = jest.fn();
        document
            .getElementById('submit-modal')
            .addEventListener('click', sendForm);
    }

    function attach(name) {
        const input = document.createElement('input');
        input.className = 'upload_filename';
        input.value = name;
        document.querySelector('.uploads_container').appendChild(input);
    }

    const error = () =>
        document.querySelector('.file-required-error').textContent;
    const submit = () => document.getElementById('submit-modal').click();

    beforeEach(() => render());

    it('stops the form without file, explains why and keeps the comment', function () {
        submit();

        expect(sendForm).not.toHaveBeenCalled();
        expect(error()).toBe('Attach a file');
        expect(document.activeElement).toBe(
            document.querySelector('.upload_button')
        );
        expect(document.querySelector('textarea').value).toBe('My answer');
    });

    it('sends the form with a file', function () {
        attach('article-v2.pdf');
        submit();

        expect(sendForm).toHaveBeenCalledTimes(1);
        expect(error()).toBe('');
    });

    it('does not count a file whose upload failed', function () {
        attach('');

        expect(hasAttachedFile(document.querySelector('form'))).toBe(false);
    });

    it('stops the submit event too', function () {
        const event = new Event('submit', { bubbles: true, cancelable: true });
        document.querySelector('form').dispatchEvent(event);

        expect(event.defaultPrevented).toBe(true);
        expect(error()).toBe('Attach a file');
    });

    it.each([
        ['chosen', '.upload_input', 'change'],
        ['dropped', 'body', 'drop'],
    ])('removes the error once a file is %s', function (_, selector, type) {
        submit();
        document
            .querySelector(selector)
            .dispatchEvent(new Event(type, { bubbles: true }));

        expect(error()).toBe('');
    });

    it('leaves the other forms of the modal alone', function () {
        render('');
        submit();

        expect(sendForm).toHaveBeenCalledTimes(1);
        expect(error()).toBe('');
    });
});

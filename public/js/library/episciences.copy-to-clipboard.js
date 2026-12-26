const CopyToClipboard = (function () {
    'use strict';

    // Announces the feedback, whose display alone is not
    let status = null;

    function createStatus() {
        if (status && status.isConnected) return;
        status = document.createElement('p');
        status.className = 'sr-only';
        status.setAttribute('role', 'status');
        document.body.appendChild(status);
    }

    function showFeedback(el) {
        if (!el) return;
        el.style.display = 'inline-block';
        if (status) status.textContent = el.textContent;
        setTimeout(function () {
            el.style.display = 'none';
            if (status) status.textContent = '';
        }, 2000);
    }

    function fallbackCopy(text, feedbackEl) {
        const textarea = document.createElement('textarea');
        textarea.value = text;
        // An open modal takes the focus back from the elements that are out of it
        const previous = document.activeElement;
        const host = (previous && previous.closest('.modal')) || document.body;
        host.appendChild(textarea);
        textarea.focus();
        textarea.select();
        try {
            document.execCommand('copy');
            showFeedback(feedbackEl);
        } catch (err) {
            console.error('Fallback copy failed', err);
        }
        textarea.remove();
        if (previous) previous.focus();
    }

    function copyText(text, feedbackEl) {
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard
                .writeText(text)
                .then(function () {
                    showFeedback(feedbackEl);
                })
                .catch(function () {
                    fallbackCopy(text, feedbackEl);
                });
        } else {
            fallbackCopy(text, feedbackEl);
        }
    }

    function init(container) {
        if (!container) return;
        createStatus();
        container.addEventListener('click', function (event) {
            const btn = event.target.closest('.copy-btn');
            if (!btn) return;
            const text = btn.getAttribute('data-copy-value');
            if (text === null) return;
            const scope = btn.closest('tr') || btn.parentElement;
            const feedback = scope ? scope.querySelector('.copy-feedback') : null;
            copyText(text, feedback);
        });
    }

    return { init: init, copyText: copyText };
})();

if (typeof module !== 'undefined' && module.exports) {
    module.exports = CopyToClipboard;
}
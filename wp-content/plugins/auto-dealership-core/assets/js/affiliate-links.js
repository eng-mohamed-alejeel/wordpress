(function () {
    'use strict';
    var config = window.adcAffiliateLinksCopy || {};
    document.addEventListener('click', function (event) {
        var button = event.target.closest('[data-copy-affiliate-link]');
        if (!button) { return; }
        var row = button.closest('.adc-affiliate-link-row');
        var input = row ? row.querySelector('[data-affiliate-link-input]') : null;
        if (!input) { return; }
        var text = input.value;
        var done = function () {
            var original = button.textContent;
            button.textContent = config.copied || 'تم نسخ الرابط.';
            button.setAttribute('aria-live', 'polite');
            window.setTimeout(function () { button.textContent = original || config.copy || 'نسخ الرابط'; }, 1800);
        };
        if (navigator.clipboard && window.isSecureContext) {
            navigator.clipboard.writeText(text).then(done).catch(function () { input.focus(); input.select(); button.textContent = config.failed || 'تعذر النسخ تلقائيًا؛ حدّد الرابط وانسخه يدويًا.'; });
        } else {
            input.focus(); input.select();
            try { document.execCommand('copy'); done(); } catch (error) { button.textContent = config.failed || 'تعذر النسخ تلقائيًا؛ حدّد الرابط وانسخه يدويًا.'; }
        }
    });
}());

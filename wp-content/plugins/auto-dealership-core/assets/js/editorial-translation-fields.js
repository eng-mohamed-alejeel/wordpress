(function () {
  'use strict';
  function setLanguage(form, language) {
    form.querySelectorAll('[data-editorial-language-panel]').forEach(function (panel) {
      panel.hidden = panel.getAttribute('data-editorial-language-panel') !== language;
    });
    form.querySelectorAll('[data-editorial-language]').forEach(function (button) {
      var selected = button.getAttribute('data-editorial-language') === language;
      button.classList.toggle('button-primary', selected);
      button.setAttribute('aria-selected', selected ? 'true' : 'false');
    });
  }
  document.addEventListener('click', function (event) {
    var button = event.target.closest('[data-editorial-language]');
    if (!button) return;
    var form = button.closest('form') || button.closest('.adc-offer-publishing');
    if (!form) return;
    event.preventDefault();
    setLanguage(form, button.getAttribute('data-editorial-language'));
  });
  document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('.adc-publishing-form').forEach(function (form) {
      var primary = form.querySelector('.adc-editor-grid main > .adc-panel');
      if (primary && !primary.hasAttribute('data-editorial-language-panel')) primary.setAttribute('data-editorial-language-panel', 'ar');
      setLanguage(form, 'ar');
    });
    document.querySelectorAll('.adc-offer-publishing').forEach(function (root) { setLanguage(root, 'ar'); });
    document.querySelectorAll('[data-editorial-translation-panel]').forEach(function (panel) {
      if (panel.closest('form')) return;
      var form = document.querySelector('.adc-offer-publishing form.adc-publishing-form');
      if (!form) return;
      form.addEventListener('submit', function () {
        panel.querySelectorAll('input[name], textarea[name], select[name]').forEach(function (field) {
          var copy = document.createElement('input');
          copy.type = 'hidden'; copy.name = field.name; copy.value = field.type === 'checkbox' ? (field.checked ? field.value : '') : field.value;
          form.appendChild(copy);
        });
      }, { once: true });
    });
  });
}());

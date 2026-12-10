(function () {
    'use strict';
    var toggle = document.querySelector('[data-document-delete-toggle]');
    var toolbar = document.querySelector('[data-document-delete-actions]');
    var form = document.getElementById('document-delete-form');
    if (!toggle || !toolbar || !form) return;
    var boxes = Array.prototype.slice.call(document.querySelectorAll('[data-document-select]'));
    var count = toolbar.querySelector('[data-document-delete-count]');
    var confirmButton = toolbar.querySelector('[data-document-delete-confirm]');
    var cancelButton = toolbar.querySelector('[data-document-delete-cancel]');
    var active = false;
    function updateCount() {
        var selected = boxes.filter(function (box) { return box.checked; }).length;
        count.textContent = String(selected);
        confirmButton.disabled = selected === 0;
    }
    function setMode(enabled) {
        active = enabled;
        toggle.setAttribute('aria-pressed', enabled ? 'true' : 'false');
        toggle.setAttribute('aria-label', enabled ? 'Cancelar seleção de documentos' : 'Selecionar documentos para excluir');
        toolbar.hidden = !enabled;
        boxes.forEach(function (box) {
            box.hidden = !enabled;
            if (!enabled) box.checked = false;
        });
        updateCount();
    }
    toggle.addEventListener('click', function () { setMode(!active); });
    cancelButton.addEventListener('click', function () { setMode(false); });
    boxes.forEach(function (box) { box.addEventListener('change', updateCount); });
    form.addEventListener('submit', function (event) {
        var selected = boxes.filter(function (box) { return box.checked; }).length;
        if (selected === 0 || !window.confirm('Excluir permanentemente ' + selected + (selected === 1 ? ' documento selecionado?' : ' documentos selecionados?'))) {
            event.preventDefault();
        }
    });
})();

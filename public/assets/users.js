(function () {
    'use strict';

    var MIN = 6;
    var MAX = 12;

    function evaluate(value) {
        if (value === '') { return { level: 'empty', text: 'Digite a senha' }; }
        if (value.length < MIN || value.length > MAX || /^\s|\s$/.test(value)) {
            return { level: 'invalid', text: 'Fora da política (6 a 12 caracteres, sem espaço nas pontas)' };
        }
        var points = 0;
        if (value.length >= 8) { points++; }
        if (/[a-z]/.test(value) && /[A-Z]/.test(value)) { points++; }
        if (/\d/.test(value)) { points++; }
        if (/[^A-Za-z0-9\s]/.test(value)) { points++; }
        if (points <= 1) { return { level: 'weak', text: 'Fraca' }; }
        if (points === 2) { return { level: 'medium', text: 'Média' }; }
        return { level: 'strong', text: 'Forte' };
    }

    document.querySelectorAll('form[data-password-form]').forEach(function (form) {
        var input = form.querySelector('[data-password-input]');
        var confirm = form.querySelector('[data-password-confirm]');
        var meter = form.querySelector('[data-password-strength]');
        var label = form.querySelector('[data-password-strength-label]');
        var match = form.querySelector('[data-password-match]');
        var toggle = form.querySelector('[data-password-toggle]');
        if (!input || !confirm) { return; }

        function update() {
            var result = evaluate(input.value);
            if (meter) { meter.setAttribute('data-level', result.level); }
            if (label) { label.textContent = result.text; }
            if (!match) { return; }
            if (confirm.value === '') {
                match.textContent = '';
                match.className = 'field-help';
            } else if (confirm.value === input.value) {
                match.textContent = 'As senhas conferem.';
                match.className = 'field-help um-match-ok';
            } else {
                match.textContent = 'As senhas não conferem.';
                match.className = 'field-help um-match-bad';
            }
        }

        input.addEventListener('input', update);
        confirm.addEventListener('input', update);

        if (toggle) {
            toggle.addEventListener('click', function () {
                var show = input.type === 'password';
                input.type = show ? 'text' : 'password';
                confirm.type = show ? 'text' : 'password';
                toggle.textContent = show ? 'Ocultar' : 'Mostrar';
                toggle.setAttribute('aria-pressed', show ? 'true' : 'false');
            });
        }

        form.addEventListener('submit', function (event) {
            if (input.value !== confirm.value) {
                event.preventDefault();
                update();
                confirm.focus();
            }
        });

        update();
    });

    var panel = document.querySelector('[data-permission-matrix]');
    if (panel) {
        var role = document.getElementById('role');
        var reveal = document.querySelector('[data-reveal-secrets]');
        var boxes = Array.prototype.slice.call(panel.querySelectorAll('input[type="checkbox"][data-module]'));
        var presets = {};
        try { presets = JSON.parse(panel.getAttribute('data-presets') || '{}'); } catch (error) { presets = {}; }

        var boxFor = function (module, action) {
            return boxes.filter(function (box) {
                return box.getAttribute('data-module') === module && box.getAttribute('data-action') === action;
            })[0] || null;
        };

        boxes.forEach(function (box) {
            box.addEventListener('change', function () {
                var module = box.getAttribute('data-module');
                var action = box.getAttribute('data-action');
                var view = boxFor(module, 'view');
                if (action === 'view' && !box.checked) {
                    boxes.forEach(function (other) {
                        if (other.getAttribute('data-module') === module) { other.checked = false; }
                    });
                } else if (action !== 'view' && box.checked && view) {
                    view.checked = true;
                }
            });
        });

        if (role) {
            role.addEventListener('change', function () {
                var preset = presets[role.value];
                if (!preset) { return; }
                boxes.forEach(function (box) {
                    var module = box.getAttribute('data-module');
                    var action = box.getAttribute('data-action');
                    box.checked = !!(preset.permissions[module] && preset.permissions[module][action]);
                });
                if (reveal) { reveal.checked = !!preset.reveal; }
            });
        }
    }
})();

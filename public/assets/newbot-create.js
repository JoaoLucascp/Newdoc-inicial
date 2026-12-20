'use strict';
(function () {
    var LIMIT = 50;
    // Logins e usuários são credenciais: enviados exatamente como digitados (sem trim).
    var EXACT_FIELDS = ['login', 'supervisor_login', 'username'];
    var STATUS = { ativo: 'Ativo', inativo: 'Inativo', manutencao: 'Manutenção', pendente: 'Pendente' };
    var template = document.getElementById('nbc-actions');
    if (!template) return;
    var editing = null;

    function fillCell(td, kind, name, values) {
        var value = values[name] || '';
        td.textContent = '';
        if (kind === 'secret') {
            td.textContent = value ? '••••••••' : '—';
            return;
        }
        if (kind === 'status') {
            var status = values.status || '';
            if (!status) { td.textContent = '—'; return; }
            var badge = document.createElement('span');
            badge.className = 'nbi-status nbi-status-' + status.replace(/[^a-z]/g, '');
            badge.appendChild(document.createElement('i'));
            badge.appendChild(document.createTextNode(STATUS[status] || status));
            td.appendChild(badge);
            return;
        }
        if (kind === 'activation') {
            var date = values.activation_date || '';
            if (!date) { td.textContent = '—'; return; }
            var parts = date.split('-');
            var text = parts.length === 3 ? parts[2] + '/' + parts[1] + '/' + parts[0] : date;
            var time = values.activation_time || '';
            td.textContent = time ? text + ' ' + time.slice(0, 5) : text;
            return;
        }
        if (!value) { td.textContent = '—'; return; }
        td.textContent = kind === 'platform' ? value.charAt(0).toUpperCase() + value.slice(1) : value;
    }

    function readValues(row) {
        var values = {};
        row.querySelectorAll('[data-nbc-field]').forEach(function (input) {
            values[input.dataset.nbcField] = input.value;
        });
        return values;
    }

    function writeHidden(row, type, values) {
        var holder = row.querySelector('[data-nbc-hidden]');
        holder.textContent = '';
        Object.keys(values).forEach(function (name) {
            if (values[name] === '') return;
            var input = document.createElement('input');
            input.type = 'hidden';
            input.setAttribute('form', 'nbi-instance-form');
            input.name = 'children[' + type + '][0][' + name + ']';
            input.value = values[name];
            input.dataset.nbcField = name;
            holder.appendChild(input);
        });
    }

    function paintRow(section, row, values) {
        var columns = section.querySelectorAll('thead th[data-nbc-col]');
        columns.forEach(function (th, index) {
            fillCell(row.children[index], th.dataset.kind || 'text', th.dataset.nbcCol, values);
        });
    }

    function refresh(section) {
        var type = section.dataset.nbcSection;
        var rows = section.querySelectorAll('tbody tr[data-nbc-row]');
        rows.forEach(function (row, index) {
            row.querySelectorAll('[data-nbc-field]').forEach(function (input) {
                input.name = 'children[' + type + '][' + index + '][' + input.dataset.nbcField + ']';
            });
        });
        section.querySelector('tr[data-nbc-empty]').hidden = rows.length > 0;
        section.querySelector('[data-nbc-add]').disabled = rows.length >= LIMIT;
    }

    function openDialog(section, row) {
        var type = section.dataset.nbcSection;
        var dialog = document.getElementById('nbc-dialog-' + type);
        var form = dialog.querySelector('form');
        var title = dialog.querySelector('[data-nbc-title]');
        form.reset();
        if (row) {
            var values = readValues(row);
            Array.prototype.forEach.call(form.elements, function (element) {
                if (!element.name || element.type === 'password' || element.tagName === 'BUTTON') return;
                if (Object.prototype.hasOwnProperty.call(values, element.name)) element.value = values[element.name];
            });
        }
        title.textContent = (row ? 'Editar ' : 'Adicionar ') + title.dataset.singular;
        dialog.querySelector('[data-nbc-submit]').textContent = row ? 'Salvar' : 'Adicionar';
        editing = row ? { section: section, row: row } : null;
        if (typeof dialog.showModal === 'function' && !dialog.open) dialog.showModal();
    }

    document.querySelectorAll('[data-nbc-section]').forEach(function (section) {
        section.querySelector('[data-nbc-add]').addEventListener('click', function () {
            openDialog(section, null);
        });
        section.querySelector('[data-nbc-rows]').addEventListener('click', function (event) {
            var button = event.target.closest('button');
            var row = button ? button.closest('tr[data-nbc-row]') : null;
            if (!row) return;
            if (button.hasAttribute('data-nbc-edit')) openDialog(section, row);
            if (button.hasAttribute('data-nbc-remove')) {
                row.remove();
                refresh(section);
            }
        });
        refresh(section);
    });

    document.querySelectorAll('form[data-nbc-form]').forEach(function (form) {
        form.addEventListener('submit', function (event) {
            event.preventDefault();
            var type = form.dataset.nbcForm;
            var section = document.querySelector('[data-nbc-section="' + type + '"]');
            var previous = editing && editing.section === section ? readValues(editing.row) : {};
            var values = {};
            new FormData(form).forEach(function (value, key) {
                if (typeof value !== 'string') return;
                var element = form.elements[key];
                var secret = element && element.type === 'password';
                values[key] = (secret || EXACT_FIELDS.indexOf(key) !== -1) ? value : value.trim();
                if (secret && values[key] === '' && previous[key]) values[key] = previous[key];
            });
            var row = editing && editing.section === section ? editing.row : null;
            if (!row) {
                row = document.createElement('tr');
                row.setAttribute('data-nbc-row', '');
                section.querySelectorAll('thead th[data-nbc-col]').forEach(function () {
                    row.appendChild(document.createElement('td'));
                });
                row.appendChild(template.content.firstElementChild.cloneNode(true));
                section.querySelector('[data-nbc-rows]').appendChild(row);
            }
            writeHidden(row, type, values);
            paintRow(section, row, values);
            refresh(section);
            editing = null;
            form.closest('dialog').close();
        });
    });
})();
'use strict';
(() => {
    if (document.documentElement.dataset.newsicRecordGrid === 'ready') return;
    document.documentElement.dataset.newsicRecordGrid = 'ready';

    const families = [
        {
            panels: '[data-trunks-panel]',
            rows: '#trunk-rows',
            template: '[data-trunk-row-template]',
            add: '[data-trunk-toggle]',
            save: '[data-trunk-save]',
            feedback: '[data-trunk-feedback]',
            rowForm: '[data-trunk-row-form]',
            dirtyKey: 'trunkDirty',
            focus: '[name="pilot_number"]',
            serverFeedback: '#newsic-panel-trunks-networks .alert-error',
            failure: 'Não foi possível salvar todos os troncos. Revise os dados e tente novamente.',
            network: 'Falha de comunicação ao salvar os troncos. Verifique a conexão e tente novamente.',
        },
        {
            panels: '[data-grid-panel]',
            rows: '[data-grid-rows]',
            template: '[data-grid-row-template]',
            add: '[data-grid-toggle]',
            save: '[data-grid-save]',
            feedback: '[data-grid-feedback]',
            rowForm: '[data-grid-row-form]',
            dirtyKey: 'gridDirty',
            focus: 'input:not([type="hidden"]):not([type="checkbox"]), select, textarea',
            serverFeedback: '#newsic-panel-routes-ura .alert-error',
            failure: 'Não foi possível salvar todos os registros. Revise os dados e tente novamente.',
            network: 'Falha de comunicação ao salvar. Verifique a conexão e tente novamente.',
        },
    ];

    const initPanel = (panel, family) => {
        const rows = panel.querySelector(family.rows);
        const template = panel.querySelector(family.template);
        const addButton = panel.querySelector(family.add);
        const saveButton = panel.querySelector(family.save);
        const feedback = panel.querySelector(family.feedback);
        if (!rows || !template || !addButton || !saveButton || !feedback) return;

        let sequence = 0;

        const showFeedback = (message, focus = true) => {
            feedback.textContent = message;
            feedback.hidden = false;
            if (focus) feedback.focus();
        };

        const clearFeedback = () => {
            feedback.hidden = true;
            feedback.textContent = '';
        };

        const markDirty = (event) => {
            const control = event.target;
            const form = control instanceof HTMLElement && 'form' in control ? control.form : null;
            if (form instanceof HTMLFormElement && form.matches(family.rowForm)) {
                form.dataset[family.dirtyKey] = '1';
            }
        };
        panel.addEventListener('input', markDirty);
        panel.addEventListener('change', markDirty);

        const attachRemove = (row) => {
            const cell = row?.firstElementChild;
            if (!cell || cell.childElementCount > 0) return;
            const remove = document.createElement('button');
            remove.type = 'button';
            remove.className = 'icon-button';
            remove.setAttribute('data-record-remove', '');
            remove.setAttribute('aria-label', 'Remover linha nova');
            remove.title = 'Remover linha nova';
            remove.textContent = '×';
            remove.addEventListener('click', () => {
                row.remove();
                clearFeedback();
                if (rows.querySelector('tr') === null) panel.querySelector('.empty-inline')?.removeAttribute('hidden');
                addButton.focus();
            });
            cell.append(remove);
        };
        rows.querySelectorAll('.extension-new-row').forEach(attachRemove);

        const isBlankNewRow = (form) => {
            const row = form.closest('.extension-new-row');
            if (row === null) return false;
            return Array.from(row.querySelectorAll('input, textarea'))
                .filter((control) => control.type !== 'hidden' && control.type !== 'checkbox')
                .every((control) => control.value.trim() === '');
        };

        addButton.addEventListener('click', () => {
            sequence += 1;
            const rowKey = `${Date.now()}-${sequence}`;
            const fragment = template.content.cloneNode(true);
            fragment.querySelectorAll('[id], [form]').forEach((element) => {
                if (element.id) element.id = element.id.replaceAll('__ROW__', rowKey);
                if (element.hasAttribute('form')) element.setAttribute('form', element.getAttribute('form').replaceAll('__ROW__', rowKey));
            });
            const newRow = fragment.querySelector('tr');
            rows.append(fragment);
            attachRemove(newRow);
            panel.querySelector('.empty-inline')?.setAttribute('hidden', '');
            newRow?.querySelector(family.focus)?.focus();
        });

        saveButton.addEventListener('click', async () => {
            clearFeedback();
            const forms = Array.from(panel.querySelectorAll(family.rowForm)).filter((form) => {
                if (form.dataset.recordSaved === '1') return false;
                return form.dataset[family.dirtyKey] === '1' || form.closest('.extension-new-row') !== null;
            });
            if (forms.length === 0) {
                showFeedback('Nenhuma alteração para salvar.');
                return;
            }
            if (forms.some((form) => !form.reportValidity())) return;
            const blankForm = forms.find(isBlankNewRow);
            if (blankForm) {
                showFeedback('Preencha ou remova a linha nova em branco antes de salvar.', false);
                blankForm.closest('tr')?.querySelector(family.focus)?.focus();
                return;
            }

            saveButton.disabled = true;
            addButton.disabled = true;
            try {
                for (const form of forms) {
                    const response = await fetch(form.getAttribute('action') || '', {
                        method: 'POST',
                        body: new FormData(form),
                        credentials: 'same-origin',
                        cache: 'no-store',
                        redirect: 'manual',
                    });
                    if (response.type === 'opaqueredirect') {
                        form.dataset[family.dirtyKey] = '';
                        if (form.closest('.extension-new-row') !== null) form.dataset.recordSaved = '1';
                        continue;
                    }
                    const responseDocument = new DOMParser().parseFromString(await response.text(), 'text/html');
                    const serverFeedback = responseDocument.querySelector(family.serverFeedback);
                    showFeedback(serverFeedback?.textContent.trim().replace(/\s+/g, ' ') || family.failure);
                    return;
                }
                window.location.reload();
            } catch (error) {
                showFeedback(family.network);
                console.error(error);
            } finally {
                saveButton.disabled = false;
                addButton.disabled = false;
            }
        });
    };

    families.forEach((family) => {
        document.querySelectorAll(family.panels).forEach((panel) => initPanel(panel, family));
    });
})();

'use strict';

(() => {
    const dialogs = new Map();
    document.querySelectorAll('[data-company-dialog]').forEach((dialog) => {
        const key = dialog.dataset.companyDialog;
        dialogs.set(key, dialog);
    });

    document.querySelectorAll('[data-company-dialog-open]').forEach((button) => {
        button.addEventListener('click', () => {
            const dialog = dialogs.get(button.dataset.companyDialogOpen);
            if (!dialog) return;
            dialog.dataset.opener = button.dataset.companyDialogOpen;
            if (typeof dialog.showModal === 'function') dialog.showModal();
            else dialog.setAttribute('open', '');
        });
    });

    dialogs.forEach((dialog) => {
        const close = () => {
            if (typeof dialog.close === 'function' && dialog.open) dialog.close();
            else dialog.removeAttribute('open');
            const opener = document.querySelector('[data-company-dialog-open="' + dialog.dataset.companyDialog + '"]');
            opener?.focus();
        };
        dialog.querySelectorAll('[data-company-dialog-close]').forEach((button) => button.addEventListener('click', close));
        dialog.addEventListener('click', (event) => {
            if (event.target === dialog && typeof dialog.close === 'function') close();
        });
        dialog.addEventListener('close', () => {
            const opener = document.querySelector('[data-company-dialog-open="' + dialog.dataset.companyDialog + '"]');
            opener?.focus();
        });
    });

    ['import', 'export'].forEach((kind) => {
        const dialog = dialogs.get(kind);
        if (!dialog) return;
        const master = dialog.querySelector('[data-company-select-all="' + kind + '"]');
        const sections = Array.from(dialog.querySelectorAll('[data-company-section="' + kind + '"]'));
        const syncMaster = () => {
            if (!master) return;
            const checked = sections.filter((input) => input.checked).length;
            master.checked = sections.length > 0 && checked === sections.length;
            master.indeterminate = checked > 0 && checked < sections.length;
        };
        master?.addEventListener('change', () => {
            sections.forEach((input) => { input.checked = master.checked; });
            master.indeterminate = false;
        });
        sections.forEach((input) => input.addEventListener('change', syncMaster));
        syncMaster();
    });

    const exportForm = document.querySelector('[data-company-export-form]');
    if (!exportForm) return;
    const status = exportForm.querySelector('[data-company-export-status]');
    const sectionInputs = Array.from(exportForm.querySelectorAll('[data-company-section="export"]'));
    const normalSubmit = () => HTMLFormElement.prototype.submit.call(exportForm);

    exportForm.addEventListener('submit', async (event) => {
        const selected = sectionInputs.filter((input) => input.checked);
        if (selected.length === 0) {
            event.preventDefault();
            if (status) status.textContent = 'Selecione ao menos uma seção para exportar.';
            sectionInputs[0]?.focus();
            return;
        }
        if (!window.isSecureContext || typeof window.showSaveFilePicker !== 'function') {
            return;
        }

        event.preventDefault();
        if (exportForm.dataset.busy === '1') return;
        exportForm.dataset.busy = '1';
        const submitButton = exportForm.querySelector('button[type="submit"]');
        if (submitButton) submitButton.disabled = true;
        if (status) status.textContent = 'Escolha onde salvar a planilha…';

        let writable = null;
        try {
            // A chamada ocorre diretamente no evento de envio para preservar a ativação do usuário.
            const handle = await window.showSaveFilePicker({
                suggestedName: exportForm.dataset.filename || 'empresa-newdoc.xlsx',
                types: [{
                    description: 'Planilha Excel (.xlsx)',
                    accept: {
                        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet': ['.xlsx'],
                    },
                }],
            });
            if (status) status.textContent = 'Gerando a planilha…';
            const response = await fetch(exportForm.action, {
                method: 'POST',
                body: new FormData(exportForm),
                credentials: 'same-origin',
                cache: 'no-store',
                redirect: 'follow',
            });
            const contentType = (response.headers.get('Content-Type') || '').toLowerCase();
            if (!response.ok || !contentType.includes('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')) {
                throw new Error('O servidor não retornou um XLSX válido.');
            }
            writable = await handle.createWritable();
            await writable.write(await response.blob());
            await writable.close();
            writable = null;
            if (status) status.textContent = 'Arquivo salvo no local escolhido.';
        } catch (error) {
            try { await writable?.abort(); } catch { /* arquivo parcial é descartado pelo navegador */ }
            if (error && error.name === 'AbortError') {
                if (status) status.textContent = 'Salvamento cancelado.';
                return;
            }
            // Se a API falhar, o endpoint autenticado mantém o download HTTP padrão.
            if (status) status.textContent = 'Usando o download normal do navegador…';
            normalSubmit();
        } finally {
            exportForm.dataset.busy = '0';
            if (submitButton) submitButton.disabled = false;
        }
    });
})();

'use strict';
(() => {
    const panel = document.querySelector('[data-trunks-panel]');
    const rows = panel?.querySelector('#trunk-rows');
    const template = panel?.querySelector('[data-trunk-row-template]');
    const addButton = panel?.querySelector('[data-trunk-toggle]');
    const saveButton = panel?.querySelector('[data-trunk-save]');
    const feedback = panel?.querySelector('[data-trunk-feedback]');
    if (!panel || !rows || !template || !addButton || !saveButton || !feedback) return;

    let sequence = 0;

    const showFeedback = (message) => {
        feedback.textContent = message;
        feedback.hidden = false;
        feedback.focus();
    };

    const markDirty = (event) => {
        const control = event.target;
        const form = control instanceof HTMLElement && 'form' in control ? control.form : null;
        if (form instanceof HTMLFormElement && form.matches('[data-trunk-row-form]')) {
            form.dataset.trunkDirty = '1';
        }
    };
    panel.addEventListener('input', markDirty);
    panel.addEventListener('change', markDirty);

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
        panel.querySelector('.empty-inline')?.setAttribute('hidden', '');
        newRow?.querySelector('[name="pilot_number"]')?.focus();
    });

    saveButton.addEventListener('click', async () => {
        feedback.hidden = true;
        feedback.textContent = '';
        const forms = Array.from(panel.querySelectorAll('[data-trunk-row-form]')).filter((form) => {
            if (form.dataset.trunkSaved === '1') return false;
            return form.dataset.trunkDirty === '1' || form.closest('.extension-new-row') !== null;
        });
        if (forms.length === 0) {
            showFeedback('Nenhuma alteração para salvar.');
            return;
        }
        if (forms.some((form) => !form.reportValidity())) return;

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
                    form.dataset.trunkDirty = '';
                    if (form.closest('.extension-new-row') !== null) form.dataset.trunkSaved = '1';
                    continue;
                }
                const responseDocument = new DOMParser().parseFromString(await response.text(), 'text/html');
                const serverFeedback = responseDocument.querySelector('#newsic-panel-trunks-networks .alert-error');
                showFeedback(
                    serverFeedback?.textContent.trim().replace(/\s+/g, ' ')
                    || 'Não foi possível salvar todos os troncos. Revise os dados e tente novamente.'
                );
                return;
            }
            window.location.reload();
        } catch (error) {
            showFeedback('Falha de comunicação ao salvar os troncos. Verifique a conexão e tente novamente.');
            console.error(error);
        } finally {
            saveButton.disabled = false;
            addButton.disabled = false;
        }
    });
})();

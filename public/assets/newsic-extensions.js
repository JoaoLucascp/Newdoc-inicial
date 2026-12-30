'use strict';
document.addEventListener('click', async (event) => {
    const addButton = event.target.closest('[data-extension-toggle]');
    if (addButton) {
        const template = document.querySelector('[data-extension-row-template]');
        const rows = document.getElementById('extension-rows');
        if (!template || !rows) return;
        const rowKey = `${Date.now()}-${rows.querySelectorAll('.extension-new-row').length + 1}`;
        const fragment = template.content.cloneNode(true);
        fragment.querySelectorAll('[id], [form]').forEach((element) => {
            if (element.id) element.id = element.id.replaceAll('__ROW__', rowKey);
            if (element.hasAttribute('form')) element.setAttribute('form', element.getAttribute('form').replaceAll('__ROW__', rowKey));
        });
        const newRow = fragment.querySelector('.extension-new-row');
        rows.append(fragment);
        newRow?.querySelector('[name="extension_number"]')?.focus();
        return;
    }

    const saveButton = event.target.closest('[data-extension-save]');
    if (!saveButton) return;

    const panel = saveButton.closest('.extensions-panel');
    const forms = Array.from(panel.querySelectorAll('[data-extension-row-form]'));
    const feedback = panel.querySelector('[data-extension-feedback]');
    if (!forms.length) return;
    if (forms.some((form) => !form.reportValidity())) return;

    const addControl = panel.querySelector('[data-extension-toggle]');
    saveButton.disabled = true;
    addControl.disabled = true;
    feedback.hidden = true;
    feedback.textContent = '';
    try {
        for (const form of forms) {
            const response = await fetch(form.action, {
                method: 'POST',
                body: new FormData(form),
                credentials: 'same-origin',
            });
            const responseUrl = new URL(response.url);
            if (!response.ok || responseUrl.pathname !== window.location.pathname) {
                const responseDocument = new DOMParser().parseFromString(await response.text(), 'text/html');
                const serverFeedback = responseDocument.querySelector('#newsic-panel-extensions .alert-error');
                feedback.textContent = serverFeedback?.textContent.trim()
                    || 'Não foi possível salvar todos os ramais. Revise os dados e tente novamente.';
                feedback.hidden = false;
                feedback.focus();
                return;
            }
        }
        window.location.reload();
    } catch (error) {
        feedback.textContent = 'Falha de comunicação ao salvar os ramais. Verifique a conexão e tente novamente.';
        feedback.hidden = false;
        feedback.focus();
        console.error(error);
    } finally {
        saveButton.disabled = false;
        addControl.disabled = false;
    }
});

document.addEventListener('change', (event) => {
    const input = event.target;
    if (!(input instanceof HTMLInputElement) || !input.matches('[data-extension-flag]')) return;
    const badge = input.closest('.extension-inline-flag');
    const value = badge?.querySelector('[data-extension-flag-value]');
    if (!badge || !value) return;
    badge.classList.toggle('status-ativo', input.checked);
    badge.classList.toggle('status-muted', !input.checked);
    value.textContent = input.checked ? 'Sim' : 'Não';
});

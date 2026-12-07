'use strict';
(() => {
    const panel = document.querySelector('[data-networks-panel]');
    const saveButton = panel?.querySelector('[data-network-save]');
    const feedback = panel?.querySelector('[data-network-feedback]');
    if (!panel || !saveButton || !feedback) return;

    const showFeedback = (message) => {
        feedback.textContent = message;
        feedback.hidden = false;
        feedback.focus();
    };

    const markDirty = (event) => {
        const control = event.target;
        const form = control instanceof HTMLElement && 'form' in control ? control.form : null;
        if (form instanceof HTMLFormElement && form.matches('[data-network-row-form]')) {
            form.dataset.networkDirty = '1';
        }
    };
    panel.addEventListener('input', markDirty);
    panel.addEventListener('change', markDirty);

    saveButton.addEventListener('click', async () => {
        feedback.hidden = true;
        feedback.textContent = '';
        const forms = Array.from(panel.querySelectorAll('[data-network-row-form]'))
            .filter((form) => form.dataset.networkSaved !== '1' && form.dataset.networkDirty === '1');
        if (forms.length === 0) {
            showFeedback('Nenhuma alteração para salvar.');
            return;
        }
        if (forms.some((form) => !form.reportValidity())) return;

        saveButton.disabled = true;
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
                    form.dataset.networkDirty = '';
                    if (form.closest('[data-network-new]') !== null) form.dataset.networkSaved = '1';
                    continue;
                }
                const responseDocument = new DOMParser().parseFromString(await response.text(), 'text/html');
                const serverFeedback = responseDocument.querySelector('#newsic-panel-trunks-networks .alert-error');
                showFeedback(
                    serverFeedback?.textContent.trim().replace(/\s+/g, ' ')
                    || 'Não foi possível salvar todas as redes. Revise os dados e tente novamente.'
                );
                return;
            }
            window.location.reload();
        } catch (error) {
            showFeedback('Falha de comunicação ao salvar as redes. Verifique a conexão e tente novamente.');
            console.error(error);
        } finally {
            saveButton.disabled = false;
        }
    });
})();

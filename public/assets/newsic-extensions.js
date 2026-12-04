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

(() => {
    const instanceMatch = window.location.pathname.match(/^\/newsic\/([1-9][0-9]*)$/);
    const trigger = document.querySelector('[data-extension-batch-open]');
    if (!instanceMatch || !trigger) return;

    const batchUrl = new URL(trigger.dataset.batchUrl || '', window.location.origin);
    const expectedPath = `/newsic/${instanceMatch[1]}/ramais/lote`;
    if (batchUrl.origin !== window.location.origin || batchUrl.pathname !== expectedPath) return;

    if (typeof HTMLDialogElement === 'undefined' || typeof HTMLDialogElement.prototype.showModal !== 'function') {
        trigger.addEventListener('click', () => window.location.assign(batchUrl));
        return;
    }

    const dialog = document.createElement('dialog');
    dialog.className = 'newsic-extension-batch-dialog';
    dialog.setAttribute('aria-labelledby', 'newsic-extension-batch-title');
    const header = document.createElement('div');
    header.className = 'newsic-extension-batch-dialog-heading';
    const title = document.createElement('h2');
    title.id = 'newsic-extension-batch-title';
    title.textContent = 'Cadastrar lote de ramais';
    const closeButton = document.createElement('button');
    closeButton.type = 'button';
    closeButton.className = 'button button-secondary';
    closeButton.textContent = 'Fechar';
    header.append(title, closeButton);
    const status = document.createElement('p');
    status.className = 'newsic-extension-batch-dialog-status';
    status.setAttribute('role', 'status');
    status.setAttribute('aria-live', 'polite');
    const content = document.createElement('div');
    content.className = 'newsic-extension-batch-dialog-content';
    dialog.append(header, status, content);
    document.body.append(dialog);

    const instancePath = `/newsic/${instanceMatch[1]}`;
    let loadingController = null;
    let busy = false;

    const copyElement = (page, selector) => {
        const element = page.querySelector(selector);
        if (!element) return null;
        const copy = document.importNode(element, true);
        copy.querySelectorAll('script, iframe, object, embed').forEach((node) => node.remove());
        return copy;
    };

    const renderInitialPage = (page) => {
        const heading = copyElement(page, '[data-batch-heading]');
        const notice = copyElement(page, '[data-batch-notice]');
        const upload = copyElement(page, '[data-batch-upload-panel]');
        if (!heading || !notice || !upload) return false;
        heading.querySelector('.back-link')?.remove();
        heading.querySelector('.eyebrow')?.remove();
        heading.querySelector('h1')?.remove();
        content.replaceChildren(heading);
        const error = copyElement(page, '[data-batch-error]');
        if (error) content.append(error);
        content.append(notice, upload);
        const preview = copyElement(page, '[data-batch-preview-panel]');
        if (preview) content.append(preview);
        return true;
    };

    const renderSubmissionState = (page) => {
        if (!page.querySelector('[data-batch-upload-panel]')) return false;
        content.querySelector('[data-batch-error]')?.remove();
        content.querySelector('[data-batch-preview-panel]')?.remove();
        const error = copyElement(page, '[data-batch-error]');
        const preview = copyElement(page, '[data-batch-preview-panel]');
        if (error) {
            const notice = content.querySelector('[data-batch-notice]');
            content.insertBefore(error, notice);
        }
        if (preview) content.append(preview);
        status.textContent = error
            ? error.textContent.trim()
            : preview
                ? 'Prévia gerada. Confira os ramais antes de confirmar a importação.'
                : 'A prévia não está mais disponível. Selecione o CSV novamente para continuar.';
        return true;
    };

    const showModalError = (message) => {
        status.textContent = message;
        content.querySelector('[data-batch-error]')?.focus();
    };

    closeButton.addEventListener('click', () => {
        if (!busy) dialog.close();
    });
    dialog.addEventListener('cancel', (event) => {
        if (busy) event.preventDefault();
    });
    dialog.addEventListener('click', (event) => {
        if (event.target === dialog && !busy) dialog.close();
    });
    dialog.addEventListener('close', () => {
        loadingController?.abort();
        loadingController = null;
        content.replaceChildren();
        status.textContent = '';
        document.body.classList.remove('newsic-extension-batch-open');
        trigger.focus();
    });

    trigger.addEventListener('click', async (event) => {
        event.preventDefault();
        if (dialog.open) return;
        document.body.classList.add('newsic-extension-batch-open');
        status.textContent = 'Carregando o formulário de importação…';
        dialog.showModal();
        loadingController = new AbortController();
        const controller = loadingController;
        try {
            const response = await fetch(batchUrl, {
                credentials: 'same-origin',
                cache: 'no-store',
                redirect: 'error',
                signal: controller.signal,
            });
            if (!response.ok) throw new Error();
            const page = new DOMParser().parseFromString(await response.text(), 'text/html');
            if (controller.signal.aborted || !dialog.open) return;
            if (!renderInitialPage(page)) throw new Error();
            status.textContent = '';
        } catch {
            if (!controller.signal.aborted) {
                showModalError('Não foi possível carregar o cadastro em lote. Feche e tente novamente ou atualize a página.');
            }
        } finally {
            if (loadingController === controller) loadingController = null;
        }
    });

    document.addEventListener('submit', async (event) => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement) || !dialog.contains(form)) return;
        event.preventDefault();
        if (!form.matches('[data-batch-upload-form], [data-batch-confirm-form], [data-batch-cancel-form]')) return;
        if (busy || !form.reportValidity()) return;

        let action = null;
        try {
            action = new URL(form.getAttribute('action') || '', window.location.origin);
        } catch {
            action = null;
        }
        const method = (form.getAttribute('method') || 'get').toLowerCase();
        if (!action || action.origin !== window.location.origin
            || action.pathname !== expectedPath || method !== 'post') {
            showModalError('O endereço do formulário não é válido. Atualize a página e tente novamente.');
            return;
        }
        // ... restante igual (busy, fetch, renderSubmissionState)
    }, true);

        busy = true;
        closeButton.disabled = true;
        content.setAttribute('aria-busy', 'true');
        const submitButtons = Array.from(content.querySelectorAll('button[type="submit"]'));
        submitButtons.forEach((button) => { button.disabled = true; });
        status.textContent = form.matches('[data-batch-upload-form]')
            ? 'Enviando CSV e preparando a prévia…'
            : form.matches('[data-batch-confirm-form]')
                ? 'Importando ramais…'
                : 'Descartando a prévia…';
        try {
            const response = await fetch(action, {
                method: 'POST',
                body: new FormData(form),
                credentials: 'same-origin',
                cache: 'no-store',
            });
            const responseUrl = new URL(response.url);
            if (response.redirected && responseUrl.pathname === instancePath) {
                dialog.close();
                window.location.reload();
                return;
            }
            const page = new DOMParser().parseFromString(await response.text(), 'text/html');
            if (responseUrl.pathname !== expectedPath || !renderSubmissionState(page)) {
                showModalError('Não foi possível concluir o lote. O formulário e o arquivo selecionado foram mantidos; revise e tente novamente.');
            } else if (!response.ok && !page.querySelector('[data-batch-error]')) {
                showModalError('Não foi possível processar o lote. Verifique sua sessão e tente novamente.');
            }
        } catch {
            showModalError('Falha de comunicação ao processar o lote. O arquivo selecionado foi mantido; verifique a conexão e tente novamente.');
        } finally {
            busy = false;
            closeButton.disabled = false;
            content.removeAttribute('aria-busy');
            content.querySelectorAll('button[type="submit"]').forEach((button) => { button.disabled = false; });
        }
    });
})();

'use strict';
(() => {
    if (document.documentElement.dataset.newsicRecordDelete === 'ready') return;
    document.documentElement.dataset.newsicRecordDelete = 'ready';

    const families = [
        {
            panels: '[data-trunks-panel]',
            form: '[data-trunk-delete-form]',
            selectAll: '[data-trunk-select-all]',
            box: '[data-trunk-select]',
            status: '[data-trunk-selection-status]',
            endpoint: /^\/newsic\/[1-9][0-9]*\/troncos\/excluir$/,
            titleId: () => 'newsic-trunk-delete-title',
            texts: () => ({
                title: 'Confirmar exclusão de troncos',
                confirm: 'Entendo e confirmo a exclusão definitiva dos troncos listados.',
                checking: 'Conferindo os troncos selecionados...',
                count: (total) => total + ' tronco(s). Confira a lista antes de confirmar.',
                expired: 'Confirmação expirada. Feche e selecione os troncos novamente.',
                row: (row) => 'Tronco ' + row.pilot_number + ' · ID ' + row.id,
            }),
        },
        {
            panels: '[data-grid-panel]',
            form: '[data-grid-delete-form]',
            selectAll: '[data-grid-select-all]',
            box: '[data-grid-select]',
            status: '[data-grid-selection-status]',
            endpoint: /^\/newsic\/[1-9][0-9]*\/(direcionamentos|ura)\/excluir$/,
            titleId: (panel) => 'newsic-grid-delete-title-' + (panel.dataset.gridPanel || 'grid'),
            texts: (panel) => {
                const plural = panel.dataset.gridPlural || 'registros';
                return {
                    title: 'Confirmar exclusão de ' + plural,
                    confirm: 'Entendo e confirmo a exclusão definitiva dos registros listados (' + plural + ').',
                    checking: 'Conferindo os registros selecionados...',
                    count: (total) => total + ' registro(s). Confira a lista antes de confirmar.',
                    expired: 'Confirmação expirada. Feche e selecione os registros novamente.',
                    row: (row) => (row.label || 'Sem identificação') + ' · ID ' + row.id,
                };
            },
        },
    ];

    const initPanel = (panel, family) => {
        const form = panel.querySelector(family.form);
        if (!form) return;
        const texts = family.texts(panel);
        const all = panel.querySelector(family.selectAll);
        const button = form.querySelector('button[type="submit"]');
        const status = form.querySelector(family.status);
        const boxes = () => Array.from(panel.querySelectorAll(family.box));
        let busy = false;
        const update = () => {
            const list = boxes();
            const count = list.filter((box) => box.checked).length;
            if (button) button.disabled = busy || count === 0 || count > 500;
            if (status) {
                status.textContent = count + ' selecionado(s)' + (count > 500 ? ' — máximo 500 por exclusão' : '');
                status.hidden = count === 0;
            }
            if (all) {
                all.checked = list.length > 0 && count === list.length;
                all.indeterminate = count > 0 && count < list.length;
            }
            return count;
        };
        all?.addEventListener('change', () => { boxes().forEach((box) => { box.checked = all.checked; }); update(); });
        panel.addEventListener('change', (event) => {
            if (event.target instanceof HTMLElement && event.target.matches(family.box)) update();
        });
        window.addEventListener('pageshow', update);
        update();
        if (typeof HTMLDialogElement === 'undefined' || typeof HTMLDialogElement.prototype.showModal !== 'function') {
            form.addEventListener('submit', (event) => { event.preventDefault(); });
            return;
        }
        if (!document.querySelector('[data-newsic-delete-style]')) {
            const link = document.createElement('link');
            link.rel = 'stylesheet';
            link.href = '/assets/newsic-delete-modal.css?v=1';
            link.setAttribute('data-newsic-delete-style', '');
            document.head.append(link);
        }
        const titleId = family.titleId(panel);
        const dialog = document.createElement('dialog');
        dialog.className = 'newsic-delete-modal';
        dialog.setAttribute('aria-labelledby', titleId);
        dialog.innerHTML = '<div class="panel-heading"><h2></h2><button type="button" class="icon-button" data-modal-close aria-label="Fechar confirmação">×</button></div><div class="modal-content"><p class="modal-context"></p><p class="notice notice-warning">A exclusão é definitiva e remove os registros do NewDOC, não do equipamento Newsic. A recuperação dependerá de backup anterior.</p><p data-modal-message role="status" aria-live="polite"></p><ul class="modal-list" hidden></ul><form><label class="checkbox-label"><input type="checkbox" required> <span data-confirm-label></span></label><div class="modal-actions"><button type="button" class="button button-quiet" data-modal-close>Cancelar</button><button type="submit" class="button button-danger" disabled>Excluir definitivamente</button></div></form></div>';
        const heading = dialog.querySelector('h2');
        heading.id = titleId;
        heading.textContent = texts.title;
        dialog.querySelector('[data-confirm-label]').textContent = texts.confirm;
        document.body.append(dialog);
        const context = dialog.querySelector('.modal-context');
        const list = dialog.querySelector('.modal-list');
        const message = dialog.querySelector('[data-modal-message]');
        const confirmForm = dialog.querySelector('form');
        const checkbox = confirmForm.querySelector('input');
        const confirmButton = confirmForm.querySelector('button[type="submit"]');
        const closers = Array.from(dialog.querySelectorAll('[data-modal-close]'));
        const csrf = form.querySelector('input[name="_csrf"]')?.value;
        const endpoint = new URL(form.getAttribute('action') || '', location.origin);
        let token = '', controller = null, committing = false, expiryTimer = null, version = 0;
        const request = async (body, signal) => {
            if (!csrf || endpoint.origin !== location.origin || !family.endpoint.test(endpoint.pathname)) {
                throw new Error('Sessão ou endereço inválido. Atualize a página.');
            }
            const response = await fetch(endpoint, {
                method: 'POST', credentials: 'same-origin', cache: 'no-store', redirect: 'error',
                headers: { Accept: 'application/json' }, body, signal,
            });
            if (!response.headers.get('content-type')?.includes('application/json')) {
                throw new Error('Resposta indisponível (HTTP ' + response.status + '). Verifique sua sessão e atualize a lista.');
            }
            const data = await response.json();
            if (!response.ok || data.success !== true) {
                throw new Error(typeof data.error === 'string' ? data.error : 'Não foi possível concluir a solicitação.');
            }
            return data;
        };
        const close = () => { if (!committing) dialog.close(); };
        closers.forEach((control) => control.addEventListener('click', close));
        dialog.addEventListener('cancel', (event) => { if (committing) event.preventDefault(); });
        dialog.addEventListener('close', () => {
            version++;
            controller?.abort();
            controller = null;
            clearTimeout(expiryTimer);
            const oldToken = token;
            token = '';
            checkbox.checked = false;
            confirmButton.disabled = true;
            list.replaceChildren();
            list.hidden = true;
            context.textContent = '';
            message.textContent = '';
            busy = false;
            update();
            button?.focus();
            if (oldToken) {
                const body = new URLSearchParams({ _csrf: csrf, action: 'cancel', draft_token: oldToken });
                void request(body).catch(() => {});
            }
        });
        form.addEventListener('submit', async (event) => {
            event.preventDefault();
            const count = update();
            if (busy || !count || count > 500) return;
            const body = new FormData(form);
            const currentVersion = ++version;
            busy = true;
            update();
            checkbox.checked = false;
            checkbox.disabled = true;
            confirmButton.disabled = true;
            token = '';
            list.replaceChildren();
            list.hidden = true;
            context.textContent = '';
            message.textContent = texts.checking;
            controller = new AbortController();
            dialog.showModal();
            closers[0]?.focus();
            try {
                const data = await request(body, controller.signal);
                if (currentVersion !== version || !dialog.open) return;
                if (!Array.isArray(data.rows) || !data.rows.length || typeof data.token !== 'string' || !data.instance || !Number.isFinite(data.expires)) {
                    throw new Error('Prévia inválida. Feche e tente novamente.');
                }
                token = data.token;
                context.textContent = 'Empresa: ' + data.instance.company_name + ' (#' + data.instance.company_id + ') · Servidor: ' + data.instance.server_name + ' (#' + data.instance.id + ')';
                message.textContent = texts.count(data.rows.length);
                data.rows.forEach((row) => {
                    const item = document.createElement('li');
                    item.textContent = texts.row(row);
                    list.append(item);
                });
                list.hidden = false;
                checkbox.disabled = false;
                expiryTimer = setTimeout(() => {
                    token = '';
                    confirmButton.disabled = true;
                    checkbox.disabled = true;
                    message.textContent = texts.expired;
                }, Math.max(0, data.expires * 1000 - Date.now()));
            } catch (error) {
                if (currentVersion === version && dialog.open) {
                    message.textContent = error instanceof Error ? error.message : 'Não foi possível preparar a exclusão.';
                }
            }
        });
        checkbox.addEventListener('change', () => { confirmButton.disabled = !token || !checkbox.checked || committing; });
        confirmForm.addEventListener('submit', async (event) => {
            event.preventDefault();
            if (!token || !checkbox.checked || committing) return;
            committing = true;
            confirmButton.disabled = true;
            checkbox.disabled = true;
            closers.forEach((control) => { control.disabled = true; });
            clearTimeout(expiryTimer);
            const providedToken = token;
            token = '';
            message.textContent = 'Processando exclusão...';
            try {
                await request(new URLSearchParams({ _csrf: csrf, action: 'confirm', draft_token: providedToken, confirm_delete: '1' }));
                committing = false;
                closers.forEach((control) => { control.disabled = false; });
                dialog.close();
                location.reload();
            } catch {
                message.textContent = 'Não foi possível confirmar o resultado. Feche e atualize a lista antes de tentar novamente.';
                committing = false;
                closers.forEach((control) => { control.disabled = false; });
            }
        });
        window.addEventListener('pagehide', () => { if (!committing) controller?.abort(); });
    };

    families.forEach((family) => {
        document.querySelectorAll(family.panels).forEach((panel) => initPanel(panel, family));
    });
})();

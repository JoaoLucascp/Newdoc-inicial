'use strict';
document.querySelectorAll('[data-sidebar-toggle]').forEach((toggle) => {
    toggle.addEventListener('click', () => {
        const sidebar = document.getElementById('sidebar');
        const isOpen = sidebar.classList.toggle('is-open');
        document.body.classList.toggle('sidebar-open', isOpen);
        document.querySelectorAll('[data-sidebar-toggle][aria-controls="sidebar"]').forEach((button) => button.setAttribute('aria-expanded', String(isOpen)));
    });
});
const readSidebarPreference = (key, fallback) => {
    try {
        return localStorage.getItem(key) ?? fallback;
    } catch (error) {
        console.warn('Não foi possível ler a preferência da barra lateral.', error);
        return fallback;
    }
};
const writeSidebarPreference = (key, value) => {
    try {
        localStorage.setItem(key, value);
    } catch (error) {
        console.warn('Não foi possível salvar a preferência da barra lateral.', error);
    }
};
(() => {
    const shell = document.querySelector('.app-shell');
    const sidebar = document.getElementById('sidebar');
    const collapseButton = document.querySelector('[data-sidebar-collapse]');
    if (!shell || !sidebar || !(collapseButton instanceof HTMLButtonElement)) return;

    const modeKey = 'newdoc-sidebar-mode';
    const collapsedKey = 'newdoc-sidebar-collapsed';
    let mode = readSidebarPreference(modeKey, 'manual');
    if (mode !== 'auto' && mode !== 'manual') mode = 'manual';
    let manuallyCollapsed = readSidebarPreference(collapsedKey, 'false') === 'true';

    const updateSidebar = () => {
        const autoMode = mode === 'auto';
        const collapsed = autoMode || manuallyCollapsed;
        shell.classList.toggle('sidebar-auto', autoMode);
        shell.classList.toggle('sidebar-is-collapsed', collapsed);
        collapseButton.setAttribute('aria-expanded', String(!collapsed));
        collapseButton.setAttribute('aria-label', collapsed ? 'Expandir menu' : 'Recolher menu');
        collapseButton.title = collapsed ? 'Expandir menu' : 'Recolher menu';
    };

    window.addEventListener('newdoc:sidebar-mode-change', (event) => {
        const selectedMode = event.detail && event.detail.mode;
        if (selectedMode !== 'auto' && selectedMode !== 'manual') return;
        mode = selectedMode;
        if (mode === 'manual') manuallyCollapsed = false;
        updateSidebar();
    });
    collapseButton.addEventListener('click', () => {
        if (mode !== 'manual') return;
        manuallyCollapsed = !manuallyCollapsed;
        writeSidebarPreference(collapsedKey, String(manuallyCollapsed));
        updateSidebar();
    });
    sidebar.addEventListener('click', (event) => {
        if (mode !== 'manual' || !manuallyCollapsed || !window.matchMedia('(min-width: 761px)').matches) return;
        if (!(event.target instanceof Element)
            || event.target.closest('a, button, input, select, textarea, [role="button"]')) return;
        manuallyCollapsed = false;
        writeSidebarPreference(collapsedKey, 'false');
        updateSidebar();
    });
    updateSidebar();
})();
(() => {
    const modeButtons = document.querySelectorAll('[data-sidebar-mode]');
    if (modeButtons.length === 0) return;

    const modeKey = 'newdoc-sidebar-mode';
    const collapsedKey = 'newdoc-sidebar-collapsed';
    let mode = readSidebarPreference(modeKey, 'manual');
    if (mode !== 'auto' && mode !== 'manual') mode = 'manual';

    const updateModeButtons = () => {
        modeButtons.forEach((button) => button.setAttribute('aria-pressed', String(button.dataset.sidebarMode === mode)));
    };
    modeButtons.forEach((button) => {
        button.addEventListener('click', (event) => {
            const selectedMode = button.dataset.sidebarMode;
            if (selectedMode !== 'auto' && selectedMode !== 'manual') return;
            mode = selectedMode;
            writeSidebarPreference(modeKey, mode);
            if (mode === 'manual') writeSidebarPreference(collapsedKey, 'false');
            updateModeButtons();
            window.dispatchEvent(new CustomEvent('newdoc:sidebar-mode-change', { detail: { mode } }));
            if (mode === 'auto' && event.detail > 0) button.blur();
        });
    });
    updateModeButtons();
})();
(() => {
    document.querySelectorAll('[data-credential]').forEach((box) => {
        const field = box.closest('.form-field');
        const button = box.querySelector('[data-credential-toggle]');
        const inputId = button?.getAttribute('aria-controls');
        const input = inputId ? document.getElementById(inputId) : null;
        if (!field || !input || !field.contains(input) || !button) return;
        const message = box.nextElementSibling;
        const name = input.name;
        const unchangedValue = input.value;
        const changedInput = field.querySelector(`input[name="${name}_changed"]`);
        let dirty = false, pending = null;
        box.prepend(input);
        input.style.paddingRight = '48px';
        input.placeholder = '********';
        input.setAttribute('aria-description', 'Senha cadastrada. Use o olho para consultar ou digite para substituir.');
        const icons = (open) => {
            button.setAttribute('aria-pressed', String(open));
            button.setAttribute('aria-label', open ? 'Ocultar senha' : 'Mostrar senha');
            button.title = open ? 'Ocultar senha' : 'Mostrar senha';
            box.querySelector('[data-eye-open]').style.display = open ? 'block' : 'none';
            box.querySelector('[data-eye-closed]').style.display = open ? 'none' : 'block';
        };
        const close = () => {
            pending?.abort();
            pending = null;
            input.type = 'password';
            if (!dirty) { input.value = unchangedValue; input.name = name; }
            button.disabled = false;
            icons(false);
        };
        input.addEventListener('input', () => {
            pending?.abort();
            pending = null;
            dirty = true;
            input.name = name;
            if (changedInput) changedInput.value = '1';
            button.disabled = false;
        });
        button.addEventListener('click', async () => {
            if (input.type === 'text') { close(); return; }
            if (dirty) {
                input.type = 'text'; icons(true);
                return;
            }
            if (pending) return;
            const token = box.closest('form')?.querySelector('input[name="_csrf"]')?.value;
            const url = new URL(box.dataset.credentialUrl, location.origin);
            if (!token || url.origin !== location.origin) return;
            const controller = new AbortController();
            pending = controller;
            button.disabled = true;
            if (message) message.textContent = '';
            try {
                const response = await fetch(url, {
                    method: 'POST', credentials: 'same-origin', cache: 'no-store', redirect: 'error',
                    headers: { Accept: 'application/json' },
                    body: new URLSearchParams({ _csrf: token }), signal: controller.signal,
                });
                if (!response.ok) throw new Error();
                const data = await response.json();
                if (controller.signal.aborted || document.hidden || dirty) return;
                if (typeof data.value !== 'string') throw new Error();
                input.removeAttribute('name');
                input.value = data.value;
                data.value = '';
                input.type = 'text';
                icons(true);
            } catch {
                if (!controller.signal.aborted && message) message.textContent = 'Não foi possível consultar a credencial. Verifique sua sessão e tente novamente.';
            } finally {
                if (pending === controller) pending = null;
                button.disabled = false;
            }
        });
    });
})();

(() => {
    const match = location.pathname.match(/^\/newsic\/([1-9][0-9]*)$/);
    if (!match || typeof HTMLDialogElement === 'undefined' || typeof HTMLDialogElement.prototype.showModal !== 'function') return;
    const path = '/newsic/' + match[1] + '/exportar';
    const trigger = Array.from(document.querySelectorAll('a[href]')).find((a) => a.getAttribute('href') === path);
    if (!trigger) return;
    const stylesheet = document.createElement('link');
    stylesheet.rel = 'stylesheet';
    stylesheet.href = '/assets/newsic-export-modal.css';
    document.head.append(stylesheet);
    const dialog = document.createElement('dialog');
    dialog.className = 'newsic-export-dialog';
    dialog.setAttribute('aria-labelledby', 'newsic-export-title');
    const header = document.createElement('div');
    header.className = 'newsic-export-dialog-heading';
    const title = document.createElement('h2');
    title.id = 'newsic-export-title';
    title.textContent = 'Exportar documentação Newsic';
    const close = document.createElement('button');
    close.type = 'button';
    close.className = 'button button-secondary';
    close.textContent = 'Fechar';
    close.autofocus = true;
    header.append(title, close);
    const status = document.createElement('p');
    status.className = 'newsic-export-dialog-status';
    status.setAttribute('role', 'status');
    status.setAttribute('aria-live', 'polite');
    const content = document.createElement('div');
    content.className = 'newsic-export-dialog-content';
    dialog.append(header, status, content);
    document.body.append(dialog);
    let loading = null;
    let busy = false;
    close.addEventListener('click', () => { if (!busy) dialog.close(); });
    dialog.addEventListener('cancel', (event) => { if (busy) event.preventDefault(); });
    dialog.addEventListener('close', () => {
        loading?.abort();
        loading = null;
        content.replaceChildren();
        status.textContent = '';
        document.body.classList.remove('newsic-export-modal-open');
        trigger.focus();
    });
    trigger.addEventListener('click', async (event) => {
        if (event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        event.preventDefault();
        if (dialog.open) return;
        document.body.classList.add('newsic-export-modal-open');
        status.textContent = 'Carregando opções de exportação…';
        dialog.showModal();
        const controller = new AbortController();
        loading = controller;
        try {
            const response = await fetch(path, { credentials: 'same-origin', cache: 'no-store', redirect: 'error', signal: controller.signal });
            if (!response.ok) throw new Error();
            const page = new DOMParser().parseFromString(await response.text(), 'text/html');
            if (controller.signal.aborted || !dialog.open) return;
            const panels = page.querySelectorAll('.page-content > .panel');
            if (panels.length !== 2) throw new Error();
            const subtitle = page.querySelector('.page-subtitle');
            if (subtitle) {
                const label = document.createElement('p');
                label.className = 'page-subtitle';
                label.textContent = subtitle.textContent;
                content.append(label);
            }
            panels.forEach((panel) => {
                const copy = document.importNode(panel, true);
                copy.querySelectorAll('script, iframe, object, embed').forEach((node) => node.remove());
                copy.querySelectorAll('.form-actions a').forEach((node) => node.remove());
                content.append(copy);
            });
            status.textContent = '';
        } catch {
            if (!controller.signal.aborted) status.textContent = 'Não foi possível carregar as opções. Feche e tente novamente. Se a sessão expirou, atualize a página.';
        } finally {
            if (loading === controller) loading = null;
        }
    });
    dialog.addEventListener('submit', async (event) => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement)) return;
        event.preventDefault();
        if (busy || !form.reportValidity()) return;
        const action = new URL(form.action, location.origin);
        if (action.origin !== location.origin || action.pathname !== path || form.method.toLowerCase() !== 'post') return;
        const data = new FormData(form);
        const format = data.get('format');
        if (!['pdf', 'csv'].includes(format)) return;
        if (format === 'csv' && data.get('confirm_secrets') !== '1') return;
        busy = true;
        close.disabled = true;
        const buttons = Array.from(content.querySelectorAll('button[type="submit"]'));
        buttons.forEach((button) => { button.disabled = true; });
        content.setAttribute('aria-busy', 'true');
        status.textContent = 'Gerando arquivo. Aguarde sem fechar esta janela…';
        try {
            const response = await fetch(action, { method: 'POST', body: data, credentials: 'same-origin', cache: 'no-store', redirect: 'error' });
            const type = (response.headers.get('Content-Type') || '').split(';')[0].trim().toLowerCase();
            if (!response.ok || type !== (format === 'pdf' ? 'application/pdf' : 'text/csv')) throw new Error();
            const blob = await response.blob();
            if (blob.size === 0) throw new Error();
            const url = URL.createObjectURL(blob);
            const link = document.createElement('a');
            link.href = url;
            const name = (response.headers.get('Content-Disposition') || '').match(/filename="(newsic-[0-9]+-[0-9-]+\.(?:pdf|csv))"/);
            link.download = name ? name[1] : 'newsic-' + match[1] + '.' + format;
            document.body.append(link);
            link.click();
            link.remove();
            setTimeout(() => URL.revokeObjectURL(url), 60000);
            form.reset();
            status.textContent = 'Arquivo recebido. Download solicitado ao navegador.';
        } catch {
            status.textContent = 'Não foi possível concluir o download. Confira os downloads do navegador antes de tentar novamente. Se a sessão expirou, atualize a página.';
        } finally {
            busy = false;
            close.disabled = false;
            buttons.forEach((button) => { button.disabled = false; });
            content.removeAttribute('aria-busy');
        }
    });
})();


(() => {
    const dialog = document.querySelector('[data-backup-dialog]');
    const openButton = document.querySelector('[data-backup-modal-open]');
    if (dialog && openButton) {
        const closeButtons = dialog.querySelectorAll('[data-backup-modal-close]');
        const open = () => {
            if (typeof dialog.showModal === 'function') dialog.showModal();
            else dialog.setAttribute('open', '');
        };
        const close = () => {
            if (typeof dialog.close === 'function' && dialog.open) dialog.close();
            else dialog.removeAttribute('open');
            openButton.focus();
        };
        openButton.addEventListener('click', open);
        closeButtons.forEach((button) => button.addEventListener('click', close));
        dialog.addEventListener('click', (event) => {
            if (event.target === dialog && typeof dialog.close === 'function') close();
        });
        dialog.addEventListener('cancel', () => openButton.focus());
    }
    document.querySelectorAll('[data-confirm-backup-delete]').forEach((form) => {
        form.addEventListener('submit', (event) => {
            const filename = form.action.split('/').pop() || 'backup selecionado';
            if (!window.confirm('Excluir permanentemente o backup ' + filename + ' e os documentos criptografados associados? Esta ação não pode ser desfeita.')) {
                event.preventDefault();
            }
        });
    });
    document.querySelectorAll('[data-copy-select]').forEach((field) => {
        field.addEventListener('click', () => field.select());
    });
})();


(() => {
    const dialog = document.querySelector('[data-restore-dialog]');
    const openButtons = document.querySelectorAll('[data-restore-open]');
    if (!dialog || openButtons.length === 0) return;

    const form = dialog.querySelector('[data-restore-form]');
    const closeButtons = dialog.querySelectorAll('[data-restore-close]');
    const filenameInput = form?.querySelector('input[name="restore_filename"]');
    const filenameLabel = dialog.querySelector('[data-restore-filename-label]');
    const directoryInput = form?.querySelector('input[name="restore_path"]');
    const confirmationInput = form?.querySelector('input[name="restore_confirmation"]');
    let activeOpenButton = null;

    openButtons.forEach((button) => {
        button.addEventListener('click', () => {
            const filename = button.dataset.restoreFilename || '';
            const directory = button.dataset.restoreDirectory || '';
            if (!filename || !directory || !form || !filenameInput || !directoryInput || !confirmationInput) return;

            activeOpenButton = button;
            filenameInput.value = filename;
            directoryInput.value = directory;
            confirmationInput.value = '';
            if (filenameLabel) filenameLabel.textContent = filename;
            if (typeof dialog.showModal === 'function') dialog.showModal();
            else dialog.setAttribute('open', '');
            confirmationInput.focus();
        });
    });

    const close = () => {
        if (typeof dialog.close === 'function' && dialog.open) dialog.close();
        else dialog.removeAttribute('open');
        activeOpenButton?.focus();
    };
    closeButtons.forEach((button) => button.addEventListener('click', close));
    dialog.addEventListener('click', (event) => {
        if (event.target === dialog && typeof dialog.close === 'function') close();
    });
    dialog.addEventListener('cancel', () => activeOpenButton?.focus());
    form?.addEventListener('submit', (event) => {
        if (confirmationInput?.value !== 'RESTAURAR') {
            event.preventDefault();
            confirmationInput?.setCustomValidity('Digite exatamente RESTAURAR para continuar.');
            confirmationInput?.reportValidity();
            confirmationInput?.addEventListener('input', () => confirmationInput.setCustomValidity(''), { once: true });
        }
    });
})();


(() => {
    const key = 'newdoc-theme';
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
    const normalize = (value) => {
        if (typeof value !== 'string') return null;
        const theme = value.trim().toLowerCase();
        return theme === 'dark' || theme === 'light' ? theme : null;
    };
    const setCookie = (theme) => {
        const secure = location.protocol === 'https:' ? '; Secure' : '';
        document.cookie = key + '=' + encodeURIComponent(theme) + '; Path=/; Max-Age=31536000; SameSite=Lax' + secure;
    };
    const syncControls = (theme) => {
        document.querySelectorAll('[data-theme-choice]').forEach((button) => {
            button.setAttribute('aria-pressed', String(button.dataset.themeChoice === theme));
        });
        document.querySelectorAll('[data-theme-switch]').forEach((toggle) => {
            toggle.setAttribute('aria-checked', String(theme === 'dark'));
            if (toggle instanceof HTMLInputElement) toggle.checked = theme === 'dark';
        });
        document.querySelectorAll('[data-theme-icon]').forEach((icon) => {
            icon.hidden = icon.dataset.themeIcon !== (theme === 'dark' ? 'moon' : 'sun');
        });
    };
    const applyTheme = (theme) => {
        const selected = normalize(theme) || 'light';
        document.documentElement.dataset.theme = selected;
        syncControls(selected);
        return selected;
    };
    const persistTheme = (theme) => {
        const selected = applyTheme(theme);
        try {
            localStorage.setItem(key, selected);
            ['NewDOC-theme', 'newdoc_theme', 'newdocTheme', 'theme'].forEach((oldKey) => localStorage.removeItem(oldKey));
        } catch (error) {
            console.warn('Não foi possível salvar o tema no armazenamento local.', error);
        }
        setCookie(selected);
        if (!csrf) return;
        fetch('/preferencias/tema', {
            method: 'POST',
            credentials: 'same-origin',
            cache: 'no-store',
            keepalive: true,
            headers: { 'Accept': 'application/json', 'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8' },
            body: new URLSearchParams({ _csrf: csrf, theme: selected }).toString()
        }).then((response) => {
            if (!response.ok) throw new Error('HTTP ' + response.status);
            return response.json();
        }).then((data) => {
            if (!data || data.ok !== true || data.theme !== selected) throw new Error('Resposta inválida');
        }).catch((error) => console.warn('Não foi possível sincronizar a preferência de tema com o servidor.', error));
    };
    document.querySelectorAll('[data-theme-choice]').forEach((button) => {
        button.addEventListener('click', () => {
            const theme = normalize(button.dataset.themeChoice);
            if (theme) persistTheme(theme);
        });
    });
    document.querySelectorAll('[data-theme-switch]').forEach((toggle) => {
        if (toggle instanceof HTMLInputElement) {
            toggle.addEventListener('change', () => persistTheme(toggle.checked ? 'dark' : 'light'));
        } else if (toggle.getAttribute('role') === 'switch') {
            toggle.addEventListener('click', () => {
                persistTheme(toggle.getAttribute('aria-checked') === 'true' ? 'light' : 'dark');
            });
        }
    });
    applyTheme(normalize(document.documentElement.dataset.theme) || 'light');
})();

(() => {
    const dialogs = document.querySelectorAll('[data-newvoz-dialog]');
    if (dialogs.length === 0 || typeof HTMLDialogElement === 'undefined') return;

    const openers = document.querySelectorAll('[data-newvoz-open]');
    let activeTrigger = null;
    let activeDialog = null;
    const initialSnapshots = new WeakMap();
    const editSnapshots = new WeakMap();

    const getForm = (dialog) => dialog.querySelector('form.newvoz-dialog-form');
    const getControls = (form) => Array.from(form.elements).filter((control) => {
        if (!(control instanceof HTMLElement) || !('name' in control)) return false;
        if (control instanceof HTMLInputElement) {
            return !['hidden', 'submit', 'button', 'reset', 'image'].includes(control.type);
        }
        return control instanceof HTMLSelectElement || control instanceof HTMLTextAreaElement;
    });
    const captureSnapshot = (form) => getControls(form).map((control) => {
        if (control instanceof HTMLInputElement && ['checkbox', 'radio'].includes(control.type)) {
            return { control, checked: control.checked };
        }
        if (control instanceof HTMLSelectElement && control.multiple) {
            return { control, selected: Array.from(control.options, (option) => option.selected) };
        }
        return { control, value: control.value };
    });
    const normalize = (value) => String(value ?? '').trim();
    const hasUnsavedChanges = (form, snapshot) => snapshot.some((entry) => {
        const control = entry.control;
        if ('checked' in entry) return control.checked !== entry.checked;
        if ('selected' in entry) {
            return entry.selected.some((selected, index) => control.options[index]?.selected !== selected);
        }
        return normalize(control.value) !== normalize(entry.value);
    });
    const restoreSnapshot = (snapshot) => snapshot.forEach((entry) => {
        const control = entry.control;
        if ('checked' in entry) control.checked = entry.checked;
        else if ('selected' in entry) entry.selected.forEach((selected, index) => {
            if (control.options[index]) control.options[index].selected = selected;
        });
        else control.value = entry.value;
    });

    const confirmation = document.createElement('dialog');
    confirmation.className = 'newvoz-discard-dialog';
    confirmation.setAttribute('aria-labelledby', 'newvoz-discard-title');
    confirmation.innerHTML = `
        <h2 id="newvoz-discard-title">Descartar alterações?</h2>
        <p>Se fechar agora, todas as alterações feitas serão perdidas.</p>
        <div class="newvoz-discard-actions">
            <button class="button button-primary" type="button" data-newvoz-discard-confirm>Sim</button>
            <button class="button button-quiet" type="button" data-newvoz-discard-cancel>Cancelar</button>
        </div>`;
    document.body.append(confirmation);

    const closeDialog = (dialog, snapshot) => {
        if (snapshot) restoreSnapshot(snapshot);
        if (dialog.open) dialog.close();
    };
    const handleCloseAttempt = (dialog) => {
        if (!dialog.open) return;
        const form = getForm(dialog);
        const snapshot = dialog.dataset.newvozDialog === 'create'
            ? initialSnapshots.get(form)
            : editSnapshots.get(dialog);
        if (!form || !snapshot || !hasUnsavedChanges(form, snapshot)) {
            closeDialog(dialog);
            return;
        }
        if (confirmation.open) return;
        confirmation.showModal();
        confirmation.querySelector('[data-newvoz-discard-confirm]').onclick = () => {
            confirmation.close();
            closeDialog(dialog, snapshot);
        };
        confirmation.querySelector('[data-newvoz-discard-cancel]').onclick = () => confirmation.close();
    };

    confirmation.addEventListener('click', (event) => {
        if (event.target === confirmation) confirmation.close();
    });
    openers.forEach((button) => {
        button.addEventListener('click', () => {
            const dialog = Array.from(dialogs).find((item) => item.dataset.newvozDialog === button.dataset.newvozOpen);
            if (!dialog || typeof dialog.showModal !== 'function') return;
            const form = getForm(dialog);
            if (!form) return;
            activeTrigger = button;
            activeDialog = dialog;
            if (dialog.dataset.newvozDialog === 'create') {
                if (!initialSnapshots.has(form)) initialSnapshots.set(form, captureSnapshot(form));
            } else {
                editSnapshots.set(dialog, captureSnapshot(form));
            }
            dialog.showModal();
            dialog.querySelector('input:not([type="hidden"]), select, textarea')?.focus();
        });
    });
    dialogs.forEach((dialog) => {
        dialog.querySelectorAll('[data-newvoz-close]').forEach((button) => {
            button.addEventListener('click', () => handleCloseAttempt(dialog));
        });
        dialog.addEventListener('click', (event) => {
            if (event.target === dialog) handleCloseAttempt(dialog);
        });
        dialog.addEventListener('cancel', (event) => {
            event.preventDefault();
            handleCloseAttempt(dialog);
        });
        dialog.addEventListener('close', () => {
            if (activeDialog === dialog) {
                if (activeTrigger && document.contains(activeTrigger)) activeTrigger.focus();
                activeTrigger = null;
                activeDialog = null;
            }
        });
    });
})();;

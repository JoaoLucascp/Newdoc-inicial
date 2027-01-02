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
        const inputId = button?.getAttribute('aria-controls')
            || box.parentElement?.querySelector('input[type="password"]')?.id;
        const input = inputId ? document.getElementById(inputId) : null;
        const autoLoad = box.dataset.credentialAutoload === 'true';
        if (!field || !input || !field.contains(input) || (!button && !autoLoad)) return;

        const message = box.nextElementSibling;
        const name = input.name;
        const unchangedValue = input.value;
        const changedInput = name ? field.querySelector(`input[name="${name}_changed"]`) : null;
        let dirty = false;
        let pending = null;

        box.prepend(input);
        input.style.paddingRight = button ? '48px' : '';
        input.placeholder = '********';
        input.setAttribute('aria-description', autoLoad
            ? 'Credencial visível para administrador. Digite para substituir.'
            : 'Senha cadastrada. Use o olho para consultar ou digite para substituir.');

        const icons = (open) => {
            if (!button) return;
            button.setAttribute('aria-pressed', String(open));
            button.setAttribute('aria-label', open ? 'Ocultar senha' : 'Mostrar senha');
            button.title = open ? 'Ocultar senha' : 'Mostrar senha';
            box.querySelector('[data-eye-open]')?.style.setProperty('display', open ? 'block' : 'none');
            box.querySelector('[data-eye-closed]')?.style.setProperty('display', open ? 'none' : 'block');
        };

        const close = () => {
            pending?.abort();
            pending = null;
            input.type = 'password';
            if (!dirty) {
                input.value = unchangedValue;
                if (name) input.name = name;
            }
            if (button) button.disabled = false;
            icons(false);
        };

        input.addEventListener('input', () => {
            pending?.abort();
            pending = null;
            dirty = true;
            if (name) input.name = name;
            if (changedInput) changedInput.value = '1';
            if (button) button.disabled = false;
        });

        const loadCredential = async () => {
            if (pending) return;
            const token = box.closest('form')?.querySelector('input[name="_csrf"]')?.value;
            const url = new URL(box.dataset.credentialUrl, location.origin);
            if (!token || url.origin !== location.origin) return;

            const controller = new AbortController();
            pending = controller;
            if (button) button.disabled = true;
            if (message) message.textContent = '';

            try {
                const response = await fetch(url, {
                    method: 'POST',
                    credentials: 'same-origin',
                    cache: 'no-store',
                    redirect: 'error',
                    headers: { Accept: 'application/json' },
                    body: new URLSearchParams({ _csrf: token }),
                    signal: controller.signal,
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
                if (!controller.signal.aborted && message) {
                    message.textContent = 'Não foi possível consultar a credencial. Verifique sua sessão e tente novamente.';
                }
            } finally {
                if (pending === controller) pending = null;
                if (button) button.disabled = false;
            }
        };

        if (autoLoad) {
            void loadCredential();
        }

        button?.addEventListener('click', async () => {
            if (input.type === 'text') {
                if (!autoLoad) close();
                return;
            }
            if (dirty) {
                input.type = 'text';
                icons(true);
                return;
            }
            await loadCredential();
        });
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

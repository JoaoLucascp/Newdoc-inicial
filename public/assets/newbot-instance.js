'use strict';
(() => {
    const tabList = document.querySelector('[data-nbi-tabs]');
    if (!tabList) return;

    const tabs = Array.from(tabList.querySelectorAll('[data-nbi-tab]'));
    if (tabs.length === 0) return;
    const storageKey = `newdoc-newbot-tab-${tabList.dataset.instanceId}`;

    const activateTab = (activeTab) => {
        tabs.forEach((tab) => {
            const isActive = tab === activeTab;
            tab.setAttribute('aria-selected', String(isActive));
            tab.tabIndex = isActive ? 0 : -1;
            const panel = document.getElementById(tab.getAttribute('aria-controls'));
            if (panel) panel.hidden = !isActive;
        });
        try {
            sessionStorage.setItem(storageKey, activeTab.dataset.nbiTab);
        } catch (error) {
            console.warn('Não foi possível preservar a aba selecionada do Newbot.', error);
        }
    };

    let initialTab = tabList.dataset.activeTab;
    if (tabList.dataset.hasErrors !== 'true') {
        try {
            const savedTab = sessionStorage.getItem(storageKey);
            if (tabs.some((tab) => tab.dataset.nbiTab === savedTab)) initialTab = savedTab;
        } catch (error) {
            console.warn('Não foi possível restaurar a aba selecionada do Newbot.', error);
        }
    }
    const initialButton = tabs.find((tab) => tab.dataset.nbiTab === initialTab) || tabs[0];
    activateTab(initialButton);

    tabs.forEach((tab) => {
        tab.addEventListener('click', () => activateTab(tab));
        tab.addEventListener('keydown', (event) => {
            const currentIndex = tabs.indexOf(tab);
            let nextIndex = currentIndex;
            if (event.key === 'ArrowRight') nextIndex = (currentIndex + 1) % tabs.length;
            else if (event.key === 'ArrowLeft') nextIndex = (currentIndex - 1 + tabs.length) % tabs.length;
            else if (event.key === 'Home') nextIndex = 0;
            else if (event.key === 'End') nextIndex = tabs.length - 1;
            else return;
            event.preventDefault();
            tabs[nextIndex].focus();
            activateTab(tabs[nextIndex]);
        });
    });
})();

document.querySelectorAll('[data-dialog-open]').forEach((button) => {
    button.addEventListener('click', () => {
        const dialog = document.getElementById(button.dataset.dialogOpen);
        if (dialog && typeof dialog.showModal === 'function' && !dialog.open) dialog.showModal();
    });
});
document.querySelectorAll('[data-dialog-close]').forEach((button) => {
    button.addEventListener('click', () => button.closest('dialog')?.close());
});
document.querySelectorAll('dialog.nbi-dialog[data-open]').forEach((dialog) => {
    if (typeof dialog.showModal === 'function' && !dialog.open) dialog.showModal();
});
document.querySelectorAll('form[data-confirm]').forEach((form) => {
    form.addEventListener('submit', (event) => {
        if (!window.confirm(form.dataset.confirm)) event.preventDefault();
    });
});

/* Auto-resize limitado e inputs curtos dimensionados pelo conteúdo. */
(() => {
    const resizeTextarea = (field) => {
        field.style.height = 'auto';
        const styles = window.getComputedStyle(field);
        const minHeight = Number.parseFloat(styles.minHeight) || 84;
        const maxHeight = Number.parseFloat(styles.maxHeight) || 240;
        const contentHeight = field.scrollHeight;
        const nextHeight = Math.min(maxHeight, Math.max(minHeight, contentHeight));
        field.style.height = nextHeight + 'px';
        field.style.overflowY = contentHeight > maxHeight ? 'auto' : 'hidden';
    };

    const resizeAdaptiveInput = (field) => {
        const content = field.value || field.placeholder || '';
        const characters = Math.max(12, Math.min(34, content.length + 2));
        field.style.setProperty('--nbi-input-width', characters + 'ch');
    };

    const enhanceDialog = (dialog) => {
        dialog.querySelectorAll('.nbi-dialog-body textarea.form-input').forEach((field) => {
            if (field.dataset.nbiAutoResize !== 'true') {
                field.dataset.nbiAutoResize = 'true';
                field.addEventListener('input', () => resizeTextarea(field));
            }
            resizeTextarea(field);
        });

        dialog.querySelectorAll(
            '.nbi-dialog-body input.form-input[type="text"],' +
            '.nbi-dialog-body input.form-input[type="email"],' +
            '.nbi-dialog-body input.form-input[type="url"],' +
            '.nbi-dialog-body input.form-input[type="tel"]'
        ).forEach((field) => {
            if (field.dataset.nbiAdaptive !== 'true') {
                field.dataset.nbiAdaptive = 'true';
                field.classList.add('nbi-adaptive-input');
                field.addEventListener('input', () => resizeAdaptiveInput(field));
            }
            resizeAdaptiveInput(field);
        });
    };

    document.querySelectorAll('dialog.nbi-dialog[data-open]').forEach(enhanceDialog);

    document.querySelectorAll('[data-dialog-open]').forEach((button) => {
        button.addEventListener('click', () => {
            const dialog = document.getElementById(button.dataset.dialogOpen);
            if (dialog && dialog.open) enhanceDialog(dialog);
        });
    });
})();

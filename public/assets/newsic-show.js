'use strict';
(() => {
    const tabList = document.querySelector('[data-newsic-tabs]');
    if (!tabList) return;

    const tabs = Array.from(tabList.querySelectorAll('[data-newsic-tab]'));
    if (tabs.length === 0) return;
    const storageKey = `newdoc-newsic-tab-${tabList.dataset.instanceId}`;

    const activateTab = (activeTab) => {
        tabs.forEach((tab) => {
            const isActive = tab === activeTab;
            tab.setAttribute('aria-selected', String(isActive));
            tab.tabIndex = isActive ? 0 : -1;
            const panel = document.getElementById(tab.getAttribute('aria-controls'));
            if (panel) panel.hidden = !isActive;
        });
        try {
            sessionStorage.setItem(storageKey, activeTab.dataset.newsicTab);
        } catch (error) {
            console.warn('Não foi possível preservar a aba selecionada do Newsic.', error);
        }
    };

    let initialTab = tabList.dataset.activeTab;
    if (tabList.dataset.hasErrors !== 'true') {
        try {
            const savedTab = sessionStorage.getItem(storageKey);
            if (tabs.some((tab) => tab.dataset.newsicTab === savedTab)) initialTab = savedTab;
            if (window.location.hash === '#ramais') initialTab = 'extensions';
        } catch (error) {
            console.warn('Não foi possível restaurar a aba selecionada do Newsic.', error);
            if (window.location.hash === '#ramais') initialTab = 'extensions';
        }
    }
    const initialButton = tabs.find((tab) => tab.dataset.newsicTab === initialTab) || tabs[0];
    activateTab(initialButton);
    if (window.location.hash === '#ramais') {
        window.requestAnimationFrame(() => document.getElementById('ramais')?.scrollIntoView({ block: 'start' }));
    }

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

    document.querySelectorAll('[data-newsic-add-toggle]').forEach((button) => {
        const details = document.getElementById(button.getAttribute('aria-controls'));
        if (!(details instanceof HTMLDetailsElement)) return;
        const updateExpanded = () => button.setAttribute('aria-expanded', String(details.open));
        details.addEventListener('toggle', updateExpanded);
        button.addEventListener('click', () => {
            details.open = !details.open;
            updateExpanded();
        });
        updateExpanded();
    });
})();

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

        const adminBody = dialog.querySelector('.nbi-dialog-body.nbi-admin-dialog-body, .nbi-dialog-body.nbi-supervisor-dialog-body, .nbi-dialog-body.nbi-attendant-dialog-body, .nbi-dialog-body.nbi-integration-dialog-body, .nbi-dialog-body.nbi-responsible-dialog-body, .nbi-dialog-body.nbi-channel-dialog-body, .nbi-dialog-body.nbi-authentication-dialog-body');
        if (adminBody) {
            adminBody.querySelectorAll('input.form-input, select.form-select').forEach((field) => {
                field.classList.remove('nbi-adaptive-input');
                field.style.removeProperty('--nbi-input-width');
                field.style.width = '100%';
                field.style.minWidth = '0';
                field.style.maxWidth = '100%';
                field.style.boxSizing = 'border-box';
            });
            adminBody.querySelectorAll('input.form-input, select.form-select').forEach((field) => {
                field.addEventListener('input', () => {
                    field.style.width = '100%';
                });
            });
        } else {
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
        }
    };
    document.querySelectorAll('dialog.nbi-dialog[data-open]').forEach(enhanceDialog);

    document.querySelectorAll('[data-dialog-open]').forEach((button) => {
        button.addEventListener('click', () => {
            const dialog = document.getElementById(button.dataset.dialogOpen);
            if (dialog && dialog.open) enhanceDialog(dialog);
        });
    });
})();


/* Data grid: resize, sort e paginação client-side para Equipe, Canais e autenticação. */
(() => {
    const MIN_WIDTHS = {
        name: 120, login: 88, username: 88, password: 136,
        email: 190, notes: 130, contact: 120, department: 120,
        attendant_type: 88
    };
    const ACTIONS_WIDTH = 100;
    const ADMIN_INITIAL_WIDTHS = { name: 200, login: 200, password: 200, email: 240 };
    const ADMIN_MIN_WIDTHS = { name: 160, login: 120, password: 140, email: 200, notes: 180 };
    const PAGE_SIZES = [5, 10, 25, 50];

    const measureHeaderMinimum = (th) => {
        const label = Array.from(th.childNodes)
            .filter((node) => node.nodeType === Node.TEXT_NODE)
            .map((node) => node.textContent)
            .join(' ')
            .trim() || th.textContent.trim();
        const style = window.getComputedStyle(th);
        const canvas = document.createElement('canvas');
        const context = canvas.getContext('2d');
        if (context) context.font = style.font;
        const labelWidth = context ? context.measureText(label).width : label.length * 8;
        const padding = (Number.parseFloat(style.paddingLeft) || 0) +
            (Number.parseFloat(style.paddingRight) || 0);
        const iconStyle = window.getComputedStyle(th, '::after');
        const iconWidth = iconStyle.content !== 'none' && iconStyle.content !== 'normal'
            ? (Number.parseFloat(iconStyle.width) || 12) : 0;
        const handleWidth = 10;
        return Math.ceil(labelWidth + padding + iconWidth + handleWidth + 12);
    };

    const initGrid = (table) => {
        if (!table.getClientRects().length) {
            const panel = table.closest('.nbi-tab-panel');
            if (panel && typeof MutationObserver !== 'undefined') {
                const observer = new MutationObserver(() => {
                    if (!panel.hidden && table.getClientRects().length) {
                        observer.disconnect();
                        initGrid(table);
                    }
                });
                observer.observe(panel, { attributes: true, attributeFilter: ['hidden'] });
            }
            return;
        }
        const wrapper = table.closest('.nbi-table-wrap');
        const headRow = table.tHead?.rows[0];
        const body = table.tBodies[0];
        if (!wrapper || !headRow || !body) return;

        const headers = Array.from(headRow.cells);
        const isAdministrator = table.classList.contains('nbi-table-administrators');
        const isSupervisor = table.classList.contains('nbi-supervisor-grid');
        const isAttendant = table.classList.contains('nbi-table-attendants');
        const isResponsible = table.classList.contains('nbi-table-responsibles');
        const isIntegration = table.classList.contains('nbi-table-integrations');
        const isChannel = table.classList.contains('nbi-channel-grid-table') && table.classList.contains('nbi-table-channels');
        const isAuthentication = table.classList.contains('nbi-channel-grid-table') && table.classList.contains('nbi-table-authentications');
        const usesAdministratorGrid = isAdministrator || isSupervisor || isAttendant;
        const actionsWidth = usesAdministratorGrid || isResponsible || isIntegration || isChannel || isAuthentication ? 128 : ACTIONS_WIDTH;
        const actionsIndex = headers.findIndex((th) => th.classList.contains('nbi-actions-col'));
        if (actionsIndex < 0) return;

        const rows = Array.from(body.querySelectorAll('tr[data-grid-row]'));
        const widths = {};
        const minimumWidths = {};
        const colgroup = document.createElement('colgroup');
        headers.forEach((th, index) => {
            const col = document.createElement('col');
            colgroup.appendChild(col);
            if (index === actionsIndex) {
                col.style.width = actionsWidth + 'px';
                return;
            }
            const name = th.dataset.column || String(index);
            const configuredMinimum = isChannel
                ? ({channel_name:160,external_id:120,plan:120,quantity:110,status:110,activation_date:150,activation_time:120,link:160,notes:180}[name])
                : (isAuthentication
                    ? ({platform:150,status:110,notes:180}[name])
                    : (usesAdministratorGrid ? (isAttendant ? ({name:160,username:120,password:140,email:200,department:120,attendant_type:88,notes:180}[name]) : ADMIN_MIN_WIDTHS[name]) : (isIntegration ? ({name:160,username:120,password:140,email:200,status:120}[name]) : undefined)));
            const minimum = Math.max(configuredMinimum || MIN_WIDTHS[name] || 96, measureHeaderMinimum(th));
            minimumWidths[name] = minimum;
            let measured = Math.max(minimum, Math.round(th.getBoundingClientRect().width));
            if ((isAdministrator || isAttendant) && Object.prototype.hasOwnProperty.call(ADMIN_INITIAL_WIDTHS, name)) {
                measured = Math.max(minimum, ADMIN_INITIAL_WIDTHS[name]);
            }
                        if ((isAdministrator || isAttendant) && name === 'notes') {
                const initialWidths = ADMIN_INITIAL_WIDTHS;
                const fixedWidth = Object.values(initialWidths).reduce((sum, width) => sum + width, 0) + actionsWidth + (isAttendant ? 408 : 0);
                measured = Math.max(minimum, wrapper.clientWidth - fixedWidth);
            }
            widths[name] = measured;
            col.style.width = measured + 'px';
        });
        table.insertBefore(colgroup, table.firstChild);

        const applyWidths = () => {
            let total = headers.reduce((sum, th, index) => {
                if (index === actionsIndex) return sum + actionsWidth;
                const name = th.dataset.column || String(index);
                const width = widths[name] || MIN_WIDTHS[name] || 96;
                colgroup.children[index].style.width = width + 'px';
                return sum + width;
            }, 0);
            if ((isResponsible || isIntegration || isChannel || isAuthentication) && total < wrapper.clientWidth) {
                const fillColumn = isResponsible ? 'department' : (isIntegration ? 'email' : (isChannel ? 'activation_date' : 'notes'));
                const fillIndex = headers.findIndex((th) => th.dataset.column === fillColumn);
                if (fillIndex >= 0) {
                    const extraWidth = wrapper.clientWidth - total;
                    widths[fillColumn] = (widths[fillColumn] || 0) + extraWidth;
                    colgroup.children[fillIndex].style.width = widths[fillColumn] + 'px';
                    total += extraWidth;
                }
            }
            table.style.width = Math.max(total, usesAdministratorGrid || isResponsible || isIntegration || isChannel || isAuthentication ? wrapper.clientWidth : 940) + 'px';
            table.style.minWidth = usesAdministratorGrid ? '0' : (isResponsible || isIntegration || isChannel || isAuthentication ? '100%' : '940px');
        };

        applyWidths();

        headers.forEach((th, index) => {
            if (index === actionsIndex) return;
            const name = th.dataset.column || String(index);
            const kind = th.dataset.columnKind || 'text';
            const resizer = document.createElement('span');
            resizer.className = 'nbi-grid-resizer';
            resizer.dataset.edge = 'right';
            resizer.setAttribute('data-resize-edge', 'right');
            resizer.setAttribute('role', 'separator');
            resizer.setAttribute('aria-orientation', 'vertical');
            resizer.setAttribute('aria-label', 'Redimensionar coluna ' + th.textContent.trim());
            resizer.tabIndex = 0;
            th.appendChild(resizer);

            let startX = 0;
            let startWidth = 0;
            const startResize = (event) => {
                if (event.button !== undefined && event.button !== 0) return;
                event.preventDefault();
                event.stopPropagation();
                startX = event.clientX;
                startWidth = widths[name] || th.getBoundingClientRect().width;
                resizer.setPointerCapture?.(event.pointerId);
                const move = (moveEvent) => {
                    const next = Math.max(minimumWidths[name] || MIN_WIDTHS[name] || 96, Math.min(900, startWidth + moveEvent.clientX - startX));
                    widths[name] = Math.round(next);
                    applyWidths();
                };
                const finish = () => {
                    resizer.removeEventListener('pointermove', move);
                    resizer.removeEventListener('pointerup', finish);
                    resizer.removeEventListener('pointercancel', finish);
                };
                resizer.addEventListener('pointermove', move);
                resizer.addEventListener('pointerup', finish, { once: true });
                resizer.addEventListener('pointercancel', finish, { once: true });
            };
            resizer.addEventListener('pointerdown', startResize);
            resizer.addEventListener('keydown', (event) => {
                if (event.key !== 'ArrowLeft' && event.key !== 'ArrowRight') return;
                event.preventDefault();
                const delta = event.key === 'ArrowRight' ? 16 : -16;
                widths[name] = Math.max(minimumWidths[name] || MIN_WIDTHS[name] || 96, Math.min(900, (widths[name] || 120) + delta));
                applyWidths();
            });

            if (kind === 'secret') {
                th.removeAttribute('aria-sort');
                th.removeAttribute('data-sortable');
            } else {
                th.dataset.sortable = 'true';
                th.setAttribute('aria-sort', 'none');
            }
        });

        let pageSize = 10;
        let currentPage = 1;
        let sortColumn = -1;
        let sortDirection = 1;

        const footer = document.createElement('div');
        footer.className = 'nbi-grid-footer';
        footer.hidden = rows.length <= 5;
        footer.innerHTML =
            '<label class="nbi-grid-page-size">Itens por página ' +
            '<select aria-label="Itens por página">' +
            PAGE_SIZES.map((size) => '<option value="' + size + '"' + (size === pageSize ? ' selected' : '') + '>' + size + '</option>').join('') +
            '</select></label>' +
            '<span class="nbi-grid-count" aria-live="polite"></span>' +
            '<nav class="nbi-grid-pagination" aria-label="Paginação da tabela">' +
            '<button type="button" data-page="prev" aria-label="Página anterior">‹</button>' +
            '<span class="nbi-grid-page"></span>' +
            '<button type="button" data-page="next" aria-label="Próxima página">›</button>' +
            '</nav>';
        wrapper.parentNode.insertBefore(footer, wrapper.nextSibling);

        const countLabel = footer.querySelector('.nbi-grid-count');
        const pageLabel = footer.querySelector('.nbi-grid-page');
        const prevButton = footer.querySelector('[data-page="prev"]');
        const nextButton = footer.querySelector('[data-page="next"]');
        const sizeSelect = footer.querySelector('select');

        const renderPage = () => {
            const pageCount = Math.max(1, Math.ceil(rows.length / pageSize));
            currentPage = Math.min(currentPage, pageCount);
            const start = (currentPage - 1) * pageSize;
            const end = Math.min(start + pageSize, rows.length);
            rows.forEach((row, index) => {
                row.hidden = index < start || index >= end;
            });
            countLabel.textContent = rows.length
                ? 'Exibindo ' + (start + 1) + '–' + end + ' de ' + rows.length
                : '0 registros';
            pageLabel.textContent = currentPage + ' / ' + pageCount;
            prevButton.disabled = currentPage <= 1;
            nextButton.disabled = currentPage >= pageCount;
            footer.hidden = rows.length <= 5;
        };

        sizeSelect.addEventListener('change', () => {
            pageSize = Number(sizeSelect.value) || 10;
            currentPage = 1;
            renderPage();
        });
        prevButton.addEventListener('click', () => { currentPage--; renderPage(); });
        nextButton.addEventListener('click', () => { currentPage++; renderPage(); });

        headers.forEach((th, columnIndex) => {
            if (th.dataset.sortable !== 'true') return;
            th.tabIndex = 0;
            th.setAttribute('aria-label', 'Ordenar por ' + th.textContent.replace(/▲|▼/g, '').trim());
            const sortByColumn = (event) => {
                if (event?.target?.closest?.('.nbi-grid-resizer')) return;
                if (sortColumn === columnIndex) sortDirection *= -1;
                else { sortColumn = columnIndex; sortDirection = 1; }
                headers.forEach((header) => {
                    if (header.dataset.sortable === 'true') header.setAttribute('aria-sort', 'none');
                });
                th.setAttribute('aria-sort', sortDirection === 1 ? 'ascending' : 'descending');
                rows.sort((a, b) => {
                    const aText = (a.cells[columnIndex]?.textContent || '').trim();
                    const bText = (b.cells[columnIndex]?.textContent || '').trim();
                    return aText.localeCompare(bText, 'pt-BR', { numeric: true, sensitivity: 'base' }) * sortDirection;
                });
                rows.forEach((row) => body.appendChild(row));
                currentPage = 1;
                renderPage();
            };
            th.addEventListener('click', sortByColumn);
            th.addEventListener('keydown', (event) => {
                if (event.key !== 'Enter' && event.key !== ' ') return;
                event.preventDefault();
                sortByColumn(event);
            });
        });

        renderPage();
    };

    document.querySelectorAll('table[data-nbi-grid="true"]').forEach(initGrid);
})();


/* Administrador: consulta automática da credencial autorizada, sem controle de olho. */
(() => {
    document.querySelectorAll('.nbi-table-administrators [data-nbi-admin-secret], .nbi-table-supervisors [data-nbi-admin-secret], .nbi-table-attendants [data-nbi-admin-secret], .nbi-table-integrations [data-nbi-admin-secret]').forEach(async (valueNode) => {
        const csrf = valueNode.parentElement?.querySelector('[data-nbi-admin-secret-csrf]')?.value;
        const rawUrl = valueNode.dataset.credentialUrl;
        if (!csrf || !rawUrl) return;
        let url;
        try {
            url = new URL(rawUrl, window.location.origin);
        } catch {
            return;
        }
        if (url.origin !== window.location.origin) return;
        try {
            const response = await fetch(url, {
                method: 'POST',
                credentials: 'same-origin',
                cache: 'no-store',
                redirect: 'error',
                headers: { Accept: 'application/json' },
                body: new URLSearchParams({ _csrf: csrf })
            });
            if (!response.ok) return;
            const data = await response.json();
            if (typeof data.value !== 'string') return;
            valueNode.textContent = data.value;
            valueNode.title = data.value;
        } catch {
            // Mantém a máscara inicial quando a consulta falha.
        }
    });
})();

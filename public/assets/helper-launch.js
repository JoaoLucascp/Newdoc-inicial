(function () {
    'use strict';

    var dialog = document.getElementById('helper-dialog');
    if (!dialog || typeof dialog.showModal !== 'function') {
        return;
    }

    var title = document.getElementById('helper-dialog-title');
    var message = document.getElementById('helper-dialog-message');
    var file = document.getElementById('helper-dialog-file');
    var retry = document.getElementById('helper-dialog-retry');
    var targetPattern = /^newdoc:\/\/open\/[0-9]+$/;

    function show(titleText, messageText, fileName, target) {
        title.textContent = titleText;
        message.textContent = messageText;
        file.textContent = fileName || '';
        if (target) {
            retry.setAttribute('href', target);
            retry.hidden = false;
        } else {
            retry.removeAttribute('href');
            retry.hidden = true;
        }
        if (!dialog.open) {
            dialog.showModal();
        }
    }

    function close() {
        if (dialog.open) {
            dialog.close();
        }
    }

    dialog.addEventListener('click', function (event) {
        if (event.target === dialog) {
            close();
        }
    });

    Array.prototype.forEach.call(dialog.querySelectorAll('[data-helper-close]'), function (control) {
        control.addEventListener('click', close);
    });

    document.addEventListener('submit', function (event) {
        var form = event.target;
        if (!(form instanceof HTMLFormElement) || !form.hasAttribute('data-helper-launch')) {
            return;
        }
        event.preventDefault();

        var button = form.querySelector('button[type="submit"]');
        if (button) {
            button.disabled = true;
        }
        show('Abrindo no aplicativo…', 'Autorizando a abertura…', '', null);

        fetch(form.action, {
            method: 'POST',
            body: new FormData(form),
            credentials: 'same-origin',
            headers: { 'X-Requested-With': 'fetch', 'Accept': 'application/json' }
        }).then(function (response) {
            var type = response.headers.get('Content-Type') || '';
            if (response.ok && type.indexOf('application/json') !== -1) {
                return response.json();
            }
            var failure = new Error('http');
            failure.status = response.ok ? 'session' : response.status;
            throw failure;
        }).then(function (data) {
            if (!data || typeof data.target !== 'string' || !targetPattern.test(data.target)) {
                throw new Error('invalid');
            }
            show(
                'Abrindo no aplicativo…',
                'O NewDOC Helper foi acionado. A autorização vale por 60 segundos e só pode ser usada uma vez.',
                typeof data.filename === 'string' ? data.filename : '',
                data.target
            );
            window.location.href = data.target;
        }).catch(function (error) {
            var status = error && error.status;
            var text = 'Não foi possível acionar o helper. Tente novamente.';
            if (status === 403) {
                text = 'Você não tem permissão para abrir este arquivo no aplicativo.';
            } else if (status === 419) {
                text = 'A página expirou. Recarregue com Ctrl+F5 e tente de novo.';
            } else if (status === 'session') {
                text = 'Sua sessão expirou. Entre novamente no NewDOC.';
            }
            show('Não foi possível abrir', text, '', null);
        }).then(function () {
            if (button) {
                button.disabled = false;
            }
        });
    });
})();

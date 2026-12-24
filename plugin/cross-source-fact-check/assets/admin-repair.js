/* Factchecker repair: the preview loads per AJAX and fills only the area right of the table.
   The apply button stays a normal form with nonce (admin-post.php). */
(function () {
        'use strict';
        var cfg = window.factcheckerRepair;
        var box = document.getElementById('fc-repair');
        if (!cfg || !box) { return; }
        var results = box.querySelector('.fc-repair-results');

        function failed() {
                if (results) {
                        var line = document.createElement('p');
                        line.setAttribute('role', 'status');
                        line.textContent = cfg.i18n.failed;
                        results.textContent = '';
                        results.appendChild(line);
                }
        }

        function ask(params) {
                var query = new URLSearchParams(params);
                query.set('action', cfg.action);
                query.set('nonce', cfg.nonce);
                return fetch(cfg.ajax + '?' + query.toString(), { credentials: 'same-origin', cache: 'no-store' })
                        .then(function (response) { return response.json(); })
                        .then(function (answer) {
                                if (!answer || !answer.success || !answer.data) { throw new Error('preview'); }
                                return answer.data;
                        });
        }

        /* Only the previewed task offers apply, as after a page load. */
        function setApply(cell, html) {
                Array.prototype.forEach.call(box.querySelectorAll('.fc-repair-actions [data-fc-repair-apply]'), function (old) {
                        old.parentNode.removeChild(old);
                });
                if (cell && html) { cell.insertAdjacentHTML('beforeend', html); }
        }

        function show(cell, data) {
                /* The markup is escaped on the server (post titles come from sources). */
                if (results) { results.innerHTML = data.result || ''; }
                setApply(cell, data.apply || '');
        }

        function run(task, fields, cell) {
                ask(Object.assign({ task: task }, fields || {}))
                        .then(function (data) { show(cell, data); })
                        .catch(failed);
        }

        /* Fields of the task form without the ones the button itself carries. */
        function fields(form) {
                var values = {};
                new FormData(form).forEach(function (value, name) {
                        if ('action' === name || '_wpnonce' === name || 'task' === name || 'apply' === name) { return; }
                        values[name] = value;
                });
                return values;
        }

        box.addEventListener('click', function (event) {
                var link = event.target.closest ? event.target.closest('a[data-fc-repair-preview]') : null;
                if (!link) { return; }
                event.preventDefault();
                var task = new URL(link.href, window.location.href).searchParams.get('task') || '';
                run(task, {}, link.closest('td.fc-repair-actions'));
        });

        /* The task forms sit outside the table (their fields point to them by the form attribute). */
        function onSubmit(event) {
                var form = event.target;
                var submitter = event.submitter;
                /* Apply stays a normal form; without a known submitter nothing is intercepted. */
                if (!submitter || !submitter.hasAttribute('data-fc-repair-preview')) { return; }
                event.preventDefault();
                var task = (new FormData(form).get('task') || '') + '';
                var button = box.querySelector('button[form="' + form.id + '"][data-fc-repair-preview]');
                run(task, fields(form), button ? button.closest('td.fc-repair-actions') : null);
        }

        Array.prototype.forEach.call(document.querySelectorAll('form[id^="fc-repair-form-"]'), function (form) {
                form.addEventListener('submit', onSubmit);
        });
})();

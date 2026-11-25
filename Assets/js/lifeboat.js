/*
 * Lifeboat (Settings → Lifeboat). No inline script anywhere (Kanboard's CSP); everything binds here.
 *  - form.lifeboat-action: posted with fetch; the step list polls the status endpoint every 2 s meanwhile, and
 *    the page follows Kanboard's X-Ajax-Redirect when the post answers.
 *  - ol.lifeboat-steps[data-op=restore] (the restore's progress page): polls status until the restore is done or
 *    failed, or the session ends (a restore ends every session, so status stops answering JSON).
 *  - form[data-lifeboat-confirm]: asks before submitting.
 */
(function () {
    'use strict';

    var INTERVAL = 2000;

    function render(list, progress) {
        if (!progress) {
            return;
        }
        var items = list.querySelectorAll('li[data-step]');
        var steps = Array.prototype.map.call(items, function (li) { return li.getAttribute('data-step'); });
        var current = steps.indexOf(progress.current);
        Array.prototype.forEach.call(items, function (li, i) {
            li.classList.remove('lifeboat-done', 'lifeboat-current', 'lifeboat-failed');
            if (progress.state === 'done' || i < current) {
                li.classList.add('lifeboat-done');
            } else if (i === current) {
                li.classList.add(progress.state === 'failed' ? 'lifeboat-failed' : 'lifeboat-current');
            }
        });
        var message = list.parentNode.querySelector('.lifeboat-progress-message');
        if (message && progress.state === 'failed') {
            var lines = [progress.message || ''];
            var detail = progress.detail || {};
            ['database', 'lease'].forEach(function (key) {
                var text = detail[key] && list.getAttribute('data-msg-' + key + '-' + detail[key]);
                if (text) {
                    lines.push(text);
                }
            });
            message.textContent = lines.join(' ');
            message.hidden = false;
            message.classList.add('alert', 'alert-error');
        }
    }

    function poll(list, op, onStop) {
        var url = list.getAttribute('data-status-url');
        var stopped = false;
        function tick() {
            if (stopped) {
                return;
            }
            fetch(url, {credentials: 'same-origin', headers: {'X-Requested-With': 'XMLHttpRequest'}, cache: 'no-store'})
                .then(function (r) {
                    var json = (r.headers.get('Content-Type') || '').indexOf('application/json') === 0;
                    if (!r.ok || r.redirected || !json) {
                        throw new Error('no status');
                    }
                    return r.json();
                })
                .then(function (body) {
                    var progress = body.progress && body.progress[op];
                    render(list, progress);
                    if (progress && progress.state !== 'running') {
                        stopped = true;
                        onStop(progress.state);
                        return;
                    }
                    setTimeout(tick, INTERVAL);
                })
                .catch(function () {
                    stopped = true;
                    onStop('gone');
                });
        }
        setTimeout(tick, INTERVAL);
        return function () { stopped = true; };
    }

    document.addEventListener('submit', function (e) {
        var form = e.target;
        if (!(form instanceof HTMLFormElement)) {
            return;
        }
        var question = form.getAttribute('data-lifeboat-confirm');
        if (question && !window.confirm(question)) {
            e.preventDefault();
            return;
        }
        if (!form.classList.contains('lifeboat-action') || !window.fetch) {
            return;
        }
        e.preventDefault();
        var list = form.querySelector('.lifeboat-steps');
        var button = form.querySelector('button[type=submit]');
        if (button) {
            button.disabled = true;
        }
        var stop = function () {};
        if (list) {
            list.hidden = false;
            render(list, {current: list.querySelector('li[data-step]').getAttribute('data-step'), state: 'running'});
            stop = poll(list, form.getAttribute('data-op'), function () {});
        }
        fetch(form.action, {method: 'POST', body: new FormData(form), credentials: 'same-origin', headers: {'X-Requested-With': 'XMLHttpRequest'}})
            .then(function (r) {
                stop();
                window.location.href = r.headers.get('X-Ajax-Redirect') || window.location.href;
            })
            .catch(function () {
                stop();
                window.location.reload();
            });
    });

    function restorePage() {
        var list = document.querySelector('ol.lifeboat-steps[data-op="restore"]');
        if (!list) {
            return;
        }
        poll(list, 'restore', function (state) {
            if (state === 'gone') {
                var ended = list.parentNode.querySelector('.lifeboat-session-ended');
                if (ended) {
                    ended.hidden = false;
                }
            }
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', restorePage);
    } else {
        restorePage();
    }
})();

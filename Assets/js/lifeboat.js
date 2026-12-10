/*
 * Lifeboat (Settings → Lifeboat). No inline script anywhere (Kanboard's CSP); everything binds here.
 *  - form.lifeboat-action: posted with fetch; the step list polls the status endpoint every 2 s meanwhile, and
 *    the page follows Kanboard's X-Ajax-Redirect when the post answers. A post answered early (X-Lifeboat-Running:
 *    a backup on FPM) or not at all (a proxy's 504, a lost connection) keeps following the progress until the run
 *    is done (reload), failed (its message), stopped (data-msg-stopped) or out of reach (data-msg-gone).
 *  - ol.lifeboat-steps[data-op=restore|move] (the restore's or the move's progress page): polls status until the
 *    run is done or failed, the session ends (a restore ends every session, so status stops answering JSON), or
 *    the run is gone (progress still says running but no run holds run.lock): then it shows the unlock-code text.
 *    A move's config lines (.lifeboat-on-done), how long it took, its single-precision columns and the columns it
 *    did not copy are shown once it is done; .lifeboat-on-gone once the poll stops answering.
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
        var detail = progress.detail || {};
        if (message && (progress.state === 'failed' || (progress.state === 'done' && Object.keys(detail).length > 0))) {
            var lines = progress.state === 'failed' ? [progress.message || ''] : [];
            ['database', 'lease', 'target'].forEach(function (key) {
                var text = detail[key] && list.getAttribute('data-msg-' + key + '-' + detail[key]);
                if (text) {
                    lines.push(text);
                }
            });
            message.textContent = lines.join(' ');
            message.hidden = false;
            message.classList.add('alert', 'alert-error');
            // The rows a refusal names (identifiers only), as a list under the message.
            var next = message.nextElementSibling;
            if (progress.state === 'failed' && Array.isArray(progress.lines) && progress.lines.length && !(next && next.classList.contains('lifeboat-findings'))) {
                var ul = document.createElement('ul');
                ul.className = 'lifeboat-findings';
                progress.lines.forEach(function (line) {
                    var li = document.createElement('li');
                    li.textContent = String(line);
                    ul.appendChild(li);
                });
                message.parentNode.insertBefore(ul, message.nextSibling);
            }
        }
        if (progress.state === 'done') {
            done(list.parentNode, progress);
        }
    }

    // A finished move: how long it took, the columns compared at single precision (Decision 13) and the columns
    // not copied (ruling R35).
    function done(page, progress) {
        var elapsed = page.querySelector('.lifeboat-elapsed');
        if (elapsed && typeof progress.seconds === 'number') {
            elapsed.textContent = (elapsed.getAttribute('data-msg') || '').replace('{seconds}', String(progress.seconds));
        }
        columns(page.querySelector('.lifeboat-single-columns'), progress.lines);
        columns(page.querySelector('.lifeboat-dropped-columns'), progress.dropped);
    }

    function columns(box, lines) {
        var ul = box && box.querySelector('ul');
        if (ul && Array.isArray(lines) && lines.length && !ul.children.length) {
            lines.forEach(function (line) {
                var li = document.createElement('li');
                li.textContent = String(line);
                ul.appendChild(li);
            });
            box.hidden = false;
        }
    }

    function poll(list, op, onStop) {
        var url = list.getAttribute('data-status-url');
        var stopped = false;
        // Polls in a row that saw "running" with no run holding run.lock. Two are needed: a finished run releases
        // the lock a moment before it writes "done" (ruling R29).
        var idle = 0;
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
                    // No progress at all (its file could not be written) counts too, or the page would poll forever.
                    idle = body.run_active === false ? idle + 1 : 0;
                    if (idle >= 2) {
                        // The run died (FPM timeout, fatal error, out of memory) and left its progress at running.
                        stopped = true;
                        onStop('stopped');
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
                // X-Lifeboat-Running: the server answered early and the run carries on (a backup on FPM).
                var running = r.ok && r.headers.get('X-Lifeboat-Running') === '1';
                if (r.ok && !running) {
                    window.location.href = r.headers.get('X-Ajax-Redirect') || window.location.href;
                    return;
                }
                // Not ok: a proxy or the web server stopped waiting (504, 524) while PHP may still be at work.
                follow(form, list, button, running ? null : 'waiting');
            })
            .catch(function () {
                stop();
                follow(form, list, button, 'waiting');
            });
    });

    // Shows a worded note under the steps; error notes in the alert colours.
    function say(list, text, error) {
        var message = list.parentNode.querySelector('.lifeboat-progress-message');
        if (!message || !text) {
            return;
        }
        message.textContent = text;
        message.hidden = false;
        message.classList.add('alert');
        message.classList.toggle('alert-error', !!error);
    }

    // After the post answered (early, or not at all): follows the run's progress until it ends, so the outcome is
    // always shown, never a silent reload. Done reloads the page (the new archive is in the list).
    function follow(form, list, button, note) {
        if (!list) {
            window.location.reload();
            return;
        }
        say(list, note && list.getAttribute('data-msg-' + note), false);
        poll(list, form.getAttribute('data-op'), function (state) {
            if (state === 'done') {
                window.location.href = window.location.href;
                return;
            }
            if (state === 'stopped' || state === 'gone') {
                say(list, list.getAttribute('data-msg-' + state), true);
                Array.prototype.forEach.call(list.querySelectorAll('li.lifeboat-current'), function (li) {
                    li.classList.remove('lifeboat-current');
                    li.classList.add('lifeboat-failed');
                });
            }
            if (button) {
                button.disabled = false;
            }
        });
    }

    function progressPage() {
        var list = document.querySelector('ol.lifeboat-steps[data-op="restore"], ol.lifeboat-steps[data-op="move"]');
        if (!list) {
            return;
        }
        poll(list, list.getAttribute('data-op'), function (state) {
            if (state === 'done') {
                Array.prototype.forEach.call(list.parentNode.querySelectorAll('.lifeboat-on-done'), function (el) {
                    el.hidden = false;
                });
            }
            if (state === 'stopped') {
                var message = list.parentNode.querySelector('.lifeboat-progress-message');
                if (message) {
                    message.textContent = list.getAttribute('data-msg-stopped') || '';
                    message.hidden = false;
                    message.classList.add('alert', 'alert-error');
                }
                Array.prototype.forEach.call(list.querySelectorAll('li.lifeboat-current'), function (li) {
                    li.classList.remove('lifeboat-current');
                    li.classList.add('lifeboat-failed');
                });
            }
            if (state === 'gone') {
                // The status poll stopped answering: a restore ended the session, or a move lost contact.
                var gone = list.parentNode.querySelector('.lifeboat-on-gone');
                if (gone) {
                    gone.hidden = false;
                }
            }
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', progressPage);
    } else {
        progressPage();
    }
})();

/*
 * Lifeboat (Settings → Lifeboat). No inline script anywhere (Kanboard's CSP); everything binds here.
 *  - form.lifeboat-action: posted with fetch; the step list polls the status endpoint every 2 s meanwhile, and
 *    .lifeboat-status beside the button shows a spinner and the current step's label (the list itself stays
 *    hidden when the form has one); a failed or stopped run swaps the spinner for a cross. The page follows
 *    Kanboard's X-Ajax-Redirect when the post answers. A post answered early (X-Lifeboat-Running: a backup on
 *    FPM) or not at all (a proxy's 504, a lost connection) keeps following the progress until the run is done
 *    (reload), failed (its message) or stopped (data-msg-stopped). While status is out of reach the page
 *    says so (data-msg-gone) and keeps trying; it carries on once status answers again.
 *  - ol.lifeboat-steps[data-op=restore|move] (the restore's or the move's progress page): polls status until the
 *    run is done or failed, the session ends (a restore ends every session, so status stops answering JSON), or
 *    the run is gone (progress still says running but no run holds run.lock): then it shows the unlock-code text.
 *    A move's config lines (.lifeboat-on-done), how long it took, its single-precision columns and the columns it
 *    did not copy are shown once it is done; .lifeboat-on-gone once the poll stops answering.
 *  - One failed poll never ends the following: a proxy's 502, a dropped connection or a request with no answer
 *    in TIMEOUT is tried again, each wait longer than the last. Only an answer that says the session is over
 *    (401, 403, a redirect, a page instead of JSON) ends a restore's or a move's poll at once.
 */
(function () {
    'use strict';

    var INTERVAL = 2000;
    // A status request with no answer after this long is given up on and counted as a failed poll.
    var TIMEOUT = 20000;
    // Failed polls in a row before the page says it lost contact.
    var TRIES = 3;
    // The longest wait between two polls while they fail.
    var MAX_WAIT = 15000;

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
        status(list, items[current] || items[0], progress.state);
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

    // The form's spinner and step label beside its button (.lifeboat-status), when it has one. state: running,
    // done or failed (a stopped run shows as failed).
    function status(list, item, state) {
        var box = list.parentNode.querySelector('.lifeboat-status');
        if (!box) {
            return;
        }
        var text = box.querySelector('.lifeboat-status-text');
        if (text && item) {
            text.textContent = item.textContent;
        }
        box.setAttribute('data-state', state);
        box.hidden = false;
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

    /**
     * Polls status until the run ends. onStop(state, status) gets done or failed (the run's own state), stopped
     * (no run holds the lock) or gone (status is out of reach; status is the HTTP code, 0 without one).
     * patient (the backup form): the poll never gives up. onStop gets "lost" after TRIES failed polls in a row
     * and "back" when status answers again; the polling carries on throughout.
     */
    function poll(list, op, onStop, patient) {
        var url = list.getAttribute('data-status-url');
        var stopped = false;
        // Polls in a row that saw "running" with no run holding run.lock. Two are needed: a finished run releases
        // the lock a moment before it writes "done" (ruling R29).
        var idle = 0;
        // Polls in a row that got no usable answer.
        var failed = 0;
        // over: the answer says the session ended, so asking again cannot help.
        function fail(status, over) {
            if (stopped) {
                return;
            }
            failed++;
            if (!patient && (over || failed >= TRIES)) {
                stopped = true;
                onStop('gone', status);
                return;
            }
            if (patient && failed === TRIES) {
                onStop('lost', status);
            }
            setTimeout(tick, Math.min(INTERVAL * Math.pow(2, failed), MAX_WAIT));
        }
        function answered(body) {
            if (stopped) {
                return;
            }
            if (patient && failed >= TRIES) {
                onStop('back', 0);
            }
            failed = 0;
            var progress = body && body.progress && body.progress[op];
            render(list, progress);
            if (progress && progress.state !== 'running') {
                stopped = true;
                onStop(progress.state, 0);
                return;
            }
            // No progress at all (its file could not be written) counts too, or the page would poll forever.
            idle = body && body.run_active === false ? idle + 1 : 0;
            if (idle >= 2) {
                // The run died (FPM timeout, fatal error, out of memory) and left its progress at running.
                stopped = true;
                onStop('stopped', 0);
                return;
            }
            setTimeout(tick, INTERVAL);
        }
        function tick() {
            if (stopped) {
                return;
            }
            var abort = window.AbortController ? new AbortController() : null;
            var timer = abort ? setTimeout(function () { abort.abort(); }, TIMEOUT) : null;
            var options = {credentials: 'same-origin', headers: {'X-Requested-With': 'XMLHttpRequest'}, cache: 'no-store'};
            if (abort) {
                options.signal = abort.signal;
            }
            fetch(url, options).then(function (r) {
                var json = (r.headers.get('Content-Type') || '').indexOf('application/json') === 0;
                if (r.redirected || r.status === 401 || r.status === 403 || (r.ok && !json)) {
                    clearTimeout(timer);
                    fail(r.status, true);
                    return;
                }
                if (!r.ok) {
                    clearTimeout(timer);
                    fail(r.status, false);
                    return;
                }
                // The timer covers the body too: a cut or stalled body is a failed poll like any other.
                return r.json().then(function (body) {
                    clearTimeout(timer);
                    answered(body);
                }, function () {
                    clearTimeout(timer);
                    fail(r.status, false);
                });
            }, function () {
                clearTimeout(timer);
                fail(0, false);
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
            list.hidden = !!form.querySelector('.lifeboat-status');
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
    // always shown, never a silent reload. Done reloads the page (the new archive is in the list). A backup ends
    // no session, so status out of reach is passing: the page says so and keeps trying.
    function follow(form, list, button, note) {
        if (!list) {
            window.location.reload();
            return;
        }
        say(list, note && list.getAttribute('data-msg-' + note), false);
        poll(list, form.getAttribute('data-op'), function (state, status) {
            if (state === 'done') {
                window.location.href = window.location.href;
                return;
            }
            if (state === 'lost') {
                // The HTTP code, when there is one, tells a proxy's 502 or 504 from a dropped connection.
                say(list, (list.getAttribute('data-msg-gone') || '') + (status ? ' (HTTP ' + status + ')' : ''), true);
                return;
            }
            if (state === 'back') {
                var message = list.parentNode.querySelector('.lifeboat-progress-message');
                if (message) {
                    message.hidden = true;
                    message.textContent = '';
                    message.classList.remove('alert', 'alert-error');
                }
                return;
            }
            if (state === 'stopped') {
                say(list, list.getAttribute('data-msg-stopped'), true);
                Array.prototype.forEach.call(list.querySelectorAll('li.lifeboat-current'), function (li) {
                    li.classList.remove('lifeboat-current');
                    li.classList.add('lifeboat-failed');
                });
                status(list, list.querySelector('li.lifeboat-failed'), 'failed');
            }
            if (button) {
                button.disabled = false;
            }
        }, true);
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

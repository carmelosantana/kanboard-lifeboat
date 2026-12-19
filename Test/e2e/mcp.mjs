// Run by mcp.sh against its own throwaway container; reads the seed's JSON on stdin.
import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {readFileSync} from 'node:fs';

const name = process.env.E2E_NAME;
const origin = 'http://127.0.0.1:' + Number(process.env.E2E_PORT);
const seed = JSON.parse(readFileSync(0, 'utf8'));
const sh = (script, user = 'root') => execFileSync('docker', ['exec', '-u', user, name, 'sh', '-c', script], {encoding: 'utf8'}).trim();
const php = code => execFileSync('docker', ['exec', '-i', '-u', 'nginx', '-w', '/var/www/app', name, 'php'],
    {input: "<?php require 'app/common.php'; $db = $container['db']->getConnection();" + code, encoding: 'utf8'}).trim();
const pass = text => console.log('PASS ' + text);
const pause = ms => new Promise(done => setTimeout(done, ms));

async function until(what, look, seconds = 180) {
    const end = Date.now() + seconds * 1000;
    for (;;) {
        const seen = await look();
        if (seen) return seen;
        assert.ok(Date.now() < end, 'timed out waiting for ' + what);
        await pause(250);
    }
}

async function rpc(method, params, token = seed.write, path = '/mcp/admin') {
    for (;;) {
        const r = await fetch(origin + path, {method: 'POST',
            headers: {Authorization: 'Bearer ' + token, 'Content-Type': 'application/json'},
            body: JSON.stringify({jsonrpc: '2.0', id: 1, method, params})});
        const text = await r.text();
        if (r.status === 429) {
            await pause(1000 * Number(r.headers.get('retry-after') || 1));
            continue;
        }
        let body = null;
        try { body = JSON.parse(text); } catch { /* the maintenance page or a plain refusal */ }
        return {status: r.status, text, body};
    }
}
const everything = [];
async function call(tool, action, args = {}, token) {
    const r = await rpc('tools/call', {name: tool, arguments: {action, ...args}}, token);
    const result = r.body?.result;
    everything.push(r.text);
    const ok = r.status === 200 && Boolean(result) && !result.isError;
    const text = result?.content?.[0]?.text ?? r.body?.error?.message ?? r.text;
    return {ok, status: r.status, text, value: ok ? JSON.parse(text) : null};
}
async function value(tool, action, args, token) {
    const r = await call(tool, action, args, token);
    assert.ok(r.ok, `${tool} ${action}: ${r.status} ${r.text}`);
    return r.value;
}
const finished = id => until('run ' + id, async () => {
    const run = await value('lifeboat_backups', 'status', {run_id: id});
    return run.state === 'running' ? null : run;
});
// The process that holds run.lock, as the kernel reports it.
const holder = () => sh("i=$(stat -c %i data/lifeboat/run.lock); awk -v i=\":$i\" '$2 == \"FLOCK\" && $6 ~ i\"$\" {print $5; exit}' /proc/locks".replace('data/', '/var/www/app/data/'));
async function startPaused(action, args) {
    const asked = Date.now();
    const started = await value('lifeboat_run', action, args);
    const took = Date.now() - asked;
    const pid = holder();
    assert.match(pid, /^[1-9]\d*$/, 'the run ended before it could be paused: seed larger attachments');
    sh('kill -STOP ' + pid);
    return {id: started.run_id, pid, took};
}
const tmp = () => sh('ls -A /var/www/app/data/lifeboat/tmp | wc -l');

// 1. Which tools each token sees.
const list = async (token, path) => (await rpc('tools/list', {}, token, path)).body.result.tools;
const tools = await list(seed.write, '/mcp/admin');
const ours = all => all.map(t => t.name).filter(n => n.startsWith('lifeboat_')).sort();
assert.deepEqual(ours(tools), ['lifeboat_backups', 'lifeboat_run']);
for (const tool of tools.filter(t => t.name.startsWith('lifeboat_'))) {
    const bytes = JSON.stringify(tool.inputSchema).length;
    assert.ok(bytes < 5000, `${tool.name} input schema is ${bytes} bytes`);
    assert.match(tool.title ?? tool.annotations?.title ?? '', /^Lifeboat /);
    console.log(`     ${tool.name}: input schema ${bytes} bytes, description ${tool.description.length} characters`);
}
assert.deepEqual(ours(await list(seed.read, '/mcp/admin')), ['lifeboat_backups']);
assert.deepEqual(ours(await list(seed.write, '/mcp')), []);
assert.equal((await rpc('tools/list', {}, seed.user)).status, 403);
pass('tools/list: both for an admin write token, reads only for a read token, none on /mcp, 403 for a manager');

// 2. Reads before anything exists, with the read token, and what that token and a manager are refused.
assert.equal((await value('lifeboat_backups', 'stats', {}, seed.read)).count, 0);
assert.equal(sh('ls -d /var/www/app/data/lifeboat 2>/dev/null || true'), '', 'a read created data/lifeboat');
assert.deepEqual((await value('lifeboat_backups', 'list', {}, seed.read)).backups, []);
assert.equal((await call('lifeboat_run', 'create_backup', {}, seed.read)).ok, false);
assert.equal((await call('lifeboat_run', 'create_backup', {}, seed.user)).status, 403);
assert.equal(sh('ls -d /var/www/app/data/lifeboat 2>/dev/null || true'), '');
assert.equal((await call('lifeboat_backups', 'list', {limit: 51})).ok, false);
pass('a read token reads and writes nothing; a read token and a manager cannot start a backup; limit 51 is refused');

// 3. A backup answers before it ends; a second run is refused meanwhile.
let run = await startPaused('create_backup');
assert.ok(run.took < 10000);
assert.equal((await value('lifeboat_backups', 'status', {run_id: run.id})).state, 'running');
assert.equal((await value('lifeboat_backups', 'stats')).busy, true);
assert.match((await call('lifeboat_run', 'create_backup')).text, /lease_held/);
sh('kill -CONT ' + run.pid);
const made = await finished(run.id);
assert.equal(made.state, 'done', JSON.stringify(made));
const backup = made.backup_id;
const item = (await value('lifeboat_backups', 'list', {limit: 1}, seed.read)).backups[0];
assert.deepEqual([item.id, item.kind, item.includes_files, item.file_present], [backup, 'agent', true, true]);
assert.ok(item.size > 100 << 20, 'the attachments are in it');
assert.equal(tmp(), '0');
pass(`create_backup answered in ${run.took} ms while the run was held, lease_held for a second, then done and listed`);

// 4. The check finds it restorable and changes nothing.
const data = () => php(`$out = [];
    foreach ($db->query("SELECT name FROM sqlite_master WHERE type = 'table' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN) as $t) {
        if (!preg_match('/^(lifeboat_|mcpserver_|sqlite_|sessions)/', $t)) { $out[$t] = md5(json_encode($db->query('SELECT * FROM "'.$t.'"')->fetchAll(PDO::FETCH_NUM))); }
    }
    echo json_encode($out), trim(shell_exec('find data/files -type f | sort | xargs md5sum | md5sum'));`);
const before = data();
const check = await finished((await value('lifeboat_run', 'check_restore', {backup_id: backup})).run_id);
assert.deepEqual([check.state, check.report.restorable, check.report.unowned_tables], ['done', true, []], JSON.stringify(check));
assert.equal(data(), before);
assert.equal(tmp(), '0');
assert.equal((await call('lifeboat_run', 'check_restore', {backup_id: 999})).ok, false);
pass('check_restore: restorable, every table and attachment unchanged, an unknown id refused');

// 5. A worker killed mid-run is "stopped", its plaintext is swept by the next run.
run = await startPaused('create_backup');
sh('kill -CONT ' + run.pid);
await until('plaintext in tmp/', async () => tmp() !== '0');
sh('kill -KILL ' + run.pid);
const dead = await finished(run.id);
assert.equal(dead.state, 'stopped', JSON.stringify(dead));
const next = await finished((await value('lifeboat_run', 'create_backup', {include_files: false})).run_id);
assert.equal(next.state, 'done');
assert.equal(tmp(), '0');
pass('a killed worker reads as stopped; the next backup succeeds and leaves tmp/ empty');

// 6. Without a way to answer early the run is refused and names the command; reads still work.
const plain = php(`$server = proc_open(['php', '-S', '127.0.0.1:8099', 'index.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $p, '/var/www/app');
    $ask = fn ($tool, $action) => @file_get_contents('http://127.0.0.1:8099/index.php?controller=McpController&action=admin&plugin=McpServer', false, stream_context_create(['http' => ['method' => 'POST', 'ignore_errors' => true,
        'header' => "Content-Type: application/json\\r\\nAuthorization: Bearer ${seed.write}", 'content' => json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => ['action' => $action]]])]]));
    for ($i = 0; $i < 100 && ($stats = $ask('lifeboat_backups', 'stats')) === false; $i++) { usleep(100000); }
    echo json_encode([$stats, $ask('lifeboat_run', 'create_backup')]); proc_terminate($server);`);
const [stats, refused] = JSON.parse(plain);
assert.equal(JSON.parse(stats).result.isError ?? false, false, stats);
assert.match(refused, /cli lifeboat:backup/);
pass('on a server without PHP-FPM create_backup is refused and names ./cli lifeboat:backup; stats works');

// 7. The link opens the page with the backup selected, and a person restores it there.
const link = await value('lifeboat_backups', 'restore_link', {backup_id: backup}, seed.read);
assert.equal(link.web_restore, true);
const jar = new Map();
async function web(url, form) {
    const r = await fetch(new URL(url.replaceAll('&amp;', '&'), origin), {redirect: 'manual', method: form ? 'POST' : 'GET',
        headers: {Cookie: [...jar].map(([k, v]) => k + '=' + v).join('; ')}, body: form ? new URLSearchParams(form) : undefined});
    for (const c of r.headers.getSetCookie()) jar.set(...c.split(';')[0].split(/=(.*)/s).slice(0, 2));
    return {status: r.status, html: await r.text()};
}
const csrf = html => html.match(/name="csrf_token" value="([^"]+)"/)[1];
const action = (html, word) => html.match(new RegExp(`action="([^"]*${word}[^"]*)"`))[1];
const login = await web('/?controller=AuthController&action=login');
await web('/?controller=AuthController&action=check', {csrf_token: csrf(login.html), username: 'e2e-admin', password: seed.password});
const target = new URL(link.url);
const page = await web(target.pathname + target.search);
assert.equal(page.status, 200);
assert.deepEqual([...page.html.matchAll(/name="source" value="(\w+)" checked/g)].map(m => m[1]), ['a' + backup]);
php(`$db->exec("UPDATE tasks SET title = 'after' WHERE id = ${seed.task}");`);
const preflight = await web(action(page.html, 'preflight'), {csrf_token: csrf(page.html), source: 'a' + backup});
const restored = web(action(preflight.html, 'run'), {csrf_token: csrf(preflight.html), source: 'a' + backup, secret: seed.password, confirm: 'RESTORE'});
assert.match((await restored).html, /lifeboat-code/);
let held = 0;
const after = await until('the end of the restore', async () => {
    const r = await call('lifeboat_backups', 'stats');
    if (r.status === 503) held++;
    return r.ok && held > 0 && !r.value.busy ? r.value : null;
});
assert.equal(php(`echo $db->query('SELECT title FROM tasks WHERE id = ${seed.task}')->fetchColumn();`), 'before');
assert.equal(after.kinds.safety, 1);
assert.ok((await value('lifeboat_backups', 'list')).backups.some(b => b.id === backup));
assert.equal((await value('lifeboat_backups', 'status')).runs.find(r => r.operation === 'restore').state, 'done');
pass(`restore_link opened the page with the backup selected; a person restored it, MCP answered 503 ${held} times meanwhile`);

// 8. Nothing any tool said carries a secret or a place on the server.
const key = php("echo bin2hex(file_get_contents('data/lifeboat/key'));");
for (const secret of [key, 'data/lifeboat', '/var/www', '.zip.lbx', 'e2e-user', seed.password]) {
    assert.ok(!everything.some(text => text.includes(secret)), 'an answer carries ' + secret.slice(0, 12));
}
pass(`${everything.length} answers carry no key, path, file name or account name`);

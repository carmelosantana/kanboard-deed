// The domain tools against the Domains pages and the board. Started by mcp.sh.
import {readFileSync} from 'node:fs';
import assert from 'node:assert/strict';

const seed = JSON.parse(readFileSync(process.argv[2], 'utf8'));
const origin = 'http://127.0.0.1:' + Number(process.env.MCP_TEST_PORT);

async function rpc(as, method, params = {}) {
    const res = await fetch(origin + '/mcp', {
        method: 'POST', redirect: 'error', signal: AbortSignal.timeout(60000),
        headers: {'Content-Type': 'application/json', Authorization: 'Bearer ' + seed.tokens[as]},
        body: JSON.stringify({jsonrpc: '2.0', id: 1, method, params})
    });
    assert.equal(res.status, 200, method + ' HTTP ' + res.status);
    return res.json();
}
async function call(as, name, args) {
    const {result, error} = await rpc(as, 'tools/call', {name: 'deed_' + name, arguments: args});
    if (error) return {error: error.message};
    return result.isError ? {error: result.content[0].text} : JSON.parse(result.content[0].text);
}

// A signed-in web session, without a browser.
async function signIn(name) {
    const jar = {};
    const go = async (url, options = {}) => {
        const res = await fetch(new URL(url, origin), {redirect: 'manual', ...options,
            headers: {...options.headers, Cookie: Object.entries(jar).map(pair => pair.join('=')).join('; ')}});
        for (const cookie of res.headers.getSetCookie()) {
            const [, key, value] = cookie.match(/^([^=]+)=([^;]*)/);
            jar[key] = value;
        }
        return res;
    };
    const login = await (await go('/?controller=AuthController&action=login')).text();
    const csrf_token = login.match(/name="csrf_token" value="([^"]+)"/)[1];
    const res = await go('/?controller=AuthController&action=check', {
        method: 'POST', body: new URLSearchParams({csrf_token, username: name, password: seed.users[name].password})
    });
    assert.equal(res.status, 302, name + ' did not sign in');
    return go;
}

const tools = async as => Object.fromEntries((await rpc(as, 'tools/list')).result.tools.filter(t => t.name.startsWith('deed_')).map(t => [t.name, t]));
const all = await tools('manager');
assert.deepEqual(Object.keys(all).sort(), ['deed_domains', 'deed_lookup', 'deed_watch']);
for (const as of ['reader', 'member', 'stranger']) assert.deepEqual(Object.keys(await tools(as)), ['deed_domains'], as);
const bytes = Object.values(all).map(tool => JSON.stringify(tool.inputSchema).length);
assert.ok(Math.max(...bytes) < 5000);
console.log('PASS tools/list: 3 tools for a manager, deed_domains only for a read-only token and for users; schemas', bytes.join(', '), 'bytes');

const project_id = seed.project;
const list = (as, args = {}) => call(as, 'domains', {action: 'list', ...args});
const added = await call('manager', 'watch', {action: 'add', domains: ['soon.example', 'later.example', 'bücher.example'], project_id});
assert.deepEqual(added, {added: ['soon.example', 'later.example'], existing: [], invalid: [{name: 'bücher.example', reason: 'use_punycode'}]});
assert.equal((await list('manager')).unknown_expiry, 2);
const soon = await call('manager', 'watch', {action: 'refresh', name: 'soon.example'});
assert.deepEqual([soon.status, soon.registrar, soon.days_left, soon.last_error], ['ok', 'Stub Registrar', 10, null]);
assert.equal((await call('manager', 'watch', {action: 'refresh', name: 'later.example'})).renewal_task_id, null);
assert.deepEqual(await call('reader', 'domains', {action: 'get', name: 'soon.example'}), soon);
console.log('PASS add 2 domains, refresh both: soon.example expires', soon.expires_at);

const web = await signIn('manager');
async function page(query) {
    const res = await web('/?' + new URLSearchParams(query));
    assert.equal(res.status, 200, JSON.stringify(query));
    return res.text();
}
const date = soon.expires_at.slice(0, 10);
const title = `Renew soon.example (expires ${date})`;
assert.ok((await page({controller: 'TaskViewController', action: 'show', task_id: soon.renewal_task_id})).includes(title));
assert.ok((await page({controller: 'BoardViewController', action: 'show', project_id})).includes(title));
const domains = await page({controller: 'ProjectDomainsController', action: 'index', plugin: 'Deed', project_id});
assert.ok(['soon.example', 'later.example', date].every(text => domains.includes(text)));
console.log('PASS the task page and the board show "' + title + '", and the project page shows both domains');

assert.deepEqual((await list('reader', {expiring_within_days: 30})).domains.map(d => d.name), ['soon.example']);
const first = await list('manager', {limit: 1});
assert.deepEqual([first.domains[0].name, first.total, first.next_offset], ['soon.example', 2, 1]);
assert.equal((await list('manager', {limit: 1, offset: 1})).next_offset, null);
assert.ok((await list('manager', {limit: 101})).error);
console.log('PASS list: expiring_within_days, paging and the limit of 100');

const assignee_id = seed.users.member.id;
const assigned = await call('manager', 'watch', {action: 'assign', name: 'later.example', assignee_id});
assert.deepEqual([assigned.project_id, assigned.assignee_id], [project_id, assignee_id]);
assert.match((await call('manager', 'watch', {action: 'assign', name: 'later.example', assignee_id: seed.users.stranger.id})).error, /cannot hold tasks/);
console.log('PASS assign keeps the project, and refuses someone outside it');

const look = query => call('manager', 'lookup', {action: 'lookup', query});
const found = [await look('soon.example'), await look('192.0.2.1'), await look('AS64500'), await look('free.example')];
assert.deepEqual(found.map(r => [r.type, r.status]), [['domain', 'ok'], ['network', 'ok'], ['autnum', 'ok'], ['domain', 'not_found']]);
assert.deepEqual([found[0].watched, found[1].name, found[2].name, found[3].watched], [true, 'STUB-NET', 'STUB-AS', false]);
console.log('PASS lookup: a domain, an IP address, an ASN and an unregistered name');

const mine = await list('member', {project_id});
assert.deepEqual(mine.domains.map(d => Object.keys(d).join()), Array(2).fill('name,registrar,expires_at,status'));
assert.match((await list('member')).error, /project_id is required/);
const denied = {error: 'Access denied'};
assert.deepEqual(await list('member', {project_id: seed.foreign}), denied);
assert.deepEqual(await list('stranger', {project_id}), denied);
assert.deepEqual(await call('member', 'domains', {action: 'get', name: 'soon.example'}), denied);
for (const as of ['reader', 'member']) {
    assert.deepEqual(await call(as, 'watch', {action: 'add', domains: ['new.example']}), {error: 'unknown tool'});
    assert.deepEqual(await call(as, 'lookup', {action: 'lookup', query: 'new.example'}), {error: 'unknown tool'});
}
// A manager who can only view the project.
assert.match((await call('onlooker', 'watch', {action: 'add', domains: ['new.example'], project_id})).error, /not a project manager or member/);
assert.match((await call('onlooker', 'watch', {action: 'assign', name: 'soon.example', assignee_id: 0})).error, /not a project manager or member/);
assert.match((await call('onlooker', 'watch', {action: 'refresh', name: 'soon.example'})).error, /cannot write to/);
assert.deepEqual(await call('manager', 'domains', {action: 'get', name: 'soon.example'}), soon);
assert.equal((await list('manager')).total, 2);
console.log('PASS a member lists the project only, a stranger, a read-only token and a viewing manager are refused, nothing changed');

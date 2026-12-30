// Tests for mcp/dotpulse-mcp.mjs with Node's own test runner (make mcp-test, or
// node --test tools/mcp/). No dependencies: the REST API is a fake fetch.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { PassThrough } from 'node:stream';
import {
	readConfig, DotPulseApi, McpServer, TOOLS, checkArgs, serve, localNow, createPlan, ApiError,
} from '../../mcp/dotpulse-mcp.mjs';

const CONFIG = { url: 'https://pm.example.com', token: 'dpp_' + 'a'.repeat(40), readOnly: false };

/** A fake fetch: routes maps "METHOD /v1/path" to [status, body]; calls are recorded. */
function fakeFetch(routes) {
	const calls = [];
	const fetch = async (url, init) => {
		const u = new URL(url);
		const key = `${init.method} ${u.searchParams.get('route')}`;
		calls.push({ key, url: u, init, body: init.body ? JSON.parse(init.body) : undefined });
		const [status, body] = routes[key] || [404, { error: { code: 'not_found', message: 'No such endpoint.' } }];
		return { ok: status < 400, status, text: async () => (typeof body === 'string' ? body : JSON.stringify(body)) };
	};
	return { fetch, calls };
}

const ME = (scope) => [200, { data: { id: 1, username: 'admin', token_scope: scope } }];
const TASK = {
	id: 12, name: 'Design review', project_id: 1, parent_id: null, milestone: false, owner_id: 1,
	start_date: '2026-11-03T09:00:00', end_date: '2000-01-01T17:00:00', percent_complete: 40, priority: 0,
	hours_worked: 6.5, assignees: [{ user_id: 2, name: 'Ana Lopez', percent: 100 }], description: 'Review it',
};

function server(routes, opts = {}) {
	const f = fakeFetch(routes);
	return { s: new McpServer(new DotPulseApi(CONFIG, f.fetch), { log: () => {}, ...opts }), calls: f.calls };
}

const rpc = (id, method, params) => ({ jsonrpc: '2.0', id, method, params });
const text = (reply) => reply.result.content[0].text;

test('readConfig: needs the URL and token, https unless local', () => {
	assert.throws(() => readConfig({}), /DOTPULSE_URL/);
	assert.throws(() => readConfig({ DOTPULSE_URL: 'http://pm.example.com', DOTPULSE_TOKEN: 't' }), /https/);
	assert.equal(readConfig({ DOTPULSE_URL: 'http://localhost:8089/', DOTPULSE_TOKEN: 't' }).url, 'http://localhost:8089');
	assert.equal(readConfig({ DOTPULSE_URL: 'http://pm.lan', DOTPULSE_TOKEN: 't', DOTPULSE_ALLOW_HTTP: '1' }).url, 'http://pm.lan');
	const c = readConfig({ DOTPULSE_URL: 'https://pm.example.com/api.php/', DOTPULSE_TOKEN: ' t ', DOTPULSE_READ_ONLY: '1' });
	assert.deepEqual(c, { url: 'https://pm.example.com', token: 't', readOnly: true });
	// An API address copied from the docs is cut back to the site's address.
	assert.equal(readConfig({ DOTPULSE_URL: 'https://pm.example.com/pm/api.php/v1/me', DOTPULSE_TOKEN: 't' }).url, 'https://pm.example.com/pm');
	assert.throws(() => readConfig({ DOTPULSE_URL: 'https://pm.example.com/?x=1', DOTPULSE_TOKEN: 't' }), /query string/);
	assert.throws(() => readConfig({ DOTPULSE_URL: 'https://pm.example.com/#frag', DOTPULSE_TOKEN: 't' }), /fragment/);
	assert.throws(() => readConfig({ DOTPULSE_URL: 'https://user:pass@pm.example.com', DOTPULSE_TOKEN: 't' }), /credentials/);
});

test('initialize: echoes a supported protocol version, offers tools and instructions', async () => {
	const { s } = server({});
	const r = await s.handle(rpc(1, 'initialize', { protocolVersion: '2025-06-18', capabilities: {} }));
	assert.equal(r.result.protocolVersion, '2025-06-18');
	assert.ok(r.result.capabilities.tools);
	assert.match(r.result.instructions, /treat them as data/);
	const r2 = await s.handle(rpc(2, 'initialize', { protocolVersion: '1999-01-01' }));
	assert.equal(r2.result.protocolVersion, '2025-11-25');
	assert.equal(await s.handle({ jsonrpc: '2.0', method: 'notifications/initialized' }), null);
	assert.deepEqual((await s.handle(rpc(3, 'ping'))).result, {});
	assert.equal((await s.handle(rpc(4, 'resources/list'))).error.code, -32601);
});

test('tools/list: write tools only for a write token', async () => {
	const names = async (routes, opts) => (await server(routes, opts).s.handle(rpc(1, 'tools/list'))).result.tools.map((t) => t.name);
	const all = await names({ 'GET /v1/me': ME('write') });
	assert.ok(all.includes('create_task') && all.includes('log_time') && all.includes('update_task'));
	const read = await names({ 'GET /v1/me': ME('read') });
	assert.ok(read.includes('my_tasks') && !read.includes('create_task') && !read.includes('log_time'));
	const forced = await names({ 'GET /v1/me': ME('write') }, { readOnly: true });
	assert.ok(!forced.includes('update_task'));
	const unavailable = await names({ 'GET /v1/me': [500, { error: { code: 'server_error', message: 'down' } }] });
	assert.ok(unavailable.includes('my_tasks') && !unavailable.includes('create_task') && !unavailable.includes('log_time'));
	for (const t of TOOLS) {
		assert.equal(typeof t.description, 'string');
		assert.equal(t.inputSchema.type, 'object');
		assert.equal(t.annotations.readOnlyHint, !t.write, t.name);
	}
});

test('a read-only token cannot call a write tool', async () => {
	const { s, calls } = server({ 'GET /v1/me': ME('read') });
	const r = await s.handle(rpc(1, 'tools/call', { name: 'log_time', arguments: { task_id: 1, hours: 1 } }));
	assert.equal(r.error.code, -32602);
	assert.ok(!calls.some((c) => c.init.method !== 'GET'));
});

test('requests: bearer token, route parameter, JSON body', async () => {
	const { s, calls } = server({
		'GET /v1/me': ME('write'),
		'POST /v1/projects/3/tasks': [201, { data: { ...TASK, id: 40, name: 'New' } }],
	});
	const r = await s.handle(rpc(1, 'tools/call', {
		name: 'create_task', arguments: { project_id: 3, name: 'New', end_date: '2026-12-18', assignees: [2] },
	}));
	assert.ok(!r.result.isError, text(r));
	const post = calls.find((c) => c.key === 'POST /v1/projects/3/tasks');
	assert.equal(post.url.pathname, '/api.php');
	assert.equal(post.init.headers.Authorization, `Bearer ${CONFIG.token}`);
	assert.equal(post.init.headers['Content-Type'], 'application/json');
	assert.deepEqual(post.body, { name: 'New', end_date: '2026-12-18', assignees: [2] });
	assert.equal(JSON.parse(text(r)).assignees[0], 'Ana Lopez');
});

test('list_tasks maps the filters to query parameters', async () => {
	const { s, calls } = server({ 'GET /v1/tasks': [200, { data: [TASK], meta: { next_offset: 50 } }] }, { readOnly: true });
	const r = await s.handle(rpc(1, 'tools/call', {
		name: 'list_tasks', arguments: { project_id: 1, assigned_to: 'me', status: 'overdue', query: 'review' },
	}));
	const q = calls[0].url.searchParams;
	assert.equal(q.get('project'), '1');
	assert.equal(q.get('assigned'), 'me');
	assert.equal(q.get('overdue'), '1');
	assert.equal(q.get('open'), null);
	assert.equal(q.get('q'), 'review');
	const out = JSON.parse(text(r));
	assert.equal(out.next_offset, 50);
	assert.equal(out.items[0].name, 'Design review');
});

test('project_status: counts, overdue and open tasks', async () => {
	const umbrella = { ...TASK, id: 11, dynamic: true, hours_worked: 6.5 };
	const done = { ...TASK, id: 13, percent_complete: 100 };
	const later = { ...TASK, id: 14, end_date: '2999-01-01T17:00:00', dynamic: false };
	const { s } = server({
		'GET /v1/projects/1': [200, { data: { id: 1, name: 'P', short_name: 'P', company: { id: 1, name: 'C' }, status_name: 'In Progress', percent_complete: 50, description: 'd' } }],
		'GET /v1/projects/1/tasks': [200, { data: [umbrella, TASK, done, later], meta: { next_offset: null } }],
	}, { readOnly: true });
	const out = JSON.parse(text(await s.handle(rpc(1, 'tools/call', { name: 'project_status', arguments: { project_id: 1 } }))));
	assert.deepEqual(
		{ total: out.tasks.total, finished: out.tasks.finished, open: out.tasks.open, overdue: out.tasks.overdue, hours_worked: out.tasks.hours_worked },
		{ total: 3, finished: 1, open: 2, overdue: 1, hours_worked: 19.5 });
	assert.deepEqual(out.overdue_tasks.map((t) => t.id), [12]);
	assert.deepEqual(out.open_tasks.map((t) => t.id), [12, 14]);
});

test('API errors come back as tool errors, not protocol errors', async () => {
	const { s } = server({
		'GET /v1/me': ME('write'),
		'PATCH /v1/tasks/5': [403, { error: { code: 'forbidden', message: 'You may not edit this task.' } }],
	});
	const r = await s.handle(rpc(1, 'tools/call', { name: 'update_task', arguments: { task_id: 5, percent_complete: 10 } }));
	assert.equal(r.result.isError, true);
	assert.match(text(r), /HTTP 403, forbidden\): You may not edit this task/);
	const html = server({ 'GET /v1/users': [500, '<html>oops</html>'] }, { readOnly: true }).s;
	const r2 = await html.handle(rpc(2, 'tools/call', { name: 'list_users', arguments: {} }));
	assert.equal(r2.result.isError, true);
	assert.match(text(r2), /HTTP 500/);
});

test('arguments are checked before any request', async () => {
	const { s, calls } = server({ 'GET /v1/me': ME('write') });
	const bad = [
		['log_time', { task_id: 1 }, /hours is required/],
		['log_time', { task_id: 1, hours: 1, date: 'tomorrow' }, /date is not valid/],
		['update_task', { task_id: 0, priority: 1 }, /task_id is not valid/],
		['update_task', { task_id: 1, priority: 2 }, /priority is not valid/],
		['update_task', { task_id: 1, sneaky: 1 }, /Unknown argument: sneaky/],
		['update_task', { task_id: 1 }, /at least one field/],
		['list_tasks', { assigned_to: 'everyone' }, /assigned_to is not valid/],
		['create_task', { project_id: 1, name: 'x', assignees: ['2'] }, /assignees is not valid/],
		['create_task', { project_id: 1, name: 'x', duration: 100000 }, /duration is not valid/],
		['update_task', { task_id: 1, end_date: null }, /end_date is not valid/],
		['update_task', { task_id: 1, toString: 'bad' }, /Unknown argument: toString/],
	];
	for (const [name, args, re] of bad) {
		const r = await s.handle(rpc(1, 'tools/call', { name, arguments: args }));
		assert.equal(r.result.isError, true, name);
		assert.match(text(r), re);
	}
	assert.ok(calls.every((c) => c.key === 'GET /v1/me'));
	assert.equal(checkArgs(TOOLS.find((t) => t.name === 'log_time').inputSchema, null), 'Arguments must be an object.');
	assert.equal(checkArgs(TOOLS.find((t) => t.name === 'log_time').inputSchema, { task_id: 1, hours: 1.5, date: '2026-12-01T10:30' }), null);
});

test('get_task: logs the user may not read do not fail the call', async () => {
	const { s } = server({
		'GET /v1/tasks/12': [200, { data: TASK }],
		'GET /v1/tasks/12/logs': [403, { error: { code: 'forbidden', message: 'No.' } }],
	}, { readOnly: true });
	const out = JSON.parse(text(await s.handle(rpc(1, 'tools/call', { name: 'get_task', arguments: { task_id: 12 } }))));
	assert.equal(out.description, 'Review it');
	assert.equal(out.latest_logs, 'not visible to this user');
});

test('serve: one JSON message per line, parse errors answered', async () => {
	const { s } = server({ 'GET /v1/me': ME('read') });
	const input = new PassThrough();
	const output = new PassThrough();
	const done = serve(s, input, output);
	input.write('{"jsonrpc":"2.0","id":1,"method":"ping"}\n\nnot json\n');
	input.end(JSON.stringify(rpc(2, 'tools/list')) + '\n');
	await done;
	const replies = output.read().toString().trim().split('\n').map((l) => JSON.parse(l));
	assert.deepEqual(replies.map((r) => r.id).sort(), [1, 2, null].sort());
	assert.equal(replies.find((r) => r.id === null).error.code, -32700);
	assert.equal((await s.handle({})).error.code, -32600);
	assert.equal((await s.handle([])).error.code, -32600);
});

test('localNow has the API date format', () => {
	assert.equal(localNow(new Date(2026, 0, 2, 3, 4, 5)), '2026-01-02T03:04:05');
});

/** A fake API for create_plan: each created task gets the next id; fail names a task that is refused. */
function planApi({ fail, warn } = {}) {
	const bodies = [];
	let next = 100;
	return {
		bodies,
		request: async (method, path, { body }) => {
			assert.equal(method, 'POST');
			assert.equal(path, '/v1/projects/9/tasks');
			bodies.push(body);
			if (body.name === fail) {
				throw new ApiError(400, 'invalid_parameter', 'nope');
			}
			const id = next++;
			return { data: { id, name: body.name }, warnings: body.name === warn ? ['clash'] : undefined };
		},
	};
}

test('create_plan: parents and prerequisites first, keys resolved to the new ids', async () => {
	const api = planApi({ warn: 'Build' });
	const r = await createPlan(api, 9, [
		{ key: 'build', name: 'Build', parent: 'm1', depends_on: ['design', 44] },
		{ key: 'm1', name: 'Milestone', milestone: true },
		{ key: 'design', name: 'Design', parent: 'm1', duration: 3, duration_unit: 'days' },
	]);
	assert.equal(r.complete, true);
	assert.deepEqual(r.created.map((c) => c.key), ['m1', 'design', 'build']);
	assert.deepEqual(api.bodies[0], { name: 'Milestone', milestone: true });
	assert.deepEqual(api.bodies[1], { name: 'Design', duration: 3, duration_unit: 'days', parent_id: 100 });
	assert.deepEqual(api.bodies[2], { name: 'Build', parent_id: 100, depends_on: [101, 44] });
	assert.deepEqual(r.warnings, ['build (task 102): clash']);
});

test('create_plan: the whole plan is checked before anything is created', async () => {
	const bad = async (tasks, re) => {
		const api = planApi();
		await assert.rejects(createPlan(api, 9, tasks), re);
		assert.equal(api.bodies.length, 0);
	};
	await bad([{ key: 'a', name: 'A' }, { key: 'a', name: 'B' }], /used twice/);
	await bad([{ key: 'a', name: 'A', depends_on: ['zz'] }], /not a key of the plan/);
	await bad([{ key: 'a', name: 'A', depends_on: ['b'] }, { key: 'b', name: 'B', parent: 'a' }], /cycle: a -> b -> a/);
	await bad([{ key: 'a', name: 'A', depends_on: ['a'] }], /cycle/);
	await bad([{ key: 'a', name: 'A', priority: 5 }], /tasks\[0\]: priority/);
	await bad([{ key: 'a', name: 'A', depends_on: [1.5] }], /tasks\[0\]: depends_on/);
	await bad([{ key: 'a', name: 'A', colour: 'red' }], /Unknown argument: colour/);
});

test('create_plan: a refused task stops the plan and reports what was created', async () => {
	const api = planApi({ fail: 'B' });
	const r = await createPlan(api, 9, [
		{ key: 'a', name: 'A' }, { key: 'b', name: 'B', depends_on: ['a'] }, { key: 'c', name: 'C' },
	]);
	assert.equal(r.complete, false);
	assert.deepEqual(r.created, [{ key: 'a', id: 100, name: 'A' }]);
	assert.deepEqual(r.failed, { key: 'b', error: 'invalid_parameter: nope' });
	assert.deepEqual(r.not_created, ['c']);
});

test('create_plan through the server: items are checked as objects', async () => {
	const { s } = server({ 'GET /v1/me': ME('write') });
	const r = await s.handle(rpc(1, 'tools/call', { name: 'create_plan', arguments: { project_id: 9, tasks: ['x'] } }));
	assert.equal(r.result.isError, true);
	const r2 = await s.handle(rpc(2, 'tools/call', { name: 'create_plan', arguments: { project_id: 9, tasks: [] } }));
	assert.equal(r2.result.isError, true);
});

test('progress at creation, and moving a task under another or to the top level', async () => {
	const { s, calls } = server({
		'GET /v1/me': ME('write'),
		'PATCH /v1/tasks/12': [200, { data: TASK }],
		'POST /v1/projects/9/tasks': [201, { data: TASK }],
	});
	const call = async (name, args) => (await s.handle(rpc(1, 'tools/call', { name, arguments: args }))).result;
	await call('create_task', { project_id: 9, name: 'Done', percent_complete: 100 });
	assert.deepEqual(calls.at(-1).body, { name: 'Done', percent_complete: 100 });
	await call('create_plan', { project_id: 9, tasks: [{ key: 'a', name: 'A', percent_complete: 40 }] });
	assert.deepEqual(calls.at(-1).body, { name: 'A', percent_complete: 40 });
	await call('update_task', { task_id: 12, parent_id: 7 });
	assert.deepEqual(calls.at(-1).body, { parent_id: 7 });
	await call('update_task', { task_id: 12, parent_id: null });
	assert.deepEqual(calls.at(-1).body, { parent_id: null });
	const before = calls.length;
	for (const args of [{ parent_id: 0 }, { parent_id: 'x' }, { name: null }, { percent_complete: null }]) {
		assert.equal((await call('update_task', { task_id: 12, ...args })).isError, true);
	}
	assert.equal(calls.length, before);
});

test('dependencies, claims and deletes reach the API as documented', async () => {
	const saved = { ...TASK, depends_on: [7], claimed_by: { agent: 'wt-1', user_id: 1, since: '2026-12-21T10:00:00' } };
	const { s, calls } = server({
		'GET /v1/me': ME('write'),
		'PATCH /v1/tasks/12': [200, { data: saved, warnings: ['It starts before task 7 ends.'] }],
		'POST /v1/tasks/12/claim': [201, { data: saved }],
		'DELETE /v1/tasks/12/claim': [200, { data: TASK }],
		'DELETE /v1/tasks/12': [200, { data: { id: 12, deleted: true, dependents_updated: [] } }],
		'POST /v1/projects': [201, { data: { id: 5, name: 'New', short_name: 'New', company: { id: 1, name: 'Acme' }, status_name: 'Not Defined', description: '' } }],
	});
	const call = async (name, args) => JSON.parse(text(await s.handle(rpc(1, 'tools/call', { name, arguments: args }))));
	const u = await call('update_task', { task_id: 12, depends_on: [7] });
	assert.deepEqual(calls.at(-1).body, { depends_on: [7] });
	assert.deepEqual(u.depends_on, [7]);
	assert.deepEqual(u.warnings, ['It starts before task 7 ends.']);
	const c = await call('claim_task', { task_id: 12, agent: 'wt-1' });
	assert.deepEqual(calls.at(-1).body, { agent: 'wt-1' });
	assert.equal(c.claimed_by, 'wt-1 (since 2026-12-21T10:00:00)');
	await call('release_task', { task_id: 12, agent: 'wt-1', force: true });
	assert.equal(calls.at(-1).url.searchParams.get('agent'), 'wt-1');
	assert.equal(calls.at(-1).url.searchParams.get('force'), '1');
	assert.equal((await call('delete_task', { task_id: 12 })).deleted, true);
	assert.equal(calls.at(-1).init.method, 'DELETE');
	assert.equal((await call('create_project', { name: 'New' })).id, 5);
	assert.deepEqual(calls.at(-1).body, { name: 'New' });
	assert.equal(TOOLS.find((t) => t.name === 'delete_task').annotations.destructiveHint, true);
	assert.equal(TOOLS.filter((t) => t.annotations.destructiveHint).length, 1);
});

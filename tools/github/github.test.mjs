// Tests for integrations/github/dotpulse-github.mjs with Node's own test runner (make js-test,
// or node --test tools/github/*.test.mjs). No dependencies: the REST API is a fake fetch.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readConfig, findRefs, eventLogs, run } from '../../integrations/github/dotpulse-github.mjs';

const ENV = {
	DOTPULSE_URL: 'https://pm.example.com/',
	DOTPULSE_TOKEN: 'dpp_' + 'a'.repeat(40),
	GITHUB_EVENT_NAME: 'pull_request',
	GITHUB_EVENT_PATH: '/event.json',
	GITHUB_REPOSITORY: 'acme/web',
};

const PR = (over = {}) => ({
	action: 'opened',
	number: 45,
	repository: { full_name: 'acme/web' },
	sender: { login: 'octocat' },
	pull_request: {
		number: 45, title: 'Fix login (DP-12)', body: 'Also touches dp-7 and DP-12.', draft: false,
		merged: false, html_url: 'https://github.com/acme/web/pull/45',
		head: { ref: 'feature/DP-3-login', repo: { full_name: 'acme/web' } },
		base: { ref: 'main', repo: { full_name: 'acme/web' } },
	},
	...over,
});

/** A fake fetch: routes maps "METHOD /v1/path" to [status, body] or a function of the call. */
function fakeFetch(routes) {
	const calls = [];
	const fetch = async (url, init) => {
		const u = new URL(url);
		const key = `${init.method} ${u.searchParams.get('route')}`;
		const call = { key, url: u, init, body: init.body ? JSON.parse(init.body) : undefined };
		calls.push(call);
		let r = routes[key] || [404, { error: { code: 'not_found', message: 'No such endpoint.' } }];
		if (typeof r === 'function') {
			r = r(call);
		}
		const [status, body] = r;
		return { ok: status < 400, status, text: async () => (typeof body === 'string' ? body : JSON.stringify(body)) };
	};
	return { fetch, calls };
}

async function runWith(payload, routes, env = {}) {
	const f = fakeFetch(routes);
	const out = [];
	const code = await run({
		env: { ...ENV, ...env },
		fetchImpl: f.fetch,
		readFile: async () => JSON.stringify(payload),
		out: (s) => out.push(s),
	});
	return { code, out, calls: f.calls, posts: f.calls.filter((c) => c.init.method === 'POST') };
}

const NO_LOGS = [200, { data: [], total: 0 }];

test('readConfig: https unless local, prefix checked', () => {
	assert.equal(readConfig(ENV).url, 'https://pm.example.com');
	assert.equal(readConfig(ENV).prefix, 'DP');
	assert.throws(() => readConfig({ ...ENV, DOTPULSE_URL: 'http://pm.example.com' }), /https/);
	assert.equal(readConfig({ ...ENV, DOTPULSE_URL: 'http://localhost:8089/api.php/' }).url, 'http://localhost:8089');
	assert.throws(() => readConfig({ ...ENV, DOTPULSE_URL: 'https://pm.example.com/?a=1' }), /query string/);
	assert.throws(() => readConfig({ ...ENV, DOTPULSE_URL: 'https://pm.example.com/#frag' }), /fragment/);
	assert.throws(() => readConfig({ ...ENV, DOTPULSE_URL: 'https://u:p@pm.example.com' }), /credentials/);
	assert.throws(() => readConfig({ ...ENV, DOTPULSE_URL: '' }), /url/);
	assert.throws(() => readConfig({ ...ENV, DOTPULSE_PREFIX: 'D(P' }), /prefix/);
	assert.equal(readConfig({ ...ENV, DOTPULSE_PREFIX: 'WEB' }).prefix, 'WEB');
});

test('findRefs: whole references only, any case, no repeats, in order', () => {
	assert.deepEqual(findRefs(['Fix DP-12 and dp-7, again DP-12', 'feature/DP-3-x']), [12, 7, 3]);
	assert.deepEqual(findRefs(['XDP-1 DP-0 DP-01 DP-12a DP-1234567890 (DP-5)']), [5]);
	assert.deepEqual(findRefs(['WEB-4 DP-4'], 'WEB'), [4]);
	assert.deepEqual(findRefs([null, undefined, '']), []);
	assert.equal(findRefs([Array.from({ length: 30 }, (_, i) => `DP-${i + 1}`).join(' ')]).length, 30);
	const many = PR();
	many.pull_request.body = Array.from({ length: 30 }, (_, i) => `DP-${i + 1}`).join(' ');
	assert.equal(eventLogs('pull_request', many).length, 20);
});

test('eventLogs: opened PR logs every task it mentions', () => {
	const logs = eventLogs('pull_request', PR(), 'acme/web');
	assert.deepEqual(logs.map((l) => l.taskId), [12, 7, 3]);
	assert.equal(logs[0].key, 'PR acme/web#45 opened:');
	assert.equal(logs[0].summary, 'PR acme/web#45 opened: Fix login (DP-12)');
	assert.match(logs[0].description, /opened by octocat\.\nFix login \(DP-12\)\nhttps:\/\/github\.com\/acme\/web\/pull\/45$/);
});

test('eventLogs: merged, closed, draft, ready, ignored actions', () => {
	const merged = PR({ action: 'closed' });
	merged.pull_request.merged = true;
	assert.equal(eventLogs('pull_request', merged)[0].key, 'PR acme/web#45 merged:');
	assert.match(eventLogs('pull_request', merged)[0].description, /merged into main by octocat/);
	assert.equal(eventLogs('pull_request', PR({ action: 'closed' }))[0].key, 'PR acme/web#45 closed:');
	const draft = PR();
	draft.pull_request.draft = true;
	assert.equal(eventLogs('pull_request', draft)[0].key, 'PR acme/web#45 opened as draft:');
	assert.equal(eventLogs('pull_request_target', PR({ action: 'ready_for_review' }))[0].key, 'PR acme/web#45 ready for review:');
	assert.deepEqual(eventLogs('pull_request', PR({ action: 'synchronize' })), []);
	assert.deepEqual(eventLogs('issues', PR()), []);
});

test('eventLogs: an edit logs only the tasks it added', () => {
	const e = PR({ action: 'edited', changes: { title: { from: 'Fix login' }, body: { from: 'Also touches dp-7' } } });
	const logs = eventLogs('pull_request', e);
	assert.deepEqual(logs.map((l) => l.taskId), [12]);
	assert.equal(logs[0].key, 'PR acme/web#45 linked:');
	assert.deepEqual(eventLogs('pull_request', PR({ action: 'edited', changes: {} })), []);

	// More than 20 refs: adding a 21st links it; reordering an existing 21st logs nothing.
	const twenty = Array.from({ length: 20 }, (_, i) => `DP-${i + 1}`).join(' ');
	const add21 = PR({ action: 'edited', changes: { title: { from: 'x' }, body: { from: twenty } } });
	add21.pull_request.title = 'x';
	add21.pull_request.head.ref = 'main';
	add21.pull_request.body = `${twenty} DP-21`;
	assert.deepEqual(eventLogs('pull_request', add21).map((l) => l.taskId), [21]);

	const reorder = PR({ action: 'edited', changes: { title: { from: 'x' }, body: { from: `${twenty} DP-21` } } });
	reorder.pull_request.title = 'x';
	reorder.pull_request.head.ref = 'main';
	reorder.pull_request.body = `DP-21 ${twenty}`;
	assert.deepEqual(eventLogs('pull_request', reorder), []);
});

test('eventLogs: push groups new commits by task', () => {
	const logs = eventLogs('push', {
		ref: 'refs/heads/main',
		repository: { full_name: 'acme/web' },
		pusher: { name: 'octocat' },
		commits: [
			{ id: 'aaaaaaa1111', message: 'DP-12: first\n\nmore', url: 'https://github.com/acme/web/commit/aaaaaaa1111', distinct: true },
			{ id: 'bbbbbbb2222', message: 'DP-12 and DP-4: second', url: 'u2', distinct: true },
			{ id: 'ccccccc3333', message: 'DP-9 seen before', url: 'u3', distinct: false },
		],
	});
	assert.deepEqual(logs.map((l) => l.taskId), [12, 4]);
	assert.equal(logs[0].summary, 'Push acme/web@bbbbbbb: 2 commits to main');
	assert.match(logs[0].description, /^2 commits pushed to acme\/web main by octocat\.\n\naaaaaaa DP-12: first\n/);
	assert.equal(logs[1].summary, 'Push acme/web@bbbbbbb: 1 commit to main');
});

test('run: posts a 0-hour log per task; unknown tasks warn without failing', async () => {
	const r = await runWith(PR(), {
		'GET /v1/tasks/12/logs': NO_LOGS,
		'POST /v1/tasks/12/logs': [201, { data: { id: 1 } }],
		'GET /v1/tasks/7/logs': [404, { error: { code: 'not_found', message: 'No such task.' } }],
		'GET /v1/tasks/3/logs': [403, { error: { code: 'forbidden', message: 'No.' } }],
		'POST /v1/tasks/3/logs': [403, { error: { code: 'forbidden', message: 'No.' } }],
	});
	assert.equal(r.code, 0);
	assert.deepEqual(r.posts.map((c) => c.key), ['POST /v1/tasks/12/logs', 'POST /v1/tasks/3/logs']);
	assert.deepEqual(r.posts[0].body, {
		hours: 0, summary: 'PR acme/web#45 opened: Fix login (DP-12)', description: r.posts[0].body.description,
	});
	assert.equal(r.posts[0].init.headers.Authorization, ENV.DOTPULSE_TOKEN.replace(/^/, 'Bearer '));
	assert.equal(r.calls[0].url.origin + r.calls[0].url.pathname, 'https://pm.example.com/api.php');
	assert.ok(r.out.includes('dotPulse: logged on DP-12.'));
	assert.equal(r.out.filter((s) => s.startsWith('::warning::')).length, 2);
});

test('run: a re-run adds nothing twice', async () => {
	const r = await runWith(PR(), {
		'GET /v1/tasks/12/logs': [200, { data: [{ summary: 'PR acme/web#45 opened: Old title' }] }],
		'GET /v1/tasks/7/logs': NO_LOGS,
		'POST /v1/tasks/7/logs': [201, { data: { id: 2 } }],
		'GET /v1/tasks/3/logs': [200, { data: [{ summary: 'PR acme/web#45 merged: x' }] }],
		'POST /v1/tasks/3/logs': [201, { data: { id: 3 } }],
	});
	assert.equal(r.code, 0);
	assert.deepEqual(r.posts.map((c) => c.key), ['POST /v1/tasks/7/logs', 'POST /v1/tasks/3/logs']);
	assert.ok(r.out.includes('dotPulse: DP-12 already has this log.'));
});

test('run: a refused token or an unreachable site fails the step', async () => {
	const ro = await runWith(PR(), {
		'GET /v1/tasks/12/logs': NO_LOGS,
		'POST /v1/tasks/12/logs': [403, { error: { code: 'read_only_token', message: 'This token can only read.' } }],
	});
	assert.equal(ro.code, 1);
	assert.equal(ro.posts.length, 1);
	assert.ok(ro.out.at(-1).startsWith('::error::dotPulse: DP-12: This token can only read.'));
	const bad = await runWith(PR(), { 'GET /v1/tasks/12/logs': [401, { error: { code: 'unauthorized', message: 'Bad token.' } }] });
	assert.equal(bad.code, 1);
	const off = await runWith(PR(), { 'GET /v1/tasks/12/logs': [404, '<html>'] });
	assert.equal(off.code, 1);
	assert.match(off.out.at(-1), /is the API turned on/);
});

test('run: no reference, no token, forks, untrusted titles', async () => {
	const none = PR();
	none.pull_request.title = 'Nothing';
	none.pull_request.body = '';
	none.pull_request.head.ref = 'x';
	const n = await runWith(none, {});
	assert.equal(n.code, 0);
	assert.equal(n.calls.length, 0);

	const fork = PR();
	fork.pull_request.head.repo.full_name = 'someone/web';
	const f = await runWith(fork, {}, { DOTPULSE_TOKEN: '' });
	assert.equal(f.code, 0);
	assert.match(f.out[0], /^::notice::.*forks/);
	const deletedFork = PR();
	deletedFork.pull_request.head = { ref: 'patch-1', repo: null };
	const df = await runWith(deletedFork, {}, { DOTPULSE_TOKEN: '' });
	assert.equal(df.code, 0);
	assert.match(df.out[0], /^::notice::.*forks/);
	const missing = await runWith(PR(), {}, { DOTPULSE_TOKEN: '' });
	assert.equal(missing.code, 1);

	// A title cannot start a workflow command line of its own.
	const evil = PR();
	evil.pull_request.title = 'DP-12\n::error::owned';
	const e = await runWith(evil, { 'GET /v1/tasks/12/logs': NO_LOGS, 'POST /v1/tasks/12/logs': [201, { data: {} }] });
	assert.ok(e.out.every((s) => !s.includes('\n')));
	assert.equal(e.posts[0].body.summary, 'PR acme/web#45 opened: DP-12 ::error::owned');
});

test('run: an unreadable event fails the step', async () => {
	const out = [];
	const code = await run({ env: ENV, fetchImpl: async () => { throw new Error('no'); }, readFile: async () => { throw new Error('ENOENT'); }, out: (s) => out.push(s) });
	assert.equal(code, 1);
	assert.match(out[0], /GITHUB_EVENT_PATH/);
});

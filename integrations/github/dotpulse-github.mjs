#!/usr/bin/env node
/**
 * dotPulse for GitHub: a GitHub Action step that logs pull requests (and, if wanted, pushed
 * commits) on the dotPulse tasks they mention, as DP-123. See integrations/github/README.md.
 *
 * It only adds task logs (0 hours) through the REST API (api.php, see
 * website/docs/developer/api.md): it never changes a task's progress or status. Every log is
 * written as the token's user, so use a token of a dedicated user ("GitHub") that may log
 * work on the projects concerned.
 *
 * Runs on the GitHub runner with Node 18 or later and no dependencies. Settings:
 *   DOTPULSE_URL, DOTPULSE_TOKEN (read-and-write), DOTPULSE_PREFIX (default DP),
 *   DOTPULSE_ALLOW_HTTP=1 (http outside localhost);
 *   GITHUB_EVENT_NAME, GITHUB_EVENT_PATH, GITHUB_REPOSITORY are set by GitHub.
 */

const VERSION = '1.0.0';
const TIMEOUT_MS = 30000;
/** At most this many tasks per event, so a pasted list cannot flood the site. */
const MAX_TASKS = 20;
/** Commits listed in one push log. */
const MAX_COMMITS = 20;

// ---- configuration

export function readConfig(env = process.env) {
	const url = (env.DOTPULSE_URL || '').trim().replace(/\/+(?:api\.php\/?)?$/, '');
	const token = (env.DOTPULSE_TOKEN || '').trim();
	const prefix = (env.DOTPULSE_PREFIX || 'DP').trim();
	if (!url) {
		throw new Error('Set the url input (the address of your dotPulse site).');
	}
	let parsed;
	try {
		parsed = new URL(url);
	} catch {
		throw new Error(`The url input is not a valid address: ${url}`);
	}
	if (parsed.username || parsed.password || parsed.search || parsed.hash) {
		throw new Error('The url input must not include credentials, a query string or a #fragment.');
	}
	const local = ['localhost', '127.0.0.1', '[::1]'].includes(parsed.hostname);
	if (parsed.protocol !== 'https:' && !(parsed.protocol === 'http:' && (local || env.DOTPULSE_ALLOW_HTTP === '1'))) {
		throw new Error('The url must use https: the token is sent with every request.');
	}
	if (!/^[A-Za-z][A-Za-z0-9]{0,9}$/.test(prefix)) {
		throw new Error('The prefix must be a letter followed by up to 9 letters or digits (default DP).');
	}
	return { url, token, prefix };
}

// ---- REST API client

export class ApiError extends Error {
	constructor(status, code, message) {
		super(message);
		this.status = status;
		this.code = code;
	}
}

export class DotPulseApi {
	constructor(config, fetchImpl = globalThis.fetch) {
		this.config = config;
		this.fetch = fetchImpl;
	}

	/** Calls api.php?route=/v1/...: works on servers that do not pass PATH_INFO too. */
	async request(method, path, { query = {}, body } = {}) {
		const url = new URL(this.config.url + '/api.php');
		url.searchParams.set('route', path);
		for (const [k, v] of Object.entries(query)) {
			url.searchParams.set(k, String(v));
		}
		const headers = {
			Authorization: `Bearer ${this.config.token}`,
			Accept: 'application/json',
			'User-Agent': `dotpulse-github/${VERSION}`,
		};
		if (body !== undefined) {
			headers['Content-Type'] = 'application/json';
		}
		let response;
		try {
			response = await this.fetch(url, {
				method,
				headers,
				body: body === undefined ? undefined : JSON.stringify(body),
				signal: AbortSignal.timeout(TIMEOUT_MS),
				redirect: 'error',
			});
		} catch (e) {
			throw new ApiError(0, 'network_error', `Could not reach ${this.config.url}: ${e.message}`);
		}
		const text = await response.text();
		let json = null;
		try {
			json = JSON.parse(text);
		} catch {
			// handled below
		}
		if (!response.ok) {
			const err = json && json.error;
			throw new ApiError(response.status, err ? err.code : 'http_error',
				err ? err.message : `HTTP ${response.status} from ${this.config.url} (is the API turned on?)`);
		}
		if (!json) {
			throw new ApiError(response.status, 'invalid_response', 'The site did not answer with JSON.');
		}
		return json;
	}
}

// ---- what to log

/** The task ids mentioned as PREFIX-123 in the texts, in order of appearance, without repeats. */
export function findRefs(texts, prefix = 'DP') {
	const re = new RegExp(`(?<![A-Za-z0-9])${prefix}-([1-9][0-9]{0,8})(?![0-9A-Za-z])`, 'gi');
	const ids = [];
	for (const t of texts) {
		for (const m of String(t || '').matchAll(re)) {
			const id = Number(m[1]);
			if (!ids.includes(id)) {
				ids.push(id);
			}
		}
	}
	return ids;
}

const oneLine = (s, max = 200) => {
	const t = String(s || '').replace(/\s+/g, ' ').trim();
	return t.length > max ? t.slice(0, max - 1) + '…' : t;
};

/**
 * The logs one GitHub event asks for: [{ taskId, key, summary, description }]. key starts the
 * summary and identifies the event, so a re-run of the same workflow adds nothing twice.
 */
export function eventLogs(eventName, payload, repository, prefix = 'DP') {
	if (eventName === 'pull_request' || eventName === 'pull_request_target') {
		return pullRequestLogs(payload, repository, prefix);
	}
	if (eventName === 'push') {
		return pushLogs(payload, repository, prefix);
	}
	return [];
}

function pullRequestLogs(payload, repository, prefix) {
	const pr = payload.pull_request;
	if (!pr) {
		return [];
	}
	const texts = [pr.title, pr.body, pr.head && pr.head.ref];
	let ids = findRefs(texts, prefix);
	let what;
	switch (payload.action) {
		case 'opened':
			what = pr.draft ? 'opened as draft' : 'opened';
			break;
		case 'reopened':
			what = 'reopened';
			break;
		case 'ready_for_review':
			what = 'ready for review';
			break;
		case 'closed':
			what = pr.merged ? 'merged' : 'closed';
			break;
		case 'edited': {
			// Only the tasks the edit added: the others were logged when the PR was opened.
			const c = payload.changes || {};
			const before = findRefs([
				c.title ? c.title.from : pr.title,
				c.body ? c.body.from : pr.body,
				pr.head && pr.head.ref,
			], prefix);
			ids = ids.filter((id) => !before.includes(id));
			what = 'linked';
			break;
		}
		default:
			return [];
	}
	const repo = (payload.repository && payload.repository.full_name) || repository || '';
	const key = `PR ${repo}#${pr.number} ${what}:`;
	const by = payload.sender && payload.sender.login ? ` by ${payload.sender.login}` : '';
	let line = `Pull request ${repo}#${pr.number} ${what}${by}`;
	if (what === 'merged' && pr.base && pr.base.ref) {
		line = `Pull request ${repo}#${pr.number} merged into ${pr.base.ref}${by}`;
	}
	const description = `${line}.\n${oneLine(pr.title, 500)}\n${pr.html_url || ''}`.trim();
	return ids.slice(0, MAX_TASKS).map((taskId) => ({
		taskId, key, summary: `${key} ${oneLine(pr.title)}`.slice(0, 255), description,
	}));
}

function pushLogs(payload, repository, prefix) {
	const branch = String(payload.ref || '').replace(/^refs\/heads\//, '');
	const repo = (payload.repository && payload.repository.full_name) || repository || '';
	// Commits already pushed to another branch of the repository (distinct: false) were
	// logged then.
	const commits = (payload.commits || []).filter((c) => c.distinct !== false);
	const byTask = new Map();
	for (const c of commits) {
		for (const id of findRefs([c.message], prefix)) {
			if (!byTask.has(id)) {
				byTask.set(id, []);
			}
			byTask.get(id).push(c);
		}
	}
	return [...byTask.entries()].slice(0, MAX_TASKS).map(([taskId, list]) => {
		const shown = list.slice(0, MAX_COMMITS);
		const lines = shown.map((c) => `${String(c.id).slice(0, 7)} ${oneLine(String(c.message).split('\n')[0], 120)}\n${c.url || ''}`);
		if (list.length > shown.length) {
			lines.push(`and ${list.length - shown.length} more`);
		}
		const key = `Push ${repo}@${String(list[list.length - 1].id).slice(0, 7)}:`;
		const n = list.length === 1 ? '1 commit' : `${list.length} commits`;
		return {
			taskId,
			key,
			summary: `${key} ${n} to ${branch}`.slice(0, 255),
			description: `${n} pushed to ${repo} ${branch}${payload.pusher && payload.pusher.name ? ` by ${payload.pusher.name}` : ''}.\n\n${lines.join('\n')}`,
		};
	});
}

// ---- run

/** Logs the event on its tasks. Returns the exit code: 0, or 1 when the site refused the token. */
export async function run({ env = process.env, fetchImpl = globalThis.fetch, readFile, out = console.log } = {}) {
	// GitHub reads lines that start with :: as commands: PR titles must not start a line.
	const say = (s) => out(String(s).replace(/[\r\n]+/g, ' '));
	let config;
	try {
		config = readConfig(env);
	} catch (e) {
		say(`::error::dotPulse: ${e.message}`);
		return 1;
	}
	if (!readFile) {
		readFile = (await import('node:fs/promises')).readFile;
	}
	const eventName = env.GITHUB_EVENT_NAME || '';
	let payload;
	try {
		payload = JSON.parse(await readFile(env.GITHUB_EVENT_PATH || '', 'utf8'));
	} catch (e) {
		say(`::error::dotPulse: cannot read the GitHub event (GITHUB_EVENT_PATH): ${e.message}`);
		return 1;
	}
	const logs = eventLogs(eventName, payload, env.GITHUB_REPOSITORY, config.prefix);
	if (!logs.length) {
		say(`dotPulse: no ${config.prefix}-123 reference to log for this ${eventName || 'event'}.`);
		return 0;
	}
	if (!config.token) {
		const pr = payload.pull_request;
		if (pr && pr.base && pr.base.repo && (!pr.head || !pr.head.repo || pr.head.repo.full_name !== pr.base.repo.full_name)) {
			say('::notice::dotPulse: skipped, GitHub does not give secrets to pull requests from forks.');
			return 0;
		}
		say('::error::dotPulse: the token input is empty (add a DOTPULSE_TOKEN secret).');
		return 1;
	}
	const api = new DotPulseApi(config, fetchImpl);
	for (const log of logs) {
		const ref = `${config.prefix}-${log.taskId}`;
		try {
			if (await alreadyLogged(api, log)) {
				say(`dotPulse: ${ref} already has this log.`);
				continue;
			}
			await api.request('POST', `/v1/tasks/${log.taskId}/logs`, {
				body: { hours: 0, summary: log.summary, description: log.description },
			});
			say(`dotPulse: logged on ${ref}.`);
		} catch (e) {
			if (e instanceof ApiError && (e.code === 'not_found' || e.code === 'forbidden')) {
				// A typo or a task of another site: worth a look, not a failed build.
				say(`::warning::dotPulse: ${ref}: no such task, or the token's user may not log work on it.`);
				continue;
			}
			say(`::error::dotPulse: ${ref}: ${e.message}`);
			return 1;
		}
	}
	return 0;
}

/** Whether the task's newest logs already hold one for this event. */
async function alreadyLogged(api, log) {
	let page;
	try {
		page = await api.request('GET', `/v1/tasks/${log.taskId}/logs`, { query: { limit: 200 } });
	} catch (e) {
		if (e instanceof ApiError && e.code === 'forbidden') {
			return false; // may log but not read logs: log anyway
		}
		throw e;
	}
	return (page.data || []).some((l) => String(l.summary || '').startsWith(log.key));
}

const isMain = process.argv[1] && import.meta.url === (await import('node:url')).pathToFileURL(process.argv[1]).href;
if (isMain) {
	process.exitCode = await run();
}

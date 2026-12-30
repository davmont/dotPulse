# REST API

dotPulse has a JSON API for scripts and other tools: list and search projects and tasks,
create and update tasks, and log work. AI assistants use it through the
[MCP server](../user-guide/ai-assistants.md). It is served by `api.php` and is **off by default**.

The code is in [`api.php`](https://github.com/davmont/dotPulse/blob/devel/api.php),
[`classes/api.class.php`](https://github.com/davmont/dotPulse/blob/devel/classes/api.class.php)
and [`classes/apitoken.class.php`](https://github.com/davmont/dotPulse/blob/devel/classes/apitoken.class.php).

## Turning it on

A system administrator ticks **Enable the REST API** (`api_enabled`) in
**System Admin › Security and sessions** (see
[API and audit](../administration/settings.md#api-and-audit)). While it is off,
`api.php` answers every request with `404 api_disabled` and the **API tokens**
tab is hidden. Turning it off stops every token at once; the tokens are kept and
work again when it is turned back on.

## Tokens

Each user creates their own tokens: **My Info**, then the **API tokens** tab (see
[API tokens](../user-guide/preferences.md#api-tokens) in the user guide).

- **Name:** what the token is for ("CI bot", "time tracker").
- **Access:** *Read only* (GET requests only) or *Read and write*.
- **Expires:** 30, 90 (the default) or 365 days, or never.

The token (`dpp_` followed by 40 hex digits) is shown **once**, right after it is
created. dotPulse stores only its SHA-256 and its first 12 characters, so a lost
token cannot be shown again: revoke it and create a new one. The tab lists each
token's name, first characters, access, when it was created, when it expires and
when it was last used, with a **Revoke** button. A user can have at most 20 tokens.

Administrators who may edit users see the tab of every user and can revoke their
tokens, but cannot create tokens for them (see
[API tokens](../administration/users.md#api-tokens) in the administration guide).

A token acts **as its user**: it reaches exactly what the user can see and change in
the web interface, no more. A read-and-write token of a user with read-only
permissions still cannot change anything.

## Requests and responses

```
GET /api.php/v1/projects HTTP/1.1
Host: pm.example.com
Authorization: Bearer dpp_0123456789abcdef0123456789abcdef01234567
```

```sh
curl -H "Authorization: Bearer $TOKEN" https://pm.example.com/api.php/v1/me
```

- **Address:** `https://<your site>/api.php/v1/...`. Where the server does not pass the
  path after `api.php` (some nginx setups), use `api.php?route=/v1/...` instead.
- **Bodies** of POST and PATCH requests are JSON objects sent with
  `Content-Type: application/json`, at most 64 KB. Unknown fields are ignored.
- **Responses** are JSON in UTF-8. Single records are `{"data": {...}}`.
- **Lists** take `limit` (1-200, default 50) and `offset`, and return
  `{"data": [...], "meta": {"limit": 50, "offset": 0, "next_offset": 50}}`.
  `next_offset` is the `offset` of the next page, or `null` on the last page.
- **Numbers in the query string** (`limit`, `offset` and the filters that take an
  id) are non-negative integers; anything else answers `400 invalid_parameter`.
- **Dates** are in the server's local time, as `YYYY-MM-DDTHH:MM:SS`; empty dates are
  `null`.
- **Errors** use the HTTP status and a body such as
  `{"error": {"code": "not_found", "message": "No such task."}}`:

  | Status | Code | When |
  | --- | --- | --- |
  | 400 | `invalid_parameter`, `invalid_body` | A parameter or the body is wrong |
  | 401 | `unauthorized` | No token, an unknown, expired or revoked one, or its user may no longer log in |
  | 403 | `read_only_token` | A read-only token sent a POST or PATCH |
  | 403 | `forbidden` | The user may see the task but not change it, or not read its logs |
  | 404 | `api_disabled` | The API is turned off |
  | 404 | `not_found` | No such endpoint, or no such record *for this user* |
  | 405 | `method_not_allowed` | The `Allow` header lists the methods |
  | 413 | `body_too_large` | The body is over 64 KB |
  | 415 | `unsupported_media_type` | The body is not sent as `application/json` |
  | 422 | `not_saved` | The record was refused when saving |
  | 429 | `too_many_attempts` | 20 failed authentications from one address in 10 minutes |
  | 500 | `server_error` | Logged in the PHP error log as "dotPulse API: ..." |
  | 503 | `not_installed` | dotPulse is not installed yet |

  A 401 response also carries `WWW-Authenticate: Bearer realm="dotPulse"`. The 429
  block applies to every request from that address, with a valid token or not,
  until the oldest failure is 10 minutes old. Requests without a token are not
  counted as failures.

## Endpoints

| Method and path | Needs | Returns |
| --- | --- | --- |
| `GET /v1/me` | | The token's user |
| `GET /v1/projects` | | Projects, a list |
| `POST /v1/projects` | write token | The new project (201) |
| `GET /v1/projects/{id}` | | One project |
| `GET /v1/projects/{id}/tasks` | | The project's tasks, a list |
| `POST /v1/projects/{id}/tasks` | write token | The new task (201) |
| `GET /v1/tasks` | | Tasks, a list |
| `GET /v1/tasks/{id}` | | One task |
| `PATCH /v1/tasks/{id}` | write token | The task |
| `DELETE /v1/tasks/{id}` | write token | What was deleted |
| `POST /v1/tasks/{id}/claim` | write token | The task, claimed (201) |
| `DELETE /v1/tasks/{id}/claim` | write token | The task, released |
| `GET /v1/tasks/{id}/logs` | | The task's work log, a list |
| `POST /v1/tasks/{id}/logs` | write token | The new log entry (201) |
| `GET /v1/users` | | The users the token's user can assign tasks to |

### GET /v1/me

The token's user: `id`, `username`, `first_name`, `last_name`, `email`, `company_id`,
`locale`, `token_scope` (`read` or `write`) and `server_time` (the server's current
local time).

### GET /v1/projects

Projects the user may view, by name. Filters: `status` (a value of the ProjectStatus
list, for example 3 = In Progress), `company` (company id) and `q` (text in the name
or short name, at most 100 characters).

```json
{
  "id": 1, "name": "Website relaunch", "short_name": "WEB",
  "company": {"id": 2, "name": "Acme"},
  "status": 3, "status_name": "In Progress", "priority": 0, "owner_id": 1,
  "start_date": "2026-11-01T09:00:00", "end_date": "2027-01-31T18:00:00",
  "percent_complete": 35.5, "color": "#1b4f9c", "description": "..."
}
```

`percent_complete` is computed from the project's tasks.

### POST /v1/projects

Creates a project, as the project form does: the token's user is its creator. Fields:

| Field | Required | |
| --- | --- | --- |
| `name` | yes | Cut to 255 characters |
| `short_name` | no | Cut to 10 characters; default: the start of the name |
| `company_id` | no | A company the user may view. Default: the user's company (required when the user belongs to none) |
| `description` | no | Text |
| `start_date`, `end_date` | no | Dates as in logs below. Start defaults to today; a date without a time starts at 00:00 and ends at 23:59:59 |
| `owner_id` | no | A user id; default: the token's user |
| `status` | no | A value of the ProjectStatus list (default 0, Not Defined) |
| `priority` | no | -1, 0 or 1 |

Needs a write token and add permission on projects. Returns 201 and the project.

### GET /v1/projects/{id}

One project.

### GET /v1/projects/{id}/tasks

The project's tasks the user may view, in start date order. Same format as below.

### GET /v1/tasks

Tasks the user may view, by project and start date. Filters:

- `project`: a project id;
- `assigned`: `me` or a user id;
- `open`: `1` for tasks below 100 %, `0` for finished ones;
- `overdue`: `1` for unfinished tasks whose end date has passed;
- `q`: text in the task's name (at most 100 characters).

```json
{
  "id": 12, "name": "Design review", "project_id": 1, "parent_id": null,
  "milestone": false, "dynamic": false, "owner_id": 1,
  "start_date": "2026-11-03T09:00:00", "end_date": "2026-11-05T18:00:00",
  "duration": 3, "duration_unit": "days", "status": 0, "priority": 0,
  "percent_complete": 40, "hours_worked": 6.5,
  "assignees": [{"user_id": 2, "name": "Ana Lopez", "percent": 100}],
  "depends_on": [10, 11],
  "claimed_by": {"agent": "feature-login", "user_id": 1, "since": "2026-11-03T10:15:00"}
}
```

`depends_on` lists the tasks this one depends on. `claimed_by` is `null` unless an
agent has claimed the task (see `POST /v1/tasks/{id}/claim`).
`parent_id` is `null` for top-level tasks. `duration_unit` is `days` or `hours`.
`status` is 0 (active) or -1 (inactive); `priority` is -1 (low), 0 (normal) or 1
(high).

### GET /v1/tasks/{id}

One task, with its `description`.

### PATCH /v1/tasks/{id}

Changes the fields sent, at least one of:

| Field | |
| --- | --- |
| `percent_complete` | An integer, 0-100. Setting 100 % on a task without an end date sets the end date to now, as the web form does. Refused (422 `dynamic_task`) for a dynamic task whose progress comes from its subtasks. |
| `priority` | -1, 0 or 1 |
| `name` | Text, cut to 255 characters |
| `description` | Text |
| `start_date`, `end_date` | Dates as in logs below; a date without a time as when creating a task. Refused (422 `dynamic_task`) for a task whose dates come from its subtasks; when *Restrict Task Time Editing* is enabled, only the task owner, project owner or an administrator may change dates (403 otherwise). Tasks that depend on this one move as in the web form. |
| `assignees` | A list of user ids (see `GET /v1/users`); replaces the assignees, each at 100 % |
| `depends_on` | A list of ids of tasks of the same project; replaces the task's dependencies (`[]` removes them). A task cannot depend on itself, or on a task that already depends on it (400). |
| `parent_id` | A task of the same project to move this one under, with its subtasks; `null` moves it to the top level. Refused (400) under itself, one of its subtasks or a task it depends on. |

Needs a write token and edit permission on the task. Returns the task.

When the task's dates clash with its dependencies (it starts before a task it depends
on ends, or a task that depends on it starts before it ends), the answer has a
`warnings` list next to `data`. Dates are not moved for you: change them, or the
dependencies, if the clash is a mistake. A milestone dated without a time does not
clash with tasks that end or start on its own day.

```sh
curl -X PATCH -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" \
  -d '{"percent_complete": 100}' https://pm.example.com/api.php/v1/tasks/12
```

### POST /v1/projects/{id}/tasks

Adds a task to the project, owned and created by the token's user. Fields:

| Field | Required | |
| --- | --- | --- |
| `name` | yes | Cut to 255 characters |
| `description` | no | Text |
| `start_date`, `end_date` | no | Dates as in logs below. A date without a time means the start of the working day for `start_date` and its end for `end_date` (*Calendar Start Hour* and *Calendar End Hour* in System Admin). Start defaults to today, end to the end of the start's day. |
| `duration`, `duration_unit` | no | A number, in `hours` (default) or `days` |
| `priority` | no | -1, 0 or 1 |
| `milestone` | no | `true` for a milestone |
| `percent_complete` | no | An integer, 0-100 (default 0), for work already started or done |
| `parent_id` | no | A task of the same project the user may view |
| `assignees` | no | User ids (see `GET /v1/users`), each at 100 %. Default: the token's user, as in the web form. |
| `depends_on` | no | Ids of tasks of the same project this one depends on |

Needs a write token, view permission on the project and add permission on tasks.
Returns 201 and the task, with `warnings` as for `PATCH`. Assignment mails, due-date reminders and project webhooks
follow the site's configuration, as in the web form.

```sh
curl -X POST -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" \
  -d '{"name": "Write the release notes", "end_date": "2026-12-18"}' \
  https://pm.example.com/api.php/v1/projects/1/tasks
```

### DELETE /v1/tasks/{id}

Deletes a task created by mistake. A task with subtasks (409 `has_subtasks`) or with
work logged on it (409 `has_work`) is refused: delete those in the web pages, which
delete the subtasks and logs too. Tasks that depended on it lose that dependency.

Needs a write token and delete permission on the task. Returns
`{"data": {"id", "name", "project_id", "deleted": true, "dependents_updated": [ids]}}`.

### POST /v1/tasks/{id}/claim

For agents working on the same project in parallel: marks the task as being worked on
by one agent, so the others leave it alone. The body names the agent:
`{"agent": "feature-login"}` (1 to 100 characters, for example the session's branch
or worktree). The first claim wins; another agent gets 409 `claimed` until it is
released. Claiming again with the same name renews the claim. Assignees do not change.

Needs a write token and edit permission on the task. Returns 201 and the task.

### DELETE /v1/tasks/{id}/claim

Ends a claim: `?agent=feature-login` for the agent's own claim (409 for another
agent's), or `?force=1` for whoever's claim it is, such as a session that stopped
without releasing its task. Needs a write token and edit permission on the task.
Returns the task.

### GET /v1/users

The users the token's user can assign tasks to, as the task form lists them:
`[{"id": 2, "name": "Lopez, Ana"}]`. Without view permission on users, only the
token's user.

### GET /v1/tasks/{id}/logs

The task's work log, newest first, in pages like the other lists:
`id`, `task_id`, `creator_id`, `date`, `hours`, `summary`, `description`, `costcode`,
`problem`. Needs view permission on task logs.

### POST /v1/tasks/{id}/logs

Logs work on a task, as the token's user. Fields:

| Field | Required | |
| --- | --- | --- |
| `hours` | yes | 0-999, decimals allowed |
| `date` | no | `YYYY-MM-DD` or `YYYY-MM-DDTHH:MM:SS` (a space instead of `T`, and no seconds, are accepted too); default now |
| `summary`, `description` | no | Text. The summary is cut to 255 characters. |
| `costcode` | no | Cut to 8 characters |
| `problem` | no | `true` flags the log as a problem |
| `percent_complete` | no | Also sets the task's progress (an integer, 0-100). Refused (422 `dynamic_task`) for a dynamic task whose progress comes from its subtasks. |

Needs a write token, edit permission on the task and add permission on task logs,
like the Log tab. Returns 201 and the log. Add-on modules that extend the web form's
log (Unit cost) are not updated by the API.

```sh
curl -X POST -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" \
  -d '{"hours": 1.5, "summary": "Review"}' https://pm.example.com/api.php/v1/tasks/12/logs
```

## Permissions

Every request runs the same checks as the web pages, for the token's user (see
[Permissions](secure-code.md#permissions)):

- projects: module permission, company and project allow/deny rules;
- tasks: the project's permission plus the task's own access level (public,
  protected, participant, private, privileged);
- changes: edit permission on the task, and add permission on task logs for logging.

Every change (POST and PATCH) is written to the [audit log](../administration/audit-and-maintenance.md#audit-log)
as `api.write`, with the method, the path and the token's name: give each tool or AI
agent its own token, named after it.

A record the user may not see answers 404, the same as a record that does not exist,
so ids cannot be probed. A user who is deactivated (no role left) can no longer use
their tokens.

## Web server notes

- **Apache** passes the `Authorization` header to `mod_php`. With PHP-FPM or CGI the
  root `.htaccess` copies it (`SetEnvIf Authorization`); without `.htaccess` add the
  same line, or `CGIPassAuth On`, to the site configuration.
- **nginx** passes the header to PHP-FPM as `HTTP_AUTHORIZATION` by default. For
  `api.php/v1/...` addresses the PHP location must accept a path after the script:

  ```nginx
  location ~ ^/api\.php(/|$) {
      fastcgi_split_path_info ^(/api\.php)(/.*)$;
      fastcgi_param PATH_INFO $fastcgi_path_info;
      include fastcgi_params;
      fastcgi_param SCRIPT_FILENAME $document_root/api.php;
      fastcgi_pass php-fpm;
  }
  ```

  Otherwise use `api.php?route=/v1/...`.
- Use **HTTPS**: the token travels in every request.
- Responses carry `Cache-Control: no-store`, `X-Content-Type-Options: nosniff` and a
  `Content-Security-Policy` of `default-src 'none'`, and set no cookies. Browsers on
  other sites cannot call the API: no CORS headers are sent.

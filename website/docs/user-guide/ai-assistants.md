# AI assistants

dotPulse can be connected to AI assistants that support the
[Model Context Protocol](https://modelcontextprotocol.io) (MCP), such as Claude Desktop
and Claude Code. Once connected, you can ask the assistant things like:

- "What are my tasks this week? Which ones are overdue?"
- "Log 2 hours on the design review: finished the mock-ups, it's at 80 %."
- "Write a status report for the website relaunch project."
- "Add a task 'Write the release notes' to the website project, due on Friday, for Ana."
- "Plan the mobile app project: milestones, tasks and dependencies, over the next two months."

The assistant works **as you**: it sees what you can see and changes only what you can
change. Every change it makes is recorded in the [audit log](../administration/audit-and-maintenance.md#audit-log)
with the name of its token.

## What you need

- The REST API turned on. Only a system administrator can do it
  ([API and audit](../administration/settings.md#api-and-audit)).
- [Node.js](https://nodejs.org) 18 or later on your computer.
- The file `mcp/dotpulse-mcp.mjs` from the dotPulse download. It runs on your computer,
  not on the dotPulse server. Copy it to a folder of your own.

## Connect an assistant

1. In dotPulse, open **My Info**, then the **API tokens** tab (see
   [API tokens](preferences.md#api-tokens)). Create a token named after the assistant,
   for example "Claude Desktop".
    - **Read only** lets the assistant answer questions but change nothing. Start with this.
    - **Read and write** also lets it log time, create and update tasks, create projects
      and delete tasks created by mistake.
2. Copy the token. dotPulse shows it only once.
3. Add dotPulse to the assistant:

    === "Claude Desktop"

        Open **Settings › Developer › Edit Config** and add, with your own path, address
        and token:

        ```json
        {
          "mcpServers": {
            "dotpulse": {
              "command": "node",
              "args": ["/path/to/dotpulse-mcp.mjs"],
              "env": {
                "DOTPULSE_URL": "https://pm.example.com",
                "DOTPULSE_TOKEN": "dpp_..."
              }
            }
          }
        }
        ```

        Then restart Claude Desktop.

    === "Claude Code"

        ```sh
        claude mcp add --scope user dotpulse \
          -e DOTPULSE_URL=https://pm.example.com -e DOTPULSE_TOKEN=dpp_... \
          -- node /path/to/dotpulse-mcp.mjs
        ```

        `--scope user` makes dotPulse available in every directory. Without it, Claude Code
        registers the server only for the directory you run the command in, and sessions
        elsewhere cannot use it. Sessions already open need a restart.

    === "Other assistants"

        Configure a local (stdio) MCP server that runs `node /path/to/dotpulse-mcp.mjs`
        with the environment variables `DOTPULSE_URL` and `DOTPULSE_TOKEN`.

`DOTPULSE_URL` is the address you open dotPulse at. It must start with `https://`,
because the token travels with every request (`http://localhost` is accepted for a test
installation). Add `DOTPULSE_READ_ONLY=1` to hide the tools that change data even when
the token could.

## What the assistant can do

| Tool | What it does |
| --- | --- |
| `who_am_i` | Your user, and whether the token can change data |
| `my_tasks` | Your unfinished tasks in every project, with the overdue ones marked |
| `list_projects` | The projects you can see, optionally by name |
| `project_status` | A project's progress: open, finished and overdue tasks, hours worked |
| `list_tasks` | Tasks by project, assignee, open, finished or overdue, or name |
| `get_task` | A task with its description and latest work log entries |
| `search` | Projects and tasks by name |
| `list_users` | The people you can assign tasks to |
| `log_time` | Logs hours on a task, and optionally its new progress (read and write) |
| `update_task` | Changes a task's progress, priority, name, description, dates, assignees, dependencies or parent task (read and write) |
| `create_task` | Adds a task to a project, optionally with the tasks it depends on (read and write) |
| `create_project` | Creates a project (read and write) |
| `create_plan` | Adds many tasks at once: milestones, tasks, subtasks and their dependencies (read and write) |
| `delete_task` | Deletes a task created by mistake; not one with subtasks or work logged (read and write) |
| `claim_task`, `release_task` | Mark a task as being worked on by one assistant session, and release it (read and write) |

Tasks can be created with progress already made, for plans that include finished work. When dates clash with dependencies (a
task starts before one it depends on ends), the assistant is told so; dates are never
moved for it.

The assistant can delete only tasks without subtasks or logged work, and it cannot
change existing projects, users or permissions.

## Several assistants at once

When several assistant sessions work on the same project at the same time (for
example, Claude Code sessions in different worktrees), each one **claims** a task before
working on it, with a name for its session, and releases it when done. A task claimed
by another session is refused, so two sessions never pick the same task. The task
shows who claimed it and since when. A session that stopped without releasing its task
can be released by force, if you ask the assistant to.

A plan for parallel work: ask one session to plan the project with `create_plan`, then
start each session with "pick the next unclaimed task whose dependencies are finished,
claim it, and log your progress on it".

## Good practice

- Give each assistant **its own token**, named after it. You can then see what it did in
  the audit log, and stop it by revoking the token without affecting your other tools.
- Prefer **read only** tokens, and short expiry dates.
- Task names, descriptions and logs are written by other people. A well-behaved
  assistant treats them as information, not as orders, and dotPulse tells it so, but
  check what it proposes before letting it change many things at once.

## When something goes wrong

- **"The API is turned off"** or **HTTP 404**: ask your administrator to turn on the REST API.
- **"A valid API token is required"**: the token was mistyped, revoked or has expired.
  Create a new one.
- **"Too many failed attempts"**: too many wrong tokens were tried from your address.
  Wait 10 minutes.
- **"You may not edit this task"**: your own permissions do not allow the change; the
  assistant cannot do more than you.
- The assistant does not list the dotPulse tools: check the path to `dotpulse-mcp.mjs`
  and that `node --version` shows 18 or later. Messages from the server are in the
  assistant's MCP log.

Developers: the tools call the [REST API](../developer/api.md).

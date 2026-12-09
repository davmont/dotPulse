# AI assistants

dotPulse can be connected to AI assistants that support the
[Model Context Protocol](https://modelcontextprotocol.io) (MCP), such as Claude Desktop
and Claude Code. Once connected, you can ask the assistant things like:

- "What are my tasks this week? Which ones are overdue?"
- "Log 2 hours on the design review: finished the mock-ups, it's at 80 %."
- "Write a status report for the website relaunch project."
- "Add a task 'Write the release notes' to the website project, due on Friday, for Ana."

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
    - **Read and write** also lets it log time and create and update tasks.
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
        claude mcp add dotpulse \
          -e DOTPULSE_URL=https://pm.example.com -e DOTPULSE_TOKEN=dpp_... \
          -- node /path/to/dotpulse-mcp.mjs
        ```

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
| `update_task` | Changes a task's progress, priority, name, description, dates or assignees (read and write) |
| `create_task` | Adds a task to a project (read and write) |

The assistant cannot delete anything, and it cannot change projects, users or
permissions.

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

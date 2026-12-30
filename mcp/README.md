# dotPulse MCP server

Connects AI assistants that support the [Model Context Protocol](https://modelcontextprotocol.io)
(Claude Desktop, Claude Code and others) to a dotPulse site. The assistant can then list
your tasks, report on a project, log your time, and create and update tasks, with your
permissions.

It runs on **your computer**, not on the dotPulse server. It needs Node.js 18 or later and
nothing else: copy `dotpulse-mcp.mjs` anywhere.

1. Your administrator turns on the REST API (System Admin › Security and sessions).
2. In dotPulse, open **My Info › API tokens** and create a token named after the assistant
   ("Claude Desktop"). Choose **Read only** unless the assistant should change data.
3. Add the server to the assistant. For Claude Desktop, in `claude_desktop_config.json`:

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

   For Claude Code:
   `claude mcp add --scope user dotpulse -e DOTPULSE_URL=https://pm.example.com -e DOTPULSE_TOKEN=dpp_... -- node /path/to/dotpulse-mcp.mjs`
   (`--scope user` registers it for every directory, not only the current one)

Settings: `DOTPULSE_URL` (https is required, except for localhost; `DOTPULSE_ALLOW_HTTP=1`
allows http), `DOTPULSE_TOKEN`, and `DOTPULSE_READ_ONLY=1` to hide the tools that change data
even with a read-and-write token.

The full guide, with the list of tools: [AI assistants](https://www.dotpulse.org/user-guide/ai-assistants/)
(`website/docs/user-guide/ai-assistants.md`). Tests: `tools/mcp/`.

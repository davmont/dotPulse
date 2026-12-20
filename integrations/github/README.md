# dotPulse for GitHub

A GitHub Action that logs pull requests on the dotPulse tasks they mention as `DP-123`
(in the title, description or branch name), when they are opened, linked, merged or
closed. Optionally it logs pushed commits that mention a task too.

It only adds task logs of 0 hours, through the REST API, as the token's user: it never
changes a task's progress or status. A re-run of the same workflow adds nothing twice.

1. Turn on the REST API (System Admin › Security and sessions).
2. Create a dotPulse user "GitHub" that may log work on the projects concerned, and a
   **Read and write** API token for it (My Info › API tokens).
3. In the repository: a secret `DOTPULSE_TOKEN` with the token and a variable
   `DOTPULSE_URL` with the site's https address.
4. Copy [`example/dotpulse.yml`](example/dotpulse.yml) to `.github/workflows/`.

Inputs: `url`, `token`, `prefix` (default `DP`). The script needs Node 18 or later, which
GitHub's runners have, and nothing else.

The full guide: [GitHub](https://www.dotpulse.org/user-guide/github/)
(`website/docs/user-guide/github.md`). Tests: `tools/github/`.

This folder is not used by the web server, which refuses every request to it
(`integrations/.htaccess`; on nginx, deny `/integrations/` yourself).

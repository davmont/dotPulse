# GitHub

Teams that keep their code on GitHub can see the code work on the dotPulse tasks it
belongs to. Mention a task as **DP-** followed by its number (the number in the
task's address, `task_id=123`) in a pull request's title, description or branch name:

- `Fix the login timeout (DP-123)`
- a branch named `feature/DP-123-login`

When the pull request is opened, merged or closed, a GitHub Action adds a task log on
task 123:

| Summary | Description |
| --- | --- |
| PR acme/web#45 merged: Fix the login timeout (DP-123) | Pull request acme/web#45 merged into main by octocat, its title and its address |

The logs have **0 hours**: they record what happened, and people still log their own
time. The Action never changes a task's progress or status. A pull request that mentions
several tasks is logged on each of them (20 at most), and running the same workflow
again adds nothing twice.

The logs are written as one dotPulse user, usually a user created for this, named
"GitHub". They appear in the task's **Task Logs** tab and in the reports like any other log,
and each is recorded in the [audit log](../administration/audit-and-maintenance.md#audit-log).

## Set it up

You need the REST API turned on
([API and audit](../administration/settings.md#api-and-audit)), and to be able to change
the GitHub repository's settings.

1. In dotPulse, create a user named **GitHub** (see [Users](../administration/users.md))
   with a role that may log work on the projects concerned. It needs no other right.
2. Log in as that user, open **My Info**, then the **API tokens** tab (see
   [API tokens](preferences.md#api-tokens)), and create a **Read and write** token named
   after the repository. Copy it: dotPulse shows it only once.
3. In the GitHub repository, open **Settings › Secrets and variables › Actions**:
    - on the **Secrets** tab, add `DOTPULSE_TOKEN` with the token;
    - on the **Variables** tab, add `DOTPULSE_URL` with the address of your dotPulse
      site, for example `https://pm.example.com`. It must start with `https://`.
4. Add the file `.github/workflows/dotpulse.yml` to the repository (a copy is in
   `integrations/github/example/` of the dotPulse download):

    ```yaml
    name: dotPulse
    on:
      pull_request:
        types: [opened, reopened, ready_for_review, edited, closed]
    permissions: {}
    jobs:
      log:
        runs-on: ubuntu-latest
        timeout-minutes: 5
        steps:
          - uses: davmont/dotPulse/integrations/github@v3.3.4
            with:
              url: ${{ vars.DOTPULSE_URL }}
              token: ${{ secrets.DOTPULSE_TOKEN }}
    ```

    Pin to a release tag matching your site (or a commit SHA) when passing a write
    token; `@master` tracks the latest release.

5. Open a pull request with `DP-` and the number of a test task in its title. Its
   **Checks** tab shows the *dotPulse* workflow, and the task has a new log.

## What is logged

| On GitHub | Log summary |
| --- | --- |
| A pull request is opened (or opened as a draft, or reopened) | PR *repository*#*number* opened: *title* |
| A draft is marked ready for review | PR … ready for review: … |
| The title or description is edited to mention a new task | PR … linked: … (on the new task only) |
| The pull request is merged | PR … merged: … |
| The pull request is closed without merging | PR … closed: … |

### Commits pushed without a pull request

Teams that push straight to a branch can log the commits that mention a task too. Add to
the workflow's `on:` section:

```yaml
  push:
    branches: [main]
```

Each push then adds one log per task with the commits that mention it (20 at most,
with their addresses). Commits already pushed to another branch are not logged again.
If your team also merges pull requests into `main`, the squashed commit of a pull
request is logged as well as the pull request: keep `push` for teams that do not use
pull requests.

### Another prefix

The prefix is `DP` by default, in capitals or not (`dp-123` works). To use another one,
add `prefix: WEB` under `with:`; the references are then `WEB-123`. The prefix is a
letter followed by up to 9 letters or digits.

## When something goes wrong

The workflow's log on GitHub (the **Actions** tab, then the run) says what it did for
each task.

- **A yellow warning "no such task, or the token's user may not log work on it"**: the
  number is wrong, or the GitHub user may not log work on that task's project. The
  workflow still succeeds.
- **The workflow fails with "This token can only read"**: create a **Read and write**
  token.
- **The workflow fails with "A valid API token is required" or "This user may not log
  in"**: the token was revoked or has expired, or the GitHub user may no longer log in.
  Create a new token and update the secret.
- **The workflow fails with "is the API turned on?"**: turn on the REST API, or check
  `DOTPULSE_URL`.
- **Pull requests from forks are not logged**: GitHub does not give secrets to the
  workflows of pull requests from forks (including after a fork is deleted). The workflow
  says so and succeeds. To log them,
  write `pull_request_target` instead of `pull_request` in the workflow: it then runs with
  the repository's secrets. The Action does not run the fork's code, but anyone who opens
  a pull request can then add logs on the tasks the GitHub user may log work on. Do it
  only if you accept that.
- **Dependabot pull requests fail with an empty token**: Dependabot pull requests only
  receive secrets added under **Settings › Secrets and variables › Dependabot**.

For developers, the Action is `integrations/github/` in the repository; it uses the
[REST API](../developer/api.md) and nothing else.

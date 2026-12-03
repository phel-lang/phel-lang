# Agent metrics

Whether the skills and guides in `resources/agents/` help a coding agent build a Phel app. Each run gives an agent the same task in an empty project, with the skill installed (`with`) or not (`without`), and a script grades the result.

## Run it

```bash
export ANTHROPIC_API_KEY=...   # for claude
export CODEX_API_KEY=...       # for codex
tools/agent-eval.sh claude with
tools/agent-eval.sh claude without
tools/agent-eval.sh codex with
tools/agent-eval.sh codex without
```

Each run:

1. Installs this checkout into a temp project through a Composer path repository, so unreleased changes count. It is a copy, not a symlink, so `vendor/` leaves out `tests/` and the other paths `.gitattributes` keeps out of a release.
2. Runs `./vendor/bin/phel agent-install <agent>` for `with`, nothing for `without`.
3. Starts the agent headless (`claude -p`, `codex exec`) in the project with an empty agent home (`CLAUDE_CONFIG_DIR`, `CODEX_HOME`), so your own instructions, skills, plugins and MCP servers stay out.
4. Stops the agent after `AGENT_EVAL_TIMEOUT` seconds (default 900). Claude also stops at `AGENT_EVAL_MAX_BUDGET_USD` (default 5).
5. Grades the project without the agent: runs `./vendor/bin/phel test`, serves the app with `php -S` and checks every route with `curl`.
6. Prints one JSON line on stdout and deletes the temp project. Progress goes to stderr.

```json
{"agent":"claude","arm":"with","scenario":"todo-api","phel_version":"...","pass":true,"wall_seconds":240,"timed_out":false,"checks":[{"name":"tests_pass","pass":true}],"agent_version":"...","model":"...","turns":12,"tokens":180000,"cost_usd":0.9}
```

`model`, `turns`, `tokens` and `cost_usd` are `null` when the agent does not report them. A failed or timed-out agent still exits 0 with `"pass": false`. The script exits 1 when it cannot run the evaluation (missing key, CLI or Composer failure) and 2 on bad arguments.

Claude runs with `--permission-mode acceptEdits` and an allow-list of the shell commands a Phel project needs. Codex runs with `--sandbox workspace-write`. `AGENT_EVAL_UNSAFE=1` turns those checks off; set it only inside a throwaway container or CI runner. Keys come from the environment only: the script never passes them as arguments or prints them.

## Scenario: `todo-api`

The prompt is [`tools/agent-eval/scenarios/todo-api/prompt.md`](../tools/agent-eval/scenarios/todo-api/prompt.md). It asks for a todo HTTP API with tests and fixes the contract the grader checks:

- served with `php -S 127.0.0.1:<port> -t public`
- `GET /todos` returns 200 and `{"todos": [...]}`
- `POST /todos` with `{"title": "..."}` returns 201 and `{"id": <integer>, "title": "..."}`
- `GET /todos/{id}` returns 200 and the todo, or 404
- `DELETE /todos/{id}` returns 204
- todos survive between requests
- `./vendor/bin/phel test` passes, with at least one `deftest` under `tests/`

A scenario is a folder in `tools/agent-eval/scenarios/<name>/` with `prompt.md` and `grade.sh`. Pass the name as the third argument.

## Results

One run is noise. Run each cell three times and report the pass count and the median wall time.

| Agent | Skill | Passed | Median wall time | Date | Phel | Runs |
|-------|-------|--------|------------------|------|------|------|
| Claude Code | without | | | | | |
| Claude Code | with | | | | | |
| Codex | without | | | | | |
| Codex | with | | | | | |

Each CLI uses its default model, so the table shows what a user gets. The JSON lines record which model ran.

## Known limits

- `resources/agents/` ships in every install, so the `without` arm can still find it under `vendor/phel-lang/phel-lang/`. A real user has the same files.
- The agent can still read the checkout by its path, which is in the project's `composer.json`; nothing blocks reads outside the project. The copy also holds files a release leaves out, such as the checkout's own `vendor/`.
- Local runs only. A CI workflow that runs the matrix is a later step, once local runs show the cost.

## Why this matters

Before bundled agent assets, a cold Claude Code run took about 23 minutes to build a todo app, most of it scraping phel-lang.org. `resources/agents/` aims to drive that well under 5 minutes for any supported agent.

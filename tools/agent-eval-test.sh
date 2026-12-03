#!/usr/bin/env bash

# Bashunit tests for tools/agent-eval.sh and the todo-api grader. No agent and
# no API key: `composer` is a stub that links this checkout's autoloader, and
# AGENT_EVAL_AGENT_CMD points to stub agents.
# Run with: tools/bashunit tools/agent-eval-test.sh

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_ROOT="$(cd "$SCRIPT_DIR/.." && pwd)"
SCENARIO_DIR="$SCRIPT_DIR/agent-eval/scenarios/todo-api"
PASS_FIXTURE="$SCENARIO_DIR/fixtures/pass"

source "$SCRIPT_DIR/agent-eval-lib.sh"

TEMP_ROOT=""
TEMP_DIR=""
ORIGINAL_PATH=""

function set_up() {
    TEMP_ROOT="$(cd "${TMPDIR:-/tmp}" && pwd -P)"
    TEMP_DIR="$(mktemp -d "$TEMP_ROOT/agent-eval-test.XXXXXX")"
    ORIGINAL_PATH="$PATH"
    unset CLAUDE_CONFIG_DIR CODEX_HOME ANTHROPIC_API_KEY CODEX_API_KEY AGENT_EVAL_UNSAFE AGENT_EVAL_AGENT_CMD
    export AGENT_EVAL_TIMEOUT=60

    mkdir -p "$TEMP_DIR/bin" "$TEMP_DIR/agents" "$TEMP_DIR/log"
    cat > "$TEMP_DIR/bin/composer" <<STUB
#!/usr/bin/env bash
mkdir -p vendor/bin vendor/phel-lang/phel-lang
printf '<?php\nreturn require %s;\n' "'$REPO_ROOT/vendor/autoload.php'" > vendor/autoload.php
ln -s "$REPO_ROOT/bin/phel" vendor/bin/phel
STUB
    chmod +x "$TEMP_DIR/bin/composer"
    PATH="$TEMP_DIR/bin:$PATH"

    _agent copy "cp -R '$PASS_FIXTURE'/. ."
    _agent noop ":"
    _agent record "ls -A > '$TEMP_DIR/log/project.txt'
ls -A \"\${CLAUDE_CONFIG_DIR:-\$CODEX_HOME}\" > '$TEMP_DIR/log/home.txt'"
}

function tear_down() {
    PATH="$ORIGINAL_PATH"
    unset AGENT_EVAL_TIMEOUT AGENT_EVAL_AGENT_CMD AGENT_EVAL_UNSAFE
    local pidfile
    for pidfile in "$TEMP_DIR"/log/*.pid; do
        [[ -f "$pidfile" ]] && kill "$(cat "$pidfile")" 2>/dev/null || true
    done
    if [[ -n "$TEMP_DIR" && "$TEMP_DIR" == "$TEMP_ROOT/agent-eval-test."* ]]; then
        rm -rf "$TEMP_DIR"
    fi
}

# A stub agent: reads the prompt from stdin, then runs the given body.
function _agent() {
    printf '#!/usr/bin/env bash\ncat > /dev/null\n%s\n' "$2" > "$TEMP_DIR/agents/$1"
    chmod +x "$TEMP_DIR/agents/$1"
}

# A project with this checkout installed, ready for the grader.
function _project() {
    local dir="$TEMP_DIR/$1"
    mkdir -p "$dir"
    cp -R "$PASS_FIXTURE"/. "$dir"
    agent_eval_composer_json "$REPO_ROOT" > "$dir/composer.json"
    (cd "$dir" && composer install)
    printf '%s' "$dir"
}

# Runs the script; stdout, stderr and exit code land in $TEMP_DIR/log.
function _eval() {
    local rc=0
    "$SCRIPT_DIR/agent-eval.sh" "$@" >"$TEMP_DIR/log/out" 2>"$TEMP_DIR/log/err" || rc=$?
    printf '%s' "$rc" > "$TEMP_DIR/log/rc"
}

function _gone() {
    local pid="$1" tries=0
    while kill -0 "$pid" 2>/dev/null && (( tries < 20 )); do
        sleep 0.1
        tries=$((tries + 1))
    done
    ! kill -0 "$pid" 2>/dev/null
}

function test_grader_passes_a_working_project() {
    local project checks
    project="$(_project pass)"
    checks="$TEMP_DIR/checks"

    bash "$SCENARIO_DIR/grade.sh" "$project" > "$checks" 2>/dev/null

    assert_not_contains "fail " "$(cat "$checks")"
    assert_contains '"pass":true' "$(agent_eval_result_json claude with todo-api 1.0 5 false "$checks" "" "{}")"
}

function test_grader_fails_a_project_whose_tests_pass_but_api_does_not() {
    local project checks
    project="$(_project broken)"
    printf '<?php\nhttp_response_code(500);\n' > "$project/public/index.php"
    checks="$TEMP_DIR/checks"

    bash "$SCENARIO_DIR/grade.sh" "$project" > "$checks" 2>/dev/null

    assert_contains "ok tests_pass" "$(cat "$checks")"
    assert_contains "fail create_todo" "$(cat "$checks")"
    assert_contains '"pass":false' "$(agent_eval_result_json claude with todo-api 1.0 5 false "$checks" "" "{}")"
}

function test_agent_that_builds_the_app_passes() {
    export AGENT_EVAL_AGENT_CMD="$TEMP_DIR/agents/copy"

    _eval claude with

    assert_equals "0" "$(cat "$TEMP_DIR/log/rc")"
    assert_equals "1" "$(wc -l < "$TEMP_DIR/log/out" | tr -d ' ')"
    assert_contains '"pass":true' "$(cat "$TEMP_DIR/log/out")"
    assert_contains '"timed_out":false' "$(cat "$TEMP_DIR/log/out")"
    assert_matches '"phel_version":"[^"]+"' "$(cat "$TEMP_DIR/log/out")"
}

function test_agent_that_does_nothing_fails_with_exit_0() {
    export AGENT_EVAL_AGENT_CMD="$TEMP_DIR/agents/noop"

    _eval codex without

    assert_equals "0" "$(cat "$TEMP_DIR/log/rc")"
    assert_equals "1" "$(wc -l < "$TEMP_DIR/log/out" | tr -d ' ')"
    assert_contains '"pass":false' "$(cat "$TEMP_DIR/log/out")"
}

function test_agent_past_the_limit_times_out_and_leaves_nothing_running() {
    local port
    port="$(agent_eval_free_port)"
    _agent slow "php -S 127.0.0.1:$port -t . >/dev/null 2>&1 &
echo \$! > '$TEMP_DIR/log/server.pid'
sleep 30 &
echo \$! > '$TEMP_DIR/log/sleep.pid'
wait"
    export AGENT_EVAL_AGENT_CMD="$TEMP_DIR/agents/slow"
    export AGENT_EVAL_TIMEOUT=2

    _eval claude without

    assert_equals "0" "$(cat "$TEMP_DIR/log/rc")"
    assert_contains '"timed_out":true' "$(cat "$TEMP_DIR/log/out")"
    assert_contains '"pass":false' "$(cat "$TEMP_DIR/log/out")"
    assert_equals "gone" "$(_gone "$(cat "$TEMP_DIR/log/sleep.pid")" && echo gone || echo alive)"
    assert_equals "gone" "$(_gone "$(cat "$TEMP_DIR/log/server.pid")" && echo gone || echo alive)"
    assert_equals "refused" "$(curl -s -o /dev/null --max-time 2 "http://127.0.0.1:$port/" && echo open || echo refused)"
}

function test_without_arm_starts_with_no_agent_files_and_an_empty_agent_home() {
    export AGENT_EVAL_AGENT_CMD="$TEMP_DIR/agents/record"

    _eval claude without

    assert_equals "0" "$(cat "$TEMP_DIR/log/rc")"
    assert_not_contains ".claude" "$(cat "$TEMP_DIR/log/project.txt")"
    assert_not_contains ".agents" "$(cat "$TEMP_DIR/log/project.txt")"
    assert_not_contains "AGENTS.md" "$(cat "$TEMP_DIR/log/project.txt")"
    assert_empty "$(cat "$TEMP_DIR/log/home.txt")"
}

function test_with_arm_starts_with_the_installed_skill() {
    export AGENT_EVAL_AGENT_CMD="$TEMP_DIR/agents/record"

    _eval claude with

    assert_equals "0" "$(cat "$TEMP_DIR/log/rc")"
    assert_contains ".claude" "$(cat "$TEMP_DIR/log/project.txt")"
    assert_contains ".agents" "$(cat "$TEMP_DIR/log/project.txt")"
    assert_empty "$(cat "$TEMP_DIR/log/home.txt")"
}

function test_with_arm_for_codex_starts_with_agents_md() {
    export AGENT_EVAL_AGENT_CMD="$TEMP_DIR/agents/record"

    _eval codex with

    assert_equals "0" "$(cat "$TEMP_DIR/log/rc")"
    assert_contains "AGENTS.md" "$(cat "$TEMP_DIR/log/project.txt")"
}

function test_unknown_agent_exits_2_with_nothing_on_stdout() {
    _eval nope with

    assert_equals "2" "$(cat "$TEMP_DIR/log/rc")"
    assert_contains "unknown agent: nope" "$(cat "$TEMP_DIR/log/err")"
    assert_empty "$(cat "$TEMP_DIR/log/out")"
}

function test_missing_api_key_is_named_and_stops_the_run() {
    _agent claude "echo should-not-run"
    cp "$TEMP_DIR/agents/claude" "$TEMP_DIR/bin/claude"

    _eval claude with

    assert_equals "1" "$(cat "$TEMP_DIR/log/rc")"
    assert_contains "ANTHROPIC_API_KEY" "$(cat "$TEMP_DIR/log/err")"
    assert_empty "$(cat "$TEMP_DIR/log/out")"
}

function test_api_key_never_reaches_the_output() {
    export ANTHROPIC_API_KEY="sk-test-SENTINEL"
    export AGENT_EVAL_AGENT_CMD="$TEMP_DIR/agents/copy"

    _eval claude with

    assert_equals "0" "$(cat "$TEMP_DIR/log/rc")"
    assert_not_contains "SENTINEL" "$(cat "$TEMP_DIR/log/out" "$TEMP_DIR/log/err")"
}

# Stand-ins for the real CLIs: log argv, stdin and the agent home.
function _fake_cli() {
    cat > "$TEMP_DIR/bin/$1" <<STUB
#!/usr/bin/env bash
if [[ "\${1:-}" == --version ]]; then echo "$1 9.9.9"; exit 0; fi
printf '%s\n' "\$@" > '$TEMP_DIR/log/argv.txt'
cat > '$TEMP_DIR/log/stdin.txt'
printf '%s' "\${CLAUDE_CONFIG_DIR:-\${CODEX_HOME:-}}" > '$TEMP_DIR/log/home-var.txt'
STUB
    chmod +x "$TEMP_DIR/bin/$1"
}

function test_claude_gets_the_prompt_on_stdin_with_permission_checks_on() {
    _fake_cli claude
    export ANTHROPIC_API_KEY="sk-test-SENTINEL"

    _eval claude without

    local argv
    argv="$(cat "$TEMP_DIR/log/argv.txt")"
    assert_equals "0" "$(cat "$TEMP_DIR/log/rc")"
    assert_contains "--max-budget-usd" "$argv"
    assert_contains "--allowedTools" "$argv"
    assert_not_contains "--dangerously" "$argv"
    assert_not_contains "SENTINEL" "$argv"
    assert_contains "Build a todo HTTP API" "$(cat "$TEMP_DIR/log/stdin.txt")"
    assert_matches "agent-eval\..*/home$" "$(cat "$TEMP_DIR/log/home-var.txt")"
    assert_contains '"agent_version":"claude 9.9.9"' "$(cat "$TEMP_DIR/log/out")"
}

function test_codex_runs_in_the_workspace_sandbox_and_reads_stdin() {
    _fake_cli codex
    export CODEX_API_KEY="sk-test-SENTINEL"

    _eval codex without

    local argv
    argv="$(cat "$TEMP_DIR/log/argv.txt")"
    assert_equals "0" "$(cat "$TEMP_DIR/log/rc")"
    assert_contains "workspace-write" "$argv"
    assert_equals "-" "$(tail -n 1 "$TEMP_DIR/log/argv.txt")"
    assert_not_contains "--dangerously" "$argv"
    assert_not_contains "SENTINEL" "$argv"
    assert_contains "Build a todo HTTP API" "$(cat "$TEMP_DIR/log/stdin.txt")"
}

function test_unsafe_mode_is_opt_in() {
    _fake_cli claude
    export ANTHROPIC_API_KEY="sk-test-SENTINEL"
    export AGENT_EVAL_UNSAFE=1

    _eval claude without

    assert_contains "--dangerously-skip-permissions" "$(cat "$TEMP_DIR/log/argv.txt")"
    assert_not_contains "--allowedTools" "$(cat "$TEMP_DIR/log/argv.txt")"
}

function test_scripts_never_trace_commands() {
    # Tracing would print the environment's key in expanded commands.
    assert_empty "$(grep -rn 'set -[x]' "$SCRIPT_DIR"/agent-eval*.sh "$SCENARIO_DIR"/*.sh || true)"
}

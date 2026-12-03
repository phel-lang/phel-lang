#!/usr/bin/env bash
#
# Measures whether resources/agents helps a coding agent build a Phel app.
# Installs this checkout into an empty project, optionally runs
# `phel agent-install`, gives the agent the scenario prompt headless, grades
# the project itself and prints one JSON line on stdout. Progress goes to stderr.
#
#   tools/agent-eval.sh <claude|codex> <with|without> [scenario]
#
# Environment:
#   ANTHROPIC_API_KEY / CODEX_API_KEY  key for the agent under test
#   AGENT_EVAL_TIMEOUT                 agent wall-clock limit in seconds (900)
#   AGENT_EVAL_MAX_BUDGET_USD          spend limit for claude (5)
#   AGENT_EVAL_UNSAFE=1                turn off the agent's permission checks;
#                                      only inside a throwaway container or runner
#   AGENT_EVAL_AGENT_CMD               run this executable instead of the agent
#                                      (tests); it gets the prompt on stdin
#
# A failed or timed-out agent is a result: exit 0 with "pass": false. Exit 1
# when the evaluation could not run, exit 2 on bad arguments.

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_ROOT="$(cd "$SCRIPT_DIR/.." && pwd)"
source "$SCRIPT_DIR/agent-eval-lib.sh"

log()  { echo "agent-eval: $*" >&2; }
fail() { log "$*"; exit 1; }
usage_error() {
  log "$*"
  echo "usage: tools/agent-eval.sh <claude|codex> <with|without> [scenario]" >&2
  exit 2
}

(( $# >= 2 && $# <= 3 )) || usage_error "expected 2 or 3 arguments"
agent="$1"
arm="$2"
scenario="${3:-todo-api}"
scenario_dir="$SCRIPT_DIR/agent-eval/scenarios/$scenario"
timeout_secs="${AGENT_EVAL_TIMEOUT:-900}"
budget="${AGENT_EVAL_MAX_BUDGET_USD:-5}"

[[ "$agent" == claude || "$agent" == codex ]] || usage_error "unknown agent: $agent (expected claude or codex)"
[[ "$arm" == with || "$arm" == without ]] || usage_error "unknown arm: $arm (expected with or without)"
[[ "$scenario" =~ ^[a-z0-9-]+$ && -f "$scenario_dir/prompt.md" && -f "$scenario_dir/grade.sh" ]] \
  || usage_error "unknown scenario: $scenario"
[[ "$timeout_secs" =~ ^[1-9][0-9]*$ ]] || usage_error "AGENT_EVAL_TIMEOUT must be a positive number of seconds"

if [[ -z "${AGENT_EVAL_AGENT_CMD:-}" ]]; then
  key_var="$(agent_eval_key_var "$agent")"
  [[ -n "${!key_var:-}" ]] || fail "$key_var is not set; the $agent run needs it"
  command -v "$agent" >/dev/null 2>&1 || fail "$agent CLI not found on PATH"
else
  [[ -x "$AGENT_EVAL_AGENT_CMD" ]] || fail "AGENT_EVAL_AGENT_CMD is not an executable file"
fi
for tool in composer php perl curl; do
  command -v "$tool" >/dev/null 2>&1 || fail "$tool not found on PATH"
done

temp_root="$(cd "${TMPDIR:-/tmp}" && pwd -P)"
work="$(mktemp -d "$temp_root/agent-eval.XXXXXX")"
cleanup() {
  if [[ "$work" == "$temp_root/agent-eval."* ]]; then
    rm -rf "$work"
  fi
}
trap cleanup EXIT

project="$work/project"
agent_home="$work/home"
mkdir -p "$project" "$agent_home"

log "installing phel from $REPO_ROOT into $project"
agent_eval_composer_json "$REPO_ROOT" > "$project/composer.json"
if ! (cd "$project" && composer install --no-interaction --no-progress) >"$work/setup.log" 2>&1; then
  tail -n 20 "$work/setup.log" >&2
  fail "composer install failed"
fi
[[ -d "$project/vendor/phel-lang/phel-lang" ]] || fail "phel-lang was not installed into vendor/"
[[ ! -e "$project/vendor/phel-lang/phel-lang/tests" ]] \
  || fail "the installed copy has tests/; the agent could read the checkout"
phel_version="$(cd "$project" && ./vendor/bin/phel --version 2>/dev/null | sed -n 's/^Phel v//p' | head -n 1 || true)"

skill_file="$(agent_eval_skill_file "$agent")"
if [[ "$arm" == with ]]; then
  (cd "$project" && ./vendor/bin/phel agent-install "$agent") >>"$work/setup.log" 2>&1 \
    || fail "phel agent-install $agent failed"
  [[ -f "$project/$skill_file" ]] || fail "phel agent-install $agent did not write $skill_file"
else
  for path in .claude AGENTS.md .agents; do
    [[ ! -e "$project/$path" ]] || fail "$path exists in the without arm"
  done
fi

if [[ -n "${AGENT_EVAL_AGENT_CMD:-}" ]]; then
  agent_cmd=("$AGENT_EVAL_AGENT_CMD")
elif [[ "$agent" == claude ]]; then
  agent_cmd=(claude -p --output-format json --max-budget-usd "$budget")
  if [[ "${AGENT_EVAL_UNSAFE:-}" == 1 ]]; then
    agent_cmd+=(--dangerously-skip-permissions)
  else
    agent_cmd+=(--permission-mode acceptEdits --allowedTools "$(agent_eval_claude_tools)")
  fi
else
  agent_cmd=(codex exec --json --skip-git-repo-check -C "$project")
  if [[ "${AGENT_EVAL_UNSAFE:-}" == 1 ]]; then
    agent_cmd+=(--dangerously-bypass-approvals-and-sandbox)
  else
    agent_cmd+=(--sandbox workspace-write)
  fi
  agent_cmd+=(-)
fi

# Each run starts from an empty agent home, so the maintainer's own
# instructions, skills, plugins and MCP servers stay out of both arms.
if [[ "$agent" == claude ]]; then
  export CLAUDE_CONFIG_DIR="$agent_home"
else
  export CODEX_HOME="$agent_home"
fi

agent_version=""
if [[ -z "${AGENT_EVAL_AGENT_CMD:-}" ]]; then
  agent_version="$("$agent" --version 2>/dev/null | head -n 1 || true)"
fi

log "running $agent ($arm arm, $scenario, limit ${timeout_secs}s)"
start=$(date +%s)
agent_rc=0
(cd "$project" && agent_eval_run_with_timeout "$timeout_secs" "${agent_cmd[@]}") \
  <"$scenario_dir/prompt.md" >"$work/agent.out" 2>"$work/agent.err" || agent_rc=$?
wall=$(( $(date +%s) - start ))
timed_out=false
if (( agent_rc == 124 )); then
  timed_out=true
  log "agent timed out after ${wall}s"
else
  log "agent exited $agent_rc after ${wall}s"
fi

log "grading"
bash "$scenario_dir/grade.sh" "$project" >"$work/checks" 2>"$work/grade.log" || true
[[ -s "$work/checks" ]] || { tail -n 20 "$work/grade.log" >&2; fail "the grader printed no checks"; }

agent_eval_result_json "$agent" "$arm" "$scenario" "$phel_version" "$wall" "$timed_out" \
  "$work/checks" "$agent_version" "$(agent_eval_metrics_json "$agent" "$work/agent.out")"

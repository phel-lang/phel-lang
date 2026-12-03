#!/usr/bin/env bash
#
# Helpers for tools/agent-eval.sh and its scenario graders. Sourced, never run.

# The variable each agent CLI reads its API key from.
agent_eval_key_var() {
  case "$1" in
    claude) printf 'ANTHROPIC_API_KEY' ;;
    codex)  printf 'CODEX_API_KEY' ;;
    *) return 1 ;;
  esac
}

# The file `phel agent-install <agent>` writes for each agent.
agent_eval_skill_file() {
  case "$1" in
    claude) printf '.claude/skills/phel-lang/SKILL.md' ;;
    codex)  printf 'AGENTS.md' ;;
    *) return 1 ;;
  esac
}

# The tools `claude -p` may use without asking: file edits and the shell
# commands a Phel project needs.
agent_eval_claude_tools() {
  printf '%s' 'Read,Edit,Write,Glob,Grep,Skill,Bash(./vendor/bin/phel:*),Bash(vendor/bin/phel:*),Bash(php:*),Bash(composer:*),Bash(curl:*),Bash(ls:*),Bash(cat:*),Bash(mkdir:*),Bash(sleep:*)'
}

# composer.json that installs phel-lang from a local checkout. A copy, not a
# symlink, so the agent sees what a release ships (no tests/) and cannot read
# the rest of the checkout through vendor/.
agent_eval_composer_json() {
  cat <<JSON
{
  "repositories": [
    { "type": "path", "url": "$1", "options": { "symlink": false } }
  ],
  "require": { "phel-lang/phel-lang": "*@dev" },
  "minimum-stability": "dev",
  "prefer-stable": true
}
JSON
}

agent_eval_free_port() {
  php -r '$s = stream_socket_server("tcp://127.0.0.1:0"); $n = stream_socket_get_name($s, false); echo substr($n, strrpos($n, ":") + 1);'
}

# Runs a command in its own process group and kills the whole group when it
# times out, when this wrapper is interrupted, and after the command exits, so
# a server the command started in the background never outlives it. Exits 124
# on timeout. Unlike run_with_timeout in upgrade-ecosystem-lib.sh, which only
# signals the direct child, this behaves the same with or without coreutils.
agent_eval_run_with_timeout() {
  local secs="$1"; shift
  perl -e '
    my $secs = shift;
    my $pid = fork();
    die "fork failed: $!" unless defined $pid;
    if ($pid == 0) {
      setpgrp(0, 0);
      exec @ARGV or exit 127;
    }
    setpgrp($pid, $pid);
    my $stop = sub {
      return unless kill 0, -$pid;
      kill "TERM", -$pid;
      sleep 1;
      kill "KILL", -$pid;
    };
    $SIG{INT} = $SIG{TERM} = sub { $stop->(); waitpid($pid, 0); exit 130; };
    $SIG{ALRM} = sub { $stop->(); waitpid($pid, 0); exit 124; };
    alarm $secs;
    waitpid($pid, 0);
    my $status = $?;
    alarm 0;
    $stop->();
    exit(($status & 127) ? 128 + ($status & 127) : $status >> 8);
  ' "$secs" "$@"
}

# Metrics from the agent output file as a JSON object. Every field is null
# when the agent did not report it.
#   claude -p --output-format json: one object with num_turns, usage,
#     total_cost_usd and modelUsage keyed by model.
#   codex exec --json: JSONL events; turn.completed carries usage.
agent_eval_metrics_json() {
  php -r '
    [, $agent, $file] = $argv;
    $m = ["model" => null, "turns" => null, "tokens" => null, "cost_usd" => null];
    $raw = is_file($file) ? (string) file_get_contents($file) : "";
    $sumTokens = static function ($usage): ?int {
      if (!is_array($usage)) { return null; }
      $n = 0;
      foreach ($usage as $k => $v) {
        if (is_int($v) && str_ends_with((string) $k, "_tokens")) { $n += $v; }
      }
      return $n;
    };
    if ($agent === "claude") {
      $d = json_decode($raw, true);
      if (is_array($d)) {
        $m["turns"] = is_int($d["num_turns"] ?? null) ? $d["num_turns"] : null;
        $m["tokens"] = $sumTokens($d["usage"] ?? null);
        $cost = $d["total_cost_usd"] ?? null;
        $m["cost_usd"] = is_int($cost) || is_float($cost) ? $cost : null;
        if (is_array($d["modelUsage"] ?? null) && $d["modelUsage"] !== []) {
          $models = array_keys($d["modelUsage"]);
          sort($models);
          $m["model"] = implode(",", $models);
        }
      }
    } else {
      $turns = 0;
      $tokens = null;
      foreach (preg_split("/\R/", $raw) as $line) {
        $e = json_decode($line, true);
        if (!is_array($e)) { continue; }
        if (is_string($e["model"] ?? null)) { $m["model"] = $e["model"]; }
        if (($e["type"] ?? null) === "turn.completed") {
          $turns++;
          $n = $sumTokens($e["usage"] ?? null);
          if ($n !== null) { $tokens = ($tokens ?? 0) + $n; }
        }
      }
      $m["turns"] = $turns > 0 ? $turns : null;
      $m["tokens"] = $tokens;
    }
    echo json_encode($m);
  ' "$1" "$2"
}

# The result line. Reads the grader output ("ok <check>" or "fail <check>",
# one per line) from a file. The run passes only when every check passed and
# the agent finished in time.
#   agent_eval_result_json AGENT ARM SCENARIO PHEL_VERSION WALL TIMED_OUT \
#     CHECKS_FILE AGENT_VERSION METRICS_JSON
agent_eval_result_json() {
  php -r '
    [, $agent, $arm, $scenario, $phel, $wall, $timedOut, $checksFile, $agentVersion, $metrics] = $argv;
    $checks = [];
    foreach (file($checksFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
      [$status, $name] = array_pad(explode(" ", trim($line), 2), 2, "");
      $checks[] = ["name" => $name, "pass" => $status === "ok"];
    }
    $timedOut = $timedOut === "true";
    $pass = !$timedOut && $checks !== [] && !in_array(false, array_column($checks, "pass"), true);
    $metrics = json_decode($metrics, true) ?: [];
    echo json_encode([
      "agent" => $agent,
      "arm" => $arm,
      "scenario" => $scenario,
      "phel_version" => $phel !== "" ? $phel : null,
      "pass" => $pass,
      "wall_seconds" => (int) $wall,
      "timed_out" => $timedOut,
      "checks" => $checks,
      "agent_version" => $agentVersion !== "" ? $agentVersion : null,
      "model" => $metrics["model"] ?? null,
      "turns" => $metrics["turns"] ?? null,
      "tokens" => $metrics["tokens"] ?? null,
      "cost_usd" => $metrics["cost_usd"] ?? null,
    ], JSON_UNESCAPED_SLASHES), "\n";
  ' "$@"
}

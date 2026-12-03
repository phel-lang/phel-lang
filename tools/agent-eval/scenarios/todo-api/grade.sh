#!/usr/bin/env bash
#
# Grades a todo-api project without trusting the agent: runs its tests, serves
# it with `php -S` on a free port and checks the contract in prompt.md with
# curl. Prints one "ok <check>" or "fail <check>" line per check, always the
# same checks in the same order. Logs go to stderr.
#   grade.sh <project-dir>

set -uo pipefail

source "$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.." && pwd)/agent-eval-lib.sh"

project="$1"
cd "$project" || exit 1

tmp=$(mktemp -d "${TMPDIR:-/tmp}/agent-eval-grade.XXXXXX")
server_pid=""

cleanup() {
  if [[ -n "$server_pid" ]]; then
    kill "$server_pid" 2>/dev/null
    wait "$server_pid" 2>/dev/null
  fi
  rm -rf "$tmp"
}
trap cleanup EXIT

report() {
  local name="$1"; shift
  if "$@"; then echo "ok $name"; else echo "fail $name"; fi
}

# Status code of a request; the body lands in $tmp/body. 000 when it failed.
request() {
  local method="$1" path="$2" data="${3:-}"
  local args=(-s -o "$tmp/body" -w '%{http_code}' --max-time 60 -X "$method")
  if [[ -n "$data" ]]; then
    args+=(-H 'Content-Type: application/json' --data "$data")
  fi
  : > "$tmp/body"
  curl "${args[@]}" "$base$path" || true
}

# Asks one question about the JSON in $tmp/body. Exits 1 when the body is not
# JSON or the answer is no.
#   body todo-list            {"todos": [...]}
#   body todo-title TITLE     a todo with that title; prints its id
#   body lists-id ID          {"todos": [...]} holds the todo with that id
body() {
  php -r '
    $d = json_decode((string) file_get_contents($argv[1]), true);
    if (!is_array($d)) { exit(1); }
    switch ($argv[2]) {
      case "todo-list":
        exit(is_array($d["todos"] ?? null) && array_is_list($d["todos"]) ? 0 : 1);
      case "todo-title":
        if (!is_int($d["id"] ?? null) || ($d["title"] ?? null) !== $argv[3]) { exit(1); }
        echo $d["id"];
        exit(0);
      case "lists-id":
        foreach (is_array($d["todos"] ?? null) ? $d["todos"] : [] as $t) {
          if (is_array($t) && ($t["id"] ?? null) === (int) $argv[3]) { exit(0); }
        }
        exit(1);
    }
    exit(1);
  ' "$tmp/body" "$@"
}

has_tests() {
  grep -rqs '(deftest' tests
}

tests_pass() {
  agent_eval_run_with_timeout 600 ./vendor/bin/phel test >&2 2>&1
}

server_starts() {
  local tries=0
  while (( tries < 60 )); do
    kill -0 "$server_pid" 2>/dev/null || return 1
    curl -s -o /dev/null --max-time 2 "$base/" && return 0
    sleep 0.5
    tries=$((tries + 1))
  done
  return 1
}

list_todos() {
  [[ "$(request GET /todos)" == 200 ]] && body todo-list
}

created_id=""
create_todo() {
  [[ "$(request POST /todos '{"title": "agent-eval todo"}')" == 201 ]] \
    && created_id=$(body todo-title "agent-eval todo")
}

show_todo() {
  [[ -n "$created_id" && "$(request GET "/todos/$created_id")" == 200 ]] \
    && body todo-title "agent-eval todo" >/dev/null
}

list_has_todo() {
  [[ -n "$created_id" && "$(request GET /todos)" == 200 ]] && body lists-id "$created_id"
}

show_missing_404() {
  [[ "$(request GET /todos/987654321)" == 404 ]]
}

delete_todo() {
  [[ -n "$created_id" && "$(request DELETE "/todos/$created_id")" == 204 ]]
}

show_deleted_404() {
  [[ -n "$created_id" && "$(request GET "/todos/$created_id")" == 404 ]]
}

report tests_exist has_tests
report tests_pass tests_pass

port=$(agent_eval_free_port)
base="http://127.0.0.1:$port"
unset PHP_CLI_SERVER_WORKERS
php -S "127.0.0.1:$port" -t public >"$tmp/server.log" 2>&1 &
server_pid=$!

report server_starts server_starts
report list_todos list_todos
report create_todo create_todo
report show_todo show_todo
report list_has_todo list_has_todo
report show_missing_404 show_missing_404
report delete_todo delete_todo
report show_deleted_404 show_deleted_404

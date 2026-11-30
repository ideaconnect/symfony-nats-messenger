#!/usr/bin/env bash
# Runs every examples/*.php (except the support files starting with "_") against a running NATS server and
# reports pass / skip / fail. Each example mirrors a README section, so this doubles as a check that the
# documented behaviour still works.
#
# Quick start: composer nats:start, then composer examples (or bash scripts/run-examples.sh).
# NATS_DSN points the examples at another server ("nats-jetstream://[user:password@]host:port").
# EXAMPLES_STRICT=1 (used in CI) makes a skipped example fail the run too. EXAMPLE_TIMEOUT overrides the
# per-example timeout: whole seconds, more than 10. "7.5" or "90s" stop the runner with an arithmetic error, and
# 10 or less puts every deadline in the past.
#
# Each example gets EXAMPLE_DEADLINE, the Unix time 10 s before its timeout: its waits give up by then with what
# they waited for (waitUntil() in examples/_bootstrap.php), and the 10 s are left for its cleanup. A failed
# example's whole output is shown, its first PHP fatal error on the FAIL line.
set -uo pipefail
root_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$root_dir"

timeout_s="${EXAMPLE_TIMEOUT:-60}"
cleanup_s=10
strict="${EXAMPLES_STRICT:-0}"
case "${strict,,}" in 1|true|yes|on) strict=1 ;; *) strict=0 ;; esac

# What the examples of one run share: the first cluster example that gives up prints the cluster's state, the
# ones after it say where it is (printTestClusterState() in examples/_bootstrap.php).
EXAMPLES_RUN_DIR="$(mktemp -d)"
export EXAMPLES_RUN_DIR
trap 'rm -rf "$EXAMPLES_RUN_DIR"' EXIT

pass=0
skip=0
fail=0
failed=""
skipped=""

for file in examples/*.php; do
  name="$(basename "$file" .php)"
  case "$name" in _*) continue ;; esac

  deadline=$(( $(date +%s) + timeout_s - cleanup_s ))
  out="$(EXAMPLE_DEADLINE="$deadline" timeout "$timeout_s" php "$file" 2>&1)"
  rc=$?
  summary="$(printf '%s\n' "$out" | grep -m1 -E '^(OK|SKIP)' || printf '%s' "$out" | tail -1)"

  if [ "$rc" -ne 0 ]; then
    fail=$((fail + 1))
    failed="$failed $name"
    # The first fatal error is what failed; a later one comes from the cleanup it ran through.
    fatal="$(printf '%s\n' "$out" | grep -m1 -E '^(PHP )?Fatal error: ')"
    [ "$rc" -eq 124 ] && summary="stopped at the ${timeout_s} s limit${summary:+, last line: $summary}"
    printf 'FAIL  %-22s exit %d: %s\n' "$name" "$rc" "${fatal:-$summary}"
    printf '%s\n' "$out" | sed 's/^/      /'
  elif printf '%s\n' "$summary" | grep -q '^SKIP'; then
    skip=$((skip + 1))
    skipped="$skipped $name"
    printf 'SKIP  %-22s %s\n' "$name" "$summary"
  else
    pass=$((pass + 1))
    printf 'PASS  %-22s %s\n' "$name" "$summary"
  fi
done

strict_label=""
[ "$strict" = "1" ] && strict_label=" (strict)"
echo
echo "examples: ${pass} passed, ${skip} skipped, ${fail} failed${strict_label}"

status=0
if [ -n "$failed" ]; then
  echo "failed:$failed"
  status=1
fi
if [ "$strict" = "1" ] && [ -n "$skipped" ]; then
  echo "skipped (strict mode treats these as failures):$skipped"
  status=1
fi

exit "$status"

#!/usr/bin/env bash
# Restart the T3 Code WSL server after a `wsl --shutdown` when the T3 desktop app
# does not relaunch its WSL backend by itself (observed 2026-12-01, T3 0.1.13).
# It runs the same binary the desktop app uses, as a transient systemd user unit,
# so it survives the calling shell. It reuses ~/.t3 userdata, so the environment ID,
# T3 Connect relay and linked-environment trust are unchanged.
#
# Usage (from Windows):  wsl.exe -d Ubuntu -e bash tools/dev/t3-wsl-serve.sh [start|stop|status]
# If the desktop app later starts its own WSL backend, stop this unit first
# (both bind port 3774).
set -euo pipefail
cmd="${1:-start}"
unit=t3-serve
runtime="$(ls -d "$HOME"/.t3/wsl-runtime/sha256-*/ 2>/dev/null | head -1)"
[[ -x "${runtime}t3" ]] || { echo "T3 WSL runtime not found under ~/.t3/wsl-runtime" >&2; exit 1; }

case "$cmd" in
  start)
    if ss -ltn | grep -q ':3774 '; then echo "port 3774 already in use; a T3 server is probably running"; exit 0; fi
    systemctl --user reset-failed "$unit" 2>/dev/null || true
    systemd-run --user --unit="$unit" --description="T3 Code WSL server (manual)" \
      --property=Restart=on-failure --working-directory="$HOME" \
      "${runtime}t3" serve --mode desktop --host 0.0.0.0 --port 3774 --no-browser
    for _ in $(seq 1 30); do ss -ltn | grep -q ':3774 ' && { echo "T3 WSL server listening on :3774"; exit 0; }; sleep 1; done
    echo "T3 WSL server did not start; see: journalctl --user -u $unit" >&2; exit 1 ;;
  stop)   systemctl --user stop "$unit" ;;
  status) systemctl --user --no-pager status "$unit" | head -8 ;;
  *) echo "usage: $0 [start|stop|status]" >&2; exit 2 ;;
esac

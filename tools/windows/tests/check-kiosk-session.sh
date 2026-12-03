#!/usr/bin/env bash
set -euo pipefail

session=$1
fixture=$(mktemp -d)
trap 'rm -rf -- "$fixture"' EXIT
export HOME="$fixture/home" PATH="$fixture/bin:$PATH" EVENTS="$fixture/events"
mkdir -p "$HOME" "$fixture/bin"

cat >"$fixture/bin/stub" <<'EOF'
#!/usr/bin/env bash
case ${0##*/} in
    id) printf '%s\n' "$TEST_USER" ;;
    xfsettingsd)
        trap 'echo settings-terminated >>"$EVENTS"; exit 0' TERM
        sleep 15 &
        wait
        ;;
    xfwm4)
        sleep 0.2
        echo wm-exited >>"$EVENTS"
        ;;
    systemctl)
        printf '%s\n' "$*" >>"$EVENTS"
        [[ $* == '--user stop kiosk-browser.service' && ${FAIL_STOP:-} == 1 ]] && exit 1
        exit 0
        ;;
esac
EOF
chmod +x "$fixture/bin/stub"
for command in id xset xsetroot python3 xfsettingsd xfwm4 systemctl; do
    ln -s stub "$fixture/bin/$command"
done

expected=$'--user import-environment DISPLAY XAUTHORITY\n--user start kiosk-browser.service\nwm-exited\n--user stop kiosk-browser.service\nsettings-terminated'

run_session() {
    rm -f -- "$EVENTS"
    timeout 5s bash "$session"
    # The settings daemon records its termination asynchronously.
    for _ in {1..20}; do
        grep -Fxq settings-terminated "$EVENTS" 2>/dev/null && break
        sleep 0.1
    done
    if [[ $(<"$EVENTS") != "$expected" ]]; then
        printf 'Unexpected session events:\n%s\n' "$(<"$EVENTS")" >&2
        exit 1
    fi
}

export TEST_USER=maintenance
if bash "$session" || [[ -e $EVENTS ]]; then
    echo 'The kiosk session must refuse a non-kiosk user.' >&2
    exit 1
fi
echo 'Pass: The kiosk session refuses a non-kiosk user'

export TEST_USER=kiosk
run_session
echo 'Pass: The kiosk browser starts while the settings daemon runs, and the session stops both after the window manager exits'

FAIL_STOP=1 run_session
echo 'Pass: A failed browser stop still terminates the settings daemon and exits cleanly'

#!/usr/bin/env bash
set -euo pipefail

session=$1
fixture=$(mktemp -d)
trap 'rm -rf -- "$fixture"' EXIT
export PATH="$fixture/bin:$PATH" FIXTURE="$fixture"
EVENTS="$FIXTURE/events"
mkdir -p "$fixture/bin"

cat >"$fixture/bin/stub" <<'EOF'
#!/usr/bin/env bash
case ${0##*/} in
    id) printf '%s\n' "$TEST_USER" ;;
    xfsettingsd|xfwm4)
        daemon=${0##*/}
        trap 'touch "$FIXTURE/$daemon.done"; exit 0' TERM
        echo "$$" >"$FIXTURE/$daemon.pid"
        if [[ ${CRASH:-} == "$daemon-early" ]]; then exit 1; fi
        if [[ $daemon == xfsettingsd ]]; then
            sleep 0.25
            touch "$FIXTURE/shortcuts-loaded"
        fi
        while :; do sleep 0.05; done
        ;;
    systemctl)
        printf '%s\n' "$*" >>"$FIXTURE/events"
        case $* in
            '--user --no-block start kiosk-browser.service')
                [[ -f $FIXTURE/shortcuts-loaded ]] || exit 1
                victim=${CRASH%-at-start}
                pid=$(<"$FIXTURE/$victim.pid")
                kill -TERM "$pid"
                while kill -0 "$pid" 2>/dev/null; do sleep 0.05; done
                ;;
            '--user stop kiosk-browser.service') [[ ${FAIL_STOP:-} != 1 ]] ;;
        esac
        ;;
esac
EOF
chmod +x "$fixture/bin/stub"
for command in id xset xsetroot python3 xfsettingsd xfwm4 systemctl; do
    ln -s stub "$fixture/bin/$command"
done

import='--user import-environment DISPLAY XAUTHORITY'
start='--user --no-block start kiosk-browser.service'
stop='--user stop kiosk-browser.service'

run_session() {
    local expected_status=$1 expected_events=$2 surviving_daemon=$3 status=0
    rm -f -- "$EVENTS" "$FIXTURE/shortcuts-loaded" "$FIXTURE"/*.pid "$FIXTURE"/*.done
    timeout 5s bash "$session" || status=$?
    [[ $status == "$expected_status" ]]
    # The surviving daemon records the cleanup trap asynchronously.
    for _ in {1..20}; do
        [[ -f $FIXTURE/$surviving_daemon.done ]] && break
        sleep 0.1
    done
    [[ -f $FIXTURE/$surviving_daemon.done ]]
    if [[ $(<"$EVENTS") != "$expected_events" ]]; then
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
CRASH=xfsettingsd-early run_session 1 "$import"$'\n'"$stop" xfwm4
echo 'Pass: The browser does not start if the settings daemon exits during the settle period'
CRASH=xfwm4-early run_session 1 "$import"$'\n'"$stop" xfsettingsd
echo 'Pass: The browser does not start if the window manager exits during the settle period'

CRASH=xfsettingsd-at-start run_session 0 "$import"$'\n'"$start"$'\n'"$stop" xfwm4
echo 'Pass: The browser starts after the shortcut channel loads and stops if the settings daemon exits during startup'
CRASH=xfwm4-at-start FAIL_STOP=1 run_session 0 "$import"$'\n'"$start"$'\n'"$stop" xfsettingsd
echo 'Pass: A window manager exit during browser startup ends the session even if the browser stop fails'

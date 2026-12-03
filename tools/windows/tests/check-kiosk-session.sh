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
    xfsettingsd) exec sleep 15 ;;
    xfwm4) sleep 0.1 ;;
    systemctl) printf '%s\n' "$*" >>"$EVENTS" ;;
esac
EOF
chmod +x "$fixture/bin/stub"
for command in id xset xsetroot python3 xfsettingsd xfwm4 systemctl; do
    ln -s stub "$fixture/bin/$command"
done

export TEST_USER=maintenance
if bash "$session" || [[ -e $EVENTS ]]; then
    echo 'The kiosk session must refuse a non-kiosk user.' >&2
    exit 1
fi
echo 'Pass: The kiosk session refuses a non-kiosk user'

export TEST_USER=kiosk
timeout 5s bash "$session"
grep -Fxq -- '--user start kiosk-browser.service' "$EVENTS"
grep -Fxq -- '--user stop kiosk-browser.service' "$EVENTS"
echo 'Pass: The kiosk browser starts while the settings daemon runs and stops at session exit'

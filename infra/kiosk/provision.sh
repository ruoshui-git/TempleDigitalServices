#!/usr/bin/env bash
set -Eeuo pipefail
umask 022

if [[ $EUID != 0 ]]; then
    echo 'Run kiosk provisioning as root.' >&2
    exit 1
fi

config=/etc/tds-kiosk
state=/var/lib/tds-kiosk
install -d -m 0755 "$state"
exec 9>"$state/provision.lock"
flock -n 9

if [[ -e $state/provisioned ]]; then
    exit 0
fi

host_ip=$(cat "$config/host-ip")
id kiosk >/dev/null
id tds-maint >/dev/null

# Keep the display and network services offline until their configuration is in place.
systemctl mask lightdm.service veyon.service ssh.service ssh.socket ctrl-alt-del.target
for unit in lightdm.service veyon.service ssh.socket ssh.service; do
    if systemctl is-active --quiet "$unit"; then
        systemctl stop "$unit"
    fi
done

if [[ ! -f $state/veyon.deb ]]; then
    seed=$(mktemp -d)
    trap 'if mountpoint -q "$seed"; then umount "$seed"; fi; rmdir "$seed"' EXIT
    mount -o ro,nosuid,nodev,noexec /dev/disk/by-label/CIDATA "$seed"
    install -m 0644 "$seed/veyon.deb" "$state/veyon.deb.part"
    mv "$state/veyon.deb.part" "$state/veyon.deb"
    umount "$seed"
    rmdir "$seed"
    trap - EXIT
fi
if ! sha256sum --check "$config/veyon.sha256"; then
    rm -f "$state/veyon.deb"
    exit 1
fi

export DEBIAN_FRONTEND=noninteractive
apt-get -o Acquire::Retries=3 update
apt-get -o Acquire::Retries=3 -y --no-install-recommends install \
    xubuntu-desktop-minimal dbus-x11 fonts-noto-cjk libnss3-tools \
    linux-cloud-tools-virtual snapd ufw x11-xserver-utils xserver-xorg-input-all xserver-xorg-video-fbdev

ufw default deny incoming
ufw default allow outgoing
ufw allow from "$host_ip" to any port 11100 proto tcp comment 'TDS Veyon Master'
ufw --force enable

apt-get -o Acquire::Retries=3 -y --no-install-recommends install "$state/veyon.deb"
# Veyon updates systemd enablement on every configuration write. Permit that
# operation while keeping the service stopped until key import succeeds.
install -d -m 0755 /etc/systemd/system/veyon.service.d
printf '[Unit]\nConditionPathExists=%s/veyon-ready\n' "$state" > /etc/systemd/system/veyon.service.d/tds-ready.conf
systemctl unmask veyon.service
systemctl daemon-reload
veyon-cli config set Authentication/Method 1
veyon-cli config set Network/FirewallExceptionEnabled 0
veyon-cli config set Network/LocalConnectOnly 0
veyon-cli config set Authentication/PublicKeyBaseDir "$config/public"
if ! cmp -s "$config/public/servicedesk/key" "$config/servicedesk-public.pem"; then
    if [[ -e $config/public/servicedesk/key ]]; then
        veyon-cli authkeys delete servicedesk/public
    fi
    veyon-cli authkeys import servicedesk/public "$config/servicedesk-public.pem"
fi

install -m 0644 "$config/demo-root.crt" /usr/local/share/ca-certificates/tds-demo-root.crt
update-ca-certificates
snap wait system seed.loaded
if ! snap list chromium >/dev/null 2>&1; then
    snap install chromium --channel=latest/stable
fi
install -D -m 0644 "$config/chromium-policy.json" /etc/chromium-browser/policies/managed/tds-kiosk.json
if ! snap connections chromium | awk '$2 == "chromium:etc-chromium-browser-policies" && $3 != "-" { connected=1 } END { exit !connected }'; then
    snap connect chromium:etc-chromium-browser-policies
fi

install -d -m 0755 /etc/lightdm/lightdm.conf.d /etc/X11/xorg.conf.d /usr/share/xsessions \
    /etc/systemd/user /usr/local/bin /usr/local/libexec /etc/default/grub.d

cat >/etc/lightdm/lightdm.conf.d/99-tds-kiosk.conf <<'EOF'
[Seat:*]
autologin-user=kiosk
autologin-user-timeout=0
autologin-session=tds-kiosk
allow-guest=false
greeter-hide-users=true
greeter-show-manual-login=true
EOF

cat >/etc/X11/xorg.conf.d/90-tds-kiosk.conf <<'EOF'
Section "ServerFlags"
    Option "DontVTSwitch" "true"
    Option "DontZap" "true"
    Option "BlankTime" "0"
    Option "StandbyTime" "0"
    Option "SuspendTime" "0"
    Option "OffTime" "0"
EndSection
EOF

cat >/etc/default/grub.d/99-tds-maintenance.cfg <<'EOF'
GRUB_TIMEOUT_STYLE=menu
GRUB_TIMEOUT=5
EOF
update-grub

cat >/usr/share/xsessions/tds-kiosk.desktop <<'EOF'
[Desktop Entry]
Name=Temple Digital Services Kiosk
Type=Application
Exec=/usr/local/libexec/tds-kiosk-session
EOF

cat >/usr/local/libexec/tds-kiosk-session <<'EOF'
#!/usr/bin/env bash
set -eu
[[ $(id -un) == kiosk ]]
xset s off
xset s noblank
xset -dpms
xsetroot -solid black
# Launch the Xfce window manager without a panel, desktop, app finder or screen locker.
# Explicitly override all packaged Xfce shortcut sets before starting the WM.
python3 - <<'PY'
from pathlib import Path
import xml.etree.ElementTree as ET

source = Path('/etc/xdg/xfce4/xfconf/xfce-perchannel-xml/xfce4-keyboard-shortcuts.xml')
target = Path.home() / '.config/xfce4/xfconf/xfce-perchannel-xml/xfce4-keyboard-shortcuts.xml'
tree = ET.parse(source)
for provider in tree.getroot().findall('property'):
    custom = provider.find("./property[@name='custom']")
    if custom is not None:
        provider.remove(custom)
    custom = ET.SubElement(provider, 'property', name='custom', type='empty')
    ET.SubElement(custom, 'property', name='override', type='bool', value='true')
target.parent.mkdir(parents=True, exist_ok=True)
tree.write(target, encoding='utf-8', xml_declaration=True)
PY
systemctl --user import-environment DISPLAY XAUTHORITY
# Keep the settings daemon in this session without blocking window manager startup.
xfsettingsd --replace &
settings=$!
xfwm4 --compositor=off &
wm=$!
# A failed browser stop (e.g. user bus already gone at logout) must not skip the process cleanup.
trap 'systemctl --user stop kiosk-browser.service || true; kill "$settings" "$wm" 2>/dev/null || true' EXIT
systemctl --user start kiosk-browser.service
wait "$wm"
EOF

cat >/usr/local/libexec/tds-kiosk-trust <<'EOF'
#!/usr/bin/env bash
set -eu
[[ $(id -un) == kiosk ]]
revision=$(basename "$(readlink -f /snap/chromium/current)")
for home in "$HOME" "$HOME/snap/chromium/common" "$HOME/snap/chromium/$revision"; do
    for db in "$home/.pki/nssdb" "$home/.local/share/pki/nssdb"; do
        install -d -m 0700 "$db"
        if [[ ! -f $db/cert9.db ]]; then
            certutil -N --empty-password -d "sql:$db"
        fi
        certutil -D -d "sql:$db" -n 'TDS Demo Root' 2>/dev/null || true
        certutil -A -d "sql:$db" -n 'TDS Demo Root' -t 'C,,' \
            -i /usr/local/share/ca-certificates/tds-demo-root.crt
    done
done
EOF

cat >/etc/systemd/user/kiosk-browser.service <<'EOF'
[Unit]
Description=Temple Digital Services visitor kiosk browser
StartLimitIntervalSec=0

[Service]
EnvironmentFile=/etc/tds-kiosk/browser.env
ExecStartPre=/usr/local/libexec/tds-kiosk-trust
ExecStart=/snap/bin/chromium --kiosk --no-first-run --noerrdialogs --hide-crash-restore-bubble --password-store=basic --user-data-dir=%h/snap/chromium/common/tds-profile ${KIOSK_URL}
Restart=always
RestartSec=2
TimeoutStopSec=20
EOF

cat >/usr/local/bin/kiosk-return <<'EOF'
#!/usr/bin/env bash
set -eu
[[ $(id -un) == kiosk && $# == 0 ]]
# Veyon Start application runs in the logged-in user's session.
XDG_RUNTIME_DIR="/run/user/$(id -u)"
export XDG_RUNTIME_DIR
export DBUS_SESSION_BUS_ADDRESS="unix:path=$XDG_RUNTIME_DIR/bus"
exec /usr/bin/systemctl --user restart kiosk-browser.service
EOF
chmod 0755 /usr/local/libexec/tds-kiosk-session /usr/local/libexec/tds-kiosk-trust /usr/local/bin/kiosk-return

touch "$state/veyon-ready"
systemctl unmask lightdm.service
systemctl daemon-reload
systemctl enable lightdm.service veyon.service
systemctl set-default graphical.target
systemctl start lightdm.service veyon.service
touch "$state/provisioned"

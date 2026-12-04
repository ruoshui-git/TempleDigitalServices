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

platform=$(/usr/local/sbin/tds-kiosk platform)
id kiosk >/dev/null
id tds-maint >/dev/null
hostnamectl set-hostname "$(/usr/local/sbin/tds-kiosk hostname)"

# The Hyper-V seed can write these files after the first boot's sysctl pass.
modprobe nf_conntrack
sysctl --quiet --load=/etc/sysctl.d/90-tds-kiosk.conf

# Keep the display and network services offline until their configuration is in place.
systemctl mask lightdm.service veyon.service ssh.service ssh.socket ctrl-alt-del.target \
    sleep.target suspend.target hibernate.target hybrid-sleep.target suspend-then-hibernate.target
for unit in lightdm.service veyon.service ssh.socket ssh.service; do
    if systemctl is-active --quiet "$unit"; then
        systemctl stop "$unit"
    fi
done

if [[ $platform == hardware ]]; then
    systemctl enable --now NetworkManager.service avahi-daemon.service
    systemctl mask --runtime --now getty@tty1.service
    trap 'systemctl unmask --runtime getty@tty1.service; if [[ ! -e $state/provisioned ]]; then systemctl --no-block start getty@tty1.service; fi' EXIT
    # Keep tty1 as the active console after the picker returns so progress stays visible.
    chvt 1
    TERM=linux setsid --fork --wait --ctty /usr/local/sbin/tds-kiosk firstboot </dev/tty1 >/dev/tty1 2>&1
    [[ -e $state/network-chosen ]]
    exec > >(tee /dev/tty1) 2>&1
    /usr/local/sbin/tds-kiosk configure-watchdog
    /usr/local/sbin/tds-kiosk wait-for-package-route
fi
echo 'Installing kiosk packages…'

if [[ $platform == hardware ]]; then
    /usr/local/sbin/tds-kiosk stage-veyon
elif [[ ! -f $state/veyon.deb ]]; then
    (
        seed=$(mktemp -d)
        trap 'if mountpoint -q "$seed"; then umount "$seed"; fi; rmdir "$seed"' EXIT
        mount -o ro,nosuid,nodev,noexec /dev/disk/by-label/CIDATA "$seed"
        install -m 0644 "$seed/veyon.deb" "$state/veyon.deb.part"
        mv "$state/veyon.deb.part" "$state/veyon.deb"
    )
fi
if [[ $platform == hyperv ]]; then
    veyon_digest=
    read -r veyon_digest _ < "$config/veyon.sha256" || true
    if [[ ! $veyon_digest =~ ^[[:xdigit:]]{64}$ ]] ||
        ! printf '%s  %s\n' "$veyon_digest" "$state/veyon.deb" | sha256sum --check --strict; then
        rm -f "$state/veyon.deb"
        exit 1
    fi
fi

export DEBIAN_FRONTEND=noninteractive
packages=(xubuntu-desktop-minimal dbus-x11 fonts-noto-cjk libnss3-tools snapd ufw
    x11-xserver-utils xserver-xorg-input-all avahi-daemon curl iputils-ping conntrack)
if [[ $platform == hardware ]]; then
    packages+=(linux-generic-hwe-24.04 linux-firmware network-manager wpasupplicant avahi-utils
        libnss-mdns whiptail xserver-xorg-video-all)
else
    packages+=(linux-cloud-tools-virtual xserver-xorg-video-fbdev)
fi
apt-get -o Acquire::Retries=3 update
apt-get -o Acquire::Retries=3 -y --no-install-recommends install "${packages[@]}"

ufw --force reset
ufw default deny incoming
ufw default allow outgoing
ufw default deny routed
ufw --force enable
systemctl enable --now avahi-daemon.service
touch "$state/network-ready"
/usr/local/sbin/tds-kiosk hostwatch
systemctl enable --now tds-kiosk-hostwatch.timer

apt-get -o Acquire::Retries=3 -y --no-install-recommends install "$state/veyon.deb"
# Veyon updates systemd enablement on every configuration write. Permit that
# operation while keeping the service stopped until key import succeeds.
install -d -m 0755 /etc/systemd/system/veyon.service.d
cat >/etc/systemd/system/veyon.service.d/tds-ready.conf <<'EOF'
[Unit]
ConditionPathExists=/var/lib/tds-kiosk/veyon-ready
Requires=tds-kiosk-hostwatch.service
After=tds-kiosk-hostwatch.service

[Service]
StandardOutput=null
StandardError=null
EOF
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
/usr/local/sbin/tds-kiosk install-snaps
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

cat >/etc/default/grub.d/99-tds-maintenance.cfg <<'EOF'
GRUB_DEFAULT=0
GRUB_TIMEOUT_STYLE=menu
GRUB_TIMEOUT=5
GRUB_RECORDFAIL_TIMEOUT=5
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
StandardOutput=null
StandardError=null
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
echo 'Kiosk provisioning complete.'

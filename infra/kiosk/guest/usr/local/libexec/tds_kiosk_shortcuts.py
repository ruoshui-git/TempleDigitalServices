from pathlib import Path
import xml.etree.ElementTree as ET

CHANNEL = Path("xfce4/xfconf/xfce-perchannel-xml/xfce4-keyboard-shortcuts.xml")
SWALLOWED = (
    "<Primary>t", "<Primary>n", "<Primary><Shift>n", "<Primary><Shift>t",
    "<Primary>h", "<Primary>j", "<Primary>d", "<Primary><Shift>d",
    "<Primary>u", "<Primary>o", "<Primary>s", "<Primary>p", "<Primary><Shift>p",
    "<Primary><Shift>a", "<Primary><Shift>b", "<Primary><Shift>m", "<Primary><Shift>o",
    "<Primary><Shift>Delete", "<Primary><Shift>i", "<Primary><Shift>j", "<Primary><Shift>c",
    "F1", "F10", "F12", "<Shift>F10", "Menu", "<Alt>Left", "<Alt>Right",
    "<Alt>Home", "<Alt>f", "<Alt>e",
)


def write_shortcuts(target):
    channel = ET.Element("channel", name="xfce4-keyboard-shortcuts", version="1.0")
    # Both providers use their custom subtree once override is set.
    commands = ET.SubElement(channel, "property", name="commands", type="empty")
    wm = ET.SubElement(channel, "property", name="xfwm4", type="empty")
    commands_custom = ET.SubElement(commands, "property", name="custom", type="empty")
    wm_custom = ET.SubElement(wm, "property", name="custom", type="empty")
    for custom in (commands_custom, wm_custom):
        ET.SubElement(custom, "property", name="override", type="bool", value="true")
    # xfsettingsd turns these command bindings into passive X11 root-window grabs.
    # XFWM only recognizes its built-in actions and does not have a no-op action.
    for shortcut in SWALLOWED:
        ET.SubElement(commands_custom, "property", name=shortcut, type="string", value="/usr/bin/true")
    ET.indent(channel)
    target.parent.mkdir(parents=True, exist_ok=True)
    ET.ElementTree(channel).write(target, encoding="utf-8", xml_declaration=True)


if __name__ == "__main__":
    write_shortcuts(Path.home() / ".config" / CHANNEL)

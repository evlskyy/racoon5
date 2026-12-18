#!/usr/bin/env python3
"""racoonwanWAF tray icon (ala 9Router): open dashboard, start/stop the
WAF service, toggle its auto-start, and quit. The WAF itself is the
systemd user unit racoon-waf; this tray only controls it."""
import subprocess
import sys
from pathlib import Path

UNIT = "racoon-waf"
DASHBOARD_URL = "http://127.0.0.1:8099/waf.php"
ROOT = Path(__file__).resolve().parent.parent
ICON_PATH = ROOT / "assets" / "racoon-icon.png"
AUTOSTART_FILE = Path.home() / ".config" / "autostart" / "racoonwan-waf-tray.desktop"


def run_cmd(args):
    return subprocess.run(args, capture_output=True, text=True)


def svc_state(run=run_cmd):
    try:
        return (run(["systemctl", "--user", "is-active", UNIT]).stdout or "").strip()
    except Exception:
        return "unknown"


def svc_enabled(run=run_cmd):
    try:
        return (run(["systemctl", "--user", "is-enabled", UNIT]).stdout or "").strip() == "enabled"
    except Exception:
        return False


def svc_action(action, run=run_cmd):
    return run(["systemctl", "--user", action, UNIT])


def autostart_enabled():
    return AUTOSTART_FILE.is_file()


def set_autostart(on):
    if on:
        AUTOSTART_FILE.parent.mkdir(parents=True, exist_ok=True)
        AUTOSTART_FILE.write_text(
            "[Desktop Entry]\n"
            "Type=Application\n"
            "Name=racoonwanWAF Tray\n"
            "Comment=Open the racoonwanWAF dashboard\n"
            f"Exec=/usr/bin/python3 {Path(__file__).resolve()}\n"
            f"Icon={ICON_PATH}\n"
            "X-GNOME-Autostart-enabled=true\n"
            "Terminal=false\n"
            "Categories=Utility;\n",
            encoding="utf-8",
        )
    else:
        try:
            AUTOSTART_FILE.unlink()
        except FileNotFoundError:
            pass


def main():
    import gi

    gi.require_version("Gtk", "3.0")
    try:
        gi.require_version("AyatanaAppIndicator3", "0.1")
        from gi.repository import AyatanaAppIndicator3 as AppIndicator
        have_indicator = True
    except Exception:
        AppIndicator = None
        have_indicator = False
    from gi.repository import GLib, Gtk

    syncing = {"on": False}

    menu = Gtk.Menu()

    title_item = Gtk.MenuItem(label=f"racoonwanWAF (Port 18082)")
    title_item.set_sensitive(False)
    menu.append(title_item)
    menu.append(Gtk.SeparatorMenuItem())

    open_item = Gtk.MenuItem(label="Open Dashboard")
    open_item.connect(
        "activate",
        lambda _w: subprocess.Popen(["xdg-open", DASHBOARD_URL],
                                    stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL,
                                    start_new_session=True),
    )
    menu.append(open_item)

    toggle_item = Gtk.MenuItem(label="Stop WAF")

    def refresh_toggle(_item=None):
        state = svc_state()
        toggle_item.set_label("Stop WAF" if state == "active" else "Start WAF")
        return True

    def on_toggle(_item):
        if syncing["on"]:
            return
        if svc_state() == "active":
            svc_action("stop")
        else:
            svc_action("start")
        refresh_toggle()

    toggle_item.connect("activate", on_toggle)
    menu.append(toggle_item)

    menu.append(Gtk.SeparatorMenuItem())

    auto_item = Gtk.CheckMenuItem(label="Enable Auto-start")
    auto_item.set_active(autostart_enabled() and svc_enabled())

    def on_auto(item):
        if syncing["on"]:
            return
        syncing["on"] = True
        try:
            if item.get_active():
                set_autostart(True)
                svc_action("enable")
            else:
                set_autostart(False)
                svc_action("disable")
        finally:
            syncing["on"] = False

    auto_item.connect("toggled", on_auto)
    menu.append(auto_item)

    menu.append(Gtk.SeparatorMenuItem())

    def on_quit(_item):
        # Quitting the tray only closes this control panel. The WAF
        # service itself is a systemd unit and keeps running; stopping
        # it is exclusively the Start/Stop WAF menu item's job.
        Gtk.main_quit()

    quit_item = Gtk.MenuItem(label="Quit")
    quit_item.connect("activate", on_quit)
    menu.append(quit_item)
    menu.show_all()

    def refresh_all():
        refresh_toggle()
        syncing["on"] = True
        try:
            auto_item.set_active(autostart_enabled() and svc_enabled())
        finally:
            syncing["on"] = False
        return True

    if have_indicator:
        indicator = AppIndicator.Indicator.new(
            "racoonwan-waf", "racoonwan-waf", AppIndicator.IndicatorCategory.APPLICATION_STATUS
        )
        indicator.set_status(AppIndicator.IndicatorStatus.ACTIVE)
        indicator.set_icon_theme_path(str(ICON_PATH.parent))
        indicator.set_icon("racoon-icon")
        indicator.set_title("racoonwanWAF")
        indicator.set_menu(menu)
        indicator.set_label("", "")
    else:
        print(
            "AyatanaAppIndicator3 typelib missing; falling back to legacy Gtk StatusIcon "
            "(install gir1.2-ayatanaappindicator3-0.1 for a proper tray icon).",
            file=sys.stderr,
        )
        icon = Gtk.StatusIcon.new_from_file(str(ICON_PATH))
        icon.set_tooltip_text("racoonwanWAF")
        icon.connect("popup-menu", lambda w, button, time: menu.popup_at_pointer(None))
        icon.connect("activate", lambda w: subprocess.Popen(
            ["xdg-open", DASHBOARD_URL], stdout=subprocess.DEVNULL,
            stderr=subprocess.DEVNULL, start_new_session=True))

    GLib.timeout_add_seconds(5, refresh_all)
    refresh_all()
    Gtk.main()
    return 0


if __name__ == "__main__":
    sys.exit(main())

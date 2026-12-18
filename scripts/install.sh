#!/bin/sh
# Run by DirectAdmin's plugin manager, or by hand as root:
#
#   sh scripts/install.sh
#
# Only sets things up; nothing is sent through SMTP2GO until you have filled
# in /etc/smtp2go/smtp2go.conf and run "scripts/smtp2go smarthost".

set -e

PLUGIN_DIR=$(cd "$(dirname "$0")/.." && pwd)
CONF_DIR=/etc/smtp2go
CRON=/etc/cron.d/smtp2go

# DirectAdmin finds a plugin by its directory name, and the menu links point
# to /CMD_PLUGINS_ADMIN/smtp2go: any other name gives "page not found".
if [ "$(basename "$PLUGIN_DIR")" != smtp2go ]; then
    echo "Error: the plugin must be in $(dirname "$PLUGIN_DIR")/smtp2go, not $PLUGIN_DIR." >&2
    echo "       mv '$PLUGIN_DIR' '$(dirname "$PLUGIN_DIR")/smtp2go' and run this again." >&2
    exit 1
fi

echo "==> Setting permissions"
chmod 755 "$PLUGIN_DIR/admin/index.html" "$PLUGIN_DIR/user/index.html" "$PLUGIN_DIR/scripts/"*.sh "$PLUGIN_DIR/scripts/smtp2go"
chmod 644 "$PLUGIN_DIR/scripts/smtp2go.php" "$PLUGIN_DIR/"*.php "$PLUGIN_DIR/lang/"*.php "$PLUGIN_DIR/hooks/"*.html "$PLUGIN_DIR/images/"*.svg

echo "==> Settings in $CONF_DIR"
mkdir -p "$CONF_DIR"
chmod 755 "$CONF_DIR"
if [ ! -e "$CONF_DIR/smtp2go.conf" ]; then
    (umask 077 && cp "$PLUGIN_DIR/config/smtp2go.conf.example" "$CONF_DIR/smtp2go.conf")
    echo "    created $CONF_DIR/smtp2go.conf"
else
    echo "    kept $CONF_DIR/smtp2go.conf"
fi
chown root:root "$CONF_DIR/smtp2go.conf"
chmod 600 "$CONF_DIR/smtp2go.conf"

echo "==> Cron job $CRON (refreshes the verified domains every 15 minutes)"
cat > "$CRON" <<CRONTAB
# Installed by the DirectAdmin smtp2go plugin.
*/15 * * * * root $PLUGIN_DIR/scripts/smtp2go sync --quiet >/dev/null 2>&1
CRONTAB
chmod 644 "$CRON"

echo
echo "==> Next steps, as root (see README.md):"
echo "    1. Fill in $CONF_DIR/smtp2go.conf (SMTP login and API key)."
echo "    2. $PLUGIN_DIR/scripts/smtp2go smarthost"
echo "    3. $PLUGIN_DIR/scripts/smtp2go add example.com   (or: add all, or AUTO_DOMAINS=yes)"
echo "Done."

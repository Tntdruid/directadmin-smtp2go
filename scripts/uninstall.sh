#!/bin/sh
# Run by DirectAdmin's plugin manager when the plugin is removed. Takes the
# smarthost out of Exim, so all mail is delivered directly again. Settings,
# DNS records and the domains at SMTP2GO are left in place.

PLUGIN_DIR=$(cd "$(dirname "$0")/.." && pwd)

"$PLUGIN_DIR/scripts/smtp2go" smarthost --remove || echo "Could not remove the smarthost: run '$PLUGIN_DIR/scripts/smtp2go smarthost --remove' by hand."
rm -f /etc/cron.d/smtp2go
echo "Removed the smarthost and the cron job. /etc/smtp2go is left in place; delete it by hand if you no longer need it."

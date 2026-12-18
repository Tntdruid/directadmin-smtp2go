# Changelog

## 1.0 — 2026-12-18

- First release.
- `scripts/smtp2go smarthost` sends mail from domains verified at SMTP2GO
  through SMTP2GO. Other mail, forwarded mail and bounces are delivered
  directly. Exim's configuration is checked before it is restarted, and the
  old files come back if Exim rejects the new ones. DirectAdmin's sending
  limits apply to relayed mail too.
- `smarthost --replace` takes over from a smarthost set up by hand and keeps
  its files; `smarthost --remove` puts them back. Empty include files are
  taken over without asking.
- `scripts/smtp2go add` approves domains at SMTP2GO and adds their DKIM and
  return-path records to the local DNS zone. `AUTO_DOMAINS=yes` does this
  for every domain on the server.
- Domains verified elsewhere, for example by a billing system, are picked up
  by the cron job every 15 minutes.
- Admin page with a system check and the domains at SMTP2GO; user page with
  the status of the user's own domains. English, Danish and German.

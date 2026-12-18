# Changelog

## 1.2 — 2026-12-18

- Fix: `smarthost` failed with "failed to open included configuration file
  /etc/exim.authenticators.post.conf", because the file was 0600 and Exim
  reads it as user mail. It is now 0640 with group mail (0644 if that group
  cannot be set).

## 1.1 — 2026-12-18

- Mail from a subdomain of a verified domain goes through SMTP2GO too, such
  as system mail from the server's hostname (`root@host.example.com` when
  `example.com` is verified). `SUBDOMAINS=no` in `/etc/smtp2go/smtp2go.conf`
  turns this off. Takes effect at the next `sync`; Exim needs
  `scripts/smtp2go smarthost` once to switch to the new lookup.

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

# SMTP2GO relay for DirectAdmin

A DirectAdmin plugin that sends the server's outgoing mail through
[SMTP2GO](https://www.smtp2go.com/) and gets the sender domains approved there.

- **Smarthost.** Exim sends mail through SMTP2GO when the sender's domain is
  verified there. SMTP2GO refuses other senders, so mail from any other
  domain is delivered directly, as are forwarded mail and bounces. Nothing
  breaks for a domain that is not set up yet. Subdomains of a verified
  domain count too (`SUBDOMAINS=yes`), so system mail from the server's
  hostname, such as `root@host.example.com`, goes through SMTP2GO when
  `example.com` is verified.
- **Sender domains.** `scripts/smtp2go add example.com` adds the domain at
  SMTP2GO, puts its DKIM and return-path CNAME records in the local DNS zone
  and verifies it. `AUTO_DOMAINS=yes` does this for every domain on the
  server.
- **Works next to other tools.** Domains verified at SMTP2GO in another way
  (by hand, or by a billing system using the same account) are picked up by
  the cron job and relayed too.
- **Panel pages.** Admins get a system check and the list of domains. Users
  see whether each of their domains is sent through SMTP2GO, and which DNS
  records to add if the domain's DNS is hosted elsewhere.

No SPF change is needed: the return-path record makes SPF checks happen
against SMTP2GO's domain, which still aligns for DMARC. DKIM signing by Exim
(`/etc/exim.dkim.conf`) keeps working on the relayed mail, and SMTP2GO adds
its own signature.

## Requirements

- DirectAdmin with Exim and a current `exim.conf` from CustomBuild (one that
  includes `/etc/exim.routers.pre.conf`, `/etc/exim.transports.pre.conf` and
  `/etc/exim.authenticators.post.conf`). If yours does not, run
  `da build exim_conf` first.
- PHP 8.1 or newer with curl at `/usr/local/bin/php` (CustomBuild's PHP).
- An SMTP2GO account with an SMTP user and an API key that may view, add and
  verify sender domains.

## Install

1. DirectAdmin → Plugin Manager → Add plugin, with the URL of
   `smtp2go.tar.gz` from the [latest release](https://github.com/Tntdruid/directadmin-smtp2go/releases/latest).
   The plugin manager runs `scripts/install.sh`, which creates
   `/etc/smtp2go/smtp2go.conf` (root only) and a cron job. To install by
   hand, as root:

   ```sh
   git clone https://github.com/Tntdruid/directadmin-smtp2go.git /usr/local/directadmin/plugins/smtp2go
   sh /usr/local/directadmin/plugins/smtp2go/scripts/install.sh
   ```

   The directory must be called `smtp2go`: DirectAdmin finds a plugin by its
   directory name, and any other name gives "page not found".
2. Fill in `/etc/smtp2go/smtp2go.conf`: `SMTP_USERNAME`, `SMTP_PASSWORD` and
   `API_KEY`. See `config/smtp2go.conf.example`.
3. As root, in the plugin directory:

   ```sh
   scripts/smtp2go smarthost --dry-run   # show the Exim configuration
   scripts/smtp2go smarthost             # write it and restart Exim
   scripts/smtp2go add example.com       # or: add all, or AUTO_DOMAINS=yes
   scripts/smtp2go status
   ```

New DNS records can take a while to show up. The cron job checks unverified
domains again every hour, so there is no need to run `add` twice.

## Commands

All are run as root through the `scripts/smtp2go` wrapper. It starts
DirectAdmin's PHP with `proc_open` allowed, which CustomBuild's `secure_php`
otherwise disables.

| Command | What it does |
|---|---|
| `smarthost [--dry-run]` | Writes the Exim router, transport and authenticator, checks them with `exim -bV` and restarts Exim. If Exim rejects them, the old files come back. Run it again after changing the SMTP login, host or port. |
| `smarthost --replace` | The same, when a smarthost was already set up by hand (for example from DirectAdmin's smarthost guide). Those files are kept as `*.before-smtp2go`. |
| `smarthost --remove` | Takes the Exim files out again: all mail is delivered directly, or through the smarthost that `--replace` set aside, which comes back. |
| `add <domain>... \| all` | Approves domains at SMTP2GO and adds their DNS records. `all` means every domain whose DNS zone is on this server. |
| `forget <domain>...` | Stops approving the domains. Their DNS records and SMTP2GO entries are left alone. |
| `sync` | Refreshes the verified domains from SMTP2GO and works on the managed ones. Cron runs it every 15 minutes. |
| `status` | Shows the setup and every domain. |

## How it works

| File | Purpose |
|---|---|
| `/etc/smtp2go/smtp2go.conf` | Settings, root only (0600). |
| `/etc/smtp2go/domains` | Verified sender domains, one per line, each followed by `*.domain` when `SUBDOMAINS=yes`. Exim's router looks the sender's domain up here with `partial-lsearch`, so a change applies right away without restarting Exim. |
| `/etc/smtp2go/managed` | Domains given to `add`. |
| `/etc/smtp2go/status.json` | Status for the panel pages. Holds no secrets. |
| `/etc/exim.routers.pre.conf` | `smtp2go_route`: remote recipients, sender domain in the list, not forwarded. |
| `/etc/exim.transports.pre.conf` | `smtp2go_relay`: SMTP with required TLS and login, DKIM included. |
| `/etc/exim.authenticators.post.conf` | `smtp2go_login`: the SMTP login (0640 root:mail, hidden from `exim -bP`). Exim reads it as user mail, so it cannot be 0600. |
| `/etc/cron.d/smtp2go` | Runs `sync` every 15 minutes. |

The plugin only touches Exim files whose first line is its own marker, or
that are empty. If one of them holds something else, `smarthost` stops and
tells you. `--replace` sets such files aside and `--remove` restores them;
or merge the output of `smarthost --dry-run` into them by hand.

### Moving from a smarthost set up by hand

DirectAdmin's smarthost guide sends all mail through SMTP2GO, forwarded mail
included (with SRS). This plugin sends only mail from verified domains and
delivers the rest directly, so a domain that is not verified yet keeps
working. To switch:

1. Put the SMTP login in `/etc/smtp2go/smtp2go.conf`. Use the host you
   already use, for example `SMTP_HOST=mail-eu.smtp2go.com`.
2. `scripts/smtp2go sync` and check that `status` lists your domains as
   verified.
3. `scripts/smtp2go smarthost --replace`.

DirectAdmin's per-user sending limits (`check_limits`) apply to relayed mail
as they do to mail delivered directly.

The Exim files live outside `exim.conf`, so they survive
`da build exim_conf`. Check the admin page after Exim updates anyway.

DNS records are added with DirectAdmin's task queue
(`directadmin taskq --run "action=dns&do=add..."`), so DNSSEC signing and
cluster sync work as usual. A name that already has another CNAME is left
alone and shown as a conflict.

If SMTP2GO cannot be reached, the last list of verified domains stays in
place and relaying continues. If SMTP2GO refuses the login, Exim keeps the
mail in the queue and retries.

### With a billing system

If a billing system approves domains at SMTP2GO itself (as HostModuleCS does
for mail packages), leave `AUTO_DOMAINS=no`. The plugin then only reads which
domains are verified and relays mail for them. Both look a domain up before
adding it, so they never conflict.

## Uninstall

The plugin manager runs `scripts/uninstall.sh`, which removes the Exim files
(all mail is delivered directly again) and the cron job. `/etc/smtp2go`, the
DNS records and the domains at SMTP2GO are left in place.

## Tests

```sh
python3 tests/test_smtp2go.py
```

The tests run the script against a fake SMTP2GO API and stand-ins for
`directadmin`, `exim` and `systemctl`. They need `php` with curl. They do not
run Exim itself, so check `scripts/smtp2go status` and a test message on a
real server.

## License

MIT

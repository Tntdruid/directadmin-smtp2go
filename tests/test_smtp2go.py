"""Tests for scripts/smtp2go.php.

Runs a copy of the script with its fixed paths pointed at a temporary
directory, a fake SMTP2GO API (tests/fake_api.php under "php -S") and small
stand-ins for directadmin, exim and systemctl (tests/fake_command.php).

    python3 tests/test_smtp2go.py        (PHP=/path/to/php to pick a PHP)
"""
import json
import os
import re
import shutil
import socket
import subprocess
import tempfile
import time
import unittest
import urllib.request
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
TESTS = ROOT / "tests"
PHP = os.environ.get("PHP") or shutil.which("php")

EXIM_CONF = """# DirectAdmin exim.conf (abridged)
.include_if_exists /etc/exim.routers.pre.conf
.include_if_exists /etc/exim.transports.pre.conf
.include_if_exists /etc/exim.authenticators.post.conf
"""

ZONE = """$TTL 14400
@\tIN\tSOA\tns1.example.net. hostmaster.{d}. ( 2026121800 14400 3600 1209600 86400 )
{d}.\t14400\tIN\tNS\tns1.example.net.
{d}.\t14400\tIN\tA\t192.0.2.1
www\t14400\tIN\tCNAME\t{d}.
"""

SETTINGS = """# test settings
SMTP_USERNAME=relay-user
SMTP_PASSWORD="pa$$:word"
SMTP_HOST=mail.smtp2go.com
SMTP_PORT=2525
API_KEY=test-key
AUTO_DOMAINS={auto}
SUBDOMAINS=yes
"""


def free_port():
    with socket.socket() as sock:
        sock.bind(("127.0.0.1", 0))
        return sock.getsockname()[1]


class Smtp2goTest(unittest.TestCase):
    def setUp(self):
        self.tmp = Path(tempfile.mkdtemp())
        self.root = self.tmp / "root"
        for sub in ("etc/smtp2go", "etc/virtual", "var/named"):
            (self.root / sub).mkdir(parents=True)
        (self.root / "etc/exim.conf").write_text(EXIM_CONF)
        self.settings()
        self.domains("example.com", "other.org")

        port = free_port()
        self.server = subprocess.Popen(
            [PHP, "-S", f"127.0.0.1:{port}", str(TESTS / "fake_api.php")],
            env={**os.environ, "FAKE_DIR": str(self.root)},
            stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        self.addCleanup(self.server.wait)
        self.addCleanup(self.server.terminate)
        for _ in range(50):
            try:
                urllib.request.urlopen(f"http://127.0.0.1:{port}/", timeout=1)
            except urllib.error.HTTPError:
                break
            except OSError:
                time.sleep(0.1)

        def stub(name):
            return f"['{PHP}', '{TESTS / 'fake_command.php'}', '{self.root}', '{name}']".replace("\\", "/")

        source = (ROOT / "scripts/smtp2go.php").read_text()
        paths = (
            "// --- paths ---\n"
            f"const ROOT = '{self.root.as_posix()}';\n"
            f"const COMMANDS = ['directadmin' => {stub('directadmin')}, 'exim' => {stub('exim')}, 'systemctl' => {stub('systemctl')}];\n"
            f"const API_URL = 'http://127.0.0.1:{port}';\n"
            "// --- end paths ---")
        source, count = re.subn(r"// --- paths ---.*?// --- end paths ---", lambda _: paths, source, flags=re.S)
        self.assertEqual(count, 1)
        self.script = self.tmp / "smtp2go.php"
        self.script.write_text(source)

    def tearDown(self):
        shutil.rmtree(self.tmp, ignore_errors=True)

    # helpers

    def settings(self, auto="no", **override):
        text = SETTINGS.format(auto=auto)
        for key, value in override.items():
            text = re.sub(rf"^{key}=.*$", lambda _: f"{key}={value}", text, flags=re.M)
        (self.root / "etc/smtp2go/smtp2go.conf").write_text(text)

    def domains(self, *names, zone=True):
        (self.root / "etc/virtual/domains").write_text("".join(n + "\n" for n in names))
        if zone:
            for name in names:
                (self.root / f"var/named/{name}.db").write_text(ZONE.format(d=name))

    def run_script(self, *args, ok=True):
        result = subprocess.run([PHP, str(self.script), *args], capture_output=True, text=True)
        if ok:
            self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        return result

    def read(self, path):
        file = self.root / path
        return file.read_text() if file.exists() else None

    def status(self):
        return json.loads(self.read("etc/smtp2go/status.json"))

    def api_log(self):
        # Leaves out the request that checks the fake server is up.
        return [line for line in (self.read("api.log") or "").splitlines() if line != "/"]

    def senders(self):
        """Domains in the list Exim reads, without the "*." subdomain lines."""
        text = self.read("etc/smtp2go/domains") or ""
        return [line for line in text.splitlines() if not line.startswith("*.")]

    def calls(self):
        return (self.read("calls") or "").splitlines()

    def api_state(self, domain, **values):
        state = json.loads(self.read("api.json") or '{"domains": {}}')
        state["domains"] = state["domains"] or {}  # PHP writes an empty map as []
        state["domains"].setdefault(domain, {
            "rpath_selector": "em1", "rpath_value": "return.smtp2go.net",
            "dkim_selector": "s1", "dkim_value": "dkim.smtp2go.net",
            "rpath_verified": False, "dkim_verified": False})
        state["domains"][domain].update(values)
        (self.root / "api.json").write_text(json.dumps(state))

    # smarthost

    def test_smarthost_writes_exim_files_and_restarts(self):
        self.run_script("smarthost")
        router = self.read("etc/exim.routers.pre.conf")
        transport = self.read("etc/exim.transports.pre.conf")
        auth = self.read("etc/exim.authenticators.post.conf")
        domains_file = (self.root / "etc/smtp2go/domains").as_posix()
        self.assertIn("smtp2go_route:", router)
        self.assertIn("route_list = * mail.smtp2go.com", router)
        # DirectAdmin's sending limits still apply to relayed mail.
        self.assertIn('condition = "${perl{check_limits}}"', router)
        self.assertIn("helo_data = ${if exists{/etc/virtual/helo_data}", transport)
        self.assertIn("domains = ! +local_domains", router)
        self.assertIn("{eq{$domain}{$original_domain}}", router)
        self.assertIn(f"{{exists{{{domains_file}}}}}", router)
        self.assertIn(f"partial-lsearch{{{domains_file}}}{{yes}}", router)
        self.assertIn("port = 2525", transport)
        self.assertIn(".include_if_exists /etc/exim.dkim.conf", transport)
        # $ escaped for expansion, : doubled for the list.
        self.assertIn(r"hide client_send = : relay-user : pa\$\$::word", auth)
        if os.name != "nt":
            # Exim must be able to read it after giving up root: 0640 with
            # group mail, or 0644 where that group cannot be set. Never 0600.
            mode = (self.root / "etc/exim.authenticators.post.conf").stat().st_mode & 0o777
            self.assertIn(mode, (0o640, 0o644))
        self.assertEqual(self.calls(), ["exim -bV", "systemctl restart exim"])
        self.assertTrue(self.status()["smarthost"])
        self.assertNotIn("relay-user", self.read("etc/smtp2go/status.json"))

    def test_smarthost_again_changes_nothing(self):
        self.run_script("smarthost")
        result = self.run_script("smarthost")
        self.assertIn("already up to date", result.stdout)
        self.assertEqual(self.calls(), ["exim -bV", "systemctl restart exim"])

    def test_smarthost_rolls_back_when_exim_rejects(self):
        self.run_script("smarthost")
        before = self.read("etc/exim.transports.pre.conf")
        self.settings(SMTP_PORT="587")
        (self.root / "exim-broken").touch()
        result = self.run_script("smarthost", ok=False)
        self.assertIn("Exim rejected", result.stderr)
        self.assertEqual(self.read("etc/exim.transports.pre.conf"), before)

    def test_smarthost_rollback_removes_new_files(self):
        (self.root / "exim-broken").touch()
        self.run_script("smarthost", ok=False)
        self.assertIsNone(self.read("etc/exim.routers.pre.conf"))
        self.assertIsNone(self.read("etc/exim.authenticators.post.conf"))

    def test_smarthost_leaves_foreign_files_alone(self):
        (self.root / "etc/exim.routers.pre.conf").write_text("my_router:\n  driver = manualroute\n")
        result = self.run_script("smarthost", ok=False)
        self.assertIn("not managed by this plugin", result.stderr)
        self.assertEqual(self.read("etc/exim.routers.pre.conf"), "my_router:\n  driver = manualroute\n")
        self.assertIn("--replace", result.stderr)
        self.assertIsNone(self.read("etc/exim.transports.pre.conf"))
        self.run_script("smarthost", "--remove")
        self.assertEqual(self.read("etc/exim.routers.pre.conf"), "my_router:\n  driver = manualroute\n")

    def test_replace_sets_hand_made_smarthost_aside_and_remove_restores_it(self):
        # DirectAdmin's own smarthost guide writes these files by hand.
        router = "smart_route:\n  driver = manualroute\n  route_list = * mail-eu.smtp2go.com\n"
        auth = "auth_login:\n  driver = plaintext\n"
        (self.root / "etc/exim.routers.pre.conf").write_text(router)
        (self.root / "etc/exim.authenticators.post.conf").write_text(auth)
        result = self.run_script("smarthost", "--replace")
        self.assertIn("Set aside", result.stdout)
        self.assertEqual(self.read("etc/exim.routers.pre.conf.before-smtp2go"), router)
        self.assertEqual(self.read("etc/exim.authenticators.post.conf.before-smtp2go"), auth)
        self.assertIn("smtp2go_route:", self.read("etc/exim.routers.pre.conf"))
        self.run_script("smarthost")  # ours now: no --replace needed
        self.run_script("smarthost", "--remove")
        self.assertEqual(self.read("etc/exim.routers.pre.conf"), router)
        self.assertEqual(self.read("etc/exim.authenticators.post.conf"), auth)
        self.assertIsNone(self.read("etc/exim.transports.pre.conf"))
        self.assertIsNone(self.read("etc/exim.routers.pre.conf.before-smtp2go"))

    def test_replace_keeps_hand_made_smarthost_when_exim_rejects(self):
        router = "smart_route:\n  driver = manualroute\n"
        (self.root / "etc/exim.routers.pre.conf").write_text(router)
        (self.root / "exim-broken").touch()
        self.run_script("smarthost", "--replace", ok=False)
        self.assertEqual(self.read("etc/exim.routers.pre.conf"), router)
        self.assertIsNone(self.read("etc/exim.routers.pre.conf.before-smtp2go"))

    def test_smarthost_takes_over_empty_files(self):
        # CustomBuild can leave empty or comment-only include files behind.
        (self.root / "etc/exim.routers.pre.conf").write_text("")
        (self.root / "etc/exim.transports.pre.conf").write_text("# nothing here\n\n")
        self.run_script("smarthost")
        self.assertIn("smtp2go_route:", self.read("etc/exim.routers.pre.conf"))
        self.assertIn("smtp2go_relay:", self.read("etc/exim.transports.pre.conf"))

    def test_remove_leaves_files_that_are_not_ours(self):
        (self.root / "etc/exim.routers.pre.conf").write_text("# empty\n")
        self.run_script("smarthost", "--remove")
        self.assertEqual(self.read("etc/exim.routers.pre.conf"), "# empty\n")

    def test_smarthost_needs_includes_in_exim_conf(self):
        (self.root / "etc/exim.conf").write_text("# old exim.conf\n")
        result = self.run_script("smarthost", ok=False)
        self.assertIn("da build exim_conf", result.stderr)
        self.assertIsNone(self.read("etc/exim.routers.pre.conf"))

    def test_smarthost_refuses_unsafe_password(self):
        self.settings(SMTP_PASSWORD="back\\slash")
        result = self.run_script("smarthost", ok=False)
        self.assertIn("backslash", result.stderr)
        self.assertIsNone(self.read("etc/exim.authenticators.post.conf"))

    def test_dry_run_hides_password_and_writes_nothing(self):
        result = self.run_script("smarthost", "--dry-run")
        self.assertIn("smtp2go_route:", result.stdout)
        self.assertNotIn("pa\\$", result.stdout)
        self.assertNotIn("relay-user", result.stdout)
        self.assertIsNone(self.read("etc/exim.routers.pre.conf"))
        self.assertEqual(self.calls(), [])

    def test_remove(self):
        self.run_script("smarthost")
        self.run_script("smarthost", "--remove")
        for name in ("routers.pre", "transports.pre", "authenticators.post"):
            self.assertIsNone(self.read(f"etc/exim.{name}.conf"))
        self.assertFalse(self.status()["smarthost"])
        self.assertEqual(self.calls()[-1], "systemctl restart exim")

    # domains

    def test_add_domain_adds_dns_and_verifies(self):
        self.run_script("add", "example.com")
        zone = self.read("var/named/example.com.db")
        self.assertRegex(zone, r"(?m)^em\w+\t14400\tIN\tCNAME\treturn\.smtp2go\.net\.$")
        self.assertRegex(zone, r"(?m)^s\w+\._domainkey\t14400\tIN\tCNAME\tdkim\.smtp2go\.net\.$")
        self.assertIn("directadmin taskq --run action=named&value=reload", self.calls())
        self.assertEqual(self.senders(), ["example.com"])
        self.assertEqual(self.read("etc/smtp2go/managed"), "example.com\n")
        entry = self.status()["domains"]["example.com"]
        self.assertTrue(entry["verified"])
        self.assertTrue(entry["local"])
        self.assertTrue(entry["managed"])

    def test_add_is_safe_to_run_again(self):
        self.run_script("add", "example.com")
        calls = len(self.calls())
        zone = self.read("var/named/example.com.db")
        self.run_script("add", "example.com")
        self.assertEqual(self.read("var/named/example.com.db"), zone)
        self.assertEqual(len(self.calls()), calls)
        api = self.api_log()
        self.assertEqual(api.count("/domain/add"), 1)

    def test_existing_other_cname_is_left_alone(self):
        self.api_state("example.com")
        with open(self.root / "var/named/example.com.db", "a") as zone:
            zone.write("em1\t14400\tIN\tCNAME\tsomewhere.else.\n")
        self.run_script("add", "example.com")
        entry = self.status()["domains"]["example.com"]
        self.assertEqual(entry["dns"], "conflict")
        self.assertFalse(entry["verified"])
        self.assertIn("somewhere.else", entry["note"])
        self.assertNotIn("em1\t14400\tIN\tCNAME\treturn.smtp2go.net.", self.read("var/named/example.com.db"))
        self.assertEqual(self.senders(), [])

    def test_domain_without_local_zone_keeps_records_for_user(self):
        self.run_script("add", "remote.net")
        entry = self.status()["domains"]["remote.net"]
        self.assertEqual(entry["dns"], "no_zone")
        self.assertFalse(entry["verified"])
        self.assertEqual(len(entry["records"]), 2)
        self.assertFalse(entry["local"])

    def test_failed_taskq_is_reported(self):
        (self.root / "taskq-broken").touch()
        self.run_script("add", "example.com")
        entry = self.status()["domains"]["example.com"]
        self.assertEqual(entry["dns"], "failed")
        self.assertFalse(entry["verified"])

    def test_add_all_uses_local_domains_with_zone(self):
        self.domains("example.com", "other.org")
        (self.root / "etc/virtual/domains").write_text("example.com\nother.org\nnozone.dk\n")
        self.run_script("add", "all")
        self.assertEqual(self.senders(), ["example.com", "other.org"])

    def test_sync_picks_up_domains_verified_elsewhere(self):
        # A billing system (HostModuleCS) approved it; the plugin only reads it.
        self.api_state("billing.dk", rpath_verified=True, dkim_verified=True)
        self.api_state("waiting.dk")
        self.run_script("sync")
        self.assertEqual(self.senders(), ["billing.dk"])
        self.assertEqual(self.api_log(), ["/domain/view"])
        self.assertFalse(self.status()["domains"]["billing.dk"]["managed"])

    def test_subdomains_of_verified_domains_are_relayed(self):
        # The server's own hostname (host.billing.dk) sends system mail.
        self.api_state("billing.dk", rpath_verified=True, dkim_verified=True)
        self.run_script("sync")
        self.assertEqual(self.read("etc/smtp2go/domains"), "billing.dk\n*.billing.dk\n")
        self.assertTrue(self.status()["settings"]["subdomains"])

    def test_subdomains_can_be_turned_off(self):
        self.settings(SUBDOMAINS="no")
        self.api_state("billing.dk", rpath_verified=True, dkim_verified=True)
        self.run_script("sync")
        self.assertEqual(self.read("etc/smtp2go/domains"), "billing.dk\n")

    def test_sync_with_auto_domains_approves_local_domains(self):
        self.settings(auto="yes")
        self.run_script("sync")
        self.assertEqual(self.senders(), ["example.com", "other.org"])
        self.assertTrue(self.status()["settings"]["auto_domains"])

    def test_sync_does_not_verify_again_too_soon(self):
        self.api_state("example.com")
        (self.root / "etc/smtp2go/managed").write_text("example.com\n")
        with open(self.root / "var/named/example.com.db", "a") as zone:
            zone.write("em1\t14400\tIN\tCNAME\tsomewhere.else.\n")
        self.run_script("sync")
        self.run_script("sync")
        self.assertEqual(self.api_log().count("/domain/verify"), 1)

    def test_api_error_keeps_the_verified_list(self):
        self.api_state("billing.dk", rpath_verified=True, dkim_verified=True)
        self.run_script("sync")
        self.settings(API_KEY="wrong")
        result = self.run_script("sync", ok=False)
        self.assertIn("Invalid API key", result.stderr)
        self.assertEqual(self.senders(), ["billing.dk"])
        self.assertIn("Invalid API key", self.status()["error"])

    def test_forget(self):
        self.run_script("add", "example.com", "other.org")
        self.run_script("forget", "other.org")
        self.assertEqual(self.read("etc/smtp2go/managed"), "example.com\n")

    def test_rejects_bad_domain(self):
        result = self.run_script("add", "../etc/passwd", ok=False)
        self.assertIn("not a domain name", result.stderr)

    def test_status_command(self):
        self.run_script("add", "example.com")
        result = self.run_script("status")
        self.assertRegex(result.stdout, r"example\.com\s+verified\s+local")


@unittest.skipUnless(shutil.which("sh"), "needs sh")
class ShellScriptsTest(unittest.TestCase):
    def test_syntax(self):
        for script in ("scripts/install.sh", "scripts/uninstall.sh", "scripts/smtp2go"):
            subprocess.run(["sh", "-n", str(ROOT / script)], check=True)

    def test_install_refuses_wrong_directory_name(self):
        # A plain "git clone" names the directory after the repository, and
        # DirectAdmin then shows "page not found" for /CMD_PLUGINS_ADMIN/smtp2go.
        tmp = Path(tempfile.mkdtemp())
        self.addCleanup(shutil.rmtree, tmp, True)
        (tmp / "directadmin-smtp2go/scripts").mkdir(parents=True)
        shutil.copy(ROOT / "scripts/install.sh", tmp / "directadmin-smtp2go/scripts")
        result = subprocess.run(["sh", "directadmin-smtp2go/scripts/install.sh"], capture_output=True, text=True, cwd=tmp)
        self.assertEqual(result.returncode, 1)
        self.assertIn("/smtp2go", result.stderr)


class PhpLintTest(unittest.TestCase):
    def test_lint(self):
        files = ["scripts/smtp2go.php", "status.php", "lang.php", "theme.php", "admin/index.html", "user/index.html"]
        files += [str(p.relative_to(ROOT)) for p in (ROOT / "lang").glob("*.php")]
        for name in files:
            result = subprocess.run([PHP, "-l", str(ROOT / name)], capture_output=True, text=True)
            self.assertEqual(result.returncode, 0, name + result.stdout + result.stderr)

    def test_translations_have_every_key(self):
        code = "$en = require 'lang/en.php'; foreach (glob('lang/*.php') as $f) { $d = array_diff_key($en, require $f); if ($d) { echo $f, ': ', implode(',', array_keys($d)), PHP_EOL; } }"
        result = subprocess.run([PHP, "-r", code], capture_output=True, text=True, cwd=ROOT)
        self.assertEqual(result.stdout, "")


if __name__ == "__main__":
    unittest.main()

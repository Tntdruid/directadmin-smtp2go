<?php
/**
 * SMTP2GO relay for DirectAdmin. Run as root through the wrapper next to it:
 *
 *   scripts/smtp2go smarthost [--dry-run]   send mail from verified domains through SMTP2GO
 *   scripts/smtp2go smarthost --replace     the same, setting aside a smarthost set up by hand
 *   scripts/smtp2go smarthost --remove      deliver all mail directly again (and restore that one)
 *   scripts/smtp2go add <domain>... | all   approve domains at SMTP2GO and add their DNS records
 *   scripts/smtp2go forget <domain>...      stop approving them (SMTP2GO and DNS are left alone)
 *   scripts/smtp2go sync                    refresh the verified domains (cron does this)
 *   scripts/smtp2go status                  show the setup and every domain
 *
 * Settings: /etc/smtp2go/smtp2go.conf (from config/smtp2go.conf.example).
 *
 * Exim sends a message through SMTP2GO only if the sender's domain is verified
 * there, because SMTP2GO refuses other senders. Everything else, forwarded
 * mail and bounces included, is delivered directly as before.
 */

declare(strict_types=1);

// Fixed paths on purpose: this runs as root. The tests replace this block.
// --- paths ---
const ROOT = '';
const COMMANDS = [
    'directadmin' => ['/usr/local/directadmin/directadmin'],
    'exim' => ['/usr/sbin/exim'],
    'systemctl' => ['/usr/bin/systemctl'],
];
const API_URL = 'https://api.smtp2go.com/v3';
// --- end paths ---

const CONF_DIR = ROOT . '/etc/smtp2go';
const CONF = CONF_DIR . '/smtp2go.conf';
const DOMAINS_FILE = CONF_DIR . '/domains';   // verified senders, read by Exim
const MANAGED_FILE = CONF_DIR . '/managed';   // domains this plugin approves
const STATUS_FILE = CONF_DIR . '/status.json'; // no secrets: read by the panel pages
const EXIM_CONF = ROOT . '/etc/exim.conf';
const LOCAL_DOMAINS = ROOT . '/etc/virtual/domains';
const ZONE_DIRS = [ROOT . '/var/named', ROOT . '/etc/bind'];
const EXIM_FILES = [
    'router' => ROOT . '/etc/exim.routers.pre.conf',
    'transport' => ROOT . '/etc/exim.transports.pre.conf',
    'authenticator' => ROOT . '/etc/exim.authenticators.post.conf',
];
const EXIM_GROUP = 'mail'; // DirectAdmin runs Exim as mail:mail
const MARKER = '# Managed by the DirectAdmin smtp2go plugin. Changes are overwritten.';
const VERIFY_INTERVAL = 3600; // seconds between checks of a domain that is not verified yet

final class Failure extends RuntimeException
{
}

function fail(string $message): never
{
    throw new Failure($message);
}

function say(string $line): void
{
    if (!QUIET) {
        echo $line, "\n";
    }
}

/* ---------- settings ---------- */

function config(): array
{
    $settings = [
        'API_KEY' => '',
        'SMTP_USERNAME' => '',
        'SMTP_PASSWORD' => '',
        'SMTP_HOST' => 'mail.smtp2go.com',
        'SMTP_PORT' => '2525',
        'AUTO_DOMAINS' => 'no',
        'SUBDOMAINS' => 'yes',
    ];
    if (!is_file(CONF)) {
        fail(CONF . ' not found. Run scripts/install.sh first.');
    }
    foreach ((array) file(CONF, FILE_IGNORE_NEW_LINES) as $line) {
        $line = trim((string) $line);
        if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) {
            continue;
        }
        [$key, $value] = explode('=', $line, 2);
        $key = trim($key);
        $value = trim($value);
        if (strlen($value) >= 2 && ($value[0] === '"' || $value[0] === "'") && substr($value, -1) === $value[0]) {
            $value = substr($value, 1, -1);
        }
        if (array_key_exists($key, $settings)) {
            $settings[$key] = $value;
        }
    }
    return $settings;
}

function enabled(string $value): bool
{
    return in_array(strtolower($value), ['yes', 'true', '1', 'on'], true);
}

function auto_domains(array $settings): bool
{
    return enabled($settings['AUTO_DOMAINS']);
}

function valid_domain(string $domain): bool
{
    return (bool) preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,62}$/', $domain);
}

/* ---------- small file helpers ---------- */

function read_list(string $file): array
{
    if (!is_file($file)) {
        return [];
    }
    $list = [];
    foreach ((array) file($file, FILE_IGNORE_NEW_LINES) as $line) {
        // /etc/virtual/domains has one domain per line; lsearch files may add ": value".
        $line = strtolower(trim(explode(':', (string) $line)[0]));
        if ($line !== '' && $line[0] !== '#') {
            $list[$line] = true;
        }
    }
    return array_keys($list);
}

function write_file(string $file, string $content, int $mode): void
{
    if (!is_dir(dirname($file))) {
        mkdir(dirname($file), 0755, true);
    }
    $temp = $file . '.tmp';
    if (file_put_contents($temp, $content) === false) {
        fail("Could not write $temp.");
    }
    chmod($temp, $mode);
    if (!rename($temp, $file)) {
        @unlink($temp);
        fail("Could not write $file.");
    }
}

function write_list(string $file, array $list): void
{
    $list = array_values(array_unique($list));
    sort($list);
    write_file($file, $list === [] ? '' : implode("\n", $list) . "\n", 0644);
}

/**
 * The list Exim reads. With subdomains, "*.example.com" follows each domain,
 * so the router's partial-lsearch also matches host.example.com, such as the
 * server's own hostname in system mail.
 */
function write_senders(array $domains, bool $subdomains): void
{
    sort($domains);
    $lines = '';
    foreach (array_unique($domains) as $domain) {
        $lines .= $domain . "\n" . ($subdomains ? "*.$domain\n" : '');
    }
    write_file(DOMAINS_FILE, $lines, 0644);
}

function load_status(): array
{
    $status = is_file(STATUS_FILE) ? json_decode((string) file_get_contents(STATUS_FILE), true) : null;
    return is_array($status) ? $status + ['domains' => []] : ['domains' => []];
}

function save_status(array $status): void
{
    ksort($status['domains']);
    write_file(STATUS_FILE, json_encode($status, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n", 0644);
}

/** Flags for the panel pages, which cannot read the settings file. */
function settings_summary(array $settings): array
{
    return [
        'api_key' => $settings['API_KEY'] !== '',
        'smtp_login' => $settings['SMTP_USERNAME'] !== '' && $settings['SMTP_PASSWORD'] !== '',
        'host' => $settings['SMTP_HOST'],
        'port' => (int) $settings['SMTP_PORT'],
        'auto_domains' => auto_domains($settings),
        'subdomains' => enabled($settings['SUBDOMAINS']),
    ];
}

/* ---------- running programs ---------- */

function run(string $name, array $args, ?string &$output = null): int
{
    if (!function_exists('proc_open')) {
        fail('proc_open is disabled. Run this through scripts/smtp2go, not with php directly.');
    }
    $process = proc_open(array_merge(COMMANDS[$name], $args), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
    if (!is_resource($process)) {
        $output = "Could not start $name.";
        return 127;
    }
    fclose($pipes[0]);
    $output = trim((string) stream_get_contents($pipes[1]));
    fclose($pipes[1]);
    return proc_close($process);
}

/* ---------- SMTP2GO API ---------- */

function api(string $key, string $endpoint, array $data): array
{
    if ($key === '') {
        fail('API_KEY is empty in ' . CONF . '.');
    }
    if (!function_exists('curl_init')) {
        fail('PHP has no curl extension.');
    }
    $curl = curl_init(API_URL . $endpoint);
    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode((object) $data, JSON_THROW_ON_ERROR),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json', 'X-Smtp2go-Api-Key: ' . $key],
    ]);
    $response = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    if ($response === false) {
        fail('SMTP2GO did not answer: ' . curl_error($curl));
    }
    $answer = json_decode((string) $response, true);
    $result = is_array($answer) && is_array($answer['data'] ?? null) ? $answer['data'] : null;
    if ($status !== 200 || $result === null || isset($result['error'])) {
        fail('SMTP2GO: ' . substr((string) ($result['error'] ?? 'HTTP ' . $status), 0, 300));
    }
    return $result;
}

/**
 * Sender domains in an API answer, keyed by domain. Only the DKIM and
 * return-path records are used; link tracking is left out.
 *
 * @return array<string, array{verified: bool, records: list<array{type: string, name: string, value: string}>}>
 */
function parse_domains(array $data): array
{
    $domains = [];
    foreach ((array) ($data['domains'] ?? []) as $entry) {
        $info = is_array($entry['domain'] ?? null) ? $entry['domain'] : [];
        $domain = strtolower((string) ($info['fulldomain'] ?? ''));
        if ($domain === '') {
            continue;
        }
        $records = [];
        foreach ([['rpath', ''], ['dkim', '._domainkey']] as [$part, $suffix]) {
            $selector = strtolower((string) ($info[$part . '_selector'] ?? ''));
            $value = strtolower(rtrim((string) ($info[$part . '_value'] ?? ''), '.'));
            if ($selector !== '' && $value !== '') {
                $records[] = ['type' => 'CNAME', 'name' => $selector . $suffix, 'value' => $value];
            }
        }
        $domains[$domain] = [
            'verified' => !empty($info['dkim_verified']) && !empty($info['rpath_verified']),
            'records' => $records,
        ];
    }
    return $domains;
}

function api_domain(string $key, string $endpoint, array $data, string $domain): array
{
    return parse_domains(api($key, $endpoint, $data))[$domain] ?? fail("SMTP2GO gave no details for $domain.");
}

/* ---------- DNS ---------- */

function zone_file(string $domain): ?string
{
    foreach (ZONE_DIRS as $dir) {
        if (is_file("$dir/$domain.db")) {
            return "$dir/$domain.db";
        }
    }
    return null;
}

/** CNAME records of a zone: relative name => target without the final dot. */
function zone_cnames(string $file, string $domain): array
{
    $found = [];
    foreach ((array) file($file, FILE_IGNORE_NEW_LINES) as $line) {
        $line = trim(explode(';', (string) $line)[0]);
        if ($line === '' || $line[0] === '$') {
            continue;
        }
        $parts = preg_split('/\s+/', $line);
        $index = array_search('CNAME', array_map('strtoupper', $parts), true);
        if ($index === false || $index === 0 || !isset($parts[$index + 1])) {
            continue;
        }
        $name = strtolower($parts[0]);
        if (str_ends_with($name, '.')) {
            $name = rtrim($name, '.');
            $name = $name === $domain ? '' : preg_replace('/\.' . preg_quote($domain, '/') . '$/', '', $name);
        } elseif ($name === '@') {
            $name = '';
        }
        $found[$name] = strtolower(rtrim($parts[$index + 1], '.'));
    }
    return $found;
}

/**
 * Adds the records SMTP2GO wants to the local zone. A name that already has
 * another CNAME is left alone.
 *
 * @return array{dns: string, note: string, changed: bool}
 */
function ensure_dns(string $domain, array $records): array
{
    $zone = zone_file($domain);
    if ($zone === null) {
        return ['dns' => 'no_zone', 'note' => 'No DNS zone on this server: add the records where the domain\'s DNS is hosted.', 'changed' => false];
    }
    if ($records === []) {
        return ['dns' => 'failed', 'note' => 'SMTP2GO gave no DNS records.', 'changed' => false];
    }

    $changed = false;
    $notes = [];
    $state = 'ok';
    foreach ($records as $record) {
        $existing = zone_cnames($zone, $domain)[$record['name']] ?? null;
        if ($existing === $record['value']) {
            continue;
        }
        if ($existing !== null) {
            $state = 'conflict';
            $notes[] = "{$record['name']} already points to $existing.";
            continue;
        }
        $task = http_build_query([
            'action' => 'dns', 'do' => 'add', 'domain' => $domain,
            'type' => 'CNAME', 'name' => $record['name'], 'value' => $record['value'] . '.',
        ], '', '&', PHP_QUERY_RFC3986);
        run('directadmin', ['taskq', '--run', $task]);
        // taskq does not report errors, so look in the zone itself.
        if ((zone_cnames($zone, $domain)[$record['name']] ?? null) === $record['value']) {
            $changed = true;
            say("$domain: added {$record['name']} CNAME {$record['value']}");
        } else {
            $state = 'failed';
            $notes[] = "Could not add {$record['name']}.";
        }
    }
    if ($changed) {
        // taskq writes the zone file but named only serves it after a reload.
        run('directadmin', ['taskq', '--run', 'action=named&value=reload']);
    }
    return ['dns' => $state, 'note' => implode(' ', $notes), 'changed' => $changed];
}

/* ---------- domains ---------- */

/** Local domains that have a DNS zone on this server. */
function local_zone_domains(): array
{
    return array_values(array_filter(read_list(LOCAL_DOMAINS), static fn(string $d): bool => valid_domain($d) && zone_file($d) !== null));
}

/** Brings one domain as far as it gets: added, DNS records in place, verified. */
function approve(string $key, string $domain, ?array $known, array $previous): array
{
    $entry = ['verified' => false, 'records' => [], 'dns' => '', 'note' => '', 'checked' => $previous['checked'] ?? 0];
    try {
        $new = $known === null;
        $state = $known ?? api_domain($key, '/domain/add', ['domain' => $domain, 'auto_verify' => false, 'requisition_ssl' => false], $domain);
        if ($new) {
            say("$domain: added at SMTP2GO");
        }
        $entry['verified'] = $state['verified'];
        $entry['records'] = $state['records'];
        if ($state['verified']) {
            $entry['dns'] = 'ok';
            return $entry;
        }
        $dns = ensure_dns($domain, $state['records']);
        $entry['dns'] = $dns['dns'];
        $entry['note'] = $dns['note'];
        if ($new || $dns['changed'] || time() - (int) $entry['checked'] >= VERIFY_INTERVAL) {
            $entry['checked'] = time();
            $state = api_domain($key, '/domain/verify', ['domain' => $domain, 'requisition_ssl' => false], $domain);
            $entry['verified'] = $state['verified'];
            $entry['records'] = $state['records'] ?: $entry['records'];
            say("$domain: " . ($state['verified'] ? 'verified' : 'not verified yet (DNS can take a while; cron checks again)'));
        }
    } catch (Failure $failure) {
        $entry['note'] = trim($entry['note'] . ' ' . $failure->getMessage());
        say("$domain: " . $failure->getMessage());
    }
    return $entry;
}

/** Refreshes the domains from SMTP2GO and approves the ones this plugin manages. */
function sync(array $settings, array $only = []): int
{
    $status = load_status();
    $status['settings'] = settings_summary($settings);
    $status['updated'] = time();
    try {
        $all = parse_domains(api($settings['API_KEY'], '/domain/view', []));
    } catch (Failure $failure) {
        // Keep the last list of verified domains, so the relay goes on working.
        $status['error'] = $failure->getMessage();
        save_status($status);
        fail($failure->getMessage());
    }
    $status['error'] = null;

    $managed = read_list(MANAGED_FILE);
    $targets = $only !== [] ? $only : array_values(array_unique(array_merge($managed, auto_domains($settings) ? local_zone_domains() : [])));
    $local = array_flip(read_list(LOCAL_DOMAINS));
    $domains = [];
    foreach ($all as $domain => $state) {
        $domains[$domain] = ['verified' => $state['verified'], 'records' => $state['records'], 'dns' => $state['verified'] ? 'ok' : '', 'note' => '', 'checked' => 0];
    }
    foreach ($targets as $domain) {
        $domains[$domain] = approve($settings['API_KEY'], $domain, $all[$domain] ?? null, $status['domains'][$domain] ?? []);
    }
    // Keep what an earlier run found out about domains this run did not touch.
    foreach ($domains as $domain => &$entry) {
        $before = $status['domains'][$domain] ?? [];
        if (!in_array($domain, $targets, true) && !$entry['verified'] && isset($before['dns'])) {
            $entry['dns'] = $before['dns'];
            $entry['note'] = $before['note'] ?? '';
            $entry['checked'] = $before['checked'] ?? 0;
        }
        $entry['local'] = isset($local[$domain]);
        $entry['managed'] = in_array($domain, $managed, true) || auto_domains($settings) && isset($local[$domain]);
    }
    unset($entry);

    $status['domains'] = $domains;
    save_status($status);
    write_senders(array_keys(array_filter($domains, static fn(array $d): bool => $d['verified'])), enabled($settings['SUBDOMAINS']));
    return 0;
}

/* ---------- Exim ---------- */

/** A username or password, made safe for Exim's client_send list. */
function exim_secret(string $label, string $value): string
{
    if ($value === '') {
        fail("$label is empty in " . CONF . '.');
    }
    if (preg_match('/[\\\\\r\n\x00]/', $value)) {
        fail("$label contains a backslash or a line break, which Exim cannot take here.");
    }
    // Expansion: $ is special. List: a colon is written twice.
    return str_replace(['$', ':'], ['\\$', '::'], $value);
}

function exim_files(array $settings): array
{
    $host = $settings['SMTP_HOST'];
    $port = $settings['SMTP_PORT'];
    if (!preg_match('/^[A-Za-z0-9.-]+$/', $host)) {
        fail('SMTP_HOST is not a host name.');
    }
    if (!ctype_digit($port) || (int) $port < 1 || (int) $port > 65535) {
        fail('SMTP_PORT is not a port number.');
    }
    $user = exim_secret('SMTP_USERNAME', $settings['SMTP_USERNAME']);
    $password = exim_secret('SMTP_PASSWORD', $settings['SMTP_PASSWORD']);
    $list = DOMAINS_FILE;
    $MARKER = MARKER;

    return [
        'router' => [0644, <<<EXIM
            $MARKER
            # Mail from a domain in $list (or, with "*.domain" lines, a
            # subdomain of one) goes through SMTP2GO, which refuses other senders.
            # Forwarded mail and bounces are delivered directly.
            smtp2go_route:
              driver = manualroute
              domains = ! +local_domains
              condition = \${if and{{!eq{\$sender_address}{}}{eq{\$domain}{\$original_domain}}{exists{{$list}}}{!eq{\${lookup{\${lc:\${domain:\$sender_address}}}partial-lsearch{{$list}}{yes}}}{}}}}
              # DirectAdmin's per-user sending limits, as on its own routers.
              condition = "\${perl{check_limits}}"
              ignore_target_hosts = 127.0.0.0/8
              transport = smtp2go_relay
              route_list = * $host
              no_more

            EXIM],
        'transport' => [0644, <<<EXIM
            $MARKER
            smtp2go_relay:
              driver = smtp
              port = $port
              hosts_require_auth = *
              hosts_require_tls = *
              message_linelength_limit = 52428800
              interface = <; \${if exists{/etc/virtual/domainips}{\${lookup{\$sender_address_domain}lsearch*{/etc/virtual/domainips}}}}
              helo_data = \${if exists{/etc/virtual/helo_data}{\${lookup{\$sending_ip_address}iplsearch{/etc/virtual/helo_data}{\$value}{\$primary_hostname}}}{\$primary_hostname}}
              hosts_try_chunking =
              hosts_try_fastopen =
            .include_if_exists /etc/exim.dkim.conf

            EXIM],
        // Exim reads its configuration as its own user too, so not 0600.
        'authenticator' => [0640, <<<EXIM
            $MARKER
            smtp2go_login:
              driver = plaintext
              public_name = LOGIN
              hide client_send = : $user : $password

            EXIM],
    ];
}

/**
 * A file that is not world-readable (0640) goes to Exim's group, so Exim can
 * still read it after giving up root. Without that group it becomes 0644,
 * as DirectAdmin's own smarthost guide has it.
 */
function write_exim_file(string $file, string $content, int $mode): void
{
    write_file($file, $content, $mode);
    if (($mode & 0004) === 0 && !@chgrp($file, EXIM_GROUP)) {
        chmod($file, $mode | 0044);
    }
}

function ours(string $file): bool
{
    $handle = @fopen($file, 'r');
    if ($handle === false) {
        return false;
    }
    $first = rtrim((string) fgets($handle), "\r\n");
    fclose($handle);
    return $first === MARKER;
}

/** True for a file with nothing in it but blank lines and comments, as CustomBuild may leave them. */
function unused(string $file): bool
{
    foreach ((array) @file($file, FILE_IGNORE_NEW_LINES) as $line) {
        $line = trim((string) $line);
        if ($line !== '' && $line[0] !== '#') {
            return false;
        }
    }
    return true;
}

const BACKUP_SUFFIX = '.before-smtp2go';

/** Exim files someone else wrote, such as a smarthost set up by hand. */
function foreign_exim_files(): array
{
    return array_filter(EXIM_FILES, static fn(string $f): bool => is_file($f) && !ours($f) && !unused($f));
}

/** Refuses to touch an Exim file someone else wrote, unless asked to set it aside. */
function check_exim_files(bool $replace): void
{
    $foreign = foreign_exim_files();
    if ($foreign !== [] && !$replace) {
        fail(implode(', ', $foreign) . ' already exist and are not managed by this plugin, for example a smarthost set up by hand. '
            . 'Run "scripts/smtp2go smarthost --replace" to set them aside (as *' . BACKUP_SUFFIX . ', restored by --remove), or merge "--dry-run" into them by hand.');
    }
    foreach ($foreign as $file) {
        if (file_exists($file . BACKUP_SUFFIX)) {
            fail("$file" . BACKUP_SUFFIX . ' already exists. Move it away first.');
        }
    }
}

function check_exim_includes(): void
{
    $conf = is_readable(EXIM_CONF) ? (string) file_get_contents(EXIM_CONF) : '';
    foreach (EXIM_FILES as $file) {
        if (!str_contains($conf, basename($file))) {
            fail(EXIM_CONF . ' does not include ' . basename($file) . '. Update it with "da build exim_conf" and try again.');
        }
    }
}

/** Puts files in place (null removes one); restores the old ones if Exim rejects the result. */
function apply_exim(array $wanted): bool
{
    $old = [];
    $changed = false;
    foreach ($wanted as $part => $file) {
        $path = EXIM_FILES[$part];
        $old[$part] = is_file($path) ? [(string) file_get_contents($path), fileperms($path) & 0777] : null;
        $current = $old[$part][0] ?? null;
        $content = $file[1] ?? null;
        if ($current !== $content) {
            $changed = true;
        }
    }
    if (!$changed) {
        return false;
    }

    $put = static function (array $files) use (&$put): void {
        foreach ($files as $part => $file) {
            if ($file === null) {
                @unlink(EXIM_FILES[$part]);
            } else {
                write_exim_file(EXIM_FILES[$part], $file[1], $file[0]);
            }
        }
    };
    $put($wanted);
    if (run('exim', ['-bV'], $output) !== 0) {
        $put(array_map(static fn(?array $o): ?array => $o === null ? null : [$o[1], $o[0]], $old));
        fail("Exim rejected the configuration, so the old files are back:\n$output");
    }
    if (run('systemctl', ['restart', 'exim'], $output) !== 0) {
        fail("Exim did not restart: $output");
    }
    return true;
}

function smarthost(array $settings, bool $remove, bool $dryRun, bool $replace = false): int
{
    if ($remove) {
        // Ours go; files set aside by --replace come back; anything else stays.
        $wanted = [];
        foreach (EXIM_FILES as $part => $file) {
            if (is_file($file . BACKUP_SUFFIX)) {
                $wanted[$part] = [fileperms($file . BACKUP_SUFFIX) & 0777, (string) file_get_contents($file . BACKUP_SUFFIX)];
            } elseif (ours($file)) {
                $wanted[$part] = null;
            }
        }
        if ($dryRun) {
            foreach ($wanted as $part => $file) {
                say(($file === null ? 'Would remove ' : 'Would restore ') . EXIM_FILES[$part]);
            }
            return 0;
        }
        $changed = apply_exim($wanted);
        foreach (array_keys($wanted) as $part) {
            @unlink(EXIM_FILES[$part] . BACKUP_SUFFIX);
        }
        say($changed ? 'Smarthost removed; Exim restarted.' : 'Smarthost was not set up.');
        $status = load_status();
        $status['smarthost'] = false;
        save_status($status);
        return 0;
    }

    $files = exim_files($settings);
    check_exim_includes();
    if ($dryRun) {
        foreach ($files as $part => [$mode, $content]) {
            say('==> ' . EXIM_FILES[$part] . sprintf(' (%o)', $mode));
            say(rtrim($part === 'authenticator' ? preg_replace('/client_send = .*/', 'client_send = : <username> : <password>', $content) : $content));
        }
        return 0;
    }
    check_exim_files($replace);
    $backups = [];
    foreach (foreign_exim_files() as $file) {
        copy($file, $file . BACKUP_SUFFIX);
        chmod($file . BACKUP_SUFFIX, fileperms($file) & 0777);
        $backups[] = $file . BACKUP_SUFFIX;
    }
    try {
        $changed = apply_exim($files);
    } catch (Failure $failure) {
        // apply_exim put the old files back, so the copies are not needed.
        array_map('unlink', $backups);
        throw $failure;
    }
    foreach ($backups as $backup) {
        say('Set aside: ' . $backup);
    }
    say($changed ? 'Smarthost set up; Exim restarted.' : 'Smarthost is already up to date.');
    $status = load_status();
    $status['smarthost'] = true;
    $status['settings'] = settings_summary($settings);
    save_status($status);
    if (!is_file(DOMAINS_FILE)) {
        say('No domains are verified yet, so mail is still delivered directly. Run: scripts/smtp2go sync');
    }
    return 0;
}

/* ---------- status ---------- */

function show_status(): int
{
    $status = load_status();
    $settings = $status['settings'] ?? [];
    $mark = static fn(bool $ok): string => $ok ? 'ok     ' : 'MISSING';
    echo 'Settings file    ', $mark(is_file(CONF)), ' ', CONF, "\n";
    echo 'API key          ', $mark(!empty($settings['api_key'])), "\n";
    echo 'SMTP login       ', $mark(!empty($settings['smtp_login'])), "\n";
    foreach (EXIM_FILES as $part => $file) {
        printf("Exim %-11s %s %s\n", $part, $mark(is_file($file) && ours($file)), $file);
    }
    echo 'Auto domains     ', !empty($settings['auto_domains']) ? 'yes' : 'no', "\n";
    echo 'Last sync        ', empty($status['updated']) ? 'never' : date('Y-m-d H:i', (int) $status['updated']), "\n";
    if (!empty($status['error'])) {
        echo 'Last error       ', $status['error'], "\n";
    }
    echo "\n";
    foreach ($status['domains'] as $domain => $entry) {
        printf("%-40s %-12s %s%s\n", $domain, $entry['verified'] ? 'verified' : 'pending', $entry['local'] ?? false ? 'local' : 'remote', $entry['note'] ? '  ' . $entry['note'] : '');
    }
    return 0;
}

/* ---------- main ---------- */

function main(array $argv): int
{
    $args = array_slice($argv, 1);
    $flags = array_values(array_filter($args, static fn(string $a): bool => str_starts_with($a, '--')));
    $words = array_values(array_filter($args, static fn(string $a): bool => !str_starts_with($a, '--')));
    define('QUIET', in_array('--quiet', $flags, true));
    $command = array_shift($words) ?? '';

    if (in_array($command, ['', 'help', '-h'], true) || in_array('--help', $flags, true)) {
        echo preg_replace('/^ ?\* ?/m', '', explode('*/', explode('/**', (string) file_get_contents(__FILE__), 2)[1], 2)[0]);
        return $command === '' ? 1 : 0;
    }
    if (ROOT === '' && function_exists('posix_geteuid') && posix_geteuid() !== 0) {
        fail('Run this as root.');
    }

    switch ($command) {
        case 'status':
            return show_status();
        case 'smarthost':
            return smarthost(config(), in_array('--remove', $flags, true), in_array('--dry-run', $flags, true), in_array('--replace', $flags, true));
        case 'sync':
            return sync(config());
        case 'add':
        case 'forget':
            $domains = array_map('strtolower', $words);
            if ($domains === ['all'] && $command === 'add') {
                $domains = local_zone_domains();
            }
            if ($domains === []) {
                fail("Name one or more domains, or \"all\".");
            }
            foreach ($domains as $domain) {
                if (!valid_domain($domain)) {
                    fail("'$domain' is not a domain name.");
                }
            }
            $settings = config();
            $managed = read_list(MANAGED_FILE);
            if ($command === 'forget') {
                write_list(MANAGED_FILE, array_diff($managed, $domains));
                say('No longer managed: ' . implode(', ', $domains) . '. Their DNS records and SMTP2GO entries are left as they are.');
                return 0;
            }
            write_list(MANAGED_FILE, array_merge($managed, $domains));
            return sync($settings, $domains);
        default:
            fail("Unknown command '$command'. Run without arguments for help.");
    }
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    try {
        exit(main($argv));
    } catch (Failure $failure) {
        fwrite(STDERR, 'Error: ' . $failure->getMessage() . "\n");
        exit(1);
    }
}

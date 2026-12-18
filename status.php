<?php
/**
 * Read-only helpers for the panel pages. They run as the panel user, not as
 * root, so they only read /etc/smtp2go/status.json (no secrets) and check
 * whether files exist.
 */

const SMTP2GO_STATUS_FILE = '/etc/smtp2go/status.json';
const SMTP2GO_CONF_FILE = '/etc/smtp2go/smtp2go.conf';
const SMTP2GO_ROUTER_FILE = '/etc/exim.routers.pre.conf';
const SMTP2GO_TRANSPORT_FILE = '/etc/exim.transports.pre.conf';
const SMTP2GO_AUTH_FILE = '/etc/exim.authenticators.post.conf';
const SMTP2GO_MARKER = '# Managed by the DirectAdmin smtp2go plugin.';

/** The status written by scripts/smtp2go, or null if it has never run. */
function smtp2go_status(): ?array
{
    $raw = @file_get_contents(SMTP2GO_STATUS_FILE);
    $data = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($data)) {
        return null;
    }
    $data['domains'] = is_array($data['domains'] ?? null) ? $data['domains'] : array();
    return $data;
}

/** 'ok' when the router is ours, 'foreign' when someone else's, 'missing' otherwise. */
function smtp2go_router_state(): string
{
    if (!@is_file(SMTP2GO_ROUTER_FILE)) {
        return 'missing';
    }
    $content = @file_get_contents(SMTP2GO_ROUTER_FILE, false, null, 0, 65536);
    if (!is_string($content)) {
        return 'unreadable';
    }
    if (strpos($content, SMTP2GO_MARKER) === 0) {
        return 'ok';
    }
    // Only blank lines and comments: not set up yet, and free to use.
    return preg_match('/^\s*(#[^\n]*\s*)*$/', $content) ? 'missing' : 'foreign';
}

/** GET request to the local DirectAdmin API with the user's own session. Returns a list of strings or null. */
function smtp2go_da_list(string $command, array $query): ?array
{
    $session = (string) getenv('SESSION_ID');
    $key = (string) getenv('SESSION_KEY');
    if ($session === '' || $key === '' || !function_exists('curl_init')) {
        return null;
    }
    $scheme = getenv('SSL') === '0' ? 'http' : 'https';
    $port = (int) getenv('SERVER_PORT') ?: 2222;
    $curl = curl_init("$scheme://127.0.0.1:$port/$command?" . http_build_query($query + array('json' => 'yes')));
    curl_setopt_array($curl, array(
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_COOKIE => "session=$session; key=$key",
        // The panel certificate is issued for the hostname, not for 127.0.0.1.
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => 0,
    ));
    $body = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
    $data = ($body !== false && $status === 200) ? json_decode($body, true) : null;
    if (!is_array($data) || array_values($data) !== $data || array_filter($data, 'is_string') !== $data) {
        return null;
    }
    return $data;
}

/** 'verified', 'pending' or 'none' for one domain. */
function smtp2go_domain_state(?array $status, string $domain): string
{
    $entry = $status['domains'][strtolower($domain)] ?? null;
    if (!is_array($entry)) {
        return 'none';
    }
    return !empty($entry['verified']) ? 'verified' : 'pending';
}

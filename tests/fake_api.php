<?php
/**
 * Stands in for the SMTP2GO API (php -S router). State lives in
 * $FAKE_DIR/api.json; a domain is verified once both CNAMEs are in its zone
 * file under $FAKE_DIR/var/named, so the tests exercise the real DNS step.
 */
$dir = getenv('FAKE_DIR');
$stateFile = "$dir/api.json";
$state = is_file($stateFile) ? json_decode(file_get_contents($stateFile), true) : ['domains' => []];
file_put_contents("$dir/api.log", $_SERVER['REQUEST_URI'] . "\n", FILE_APPEND);

header('Content-Type: application/json');
$answer = static function (array $data, int $code = 200) use (&$state, $stateFile): void {
    file_put_contents($stateFile, json_encode($state));
    http_response_code($code);
    echo json_encode(['request_id' => 'test', 'data' => $data]);
};

if (($_SERVER['HTTP_X_SMTP2GO_API_KEY'] ?? '') !== 'test-key') {
    $answer(['error' => 'Invalid API key'], 401);
    return;
}
$body = json_decode((string) file_get_contents('php://input'), true) ?: [];
$domain = strtolower((string) ($body['domain'] ?? ''));
$id = substr(md5($domain), 0, 6);

$view = static function (?array $only = null) use (&$state): array {
    $list = [];
    foreach ($state['domains'] as $name => $info) {
        if ($only === null || in_array($name, $only, true)) {
            $list[] = ['domain' => $info + ['fulldomain' => $name]];
        }
    }
    return ['domains' => $list];
};

switch (parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH)) {
    case '/domain/view':
        $answer($view());
        break;
    case '/domain/add':
        if (isset($state['domains'][$domain])) {
            $answer(['error' => 'Domain already exists'], 400);
            break;
        }
        $state['domains'][$domain] = [
            'rpath_selector' => "em$id", 'rpath_value' => 'return.smtp2go.net',
            'dkim_selector' => "s$id", 'dkim_value' => 'dkim.smtp2go.net',
            'rpath_verified' => false, 'dkim_verified' => false,
        ];
        $answer($view([$domain]));
        break;
    case '/domain/verify':
        $info = &$state['domains'][$domain];
        $zone = is_file("$dir/var/named/$domain.db") ? file_get_contents("$dir/var/named/$domain.db") : '';
        $info['rpath_verified'] = (bool) preg_match('/^' . $info['rpath_selector'] . '\s.*CNAME\s+return\.smtp2go\.net\.$/mi', $zone);
        $info['dkim_verified'] = (bool) preg_match('/^' . $info['dkim_selector'] . '\._domainkey\s.*CNAME\s+dkim\.smtp2go\.net\.$/mi', $zone);
        unset($info);
        $answer($view([$domain]));
        break;
    default:
        $answer(['error' => 'Unknown endpoint'], 404);
}

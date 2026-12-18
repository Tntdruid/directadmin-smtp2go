<?php
/**
 * Stands in for directadmin, exim and systemctl:
 *   php fake_command.php <dir> <name> <args...>
 * Every call is logged to <dir>/calls. "directadmin taskq --run action=dns&do=add"
 * appends the record to the zone file. "exim -bV" fails while <dir>/exim-broken exists.
 */
[, $dir, $name] = $argv;
$args = array_slice($argv, 3);
file_put_contents("$dir/calls", $name . ' ' . implode(' ', $args) . "\n", FILE_APPEND);

if ($name === 'exim') {
    if (is_file("$dir/exim-broken")) {
        echo "Exim configuration error in line 3\n";
        exit(1);
    }
    echo "Exim version 4.98\n";
    exit(0);
}
if ($name === 'directadmin' && ($args[0] ?? '') === 'taskq' && !is_file("$dir/taskq-broken")) {
    parse_str($args[2] ?? '', $task);
    if (($task['action'] ?? '') === 'dns' && ($task['do'] ?? '') === 'add') {
        file_put_contents("$dir/var/named/{$task['domain']}.db", "{$task['name']}\t14400\tIN\t{$task['type']}\t{$task['value']}\n", FILE_APPEND);
    }
}
exit(0);

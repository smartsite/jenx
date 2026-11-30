<?php

declare(strict_types=1);

$socket = '/run/jenx/web.sock';
$bridge = '/usr/bin/sudo /usr/local/sbin/jenx-web-bridge';

if (!file_exists($socket)) {
    @mkdir('/run/jenx', 0755, true);
}

@unlink($socket);

$server = stream_socket_server(
    'unix://' . $socket,
    $errno,
    $errstr,
    STREAM_SERVER_BIND | STREAM_SERVER_LISTEN
);

if ($server === false) {
    fwrite(STDERR, "Unable to create socket: $errstr\n");
    exit(1);
}

chmod($socket, 0660);
chown($socket, 'www-data');
chgrp($socket, 'www-data');

while ($conn = @stream_socket_accept($server, -1)) {
    $request = '';

    while (!feof($conn)) {
        $chunk = fread($conn, 8192);

        if ($chunk === false || $chunk === '') {
            break;
        }

        $request .= $chunk;

        if (strlen($chunk) < 8192) {
            break;
        }
    }

    $payload = json_decode($request, true);

    if (!is_array($payload) || !isset($payload['command']) || !is_array($payload['command'])) {
        fwrite($conn, json_encode([
            'ok' => false,
            'error' => 'Invalid gateway request.',
        ]));

        fclose($conn);
        continue;
    }

    $allowed = [
        'deploy',
        'promote',
        'rollback',
        'status',
        'build',
        'build-list',
        'build-status',
    ];

    $command = $payload['command'];

    if (
        count($command) < 1 ||
        !is_string($command[0]) ||
        !in_array($command[0], $allowed, true)
    ) {
        fwrite($conn, json_encode([
            'ok' => false,
            'error' => 'Command not permitted.',
        ]));

        fclose($conn);
        continue;
    }

    $escaped = [];

    foreach ($command as $argument) {
        if (!is_string($argument)) {
            $escaped = [];
            break;
        }

        $escaped[] = escapeshellarg($argument);
    }

    if ($escaped === []) {
        fwrite($conn, json_encode([
            'ok' => false,
            'error' => 'Invalid command arguments.',
        ]));

        fclose($conn);
        continue;
    }

    $process = proc_open(
        $bridge . ' ' . implode(' ', $escaped),
        [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ],
        $pipes
    );

    if (!is_resource($process)) {
        fwrite($conn, json_encode([
            'ok' => false,
            'error' => 'Unable to start Jen-X bridge.',
        ]));

        fclose($conn);
        continue;
    }

    fclose($pipes[0]);

    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);

    fclose($pipes[1]);
    fclose($pipes[2]);

    $exitCode = proc_close($process);

    $response = [
        'ok' => $exitCode === 0,
        'exit_code' => $exitCode,
        'stdout' => $stdout,
        'stderr' => $stderr,
    ];

    fwrite(
        $conn,
        json_encode($response, JSON_UNESCAPED_SLASHES)
    );

    fclose($conn);
}

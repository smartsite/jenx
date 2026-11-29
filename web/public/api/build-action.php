<?php

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function buildActionFail(string $code, string $message, int $status = 400): never
{
    http_response_code($status);

    echo json_encode([
        'schema_version' => 1,
        'ok' => false,
        'error' => [
            'code' => $code,
            'message' => $message,
        ],
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

    exit;
}

function buildActionRunBridge(array $arguments): never
{
    $socket = '/run/jenx/web.sock';

    $connection = @stream_socket_client(
        'unix://' . $socket,
        $errno,
        $errstr,
        10
    );

    if ($connection === false) {
        buildActionFail(
            'BRIDGE_CONNECTION_FAILED',
            'Unable to connect to the Jen-X build gateway.',
            502
        );
    }

    $payload = json_encode([
        'command' => $arguments,
    ], JSON_THROW_ON_ERROR);

    if (fwrite($connection, $payload) === false) {
        fclose($connection);

        buildActionFail(
            'BRIDGE_WRITE_FAILED',
            'Unable to send the build request to the Jen-X gateway.',
            502
        );
    }

    $response = stream_get_contents($connection);

    fclose($connection);

    if ($response === false || trim($response) === '') {
        buildActionFail(
            'BRIDGE_EMPTY_RESPONSE',
            'The Jen-X build gateway returned no response.',
            502
        );
    }

    $decoded = json_decode($response, true);

    if (!is_array($decoded)) {
        buildActionFail(
            'BRIDGE_INVALID_RESPONSE',
            'The Jen-X build gateway returned invalid JSON.',
            502
        );
    }


    if (
        !isset($decoded['ok']) ||
        $decoded['ok'] !== true
    ) {
        $message = isset($decoded['error'])
            ? (string) $decoded['error']
            : 'The Jen-X build gateway failed.';

        $stderr = trim((string) ($decoded['stderr'] ?? ''));

        if ($stderr !== '') {
            $message .= ' ' . $stderr;
        }

        buildActionFail(
            'BRIDGE_FAILED',
            $message,
            500
        );
    }

    $stdout = $decoded['stdout'] ?? '';

    if ($stdout !== '') {
        http_response_code(200);

        echo json_encode([
            'schema_version' => 1,
            'ok' => true,
            'output' => $stdout,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        exit;
    }

    buildActionFail(
        'BUILD_NO_OUTPUT',
        'The Jen-X build dispatcher returned no output.',
        500
    );
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');

    buildActionFail(
        'METHOD_NOT_ALLOWED',
        'Only POST requests are allowed.',
        405
    );
}

$raw = file_get_contents('php://input');

if ($raw === false || trim($raw) === '') {
    buildActionFail(
        'INVALID_REQUEST',
        'Request body is required.'
    );
}

try {
    $request = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
} catch (JsonException) {
    buildActionFail(
        'INVALID_JSON',
        'Request body must contain valid JSON.'
    );
}

if (!is_array($request)) {
    buildActionFail(
        'INVALID_REQUEST',
        'Request body must be a JSON object.'
    );
}

$action = $request['action'] ?? null;

if ($action !== 'build') {
    buildActionFail(
        'INVALID_ACTION',
        'Action must be build.'
    );
}

$releaseTag = $request['release_tag'] ?? null;
$sourceCommit = $request['source_commit'] ?? null;

if (
    !is_string($releaseTag)
    || preg_match(
        '/^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$/',
        $releaseTag
    ) !== 1
) {
    buildActionFail(
        'INVALID_RELEASE_TAG',
        'Release tag must contain only letters, numbers, dots, underscores, and hyphens.'
    );
}

if (
    !is_string($sourceCommit)
    || preg_match('/^[0-9a-fA-F]{40}$/', $sourceCommit) !== 1
) {
    buildActionFail(
        'INVALID_SOURCE_COMMIT',
        'Source commit must be a 40-character Git commit SHA.'
    );
}

buildActionRunBridge([
    'build',
    $releaseTag,
    strtolower($sourceCommit),
]);

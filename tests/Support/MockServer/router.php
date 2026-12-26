<?php

declare(strict_types=1);

$scenarioFile = textOf(getenv('MOCK_SERVER_SCENARIO_FILE'));
$stateFile = textOf(getenv('MOCK_SERVER_STATE_FILE'));
$logFile = textOf(getenv('MOCK_SERVER_LOG_FILE'));

if ($scenarioFile === '' || $stateFile === '' || $logFile === '') {
    http_response_code(500);
    echo 'Mock server is not configured.';

    return;
}

$request = [
    'method' => textOf($_SERVER['REQUEST_METHOD'] ?? null, 'GET'),
    'uri' => textOf($_SERVER['REQUEST_URI'] ?? null, '/'),
    'headers' => collectHeaders(),
    'body' => (string) file_get_contents('php://input'),
];

file_put_contents(
    $logFile,
    json_encode($request, JSON_THROW_ON_ERROR) . PHP_EOL,
    FILE_APPEND | LOCK_EX,
);

$response = popResponse(
    scenarioFile: $scenarioFile,
    stateFile: $stateFile,
    method: $request['method'],
    uri: $request['uri'],
);

http_response_code($response['status']);
foreach ($response['headers'] as $headerName => $headerValue) {
    header($headerName . ': ' . $headerValue);
}

echo $response['body'];

/**
 * @return array<string, string>
 */
function collectHeaders(): array
{
    if (function_exists('getallheaders')) {
        $normalized = [];
        foreach (getallheaders() as $name => $value) {
            $normalized[strtolower((string) $name)] = textOf($value);
        }

        return $normalized;
    }

    $normalized = [];
    foreach ($_SERVER as $key => $value) {
        if (!str_starts_with($key, 'HTTP_')) {
            continue;
        }

        $name = strtolower(str_replace('_', '-', substr($key, 5)));
        $normalized[$name] = textOf($value);
    }

    if (isset($_SERVER['CONTENT_TYPE'])) {
        $normalized['content-type'] = textOf($_SERVER['CONTENT_TYPE']);
    }

    if (isset($_SERVER['CONTENT_LENGTH'])) {
        $normalized['content-length'] = textOf($_SERVER['CONTENT_LENGTH']);
    }

    return $normalized;
}

/**
 * @return array{status: int, headers: array<string, string>, body: string}
 */
function popResponse(string $scenarioFile, string $stateFile, string $method, string $uri): array
{
    $stateHandle = fopen($stateFile, 'c+');
    if (!is_resource($stateHandle)) {
        return [
            'status' => 500,
            'headers' => ['Content-Type' => 'text/plain'],
            'body' => 'Unable to open state file.',
        ];
    }

    flock($stateHandle, LOCK_EX);
    $stateContent = stream_get_contents($stateHandle);
    $state = [];

    if (is_string($stateContent) && trim($stateContent) !== '') {
        $decodedState = json_decode($stateContent, true, flags: JSON_THROW_ON_ERROR);
        if (is_array($decodedState)) {
            $state = $decodedState;
        }
    } else {
        $scenarioContent = (string) file_get_contents($scenarioFile);
        if (trim($scenarioContent) !== '') {
            $decodedScenario = json_decode($scenarioContent, true, flags: JSON_THROW_ON_ERROR);
            if (is_array($decodedScenario)) {
                $state = $decodedScenario;
            }
        }
    }

    $requestKey = $method . ' ' . $uri;
    $path = textOf(parse_url($uri, PHP_URL_PATH), '/');
    $fallbackKey = $method . ' ' . $path;

    $response = null;
    foreach ([$requestKey, $fallbackKey, '*'] as $key) {
        if (!isset($state[$key]) || !is_array($state[$key]) || $state[$key] === []) {
            continue;
        }

        $response = array_shift($state[$key]);
        $state[$key] = array_values($state[$key]);
        break;
    }

    ftruncate($stateHandle, 0);
    rewind($stateHandle);
    fwrite($stateHandle, json_encode($state, JSON_THROW_ON_ERROR));
    fflush($stateHandle);
    flock($stateHandle, LOCK_UN);
    fclose($stateHandle);

    if (!is_array($response)) {
        return [
            'status' => 404,
            'headers' => ['Content-Type' => 'application/json'],
            'body' => json_encode(['error' => 'No mocked response for request'], JSON_THROW_ON_ERROR),
        ];
    }

    $headers = [];
    foreach (is_array($response['headers'] ?? null) ? $response['headers'] : [] as $name => $value) {
        $headers[(string) $name] = textOf($value);
    }

    return [
        'status' => is_int($response['status'] ?? null) ? $response['status'] : 200,
        'headers' => $headers,
        'body' => textOf($response['body'] ?? null),
    ];
}

/** A scalar as text; anything else, and an empty string, as the default. */
function textOf(mixed $value, string $default = ''): string
{
    $text = is_scalar($value) ? (string) $value : '';

    return $text === '' ? $default : $text;
}

<?php

declare(strict_types=1);

/**
 * Local mock Converter Studio REST API server for OpenPanel plugin tests.
 */

$stateFile = getenv('MOCK_STATE_FILE') ?: sys_get_temp_dir() . '/cs_op_mock_state.json';

function loadState(string $file): array
{
    if (!is_file($file)) {
        return ['requests' => [], 'jobs' => []];
    }
    $raw = @file_get_contents($file);
    $decoded = is_string($raw) ? json_decode($raw, true) : null;
    return is_array($decoded) ? $decoded : ['requests' => [], 'jobs' => []];
}

function saveState(string $file, array $state): void
{
    file_put_contents($file, json_encode($state, JSON_PRETTY_PRINT), LOCK_EX);
}

function getAllRequestHeaders(): array
{
    $headers = [];
    foreach ($_SERVER as $key => $val) {
        if (!is_string($val)) {
            continue;
        }
        if (str_starts_with($key, 'HTTP_')) {
            $name = strtolower(str_replace('_', '-', substr($key, 5)));
            $headers[$name] = $val;
        } elseif ($key === 'CONTENT_TYPE') {
            $headers['content-type'] = $val;
        } elseif ($key === 'CONTENT_LENGTH') {
            $headers['content-length'] = $val;
        }
    }
    return $headers;
}

function jsonResponse(int $status, array $payload, array $extraHeaders = []): void
{
    header('Content-Type: application/json');
    foreach ($extraHeaders as $k => $v) {
        header($k . ': ' . $v, true, $status);
    }
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES);
    exit;
}

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
$uri = $_SERVER['REQUEST_URI'] ?? '/';
$path = parse_url($uri, PHP_URL_PATH) ?: '/';
$query = [];
parse_str((string) (parse_url($uri, PHP_URL_QUERY) ?? ''), $query);
$headers = getAllRequestHeaders();
$body = (string) file_get_contents('php://input');

$state = loadState($stateFile);
$state['requests'][] = [
    'method' => $method,
    'path' => $path,
    'query' => $query,
    'headers' => $headers,
    'bodyLength' => strlen($body),
    'bodySha256' => hash('sha256', $body),
];
saveState($stateFile, $state);

if ($method === 'GET' && $path === '/health') {
    jsonResponse(200, ['ok' => true]);
}

if ($method === 'GET' && $path === '/v1/formats') {
    $all = [
        ['id' => 'heic', 'category' => 'image', 'targets' => ['jpg', 'webp', 'avif', 'png']],
        ['id' => 'pdf', 'category' => 'document', 'targets' => ['docx', 'xlsx', 'md', 'pdf']],
        ['id' => 'csv', 'category' => 'data', 'targets' => ['xlsx', 'json', 'sql']],
    ];
    if (!empty($query['from'])) {
        $from = strtolower((string) $query['from']);
        $all = array_values(array_filter($all, static fn (array $f): bool => $f['id'] === $from));
    }
    jsonResponse(200, ['formats' => $all]);
}

$auth = $headers['authorization'] ?? '';
$expectedKey = getenv('MOCK_API_KEY') ?: 'cvs_live_test_openpanel_key_9876';

if ($auth === 'Bearer cvs_live_rate_limited') {
    jsonResponse(429, ['error' => ['code' => 'tooManyRequests', 'message' => 'Rate limit exceeded.']], ['Retry-After' => '4']);
}
if ($auth === 'Bearer cvs_live_no_credits') {
    jsonResponse(402, ['error' => ['code' => 'insufficientCredits', 'message' => 'Insufficient credits.']]);
}
if ($auth !== 'Bearer ' . $expectedKey) {
    jsonResponse(401, ['error' => ['code' => 'invalidApiKey', 'message' => 'Invalid API key.']]);
}

if ($method === 'GET' && $path === '/v1/account') {
    jsonResponse(200, [
        'email' => null,
        'plan' => 'pro',
        'allApps' => true,
        'credits' => 350,
        'allowance' => ['remaining' => 350, 'limit' => 500],
        'packs' => 0,
        'maxFileBytes' => 99614720,
        'maxMediaSeconds' => 3600,
        'wallet' => null,
    ]);
}

if ($method === 'POST' && $path === '/v1/convert') {
    if (preg_match('/^\s*multipart\//i', $headers['content-type'] ?? '') === 1) {
        jsonResponse(400, ['error' => ['code' => 'invalidRequest', 'message' => 'multipart/form-data is not allowed.']]);
    }
    $to = (string) ($query['to'] ?? '');
    $fileName = (string) ($query['fileName'] ?? '');
    $maxCredits = isset($query['maxCredits']) ? (int) $query['maxCredits'] : 20;

    if ($fileName === 'huge_video.mov') {
        jsonResponse(413, ['error' => ['code' => 'fileTooLarge', 'message' => 'File exceeds plan limit.']]);
    }

    $jobId = 'opjob_' . bin2hex(random_bytes(6));
    $mode = 'ok';
    if ($fileName === 'expensive.pdf' && $maxCredits < 45) {
        $mode = 'quoted';
    } elseif ($fileName === 'broken.bin') {
        $mode = 'failed';
    }

    $stem = pathinfo($fileName, PATHINFO_FILENAME);
    $state['jobs'][$jobId] = [
        'id' => $jobId,
        'to' => $to,
        'fileName' => $fileName,
        'outputName' => $stem . '.' . $to,
        'maxCredits' => $maxCredits,
        'mode' => $mode,
        'polls' => 0,
        'confirmed' => false,
        'inputSha256' => hash('sha256', $body),
        'inputSize' => strlen($body),
    ];
    saveState($stateFile, $state);

    $host = $_SERVER['HTTP_HOST'] ?? '127.0.0.1';
    jsonResponse(202, [
        'id' => $jobId,
        'status' => 'queued',
        'to' => $to,
        'maxCredits' => $maxCredits,
    ], [
        'Location' => sprintf('http://%s/v1/conversions/%s/result', $host, $jobId),
        'Retry-After' => '0',
    ]);
}

if ($method === 'POST' && preg_match('#^/v1/conversions/([A-Za-z0-9_-]+)/confirm$#', $path, $m) === 1) {
    $jobId = $m[1];
    if (!isset($state['jobs'][$jobId])) {
        jsonResponse(404, ['error' => ['code' => 'notFound', 'message' => 'Not found.']]);
    }
    $state['jobs'][$jobId]['confirmed'] = true;
    $state['jobs'][$jobId]['mode'] = 'ok';
    $state['jobs'][$jobId]['polls'] = 1;
    saveState($stateFile, $state);
    jsonResponse(200, ['id' => $jobId, 'status' => 'processing', 'credits' => 45]);
}

if ($method === 'GET' && preg_match('#^/v1/conversions/([A-Za-z0-9_-]+)/result$#', $path, $m) === 1) {
    $jobId = $m[1];
    if (!isset($state['jobs'][$jobId])) {
        jsonResponse(404, ['error' => ['code' => 'notFound', 'message' => 'Not found.']]);
    }
    $job = $state['jobs'][$jobId];
    $job['polls'] = (int) $job['polls'] + 1;
    $state['jobs'][$jobId] = $job;
    saveState($stateFile, $state);

    if ($job['mode'] === 'quoted' && !$job['confirmed']) {
        jsonResponse(409, [
            'error' => [
                'code' => 'invalidRequest',
                'message' => 'Conversion requires 45 credits (maxCredits=5). Confirm to proceed.',
                'params' => ['status' => 'quoted', 'credits' => 45, 'maxCredits' => $job['maxCredits']],
            ],
            'conversion' => [
                'id' => $jobId,
                'status' => 'quoted',
                'credits' => 45,
                'maxCredits' => $job['maxCredits'],
            ],
        ]);
    }

    if ($job['mode'] === 'failed') {
        jsonResponse(422, [
            'error' => ['code' => 'conversionFailed', 'message' => 'Unsupported or corrupted file.'],
            'conversion' => ['id' => $jobId, 'status' => 'failed'],
        ]);
    }

    if ($job['polls'] === 1) {
        $host = $_SERVER['HTTP_HOST'] ?? '127.0.0.1';
        jsonResponse(202, ['id' => $jobId, 'status' => 'processing'], [
            'Location' => sprintf('http://%s/v1/conversions/%s/result', $host, $jobId),
            'Retry-After' => '0',
        ]);
    }

    $payload = "OPENPANEL_CONVERTED::{$job['to']}::{$job['inputSha256']}::LEN={$job['inputSize']}";
    $credits = $job['confirmed'] ? 45 : 1;
    http_response_code(200);
    header('Content-Type: application/octet-stream');
    header('Content-Length: ' . strlen($payload));
    header('Content-Disposition: attachment; filename="' . $job['outputName'] . '"');
    header('X-Conversion-Id: ' . $jobId);
    header('X-Output-Name: ' . rawurlencode($job['outputName']));
    header('X-Credits: ' . (string) $credits);
    echo $payload;
    exit;
}

jsonResponse(404, ['error' => ['code' => 'notFound', 'message' => 'Unknown route: ' . $path]]);

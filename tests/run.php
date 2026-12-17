<?php

declare(strict_types=1);

/**
 * Automated test suite for the Converter Studio OpenPanel plugin.
 *
 * Covers:
 *  1. `php -l` syntax checks on all PHP scripts and `bash -n`/`shellcheck` on `tools/build.sh`
 *  2. `readme.txt` exact OpenPanel header validation + template & icon asset checks
 *  3. `actions.json` schema & regex injection safety (rejects `..`, `;`, `|`, `$()`, backticks, leading `-`, etc.)
 *  4. `plugins-entry.yml` required fields check (`folder`, `uri`, `author_uri`, `download`)
 *  5. Live mock HTTP API tests against `scripts/converter_cli.php` (cURL + stream fallback):
 *     - verifies `X-Converter-Studio-Client: openpanel/1.0.0` on every request
 *     - `save_settings` (HTTPS validation, rejects config inside webroot, 0600 file, masked stdout)
 *     - `list_formats`, `account_status`, `list_files`
 *     - `convert_file` raw binary POST -> 202 -> poll -> 200 atomic write
 *     - `409` quoted + `confirm_conversion`, `422`, `401`, `402`, `413`, `429`
 *     - `/var/www/html` confinement: traversal `..`, symlinks, blocked `.php`/`.htaccess`, no silent overwrite
 *  6. `tools/build.sh` packaging + tarball contents & exclusion verification
 */

$root = dirname(__DIR__);
$passed = 0;
$failed = 0;

function assertTrue(bool $cond, string $message): void
{
    if (!$cond) {
        throw new RuntimeException('Assertion failed: ' . $message);
    }
}

function assertSame(mixed $expected, mixed $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(
            sprintf(
                'Assertion failed (%s): expected %s, got %s',
                $message,
                var_export($expected, true),
                var_export($actual, true)
            )
        );
    }
}

function runTest(string $name, callable $fn): void
{
    global $passed, $failed;
    try {
        $fn();
        $passed++;
        echo "[PASS] {$name}\n";
    } catch (Throwable $e) {
        $failed++;
        fwrite(STDERR, "[FAIL] {$name}: {$e->getMessage()}\n");
    }
}

function rmTree(string $dir): void
{
    if (!file_exists($dir) && !is_link($dir)) {
        return;
    }
    if (is_link($dir) || !is_dir($dir)) {
        @unlink($dir);
        return;
    }
    foreach (scandir($dir) ?: [] as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        rmTree($dir . '/' . $item);
    }
    @rmdir($dir);
}

function runCmd(array $cmd, ?string $cwd = null, ?array $env = null): array
{
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $proc = proc_open($cmd, $descriptors, $pipes, $cwd, $env);
    if (!is_resource($proc)) {
        throw new RuntimeException('Failed to spawn: ' . implode(' ', $cmd));
    }
    fclose($pipes[0]);
    $stdout = (string) stream_get_contents($pipes[1]);
    $stderr = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);
    return ['code' => $code, 'stdout' => $stdout, 'stderr' => $stderr];
}

function findFreePort(): int
{
    $sock = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if ($sock === false) {
        throw new RuntimeException("Could not allocate local port: {$errstr}");
    }
    $name = stream_socket_get_name($sock, false);
    fclose($sock);
    $parts = explode(':', (string) $name);
    return (int) end($parts);
}

function startMockServer(string $root, string $apiKey): array
{
    $port = findFreePort();
    $stateFile = sys_get_temp_dir() . '/cs_op_mock_' . bin2hex(random_bytes(8)) . '.json';
    $cmd = [PHP_BINARY, '-S', '127.0.0.1:' . $port, $root . '/tests/mock_server.php'];
    $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $env = array_merge($_ENV, getenv(), [
        'MOCK_STATE_FILE' => $stateFile,
        'MOCK_API_KEY' => $apiKey,
    ]);
    $proc = proc_open($cmd, $descriptors, $pipes, $root, $env);
    if (!is_resource($proc)) {
        throw new RuntimeException('Failed to start mock server.');
    }
    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);

    $baseUrl = 'http://127.0.0.1:' . $port;
    $deadline = microtime(true) + 5.0;
    while (microtime(true) < $deadline) {
        $ctx = stream_context_create(['http' => ['timeout' => 0.5, 'ignore_errors' => true]]);
        $res = @file_get_contents($baseUrl . '/health', false, $ctx);
        if (is_string($res) && str_contains($res, '"ok":true')) {
            return ['proc' => $proc, 'pipes' => $pipes, 'baseUrl' => $baseUrl, 'stateFile' => $stateFile];
        }
        usleep(50_000);
    }

    proc_terminate($proc);
    throw new RuntimeException('OpenPanel mock server failed to start in time.');
}

function stopMockServer(array $server): void
{
    foreach ($server['pipes'] ?? [] as $p) {
        if (is_resource($p)) {
            @fclose($p);
        }
    }
    if (is_resource($server['proc'] ?? null)) {
        @proc_terminate($server['proc']);
        @proc_close($server['proc']);
    }
    if (!empty($server['stateFile']) && is_file($server['stateFile'])) {
        @unlink($server['stateFile']);
    }
}

// ---------------------------------------------------------------------------
// 1. PHP & Shell Linting
// ---------------------------------------------------------------------------
runTest('php -l and bash/shellcheck pass cleanly', function () use ($root): void {
    $phpFiles = array_merge(
        [$root . '/scripts/converter_cli.php'],
        glob($root . '/tests/*.php') ?: []
    );
    foreach ($phpFiles as $file) {
        $res = runCmd([PHP_BINARY, '-l', $file]);
        assertSame(0, $res['code'], "php -l failed for {$file}: {$res['stderr']} {$res['stdout']}");
    }
    $buildScript = $root . '/tools/build.sh';
    $bashCheck = runCmd(['bash', '-n', $buildScript]);
    assertSame(0, $bashCheck['code'], "bash -n failed: {$bashCheck['stderr']}");

    $sc = runCmd(['which', 'shellcheck']);
    if ($sc['code'] === 0) {
        $scRes = runCmd(['shellcheck', $buildScript]);
        assertSame(0, $scRes['code'], "shellcheck failed: {$scRes['stdout']} {$scRes['stderr']}");
    }
});

// ---------------------------------------------------------------------------
// 2. readme.txt, Templates, Static Assets, and plugins-entry.yml Validation
// ---------------------------------------------------------------------------
runTest('readme.txt matches exact official OpenPanel plugin headers and page templates exist', function () use ($root): void {
    $raw = (string) file_get_contents($root . '/readme.txt');
    $headers = [];
    foreach (explode("\n", $raw) as $line) {
        $trimmed = trim($line);
        if ($trimmed === '' || str_starts_with($trimmed, '==')) {
            break;
        }
        $parts = explode(':', $trimmed, 2);
        if (count($parts) === 2) {
            $headers[trim($parts[0])] = trim($parts[1]);
        }
    }

    assertSame('Converter Studio', $headers['Plugin Name'] ?? null, 'Plugin Name');
    assertSame('https://converter.studio', $headers['Plugin URI'] ?? null, 'Plugin URI');
    assertSame('Converter Studio', $headers['Author'] ?? null, 'Author');
    assertSame('https://converter.studio', $headers['Author URI'] ?? null, 'Author URI');
    assertSame('1.0.1', $headers['Version'] ?? null, 'Version');
    assertSame('MIT', $headers['License'] ?? null, 'License');
    assertSame('https://github.com/tariksucu/openpanel-converter-studio/blob/main/LICENSE', $headers['License URI'] ?? null, 'License URI');
    assertTrue(!empty($headers['Description']), 'Description non-empty');
    assertSame('File Converter', $headers['Menu Label'] ?? null, 'Menu Label');
    assertSame('Plugins', $headers['Menu Section'] ?? null, 'Menu Section');
    assertSame('index=Convert Files, settings=API Settings', $headers['Pages'] ?? null, 'Pages');

    // Verify every declared page template exists with Go html/template content block
    foreach (explode(',', $headers['Pages']) as $pageSpec) {
        [$slug] = explode('=', trim($pageSpec), 2);
        $tplPath = $root . '/templates/' . trim($slug) . '.html';
        assertTrue(is_file($tplPath), "template exists for page {$slug}");
        $tpl = (string) file_get_contents($tplPath);
        assertTrue(str_contains($tpl, '{{define "content"}}'), "{$slug}.html defines content block");
        assertTrue(str_contains($tpl, '{{end}}'), "{$slug}.html closes content block");
        assertTrue(str_contains($tpl, '.Plugin.ActionURL'), "{$slug}.html uses .Plugin.ActionURL");
    }

    $svg = (string) file_get_contents($root . '/static/icon.svg');
    assertTrue(str_contains($svg, '<svg') && str_contains($svg, '</svg>'), 'valid icon.svg');
    assertTrue(is_file($root . '/static/app.js'), 'static/app.js exists');
});

runTest('plugins-entry.yml contains valid OpenPanel plugins.yml catalog fields', function () use ($root): void {
    $entryFile = $root . '/plugins-entry.yml';
    if (!is_file($entryFile)) {
        return; // Monorepo-only catalog helper (excluded from standalone exported repo).
    }
    $yml = (string) file_get_contents($entryFile);
    assertTrue(str_contains($yml, 'folder: converter-studio'), 'folder field');
    assertTrue(str_contains($yml, 'name: Converter Studio'), 'name field');
    assertTrue(str_contains($yml, 'author: Converter Studio'), 'author field');
    assertTrue(str_contains($yml, 'author_uri: https://converter.studio'), 'author_uri field');
    assertTrue(str_contains($yml, 'uri: https://converter.studio'), 'uri field');
    assertTrue(str_contains($yml, 'download: https://github.com/tariksucu/openpanel-converter-studio/releases/download/v1.0.1/openpanel-converter-studio-1.0.1.tar.gz'), 'download field');
});

// ---------------------------------------------------------------------------
// 3. actions.json Schema & Regex Injection Fuzz Validation
// ---------------------------------------------------------------------------
runTest('actions.json enforces {php} container, no shell interpreter, and strict injection-safe param regexes', function () use ($root): void {
    $decoded = json_decode((string) file_get_contents($root . '/actions.json'), true);
    assertTrue(is_array($decoded), 'actions.json parses as JSON object');
    foreach (json_decode((string) file_get_contents($root . '/actions.json'), false) as $actionName => $spec) {
        assertTrue($spec->params instanceof stdClass, "{$actionName} params is a JSON object, OpenPanel rejects []");
    }

    $requiredActions = ['list_formats', 'account_status', 'list_files', 'convert_file', 'confirm_conversion', 'save_settings', 'get_settings'];
    foreach ($requiredActions as $act) {
        assertTrue(isset($decoded[$act]), "action {$act} exists");
    }

    $maliciousPayloads = [
        '..',
        '../etc/passwd',
        'site/../../etc/shadow',
        'a/..',
        'file.png;id',
        'file.png|cat /etc/passwd',
        '$(whoami)',
        '`id`',
        'file.png && uname -a',
        'file.png > /tmp/pwn',
        'file.png < /etc/passwd',
        '-rf',
        '--root=/',
        '"quoted"',
        "'single'",
        "line1\nline2",
        "null\0byte",
        'https://evil.com/a..b',
        'https://user:pass@converter.studio/api',
    ];

    foreach ($decoded as $actionName => $spec) {
        assertSame('{php}', $spec['service'] ?? null, "{$actionName} runs in {php} container");
        assertSame('/var/www/html', $spec['workdir'] ?? null, "{$actionName} workdir is /var/www/html");
        assertTrue(is_int($spec['timeout'] ?? null) && $spec['timeout'] > 0 && $spec['timeout'] <= 300, "{$actionName} valid timeout");

        $cmd = $spec['command'] ?? null;
        assertTrue(is_array($cmd) && count($cmd) >= 5, "{$actionName} command array");
        assertSame('php', $cmd[0], "{$actionName} invokes php directly (no sh/bash)");
        // the plugin folder is not mounted in user containers, so the CLI rides along inline
        assertSame('-r', $cmd[1], "{$actionName} runs the CLI with php -r");
        assertTrue(str_contains((string) $cmd[2], 'class OpenPanelConverterCli'), "{$actionName} inlines converter_cli.php");
        assertSame('--', $cmd[3], "{$actionName} ends php options before CLI args");
        assertTrue(strlen((string) $cmd[2]) <= 120000, "{$actionName} inline code fits one argv string");

        $params = $spec['params'] ?? [];
        assertTrue(is_array($params), "{$actionName} params map");

        // Ensure every {placeholder} in command is declared in params
        foreach ($cmd as $arg) {
            if (preg_match_all('/\{([a-z0-9_]+)\}/', (string) $arg, $matches)) {
                foreach ($matches[1] as $placeholder) {
                    assertTrue(array_key_exists($placeholder, $params), "{$actionName} declares regex for {{$placeholder}}");
                }
            }
        }

        // Every param regex MUST reject ALL malicious payloads!
        foreach ($params as $paramName => $pattern) {
            $regex = '~' . str_replace('~', '\\~', (string) $pattern) . '~';
            // Verify regex compiles cleanly
            assertTrue(@preg_match($regex, '') !== false, "{$actionName}.{$paramName} regex compiles");
            foreach ($maliciousPayloads as $bad) {
                $matched = preg_match($regex, $bad) === 1;
                assertTrue(
                    !$matched,
                    sprintf('Regex for %s.%s MUST reject malicious payload %s', $actionName, $paramName, json_encode($bad))
                );
            }
        }
    }

    // Also verify valid benign inputs DO match their respective regexes
    $validSamples = [
        ['list_formats', 'from', 'heic'],
        ['list_formats', 'from', ''],
        ['list_files', 'subdir', 'example.com/wp-content/uploads'],
        ['list_files', 'subdir', ''],
        ['convert_file', 'input', 'example.com/uploads/photo.v1.heic'],
        ['convert_file', 'to', 'webp'],
        ['convert_file', 'output_dir', 'converted/2026'],
        ['convert_file', 'max_credits', '20'],
        ['convert_file', 'quality', 'balanced'],
        ['convert_file', 'compression', 'strong'],
        ['convert_file', 'ocr', 'true'],
        ['convert_file', 'ocr_language', 'eng'],
        ['convert_file', 'overwrite', 'false'],
        ['save_settings', 'api_key', 'cvs_live_abc123456789'],
        ['save_settings', 'base_url', 'https://converter.studio/api'],
        ['save_settings', 'base_url', 'http://127.0.0.1:9090'],
        ['save_settings', 'max_credits', '25'],
    ];
    foreach ($validSamples as [$act, $param, $val]) {
        $pattern = $decoded[$act]['params'][$param];
        $regex = '~' . str_replace('~', '\\~', $pattern) . '~';
        assertTrue(preg_match($regex, $val) === 1, "Valid sample {$val} accepted by {$act}.{$param}");
    }
});

runTest('actions.json is generated from actions.src.json and the current converter_cli.php', function () use ($root): void {
    $check = runCmd([PHP_BINARY, $root . '/tools/build-actions.php', '--check'], $root);
    assertSame(0, $check['code'], 'build-actions --check: ' . $check['stderr']);
});

// ---------------------------------------------------------------------------
// 4. Live Mock HTTP API Tests Against scripts/converter_cli.php
// ---------------------------------------------------------------------------
$apiKey = 'cvs_live_test_openpanel_key_9876';
$mock = startMockServer($root, $apiKey);
$sandbox = sys_get_temp_dir() . '/cs_op_run_' . bin2hex(random_bytes(8));
$webRoot = $sandbox . '/var/www/html';
$cfgDir = $sandbox . '/user_config';
$outside = $sandbox . '/outside';
mkdir($webRoot . '/example.com/uploads', 0755, true);
mkdir($outside, 0755, true);

file_put_contents($webRoot . '/example.com/uploads/banner.heic', "OPENPANEL_HEIC_BINARY_\x00\xFE");
file_put_contents($webRoot . '/example.com/uploads/expensive.pdf', '%PDF-1.7 BIG');
file_put_contents($webRoot . '/example.com/uploads/broken.bin', 'CORRUPT');
file_put_contents($webRoot . '/example.com/uploads/huge_video.mov', 'HUGE_VIDEO');
file_put_contents($webRoot . '/.secret_dotfile', 'HIDDEN');
file_put_contents($outside . '/host_secret.txt', 'DO_NOT_READ');
symlink($outside . '/host_secret.txt', $webRoot . '/escape_link.txt');
symlink($outside, $webRoot . '/escape_dir');

$cliScript = $root . '/scripts/converter_cli.php';
$baseEnv = array_merge($_ENV, getenv(), [
    'CONVERTER_STUDIO_ROOT' => $webRoot,
    'CONVERTER_STUDIO_CONFIG_DIR' => $cfgDir,
]);

$runCli = static function (array $args, array $extraEnv = []) use ($cliScript, $root, $baseEnv): array {
    $env = array_merge($baseEnv, $extraEnv);
    $res = runCmd(array_merge([PHP_BINARY, $cliScript], $args), $root, $env);
    $decoded = json_decode(trim($res['stdout']), true);
    return ['code' => $res['code'], 'json' => is_array($decoded) ? $decoded : null, 'stdout' => $res['stdout'], 'stderr' => $res['stderr']];
};

try {
    runTest('save_settings enforces HTTPS, blocks config inside webroot, writes 0600, and masks API key', function () use ($runCli, $mock, $apiKey, $webRoot, $cfgDir): void {
        // Reject non-HTTPS remote URL
        $badUrl = $runCli(['save_settings', '--base-url=http://converter.studio/api']);
        assertTrue($badUrl['code'] !== 0, 'non-HTTPS remote URL exits non-zero');
        assertSame('insecureBaseUrl', $badUrl['json']['code'] ?? null, 'insecureBaseUrl error code');

        // Reject config dir inside /var/www/html
        $inWebroot = $runCli(['save_settings', '--max-credits=10'], ['CONVERTER_STUDIO_CONFIG_DIR' => $webRoot . '/cfg']);
        assertTrue($inWebroot['code'] !== 0, 'config inside webroot rejected');
        assertSame('insecureConfigDir', $inWebroot['json']['code'] ?? null, 'insecureConfigDir error code');

        // Valid save_settings with loopback mock URL
        $ok = $runCli([
            'save_settings',
            '--api-key=' . $apiKey,
            '--base-url=' . $mock['baseUrl'],
            '--max-credits=20',
            '--default-output-dir=converted',
        ]);
        assertSame(0, $ok['code'], 'save_settings exit 0: ' . $ok['stdout']);
        assertTrue(($ok['json']['ok'] ?? false) === true, 'save_settings ok=true');
        assertTrue(!str_contains($ok['stdout'], $apiKey), 'raw API key never echoed in stdout');
        assertSame(0700, fileperms($cfgDir) & 0777, 'config dir permissions 0700');
        assertSame(0600, fileperms($cfgDir . '/config.json') & 0777, 'config file permissions 0600');
    });

    runTest('list_formats and account_status send X-Converter-Studio-Client: openpanel/1.0.0', function () use ($runCli, $mock): void {
        $fmts = $runCli(['list_formats', '--from=heic']);
        assertSame(0, $fmts['code'], 'list_formats exit 0');
        assertSame(1, count($fmts['json']['formats'] ?? []), '1 heic format');

        $acct = $runCli(['account_status']);
        assertSame(0, $acct['code'], 'account_status exit 0');
        assertSame('pro', $acct['json']['account']['plan'] ?? null, 'plan=pro');
        assertSame(350, $acct['json']['account']['credits'] ?? null, 'credits=350');

        $state = json_decode((string) file_get_contents($mock['stateFile']), true);
        foreach (array_slice($state['requests'] ?? [], -2) as $r) {
            assertSame('openpanel/1.0.0', $r['headers']['x-converter-studio-client'] ?? null, 'client header openpanel/1.0.0');
        }
    });

    runTest('list_files confines listing to /var/www/html and hides dotfiles and symlinks', function () use ($runCli): void {
        $list = $runCli(['list_files', '--subdir=']);
        assertSame(0, $list['code'], 'list_files exit 0');
        $names = array_map(static fn (array $e): string => $e['name'], $list['json']['entries'] ?? []);
        assertTrue(in_array('example.com', $names, true), 'example.com listed');
        assertTrue(!in_array('.secret_dotfile', $names, true), 'dotfile hidden');
        assertTrue(!in_array('escape_link.txt', $names, true), 'file symlink hidden');
        assertTrue(!in_array('escape_dir', $names, true), 'dir symlink hidden');

        $trav = $runCli(['list_files', '--subdir=../outside']);
        assertTrue($trav['code'] !== 0, 'traversal in list_files blocked');
        $sym = $runCli(['list_files', '--subdir=escape_dir']);
        assertTrue($sym['code'] !== 0, 'symlink dir in list_files blocked');
    });

    runTest('convert_file runs raw binary POST /v1/convert -> 202 -> poll -> 200 with openpanel/1.0.0 header', function () use ($runCli, $mock, $webRoot): void {
        $res = $runCli([
            'convert_file',
            '--input=example.com/uploads/banner.heic',
            '--to=webp',
            '--output-dir=converted',
            '--max-credits=20',
            '--quality=balanced',
            '--ocr=false',
            '--overwrite=false',
            '--wait=2',
        ]);
        assertSame(0, $res['code'], 'convert_file exit 0: ' . $res['stdout']);
        assertSame('converted/banner.webp', $res['json']['output'] ?? null, 'converted output relative path');
        assertSame(1, $res['json']['credits'] ?? null, 'credits=1');

        $outFile = $webRoot . '/converted/banner.webp';
        assertTrue(is_file($outFile), 'converted file exists');
        assertSame(0640, fileperms($outFile) & 0777, 'output file permissions 0640');
        $expectedHash = hash_file('sha256', $webRoot . '/example.com/uploads/banner.heic');
        assertTrue(str_contains((string) file_get_contents($outFile), "OPENPANEL_CONVERTED::webp::{$expectedHash}"), 'output binary verified');

        // Silent overwrite refused by default
        $dup = $runCli([
            'convert_file',
            '--input=example.com/uploads/banner.heic',
            '--to=webp',
            '--output-dir=converted',
            '--overwrite=false',
            '--wait=2',
        ]);
        assertTrue($dup['code'] !== 0, 'silent overwrite refused');
        assertSame('fileExists', $dup['json']['code'] ?? null, 'fileExists error code');

        // Explicit overwrite succeeds (using stream fallback too!)
        $streamOverwrite = $runCli([
            'convert_file',
            '--input=example.com/uploads/banner.heic',
            '--to=webp',
            '--output-dir=converted',
            '--overwrite=true',
            '--wait=2',
        ], ['CONVERTER_STUDIO_FORCE_STREAM' => '1']);
        assertSame(0, $streamOverwrite['code'], 'stream fallback + explicit overwrite succeeded: ' . $streamOverwrite['stdout']);

        // Verify mock server saw raw binary Content-Type & X-Converter-Studio-Client: openpanel/1.0.0
        $state = json_decode((string) file_get_contents($mock['stateFile']), true);
        $convReqs = array_values(array_filter(
            $state['requests'] ?? [],
            static fn (array $r): bool => $r['method'] === 'POST' && $r['path'] === '/v1/convert'
        ));
        assertTrue(count($convReqs) >= 2, 'at least 2 POST /v1/convert requests');
        foreach ($convReqs as $cr) {
            assertSame('openpanel/1.0.0', $cr['headers']['x-converter-studio-client'] ?? null, 'client header on /v1/convert');
            assertSame('application/octet-stream', $cr['headers']['content-type'] ?? null, 'raw binary upload');
            assertSame($expectedHash, $cr['bodySha256'] ?? null, 'uploaded binary sha256');
        }
    });

    runTest('convert_file enforces /var/www/html confinement and blocks executable outputs', function () use ($runCli): void {
        $trav = $runCli(['convert_file', '--input=../outside/host_secret.txt', '--to=pdf']);
        assertTrue($trav['code'] !== 0, 'traversal input blocked');

        $symIn = $runCli(['convert_file', '--input=escape_link.txt', '--to=pdf']);
        assertTrue($symIn['code'] !== 0, 'symlink input blocked');

        $symOut = $runCli(['convert_file', '--input=example.com/uploads/banner.heic', '--to=webp', '--output-dir=escape_dir']);
        assertTrue($symOut['code'] !== 0, 'symlink output dir blocked');

        $phpOut = $runCli(['convert_file', '--input=example.com/uploads/banner.heic', '--to=php', '--output-dir=converted']);
        assertTrue($phpOut['code'] !== 0, 'writing .php to webroot blocked');
        assertSame('blockedExtension', $phpOut['json']['code'] ?? null, 'blockedExtension error');
    });

    runTest('Handles 409 quoted + confirm_conversion, 422 failed, 413 too large, 401, 402, 429', function () use ($runCli, $webRoot): void {
        // 409 quoted -> exit code 2
        $quoted = $runCli([
            'convert_file',
            '--input=example.com/uploads/expensive.pdf',
            '--to=docx',
            '--output-dir=converted',
            '--max-credits=5',
            '--wait=2',
        ]);
        assertSame(2, $quoted['code'], '409 quoted exits with code 2');
        assertSame('converted/expensive.docx', $quoted['json']['plannedOutput'] ?? null, 'quote carries the output path confirm_conversion needs');
        assertTrue(($quoted['json']['quoted'] ?? false) === true, 'quoted flag true');
        assertSame(45, $quoted['json']['credits'] ?? null, 'quoted credits=45');
        $convId = (string) ($quoted['json']['conversionId'] ?? '');
        assertTrue(str_starts_with($convId, 'opjob_'), 'quoted conversionId');

        // Confirm & download
        $confirmed = $runCli([
            'confirm_conversion',
            '--id=' . $convId,
            '--output=converted/expensive.docx',
            '--overwrite=false',
            '--wait=2',
        ]);
        assertSame(0, $confirmed['code'], 'confirm_conversion succeeded: ' . $confirmed['stdout']);
        assertSame(45, $confirmed['json']['credits'] ?? null, 'confirmed credits=45');
        assertTrue(is_file($webRoot . '/converted/expensive.docx'), 'confirmed docx written');

        // 422 failed
        $r422 = $runCli(['convert_file', '--input=example.com/uploads/broken.bin', '--to=pdf', '--wait=2']);
        assertSame(1, $r422['code'], '422 exit 1');
        assertSame(422, $r422['json']['httpStatus'] ?? null, '422 httpStatus');

        // 413 too large
        $r413 = $runCli(['convert_file', '--input=example.com/uploads/huge_video.mov', '--to=mp4', '--wait=2']);
        assertSame(1, $r413['code'], '413 exit 1');
        assertSame(413, $r413['json']['httpStatus'] ?? null, '413 httpStatus');

        // 401 / 402 / 429 via isolated temp config dir + env API key
        $tmpCfg = sys_get_temp_dir() . '/cs_op_errcfg_' . bin2hex(random_bytes(6));
        try {
            $r401 = $runCli(['account_status'], ['CONVERTER_STUDIO_CONFIG_DIR' => $tmpCfg, 'CONVERTER_STUDIO_API_KEY' => 'cvs_live_bad_key', 'CONVERTER_STUDIO_BASE_URL' => $GLOBALS['mock']['baseUrl']]);
            assertSame(401, $r401['json']['httpStatus'] ?? null, '401 invalidApiKey');

            $r402 = $runCli(['account_status'], ['CONVERTER_STUDIO_CONFIG_DIR' => $tmpCfg, 'CONVERTER_STUDIO_API_KEY' => 'cvs_live_no_credits', 'CONVERTER_STUDIO_BASE_URL' => $GLOBALS['mock']['baseUrl']]);
            assertSame(402, $r402['json']['httpStatus'] ?? null, '402 insufficientCredits');

            $r429 = $runCli(['account_status'], ['CONVERTER_STUDIO_CONFIG_DIR' => $tmpCfg, 'CONVERTER_STUDIO_API_KEY' => 'cvs_live_rate_limited', 'CONVERTER_STUDIO_BASE_URL' => $GLOBALS['mock']['baseUrl']]);
            assertSame(429, $r429['json']['httpStatus'] ?? null, '429 tooManyRequests');
            assertSame(4, $r429['json']['retryAfter'] ?? null, '429 Retry-After=4');
        } finally {
            rmTree($tmpCfg);
        }
    });
    runTest('actions.json commands run inline the way OpenPanel execs them', function () use ($root, $baseEnv, $webRoot, $mock, $apiKey): void {
        $actions = json_decode((string) file_get_contents($root . '/actions.json'), true);
        $run = static function (string $name, array $params, array $env = []) use ($actions, $baseEnv, $webRoot): array {
            $cmd = array_map(static fn (string $arg): string => (string) preg_replace_callback(
                '/\{([a-z0-9_]+)\}/',
                static fn (array $m): string => $params[$m[1]] ?? '',
                $arg
            ), $actions[$name]['command']);
            $cmd[0] = PHP_BINARY;
            $res = runCmd($cmd, $webRoot, array_merge($baseEnv, $env));
            return ['code' => $res['code'], 'json' => json_decode(trim($res['stdout']), true), 'stdout' => $res['stdout'] . $res['stderr']];
        };

        $settings = $run('get_settings', []);
        assertSame(0, $settings['code'], 'inline get_settings: ' . $settings['stdout']);
        assertTrue(($settings['json']['settings']['has_api_key'] ?? false) === true, 'inline get_settings reads saved config');

        $list = $run('list_files', ['subdir' => 'example.com/uploads']);
        assertSame(0, $list['code'], 'inline list_files: ' . $list['stdout']);
        assertSame('example.com/uploads', $list['json']['subdir'] ?? null, 'inline list_files subdir');

        $fmts = $run('list_formats', ['from' => 'heic']);
        assertSame(0, $fmts['code'], 'inline list_formats: ' . $fmts['stdout']);

        // without an override the key lands in the dedicated dot folder under the web root and stays hidden
        $env = $baseEnv;
        unset($env['CONVERTER_STUDIO_CONFIG_DIR']);
        $saved = $run('save_settings', ['api_key' => $apiKey, 'base_url' => $mock['baseUrl'], 'max_credits' => '', 'default_output_dir' => ''], ['CONVERTER_STUDIO_CONFIG_DIR' => '']);
        assertSame(0, $saved['code'], 'inline save_settings to default dir: ' . $saved['stdout']);
        assertSame(0600, fileperms($webRoot . '/.converter-studio/config.json') & 0777, 'default config is 0600');
        assertSame(0700, fileperms($webRoot . '/.converter-studio') & 0777, 'default config dir is 0700');
        $root2 = $run('list_files', ['subdir' => ''], ['CONVERTER_STUDIO_CONFIG_DIR' => '']);
        $names = array_map(static fn (array $e): string => $e['name'], $root2['json']['entries'] ?? []);
        assertTrue(!in_array('.converter-studio', $names, true), 'config folder hidden from list_files');
        $steal = $run('convert_file', ['input' => '.converter-studio/config.json', 'to' => 'txt', 'output_dir' => '', 'max_credits' => '1', 'quality' => '', 'compression' => '', 'ocr' => 'false', 'ocr_language' => '', 'overwrite' => 'false'], ['CONVERTER_STUDIO_CONFIG_DIR' => '']);
        assertSame('pathViolation', $steal['json']['code'] ?? null, 'config file cannot be sent for conversion');
    });
} finally {
    stopMockServer($mock);
    rmTree($sandbox);
}

// ---------------------------------------------------------------------------
// 5. Packaging (tools/build.sh) Verification
// ---------------------------------------------------------------------------
runTest('tools/build.sh builds clean dist/openpanel-converter-studio-1.0.1.tar.gz archive', function () use ($root): void {
    $build = runCmd(['bash', $root . '/tools/build.sh'], $root);
    assertSame(0, $build['code'], "tools/build.sh failed: {$build['stderr']} {$build['stdout']}");

    $tarball = $root . '/dist/openpanel-converter-studio-1.0.1.tar.gz';
    assertTrue(is_file($tarball), 'built tarball exists');

    $list = runCmd(['tar', '-tzf', $tarball]);
    assertSame(0, $list['code'], 'tar -tzf succeeded');
    $entries = array_values(array_filter(explode("\n", trim($list['stdout']))));

    $required = [
        'converter-studio/readme.txt',
        'converter-studio/actions.json',
        'converter-studio/LICENSE',
        'converter-studio/README.md',
        'converter-studio/scripts/converter_cli.php',
        'converter-studio/templates/index.html',
        'converter-studio/templates/settings.html',
        'converter-studio/static/icon.svg',
        'converter-studio/static/app.js',
    ];
    foreach ($required as $req) {
        assertTrue(in_array($req, $entries, true), "tarball includes {$req}");
    }

    foreach ($entries as $entry) {
        assertTrue(!str_contains($entry, 'SUBMISSION.md'), 'tarball excludes SUBMISSION.md');
        assertTrue(!str_contains($entry, 'plugins-entry.yml'), 'tarball excludes plugins-entry.yml');
        assertTrue(!str_contains($entry, '/tests/'), 'tarball excludes tests/');
        assertTrue(!str_contains($entry, '/tools/'), 'tarball excludes tools/');
        assertTrue(!str_contains($entry, '/.github/'), 'tarball excludes .github/');
    }
});

echo "\nOpenPanel test summary: {$passed} passed, {$failed} failed.\n";
exit($failed === 0 ? 0 : 1);

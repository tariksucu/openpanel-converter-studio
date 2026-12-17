#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Converter Studio CLI backend for OpenPanel plugins (v2.0.35+).
 *
 * Executed inside the user's isolated PHP container via OpenPanel's
 * whitelisted `actions.json` (no shell interpreter). The plugin folder is not
 * mounted in user containers, so tools/build-actions.php inlines this file into
 * actions.json and it runs as `php -r <code> -- <command> ...`.
 *
 * - Standalone MIT PHP 8.1+ client (zero third-party dependencies)
 * - Calls the public Converter Studio REST API (https://converter.studio/developers)
 * - Sends `X-Converter-Studio-Client: openpanel/1.0.0` on every API request
 * - Strictly confined to `/var/www/html` (with component-by-component lstat symlink checks)
 * - Zero database connections or credentials
 * - Stores user API configuration with 0600 permissions in /var/www/html/.converter-studio,
 *   which is never a document root in OpenPanel and survives container recreation
 */

namespace ConverterStudio\OpenPanel;

use RuntimeException;

final class CliException extends RuntimeException
{
    /**
     * @param array<string, mixed> $extra
     */
    public function __construct(
        string $message,
        public readonly string $errorCode = 'error',
        public readonly int $httpStatus = 0,
        public readonly int $exitCode = 1,
        public readonly array $extra = [],
    ) {
        parent::__construct($message, $httpStatus);
    }
}

final class OpenPanelConverterCli
{
    public const DEFAULT_BASE_URL = 'https://converter.studio/api';
    public const CLIENT_HEADER_NAME = 'X-Converter-Studio-Client';
    public const CLIENT_HEADER_VALUE = 'openpanel/1.0.0';
    public const DEFAULT_ROOT = '/var/www/html';
    public const DEFAULT_MAX_CREDITS = 20;
    public const DEFAULT_MAX_FILE_BYTES = 99614720; // 95 MB
    // OpenPanel refuses /var/www/html itself as a docroot, so this folder is never web-served and lives on the persistent volume
    public const CONFIG_DIR_NAME = '.converter-studio';

    /** Extensions unconditionally blocked from being written inside /var/www/html. */
    private const BLOCKED_WEBROOT_EXTENSIONS = [
        'php', 'phtml', 'phar', 'php3', 'php4', 'php5', 'php7', 'php8', 'phps',
        'htaccess', 'htpasswd', 'sh', 'bash', 'zsh', 'cgi', 'pl', 'py', 'rb',
        'jsp', 'asp', 'aspx', 'env', 'ini', 'conf', 'key', 'pem', 'p12',
    ];

    /** Options never allowed in query strings. */
    private const FORBIDDEN_QUERY_OPTIONS = ['password', 'token', 'apikey', 'api_key'];

    public readonly string $rootDir;
    public readonly string $configDir;
    private readonly bool $forceStreamTransport;

    public function __construct(?string $rootDir = null, ?string $configDir = null, bool $forceStreamTransport = false)
    {
        $rawRoot = $rootDir ?? (getenv('CONVERTER_STUDIO_ROOT') ?: self::DEFAULT_ROOT);
        $resolvedRoot = realpath($rawRoot);
        if ($resolvedRoot === false || !is_dir($resolvedRoot) || $resolvedRoot === '/') {
            throw new CliException('Configured web root directory does not exist or is invalid.', 'invalidRoot');
        }
        $this->rootDir = rtrim($resolvedRoot, '/');
        $this->configDir = $this->resolveSafeConfigDir($configDir);
        $this->forceStreamTransport = $forceStreamTransport || getenv('CONVERTER_STUDIO_FORCE_STREAM') === '1';
    }

    /**
     * @param list<string> $argv
     * @return array<string, mixed>
     */
    public function dispatch(array $argv): array
    {
        $command = $argv[1] ?? '';
        $opts = self::parseOptions(array_slice($argv, 2));

        return match ($command) {
            'list_formats' => $this->cmdListFormats($opts),
            'account_status' => $this->cmdAccountStatus(),
            'list_files' => $this->cmdListFiles($opts),
            'convert_file' => $this->cmdConvertFile($opts),
            'confirm_conversion' => $this->cmdConfirmConversion($opts),
            'save_settings' => $this->cmdSaveSettings($opts),
            'get_settings' => $this->cmdGetSettings(),
            default => throw new CliException(
                'Unknown command. Supported commands: list_formats, account_status, list_files, convert_file, confirm_conversion, save_settings, get_settings.',
                'invalidCommand',
                400
            ),
        };
    }

    /**
     * Validates API base URL: requires https:// for remote hosts; permits plain http://
     * strictly for local testing on 127.0.0.1, localhost, or ::1.
     */
    public static function validateBaseUrl(string $url): string
    {
        $trimmed = rtrim(trim($url), '/');
        if ($trimmed === '' || preg_match('/[\x00-\x1F\x7F\s]/', $trimmed) === 1) {
            throw new CliException('API base URL is empty or contains invalid characters.', 'invalidBaseUrl', 400);
        }

        $parts = parse_url($trimmed);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            throw new CliException('API base URL must include scheme and host.', 'invalidBaseUrl', 400);
        }
        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            throw new CliException('API base URL must not contain credentials, query strings, or fragments.', 'invalidBaseUrl', 400);
        }

        $scheme = strtolower($parts['scheme']);
        $host = strtolower(trim($parts['host'], '[]'));
        if ($scheme === 'https') {
            return $trimmed;
        }
        if ($scheme === 'http' && in_array($host, ['127.0.0.1', 'localhost', '::1'], true)) {
            return $trimmed;
        }

        throw new CliException(
            'API base URL must use https:// (plain http:// is allowed only for 127.0.0.1 or localhost testing).',
            'insecureBaseUrl',
            400
        );
    }

    /**
     * @param array<string, string> $opts
     * @return array<string, mixed>
     */
    private function cmdListFormats(array $opts): array
    {
        $cfg = $this->loadConfig();
        $from = strtolower(ltrim(trim($opts['from'] ?? ''), '.'));
        $query = [];
        if ($from !== '') {
            if (preg_match('/^[a-z0-9]{1,16}$/', $from) !== 1) {
                throw new CliException('Invalid source format filter.', 'invalidRequest', 400);
            }
            $query['from'] = $from;
        }

        $res = $this->apiJsonRequest('GET', $cfg['base_url'], '/v1/formats', $query, $cfg['api_key'], requireAuth: false);
        return [
            'ok' => true,
            'formats' => is_array($res['formats'] ?? null) ? array_values($res['formats']) : [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function cmdAccountStatus(): array
    {
        $cfg = $this->loadConfig();
        if ($cfg['api_key'] === '') {
            throw new CliException(
                'Converter Studio API key is not configured. Open API Settings and add a key from https://converter.studio/account#api-keys.',
                'missingApiKey',
                401
            );
        }
        $account = $this->apiJsonRequest('GET', $cfg['base_url'], '/v1/account', [], $cfg['api_key'], requireAuth: true);
        return [
            'ok' => true,
            'account' => $account,
            'settings' => [
                'base_url' => $cfg['base_url'],
                'max_credits' => $cfg['max_credits'],
                'default_output_dir' => $cfg['default_output_dir'],
                'api_key_masked' => self::maskApiKey($cfg['api_key']),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function cmdGetSettings(): array
    {
        $cfg = $this->loadConfig();
        return [
            'ok' => true,
            'settings' => [
                'base_url' => $cfg['base_url'],
                'max_credits' => $cfg['max_credits'],
                'default_output_dir' => $cfg['default_output_dir'],
                'has_api_key' => $cfg['api_key'] !== '',
                'api_key_masked' => self::maskApiKey($cfg['api_key']),
            ],
        ];
    }

    /**
     * @param array<string, string> $opts
     * @return array<string, mixed>
     */
    private function cmdSaveSettings(array $opts): array
    {
        $cfg = $this->loadConfig();

        if (isset($opts['api-key']) && trim($opts['api-key']) !== '') {
            $key = trim($opts['api-key']);
            if (preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{7,127}$/', $key) !== 1) {
                throw new CliException('API key format is invalid.', 'invalidApiKeyFormat', 400);
            }
            $cfg['api_key'] = $key;
        }
        if (($opts['clear-api-key'] ?? '') === 'true') {
            $cfg['api_key'] = '';
        }

        if (isset($opts['base-url']) && trim($opts['base-url']) !== '') {
            $cfg['base_url'] = self::validateBaseUrl($opts['base-url']);
        }

        if (isset($opts['max-credits']) && trim($opts['max-credits']) !== '') {
            if (preg_match('/^[0-9]{1,6}$/', trim($opts['max-credits'])) !== 1) {
                throw new CliException('max-credits must be a non-negative integer.', 'invalidRequest', 400);
            }
            $cfg['max_credits'] = max(0, min(100000, (int) $opts['max-credits']));
        }

        if (isset($opts['default-output-dir'])) {
            $dir = trim($opts['default-output-dir'], "/ \t\n\r");
            if ($dir !== '') {
                $this->parseConfinedSegments($dir);
                $cfg['default_output_dir'] = $dir;
            }
        }

        $this->saveConfig($cfg);

        return [
            'ok' => true,
            'settings' => [
                'base_url' => $cfg['base_url'],
                'max_credits' => $cfg['max_credits'],
                'default_output_dir' => $cfg['default_output_dir'],
                'has_api_key' => $cfg['api_key'] !== '',
                'api_key_masked' => self::maskApiKey($cfg['api_key']),
            ],
        ];
    }

    /**
     * @param array<string, string> $opts
     * @return array<string, mixed>
     */
    private function cmdListFiles(array $opts): array
    {
        $subdir = trim($opts['subdir'] ?? '');
        $resolved = $this->resolveExistingDir($subdir);
        $relDir = ltrim(substr($resolved, strlen($this->rootDir)), '/');

        $raw = @scandir($resolved);
        if (!is_array($raw)) {
            throw new CliException('Could not list files in directory.', 'filesystemError', 500);
        }

        $entries = [];
        foreach ($raw as $name) {
            if ($name === '.' || $name === '..' || str_starts_with($name, '.')) {
                continue;
            }
            $full = $resolved . '/' . $name;
            $stat = @lstat($full);
            if ($stat === false) {
                continue;
            }
            $type = $stat['mode'] & 0170000;
            // Skip symlinks entirely in listing so users never see escaping targets
            if ($type === 0120000) {
                continue;
            }
            if ($type !== 0040000 && $type !== 0100000) {
                continue;
            }
            $isDir = ($type === 0040000);
            $entries[] = [
                'name' => $name,
                'path' => $relDir !== '' ? $relDir . '/' . $name : $name,
                'type' => $isDir ? 'dir' : 'file',
                'size' => $isDir ? 0 : (int) ($stat['size'] ?? 0),
                'mtime' => (int) ($stat['mtime'] ?? 0),
            ];
        }

        usort($entries, static function (array $a, array $b): int {
            if ($a['type'] !== $b['type']) {
                return $a['type'] === 'dir' ? -1 : 1;
            }
            return strcasecmp($a['name'], $b['name']);
        });

        return [
            'ok' => true,
            'subdir' => $relDir,
            'entries' => $entries,
        ];
    }

    /**
     * @param array<string, string> $opts
     * @return array<string, mixed>
     */
    private function cmdConvertFile(array $opts): array
    {
        $cfg = $this->loadConfig();
        if ($cfg['api_key'] === '') {
            throw new CliException(
                'Converter Studio API key is not configured. Save your API key in API Settings first.',
                'missingApiKey',
                401
            );
        }

        $inputRel = trim($opts['input'] ?? '');
        $to = strtolower(ltrim(trim($opts['to'] ?? ''), '.'));
        if ($inputRel === '' || preg_match('/^[a-z0-9]{1,16}$/', $to) !== 1) {
            throw new CliException('Both --input and valid --to format are required.', 'invalidRequest', 400);
        }

        $inputPath = $this->resolveExistingFile($inputRel);
        $size = filesize($inputPath);
        if ($size === false || $size <= 0) {
            throw new CliException('Input file is empty or unreadable.', 'localFileError', 400);
        }
        if ($size > self::DEFAULT_MAX_FILE_BYTES) {
            throw new CliException('Input file exceeds 95 MB single-request upload limit.', 'fileTooLarge', 413);
        }

        $maxCredits = isset($opts['max-credits']) && trim($opts['max-credits']) !== ''
            ? max(0, min(100000, (int) $opts['max-credits']))
            : $cfg['max_credits'];

        $outputDir = trim($opts['output-dir'] ?? '');
        if ($outputDir === '') {
            $outputDir = $cfg['default_output_dir'];
        }
        $overwrite = strtolower(trim($opts['overwrite'] ?? 'false')) === 'true';
        $waitSec = isset($opts['wait']) && is_numeric($opts['wait']) ? max(0, min(60, (int) $opts['wait'])) : 10;

        $inputName = basename($inputPath);
        $stem = pathinfo($inputName, PATHINFO_FILENAME);
        $plannedName = self::sanitizeFileName($opts['output-name'] ?? null, $stem, $to);
        $plannedRel = trim($outputDir, '/') !== '' ? trim($outputDir, '/') . '/' . $plannedName : $plannedName;

        // Pre-flight output confinement, extension block, and overwrite check BEFORE spending credits
        $plannedTarget = $this->prepareOutputPath($plannedRel, $overwrite);

        $query = [
            'to' => $to,
            'fileName' => $inputName,
            'maxCredits' => (string) $maxCredits,
        ];

        $quality = trim($opts['quality'] ?? '');
        if ($quality !== '') {
            $query['quality'] = $quality;
        }
        $compression = trim($opts['compression'] ?? '');
        if ($compression !== '') {
            $query['compression'] = $compression;
        }
        if (strtolower(trim($opts['ocr'] ?? 'false')) === 'true') {
            $query['ocr'] = 'true';
        }
        $ocrLang = trim($opts['ocr-language'] ?? '');
        if ($ocrLang !== '') {
            $query['ocrLanguage'] = $ocrLang;
        }

        foreach (array_keys($query) as $qKey) {
            if (in_array(strtolower($qKey), self::FORBIDDEN_QUERY_OPTIONS, true)) {
                throw new CliException('Secret options are not allowed in query parameters.', 'invalidRequest', 400);
            }
        }

        $convertUrl = $cfg['base_url'] . '/v1/convert?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        $headers = [
            self::CLIENT_HEADER_NAME => self::CLIENT_HEADER_VALUE,
            'Authorization' => 'Bearer ' . $cfg['api_key'],
            'Content-Type' => 'application/octet-stream',
            'Accept' => 'application/json',
            'Idempotency-Key' => 'cvs-op-' . bin2hex(random_bytes(16)),
        ];

        $startRes = $this->uploadBinary('POST', $convertUrl, $headers, $inputPath, 120);
        if (!in_array($startRes['status'], [200, 201, 202], true)) {
            $this->throwApiHttpError($startRes['status'], $startRes['body'], $startRes['headers'], $plannedTarget['relativePath']);
        }

        $startJson = json_decode($startRes['body'], true);
        $conversionId = is_array($startJson) && is_string($startJson['id'] ?? null) ? $startJson['id'] : '';
        if ($conversionId === '' || preg_match('/^[A-Za-z0-9_-]{4,128}$/', $conversionId) !== 1) {
            throw new CliException('API did not return a valid conversion ID.', 'invalidResponse', 502);
        }

        return $this->pollAndCommit(
            baseUrl: $cfg['base_url'],
            apiKey: $cfg['api_key'],
            conversionId: $conversionId,
            plannedTarget: $plannedTarget,
            plannedRel: $plannedRel,
            outputDir: trim($outputDir, '/'),
            stem: $stem,
            targetExt: $to,
            explicitOutputName: !empty($opts['output-name']),
            overwrite: $overwrite,
            waitSec: $waitSec,
            locationHeader: $startRes['headers']['location'] ?? null,
            inputRel: ltrim(substr($inputPath, strlen($this->rootDir)), '/')
        );
    }

    /**
     * @param array<string, string> $opts
     * @return array<string, mixed>
     */
    private function cmdConfirmConversion(array $opts): array
    {
        $cfg = $this->loadConfig();
        if ($cfg['api_key'] === '') {
            throw new CliException('Converter Studio API key is not configured.', 'missingApiKey', 401);
        }

        $conversionId = trim($opts['id'] ?? '');
        $outputRel = trim($opts['output'] ?? '');
        $overwrite = strtolower(trim($opts['overwrite'] ?? 'false')) === 'true';
        $waitSec = isset($opts['wait']) && is_numeric($opts['wait']) ? max(0, min(60, (int) $opts['wait'])) : 10;

        if (preg_match('/^[A-Za-z0-9_-]{4,128}$/', $conversionId) !== 1 || $outputRel === '') {
            throw new CliException('Valid --id and --output are required.', 'invalidRequest', 400);
        }

        $target = $this->prepareOutputPath($outputRel, $overwrite);
        $this->apiJsonRequest('POST', $cfg['base_url'], '/v1/conversions/' . rawurlencode($conversionId) . '/confirm', [], $cfg['api_key'], requireAuth: true);

        return $this->pollAndCommit(
            baseUrl: $cfg['base_url'],
            apiKey: $cfg['api_key'],
            conversionId: $conversionId,
            plannedTarget: $target,
            plannedRel: $outputRel,
            outputDir: dirname($outputRel) === '.' ? '' : dirname($outputRel),
            stem: pathinfo(basename($outputRel), PATHINFO_FILENAME),
            targetExt: pathinfo(basename($outputRel), PATHINFO_EXTENSION) ?: 'bin',
            explicitOutputName: true,
            overwrite: $overwrite,
            waitSec: $waitSec,
            locationHeader: null,
            inputRel: null
        );
    }

    /**
     * @param array{path: string, dir: string, relativePath: string} $plannedTarget
     * @return array<string, mixed>
     */
    private function pollAndCommit(
        string $baseUrl,
        string $apiKey,
        string $conversionId,
        array $plannedTarget,
        string $plannedRel,
        string $outputDir,
        string $stem,
        string $targetExt,
        bool $explicitOutputName,
        bool $overwrite,
        int $waitSec,
        ?string $locationHeader,
        ?string $inputRel,
    ): array {
        $tempPath = $this->createTempFile($plannedTarget['dir']);
        $pollBase = $this->resolveSafeResultUrl($baseUrl, $conversionId, $locationHeader);
        $pollUrl = $this->withWaitQuery($pollBase, $waitSec);
        $deadline = microtime(true) + 280.0;

        $headers = [
            self::CLIENT_HEADER_NAME => self::CLIENT_HEADER_VALUE,
            'Authorization' => 'Bearer ' . $apiKey,
            'Accept' => '*/*',
        ];

        try {
            while (true) {
                $res = $this->downloadToFile('GET', $pollUrl, $headers, $tempPath, max(60, $waitSec + 30));
                if ($res['status'] === 200) {
                    $finalTarget = $plannedTarget;
                    $serverName = !empty($res['headers']['x-output-name'])
                        ? rawurldecode($res['headers']['x-output-name'])
                        : null;

                    if (!$explicitOutputName && $serverName !== null && $serverName !== '') {
                        $safeName = self::sanitizeFileName($serverName, $stem, $targetExt);
                        $candidateRel = $outputDir !== '' ? $outputDir . '/' . $safeName : $safeName;
                        if ($candidateRel !== $plannedRel) {
                            $finalTarget = $this->prepareOutputPath($candidateRel, $overwrite);
                        }
                    }

                    $this->commitTempFile($tempPath, $finalTarget['path'], $overwrite);
                    $credits = isset($res['headers']['x-credits']) && is_numeric($res['headers']['x-credits'])
                        ? (int) $res['headers']['x-credits']
                        : 0;

                    return [
                        'ok' => true,
                        'conversionId' => $res['headers']['x-conversion-id'] ?? $conversionId,
                        'input' => $inputRel,
                        'output' => $finalTarget['relativePath'],
                        'bytes' => $res['bytes'],
                        'credits' => $credits,
                        'contentType' => $res['headers']['content-type'] ?? 'application/octet-stream',
                    ];
                }

                if ($res['status'] === 202) {
                    $remaining = $deadline - microtime(true);
                    if ($remaining <= 0) {
                        throw new CliException('Timed out waiting for conversion result.', 'conversionTimeout', 504);
                    }
                    if (!empty($res['headers']['location'])) {
                        $pollBase = $this->resolveSafeResultUrl($baseUrl, $conversionId, $res['headers']['location']);
                        $pollUrl = $this->withWaitQuery($pollBase, $waitSec);
                    }
                    $retryAfter = isset($res['headers']['retry-after']) && is_numeric($res['headers']['retry-after'])
                        ? max(0, min(10, (int) $res['headers']['retry-after']))
                        : 2;
                    if ($retryAfter > 0) {
                        usleep($retryAfter * 1_000_000);
                    }
                    continue;
                }

                $this->throwApiHttpError($res['status'], $res['errorBody'], $res['headers'], $plannedTarget['relativePath']);
            }
        } catch (\Throwable $e) {
            if (is_file($tempPath)) {
                @unlink($tempPath);
            }
            throw $e;
        }
    }

    // -----------------------------------------------------------------------
    // Path Confinement (strict /var/www/html sandbox)
    // -----------------------------------------------------------------------

    /**
     * @return list<string>
     */
    private function parseConfinedSegments(string $rawPath): array
    {
        if (str_contains($rawPath, "\0") || preg_match('/[\x00-\x1F\x7F]/', $rawPath) === 1) {
            throw new CliException('Path contains disallowed control characters.', 'pathViolation', 400);
        }
        if (str_contains($rawPath, '\\')) {
            throw new CliException('Backslashes are not allowed in file paths.', 'pathViolation', 400);
        }

        $trimmed = trim($rawPath);
        if ($trimmed === '') {
            return [];
        }

        if (str_starts_with($trimmed, '/')) {
            if ($trimmed === $this->rootDir || $trimmed === $this->rootDir . '/') {
                return [];
            }
            if (!str_starts_with($trimmed, $this->rootDir . '/')) {
                throw new CliException('Path escapes /var/www/html root.', 'pathViolation', 400);
            }
            $trimmed = substr($trimmed, strlen($this->rootDir) + 1);
        }

        $segments = [];
        foreach (explode('/', $trimmed) as $seg) {
            if ($seg === '' || $seg === '.') {
                continue;
            }
            if ($seg === '..') {
                throw new CliException('Path traversal ("..") is strictly forbidden.', 'pathViolation', 400);
            }
            if (str_starts_with($seg, '.')) {
                throw new CliException('Access to hidden dotfiles/dot-directories is forbidden.', 'pathViolation', 400);
            }
            $segments[] = $seg;
        }

        return $segments;
    }

    private function resolveExistingFile(string $relPath): string
    {
        $segments = $this->parseConfinedSegments($relPath);
        if ($segments === []) {
            throw new CliException('Input file path cannot be empty.', 'pathViolation', 400);
        }

        $current = $this->rootDir;
        foreach ($segments as $seg) {
            $next = $current . '/' . $seg;
            $stat = @lstat($next);
            if ($stat === false) {
                throw new CliException(sprintf('File or directory "%s" does not exist.', $seg), 'notFound', 404);
            }
            if (($stat['mode'] & 0170000) === 0120000) {
                throw new CliException('Symlinks are not permitted inside confined OpenPanel file operations.', 'symlinkBlocked', 400);
            }
            $current = $next;
        }

        $resolved = realpath($current);
        if ($resolved === false || !$this->isInsideRoot($resolved) || !is_file($resolved) || !is_readable($resolved)) {
            throw new CliException('Input path is not a readable file inside /var/www/html.', 'pathViolation', 400);
        }
        return $resolved;
    }

    private function resolveExistingDir(string $relPath): string
    {
        $segments = $this->parseConfinedSegments($relPath);
        $current = $this->rootDir;
        foreach ($segments as $seg) {
            $next = $current . '/' . $seg;
            $stat = @lstat($next);
            if ($stat === false) {
                throw new CliException(sprintf('Directory "%s" does not exist.', $seg), 'notFound', 404);
            }
            if (($stat['mode'] & 0170000) === 0120000) {
                throw new CliException('Symlinks are not permitted inside confined OpenPanel directories.', 'symlinkBlocked', 400);
            }
            if (($stat['mode'] & 0170000) !== 0040000) {
                throw new CliException(sprintf('"%s" is not a directory.', $seg), 'pathViolation', 400);
            }
            $current = $next;
        }

        $resolved = realpath($current);
        if ($resolved === false || !$this->isInsideRoot($resolved) || !is_dir($resolved)) {
            throw new CliException('Directory escapes /var/www/html.', 'pathViolation', 400);
        }
        return $resolved;
    }

    /**
     * @return array{path: string, dir: string, relativePath: string}
     */
    private function prepareOutputPath(string $relPath, bool $overwrite): array
    {
        $segments = $this->parseConfinedSegments($relPath);
        if ($segments === []) {
            throw new CliException('Output path cannot be empty.', 'pathViolation', 400);
        }

        $fileName = array_pop($segments);
        $ext = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
        if ($ext === '' || in_array($ext, self::BLOCKED_WEBROOT_EXTENSIONS, true)) {
            throw new CliException(
                sprintf('Writing ".%s" files inside /var/www/html is blocked for security.', $ext),
                'blockedExtension',
                400
            );
        }

        $current = $this->rootDir;
        foreach ($segments as $seg) {
            $next = $current . '/' . $seg;
            $stat = @lstat($next);
            if ($stat === false) {
                if (!@mkdir($next, 0750) && !is_dir($next)) {
                    throw new CliException(sprintf('Could not create output directory "%s".', $seg), 'filesystemError', 500);
                }
                $stat = @lstat($next);
                if ($stat === false) {
                    throw new CliException('Failed to stat created directory.', 'filesystemError', 500);
                }
            }
            $type = $stat['mode'] & 0170000;
            if ($type === 0120000) {
                throw new CliException('Symlink detected in output path; write refused.', 'symlinkBlocked', 400);
            }
            if ($type !== 0040000) {
                throw new CliException(sprintf('Output parent "%s" is not a directory.', $seg), 'pathViolation', 400);
            }
            $current = $next;
        }

        $destPath = $current . '/' . $fileName;
        $leafStat = @lstat($destPath);
        if ($leafStat !== false) {
            if (($leafStat['mode'] & 0170000) === 0120000) {
                throw new CliException('Refusing to write through a symlink destination.', 'symlinkBlocked', 400);
            }
            if (($leafStat['mode'] & 0170000) === 0040000) {
                throw new CliException('Output destination is an existing directory.', 'pathViolation', 400);
            }
            if (!$overwrite) {
                throw new CliException('Output file already exists; enable overwrite to replace it.', 'fileExists', 409);
            }
        }

        return [
            'path' => $destPath,
            'dir' => $current,
            'relativePath' => ltrim(substr($destPath, strlen($this->rootDir)), '/'),
        ];
    }

    private function createTempFile(string $validatedDir): string
    {
        for ($i = 0; $i < 8; $i++) {
            $tmp = $validatedDir . '/.converter-studio.tmp.' . bin2hex(random_bytes(12));
            $fp = @fopen($tmp, 'xb');
            if ($fp !== false) {
                fclose($fp);
                @chmod($tmp, 0600);
                return $tmp;
            }
        }
        throw new CliException('Failed to allocate temporary download file.', 'filesystemError', 500);
    }

    private function commitTempFile(string $tempPath, string $destPath, bool $overwrite): void
    {
        $leafStat = @lstat($destPath);
        if ($leafStat !== false) {
            if (($leafStat['mode'] & 0170000) === 0120000) {
                throw new CliException('Destination became a symlink before commit.', 'symlinkBlocked', 400);
            }
            if (!$overwrite) {
                throw new CliException('Output file already exists; refusing silent overwrite.', 'fileExists', 409);
            }
        }

        @chmod($tempPath, 0640);
        if (!$overwrite) {
            if (@link($tempPath, $destPath)) {
                @unlink($tempPath);
                return;
            }
            if (@lstat($destPath) !== false) {
                throw new CliException('Output file already exists; refusing silent overwrite.', 'fileExists', 409);
            }
        }

        if (!@rename($tempPath, $destPath)) {
            throw new CliException('Atomic file commit failed.', 'filesystemError', 500);
        }
    }

    private function isInsideRoot(string $absPath): bool
    {
        $norm = rtrim($absPath, '/');
        return $norm === $this->rootDir || str_starts_with($norm, $this->rootDir . '/');
    }

    // -----------------------------------------------------------------------
    // 0600 Config Storage Strictly Outside /var/www/html
    // -----------------------------------------------------------------------

    private function resolveSafeConfigDir(?string $override): string
    {
        $dedicated = $this->rootDir . '/' . self::CONFIG_DIR_NAME;
        $candidates = [];
        if ($override !== null && trim($override) !== '') {
            $candidates[] = trim($override);
        }
        $envCfg = getenv('CONVERTER_STUDIO_CONFIG_DIR');
        if (is_string($envCfg) && trim($envCfg) !== '') {
            $candidates[] = trim($envCfg);
        }
        $candidates[] = $dedicated;

        foreach ($candidates as $cand) {
            $norm = rtrim($cand, '/');
            if ($norm === '' || str_contains($norm, '..') || str_contains($norm, "\0")) {
                continue;
            }
            // only the dedicated dot folder is allowed under the web root, nothing a docroot could point at
            if ($norm !== $dedicated && ($norm === $this->rootDir || str_starts_with($norm, $this->rootDir . '/'))) {
                throw new CliException('Refusing to store API config inside /var/www/html outside of ' . self::CONFIG_DIR_NAME . '.', 'insecureConfigDir', 400);
            }
            return $norm;
        }

        throw new CliException('Could not determine a safe configuration directory.', 'insecureConfigDir', 500);
    }

    /**
     * @return array{api_key: string, base_url: string, max_credits: int, default_output_dir: string}
     */
    private function loadConfig(): array
    {
        $cfg = [
            'api_key' => '',
            'base_url' => self::DEFAULT_BASE_URL,
            'max_credits' => self::DEFAULT_MAX_CREDITS,
            'default_output_dir' => 'converted',
        ];

        $file = $this->configDir . '/config.json';
        if (is_file($file) && is_readable($file)) {
            $raw = @file_get_contents($file);
            $decoded = is_string($raw) ? json_decode($raw, true) : null;
            if (is_array($decoded)) {
                if (is_string($decoded['api_key'] ?? null)) {
                    $cfg['api_key'] = trim($decoded['api_key']);
                }
                if (is_string($decoded['base_url'] ?? null) && trim($decoded['base_url']) !== '') {
                    try {
                        $cfg['base_url'] = self::validateBaseUrl($decoded['base_url']);
                    } catch (CliException) {
                        // Fall back to safe HTTPS default
                    }
                }
                if (isset($decoded['max_credits']) && is_numeric($decoded['max_credits'])) {
                    $cfg['max_credits'] = max(0, min(100000, (int) $decoded['max_credits']));
                }
                if (is_string($decoded['default_output_dir'] ?? null) && trim($decoded['default_output_dir']) !== '') {
                    $cfg['default_output_dir'] = trim($decoded['default_output_dir'], '/');
                }
            }
        }

        $envKey = getenv('CONVERTER_STUDIO_API_KEY');
        if ($cfg['api_key'] === '' && is_string($envKey) && trim($envKey) !== '') {
            $cfg['api_key'] = trim($envKey);
        }
        $envUrl = getenv('CONVERTER_STUDIO_BASE_URL');
        if (is_string($envUrl) && trim($envUrl) !== '') {
            $cfg['base_url'] = self::validateBaseUrl($envUrl);
        }

        return $cfg;
    }

    /**
     * @param array{api_key: string, base_url: string, max_credits: int, default_output_dir: string} $cfg
     */
    private function saveConfig(array $cfg): void
    {
        if (!is_dir($this->configDir)) {
            if (!@mkdir($this->configDir, 0700, true) && !is_dir($this->configDir)) {
                throw new CliException('Could not create config directory.', 'filesystemError', 500);
            }
        }
        @chmod($this->configDir, 0700);

        $realCfg = realpath($this->configDir);
        $dedicated = $this->rootDir . '/' . self::CONFIG_DIR_NAME;
        if ($realCfg === false || ($realCfg !== $dedicated && $this->isInsideRoot($realCfg))) {
            throw new CliException('Refusing to save API config inside webroot.', 'insecureConfigDir', 400);
        }
        $cfgStat = @lstat($this->configDir);
        if ($cfgStat === false || ($cfgStat['mode'] & 0170000) !== 0040000) {
            throw new CliException('Config directory must be a real directory, not a symlink.', 'insecureConfigDir', 400);
        }

        $dest = $realCfg . '/config.json';
        $tmp = $realCfg . '/.config.json.tmp.' . bin2hex(random_bytes(8));
        $fp = @fopen($tmp, 'xb');
        if ($fp === false) {
            throw new CliException('Failed to create temporary config file.', 'filesystemError', 500);
        }
        try {
            @chmod($tmp, 0600);
            $json = json_encode($cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
            if (fwrite($fp, $json) === false) {
                throw new CliException('Failed to write config file.', 'filesystemError', 500);
            }
            fflush($fp);
        } finally {
            fclose($fp);
        }

        if (!@rename($tmp, $dest)) {
            @unlink($tmp);
            throw new CliException('Failed to commit config file.', 'filesystemError', 500);
        }
        @chmod($dest, 0600);
    }

    // -----------------------------------------------------------------------
    // HTTP Transport (cURL + Pure PHP Stream Fallback)
    // -----------------------------------------------------------------------

    /**
     * @param array<string, string> $query
     * @return array<string, mixed>
     */
    private function apiJsonRequest(
        string $method,
        string $baseUrl,
        string $path,
        array $query,
        string $apiKey,
        bool $requireAuth,
    ): array {
        $url = $baseUrl . $path;
        if ($query !== []) {
            $url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }
        $headers = [
            self::CLIENT_HEADER_NAME => self::CLIENT_HEADER_VALUE,
            'Accept' => 'application/json',
        ];
        if ($apiKey !== '' && ($requireAuth || $apiKey !== '')) {
            $headers['Authorization'] = 'Bearer ' . $apiKey;
        }

        $res = $this->useCurl()
            ? $this->curlRequest($method, $url, $headers, null, 30)
            : $this->streamRequest($method, $url, $headers, null, 30);

        if ($res['status'] < 200 || $res['status'] >= 300) {
            $this->throwApiHttpError($res['status'], $res['body'], $res['headers']);
        }

        $decoded = json_decode($res['body'], true);
        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: int, body: string, headers: array<string, string>}
     */
    private function uploadBinary(string $method, string $url, array $headers, string $filePath, int $timeout): array
    {
        $size = filesize($filePath);
        if ($size === false) {
            throw new CliException('Could not determine input file size.', 'localFileError', 400);
        }

        if ($this->useCurl()) {
            $fp = fopen($filePath, 'rb');
            if ($fp === false) {
                throw new CliException('Could not open input file for upload.', 'localFileError', 400);
            }
            $ch = curl_init($url);
            if ($ch === false) {
                fclose($fp);
                throw new CliException('Failed to initialize cURL.', 'networkError', 0);
            }
            $respHeaders = [];
            try {
                $headers['Content-Length'] = (string) $size;
                $lines = self::formatHeaders($headers);
                $lines[] = 'Expect:';
                curl_setopt_array($ch, [
                    CURLOPT_UPLOAD => true,
                    CURLOPT_CUSTOMREQUEST => $method,
                    CURLOPT_INFILE => $fp,
                    CURLOPT_INFILESIZE => $size,
                    CURLOPT_HTTPHEADER => $lines,
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_FOLLOWLOCATION => false,
                    CURLOPT_CONNECTTIMEOUT => 15,
                    CURLOPT_TIMEOUT => $timeout,
                    CURLOPT_SSL_VERIFYPEER => true,
                    CURLOPT_SSL_VERIFYHOST => 2,
                    CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                    CURLOPT_HEADERFUNCTION => static function ($c, string $line) use (&$respHeaders): int {
                        $len = strlen($line);
                        $parts = explode(':', $line, 2);
                        if (count($parts) === 2) {
                            $respHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                        }
                        return $len;
                    },
                ]);
                $body = curl_exec($ch);
                if ($body === false) {
                    throw new CliException('Upload failed: ' . curl_error($ch), 'networkError', 0);
                }
                return [
                    'status' => (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE),
                    'body' => is_string($body) ? $body : '',
                    'headers' => $respHeaders,
                ];
            } finally {
                curl_close($ch);
                fclose($fp);
            }
        }

        $bytes = file_get_contents($filePath);
        if ($bytes === false) {
            throw new CliException('Could not read input file.', 'localFileError', 400);
        }
        return $this->streamRequest($method, $url, $headers, $bytes, $timeout);
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: int, headers: array<string, string>, bytes: int, errorBody: string}
     */
    private function downloadToFile(
        string $method,
        string $url,
        array $headers,
        string $destTempPath,
        int $timeout,
    ): array {
        if ($this->useCurl()) {
            $ch = curl_init($url);
            if ($ch === false) {
                throw new CliException('Failed to initialize cURL download.', 'networkError', 0);
            }
            $respHeaders = [];
            $status = 0;
            $fp = null;
            $written = 0;
            $errBody = '';
            try {
                $lines = self::formatHeaders($headers);
                $lines[] = 'Expect:';
                curl_setopt_array($ch, [
                    CURLOPT_CUSTOMREQUEST => $method,
                    CURLOPT_HTTPHEADER => $lines,
                    CURLOPT_FOLLOWLOCATION => false,
                    CURLOPT_CONNECTTIMEOUT => 15,
                    CURLOPT_TIMEOUT => $timeout,
                    CURLOPT_SSL_VERIFYPEER => true,
                    CURLOPT_SSL_VERIFYHOST => 2,
                    CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                    CURLOPT_HEADERFUNCTION => static function ($c, string $line) use (&$respHeaders, &$status): int {
                        $len = strlen($line);
                        if (preg_match('#^HTTP/\d(?:\.\d)?\s+(\d\d\d)#i', $line, $m) === 1) {
                            $status = (int) $m[1];
                            $respHeaders = [];
                            return $len;
                        }
                        $parts = explode(':', $line, 2);
                        if (count($parts) === 2) {
                            $respHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                        }
                        return $len;
                    },
                    CURLOPT_WRITEFUNCTION => static function ($c, string $chunk) use (
                        &$status,
                        &$fp,
                        &$written,
                        &$errBody,
                        $destTempPath
                    ): int {
                        $len = strlen($chunk);
                        if ($status === 200) {
                            if ($fp === null) {
                                $fp = fopen($destTempPath, 'wb');
                                if ($fp === false) {
                                    return 0;
                                }
                                @chmod($destTempPath, 0600);
                            }
                            $n = fwrite($fp, $chunk);
                            if ($n === false) {
                                return 0;
                            }
                            $written += $n;
                            return $n;
                        }
                        if (strlen($errBody) < 262144) {
                            $errBody .= substr($chunk, 0, 262144 - strlen($errBody));
                        }
                        return $len;
                    },
                ]);
                $ok = curl_exec($ch);
                if ($ok === false) {
                    throw new CliException('Download failed: ' . curl_error($ch), 'networkError', 0);
                }
                if ($status === 0) {
                    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
                }
                return [
                    'status' => $status,
                    'headers' => $respHeaders,
                    'bytes' => $written,
                    'errorBody' => $errBody,
                ];
            } finally {
                if (is_resource($fp)) {
                    fclose($fp);
                }
                curl_close($ch);
            }
        }

        $res = $this->streamRequest($method, $url, $headers, null, $timeout);
        if ($res['status'] === 200) {
            $n = file_put_contents($destTempPath, $res['body']);
            if ($n === false) {
                throw new CliException('Failed writing downloaded file.', 'filesystemError', 500);
            }
            @chmod($destTempPath, 0600);
            return [
                'status' => 200,
                'headers' => $res['headers'],
                'bytes' => $n,
                'errorBody' => '',
            ];
        }
        return [
            'status' => $res['status'],
            'headers' => $res['headers'],
            'bytes' => 0,
            'errorBody' => $res['body'],
        ];
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: int, body: string, headers: array<string, string>}
     */
    private function curlRequest(string $method, string $url, array $headers, ?string $body, int $timeout): array
    {
        $ch = curl_init($url);
        if ($ch === false) {
            throw new CliException('Failed to initialize cURL.', 'networkError', 0);
        }
        $respHeaders = [];
        try {
            $lines = self::formatHeaders($headers);
            $lines[] = 'Expect:';
            $opts = [
                CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_HTTPHEADER => $lines,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT => 15,
                CURLOPT_TIMEOUT => $timeout,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                CURLOPT_HEADERFUNCTION => static function ($c, string $line) use (&$respHeaders): int {
                    $len = strlen($line);
                    $parts = explode(':', $line, 2);
                    if (count($parts) === 2) {
                        $respHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                    }
                    return $len;
                },
            ];
            if ($body !== null) {
                $opts[CURLOPT_POSTFIELDS] = $body;
            }
            curl_setopt_array($ch, $opts);
            $res = curl_exec($ch);
            if ($res === false) {
                throw new CliException('HTTP request failed: ' . curl_error($ch), 'networkError', 0);
            }
            return [
                'status' => (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE),
                'body' => is_string($res) ? $res : '',
                'headers' => $respHeaders,
            ];
        } finally {
            curl_close($ch);
        }
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: int, body: string, headers: array<string, string>}
     */
    private function streamRequest(string $method, string $url, array $headers, ?string $body, int $timeout): array
    {
        $http = [
            'method' => $method,
            'header' => implode("\r\n", self::formatHeaders($headers)) . "\r\n",
            'timeout' => $timeout,
            'ignore_errors' => true,
            'follow_location' => 0,
            'protocol_version' => 1.1,
        ];
        if ($body !== null) {
            $http['content'] = $body;
        }
        $ctx = stream_context_create([
            'http' => $http,
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
        ]);
        $err = '';
        set_error_handler(static function (int $no, string $str) use (&$err): bool {
            $err = $str;
            return true;
        });
        try {
            $stream = fopen($url, 'rb', false, $ctx);
        } finally {
            restore_error_handler();
        }
        if ($stream === false) {
            throw new CliException('Stream HTTP request failed: ' . ($err !== '' ? $err : 'connection error'), 'networkError', 0);
        }
        try {
            $meta = stream_get_meta_data($stream);
            $rawHeaders = is_array($meta['wrapper_data'] ?? null) ? $meta['wrapper_data'] : [];
            $content = stream_get_contents($stream);
        } finally {
            fclose($stream);
        }

        $status = 0;
        $respHeaders = [];
        foreach ($rawHeaders as $line) {
            if (!is_string($line)) {
                continue;
            }
            if (preg_match('#^HTTP/\d(?:\.\d)?\s+(\d\d\d)#i', $line, $m) === 1) {
                $status = (int) $m[1];
                $respHeaders = [];
                continue;
            }
            $parts = explode(':', $line, 2);
            if (count($parts) === 2) {
                $respHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
            }
        }
        return [
            'status' => $status,
            'body' => is_string($content) ? $content : '',
            'headers' => $respHeaders,
        ];
    }

    private function useCurl(): bool
    {
        return !$this->forceStreamTransport && function_exists('curl_init');
    }

    private function resolveSafeResultUrl(string $baseUrl, string $conversionId, ?string $location): string
    {
        $canonical = $baseUrl . '/v1/conversions/' . rawurlencode($conversionId) . '/result';
        if ($location === null || trim($location) === '') {
            return $canonical;
        }
        $loc = trim($location);
        $baseParts = parse_url($baseUrl);
        $locParts = parse_url($loc);
        if (!is_array($baseParts) || !is_array($locParts)) {
            return $canonical;
        }
        $sameScheme = strtolower($baseParts['scheme'] ?? '') === strtolower($locParts['scheme'] ?? '');
        $sameHost = strtolower($baseParts['host'] ?? '') === strtolower($locParts['host'] ?? '');
        $basePort = $baseParts['port'] ?? (($baseParts['scheme'] ?? '') === 'https' ? 443 : 80);
        $locPort = $locParts['port'] ?? (($locParts['scheme'] ?? '') === 'https' ? 443 : 80);
        if ($sameScheme && $sameHost && $basePort === $locPort && !isset($locParts['user']) && !isset($locParts['pass'])) {
            return $loc;
        }
        return $canonical;
    }

    private function withWaitQuery(string $url, int $waitSec): string
    {
        $sep = str_contains($url, '?') ? '&' : '?';
        if (preg_match('/([?&])wait=\d+/', $url) === 1) {
            return (string) preg_replace('/([?&])wait=\d+/', '$1wait=' . $waitSec, $url);
        }
        return $url . $sep . 'wait=' . $waitSec;
    }

    /**
     * @param array<string, string> $headers
     */
    private function throwApiHttpError(int $status, string $body, array $headers, ?string $plannedOutput = null): never
    {
        $decoded = json_decode($body, true);
        $errObj = is_array($decoded) && is_array($decoded['error'] ?? null) ? $decoded['error'] : [];
        $conv = is_array($decoded) && is_array($decoded['conversion'] ?? null) ? $decoded['conversion'] : null;

        $code = is_string($errObj['code'] ?? null) ? $errObj['code'] : match ($status) {
            401 => 'invalidApiKey',
            402 => 'insufficientCredits',
            409 => 'conflict',
            410 => 'fileExpired',
            413 => 'fileTooLarge',
            422 => 'conversionFailed',
            429 => 'tooManyRequests',
            default => 'apiError',
        };
        $msg = is_string($errObj['message'] ?? null) && trim($errObj['message']) !== ''
            ? $errObj['message']
            : sprintf('Converter Studio API returned HTTP %d.', $status);

        $extra = [];
        if (is_array($errObj['params'] ?? null)) {
            $extra['params'] = $errObj['params'];
        }
        if ($conv !== null) {
            $extra['conversion'] = $conv;
        }
        if ($plannedOutput !== null) {
            $extra['plannedOutput'] = $plannedOutput;
        }
        if (isset($headers['retry-after']) && is_numeric($headers['retry-after'])) {
            $extra['retryAfter'] = (int) $headers['retry-after'];
        }

        $isQuoted = $status === 409
            && (($errObj['params']['status'] ?? null) === 'quoted' || ($conv['status'] ?? null) === 'quoted');
        if ($isQuoted) {
            $extra['quoted'] = true;
            $extra['conversionId'] = $conv['id'] ?? null;
            $extra['credits'] = $errObj['params']['credits'] ?? ($conv['credits'] ?? null);
            $extra['maxCredits'] = $errObj['params']['maxCredits'] ?? ($conv['maxCredits'] ?? null);
        }

        throw new CliException($msg, $code, $status, $isQuoted ? 2 : 1, $extra);
    }

    /**
     * @param array<string, string> $headers
     * @return list<string>
     */
    private static function formatHeaders(array $headers): array
    {
        $lines = [];
        foreach ($headers as $k => $v) {
            $lines[] = str_replace(["\r", "\n"], '', $k) . ': ' . str_replace(["\r", "\n"], '', $v);
        }
        return $lines;
    }

    /**
     * @param list<string> $args
     * @return array<string, string>
     */
    private static function parseOptions(array $args): array
    {
        $opts = [];
        foreach ($args as $arg) {
            if (!str_starts_with($arg, '--')) {
                continue;
            }
            $pair = substr($arg, 2);
            $eqPos = strpos($pair, '=');
            if ($eqPos === false) {
                $opts[$pair] = 'true';
            } else {
                $opts[substr($pair, 0, $eqPos)] = substr($pair, $eqPos + 1);
            }
        }
        return $opts;
    }

    private static function sanitizeFileName(?string $candidate, string $fallbackStem, string $targetExt): string
    {
        $ext = strtolower(preg_replace('/[^a-z0-9]/i', '', $targetExt) ?? '');
        if ($ext === '') {
            $ext = 'bin';
        }
        $stem = preg_replace('/[^A-Za-z0-9._-]+/', '_', $fallbackStem) ?? 'converted';
        $stem = trim($stem, '._-');
        if ($stem === '') {
            $stem = 'converted';
        }
        if ($candidate !== null && trim($candidate) !== '') {
            $base = basename(str_replace('\\', '/', $candidate));
            $base = preg_replace('/[^A-Za-z0-9._-]+/', '_', $base) ?? '';
            $base = ltrim($base, '.');
            if ($base !== '' && !str_contains($base, '..')) {
                return substr($base, 0, 200);
            }
        }
        return substr($stem, 0, 180) . '.' . $ext;
    }

    private static function maskApiKey(string $apiKey): string
    {
        $len = strlen($apiKey);
        if ($len === 0) {
            return '(not configured)';
        }
        if ($len <= 10) {
            return str_repeat('*', $len);
        }
        return substr($apiKey, 0, 9) . str_repeat('*', max(4, $len - 13)) . substr($apiKey, -4);
    }
}

// runs as a script or inlined with php -r (then __FILE__ is not a real file), not when a test includes it
if (PHP_SAPI === 'cli' && (!is_file(__FILE__) || realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__)) {
    try {
        $cli = new OpenPanelConverterCli();
        $result = $cli->dispatch($argv);
        echo json_encode($result, JSON_UNESCAPED_SLASHES) . "\n";
        exit(0);
    } catch (CliException $e) {
        $payload = array_merge([
            'ok' => false,
            'code' => $e->errorCode,
            'httpStatus' => $e->httpStatus,
            'message' => $e->getMessage(),
        ], $e->extra);
        echo json_encode($payload, JSON_UNESCAPED_SLASHES) . "\n";
        exit($e->exitCode);
    } catch (\Throwable $e) {
        echo json_encode([
            'ok' => false,
            'code' => 'internalError',
            'httpStatus' => 500,
            'message' => $e->getMessage(),
        ], JSON_UNESCAPED_SLASHES) . "\n";
        exit(1);
    }
}

<?php

declare(strict_types=1);

// Builds actions.json from actions.src.json with scripts/converter_cli.php inlined as `php -r`,
// because OpenPanel does not mount the plugin folder into user containers.
// Usage: php tools/build-actions.php [--check]

$root = dirname(__DIR__);
$check = in_array('--check', $argv, true);

$src = json_decode((string) file_get_contents($root . '/actions.src.json'), true, 512, JSON_THROW_ON_ERROR);

// php -w drops comments and whitespace, then the opening tag goes since php -r takes bare code
$stripped = php_strip_whitespace($root . '/scripts/converter_cli.php');
$code = trim((string) preg_replace('/^(#![^\n]*\n)?<\?php\s*/', '', $stripped));

// OpenPanel reads {name} in a command as a param placeholder and refuses to load the plugin on unknown ones
if (preg_match('/\{([a-z0-9_]+)\}/', $code, $m) === 1) {
    fwrite(STDERR, "converter_cli.php contains {$m[0]}, which OpenPanel would read as a placeholder\n");
    exit(1);
}
// Linux caps a single argv string at 128 KiB
if (strlen($code) > 120000) {
    fwrite(STDERR, 'Inlined code is ' . strlen($code) . " bytes, over the 120000 byte argv budget\n");
    exit(1);
}

$out = [];
foreach ($src as $name => $spec) {
    $cmd = [];
    foreach ($spec['command'] as $arg) {
        if ($arg === '@converter_cli@') {
            array_push($cmd, '-r', $code, '--');
        } else {
            $cmd[] = $arg;
        }
    }
    $spec['command'] = $cmd;
    // OpenPanel decodes params into a map, an empty PHP array would be written as []
    $spec['params'] = (object) ($spec['params'] ?? []);
    $out[$name] = $spec;
}

$json = json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
$dest = $root . '/actions.json';

if ($check) {
    if ((string) @file_get_contents($dest) !== $json) {
        fwrite(STDERR, "actions.json is out of date, run: php tools/build-actions.php\n");
        exit(1);
    }
    echo "actions.json is up to date\n";
    exit(0);
}

file_put_contents($dest, $json);
echo 'Wrote actions.json (' . strlen($code) . " bytes of inlined code per action)\n";

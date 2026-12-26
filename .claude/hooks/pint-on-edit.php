<?php

// PostToolUse hook: auto-formats a .php file with Laravel Pint right after Claude edits it.
// Runs via `php` (already a project dependency) so the same script works on Windows and Linux.
// Skips silently if vendor/ isn't installed yet, instead of failing the hook.

$input = json_decode(file_get_contents('php://stdin'), true) ?: [];
$path = $input['tool_input']['file_path'] ?? '';
$cwd = $input['cwd'] ?? getcwd();

if (! str_ends_with($path, '.php') || ! is_file($path)) {
    exit(0);
}

$isWindows = str_starts_with(PHP_OS_FAMILY, 'Win');
$pintBin = $cwd.DIRECTORY_SEPARATOR.'vendor'.DIRECTORY_SEPARATOR.'bin'.DIRECTORY_SEPARATOR.($isWindows ? 'pint.bat' : 'pint');

if (! is_file($pintBin)) {
    exit(0); // vendor/bin/pint not installed yet — nothing to run
}

$command = escapeshellarg($pintBin).' '.escapeshellarg($path).' 2>&1';
exec($command, $output, $exitCode);

if ($exitCode !== 0) {
    fwrite(STDERR, "Pint não conseguiu formatar $path:\n".implode("\n", $output)."\n");
    exit(2); // lets Claude see the error and decide whether to fix the file
}

exit(0);

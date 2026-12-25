<?php

// PreToolUse hook: blocks edits to real .env files (keeps .env.example editable).
// Runs via `php`, so it works the same on Windows and Linux without a shell-specific script.

$input = json_decode(file_get_contents('php://stdin'), true) ?: [];
$path = $input['tool_input']['file_path'] ?? '';

if ($path === '') {
    exit(0);
}

$name = basename(str_replace('\\', '/', $path));
$isEnvFile = $name === '.env' || (str_starts_with($name, '.env.') && $name !== '.env.example');

if ($isEnvFile) {
    fwrite(STDERR, "Edição bloqueada: \"$name\" guarda segredos (DB, Stripe, etc.) e não deve ser editado ou commitado. Use .env.example para documentar novas variáveis.\n");
    exit(2);
}

exit(0);

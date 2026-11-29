<?php

namespace App\Support;

use RuntimeException;

/**
 * Fails fast at boot when a required setting is missing (spec 01).
 * The error names the env key and never prints any configured value.
 */
final class RequiredConfig
{
    /** env key => config path */
    public const KEYS = [
        'APP_KEY' => 'app.key',
        'APP_URL' => 'app.url',
        'DB_HOST' => 'database.connections.mysql.host',
        'DB_PORT' => 'database.connections.mysql.port',
        'DB_DATABASE' => 'database.connections.mysql.database',
        'DB_USERNAME' => 'database.connections.mysql.username',
    ];

    /** Console commands that must work before .env is complete. */
    public const SKIP_COMMANDS = [
        'key:generate', 'package:discover', 'config:clear', 'config:publish', 'cache:clear',
        'list', 'help', 'env', 'about', 'vendor:publish', 'optimize:clear',
    ];

    public static function check(): void
    {
        $missing = [];
        foreach (self::KEYS as $envKey => $path) {
            $value = config($path);
            if ($value === null || (is_string($value) && trim($value) === '')) {
                $missing[] = $envKey;
            }
        }

        if ($missing !== []) {
            throw new RuntimeException('Missing required configuration: '.implode(', ', $missing).'. Set it in .env.');
        }
    }

    public static function shouldSkip(bool $runningInConsole, array $argv): bool
    {
        if (! $runningInConsole) {
            return false;
        }

        $command = $argv[1] ?? null;

        return $command === null || in_array($command, self::SKIP_COMMANDS, true);
    }
}

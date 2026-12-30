<?php

namespace TypePhp\Build;

/** Keep private PHP probes and generated Std thread aliases in sync. */
final class SwooleThreadBackend
{
    public const array TYPES = [
        'Thread', 'Thread\\Lock', 'Thread\\Atomic', 'Thread\\Atomic\\Long',
        'Thread\\Queue', 'Thread\\Map', 'Thread\\ArrayList', 'Thread\\Barrier',
    ];

    /** @param array<string, mixed> $probe */
    public static function validate(array $probe, string $php): void
    {
        $error = "std::thread() requires a ZTS PHP runtime with Swoole 6.3.x >= 6.3.2 "
            . "and --enable-swoole-thread. Rebuild the private runtime at {$php}";
        if (($probe['zts'] ?? false) !== true) {
            throw new \RuntimeException("$error (missing ZTS)");
        }
        $version = $probe['version'] ?? false;
        if (!is_string($version) || !str_starts_with($version, '6.3.') || version_compare($version, '6.3.2', '<')) {
            throw new \RuntimeException("$error (Swoole version: " . ($version ?: 'missing') . ')');
        }
        foreach (self::TYPES as $type) {
            if (!in_array("Swoole\\$type", $probe['classes'] ?? [], true)) {
                throw new \RuntimeException("$error (missing Swoole\\$type)");
            }
        }
        foreach (['join', 'getExitStatus', 'getResult', 'getArguments'] as $method) {
            if (!in_array($method, $probe['methods'] ?? [], true)) {
                throw new \RuntimeException("$error (missing Swoole\\Thread::{$method}())");
            }
        }
    }
}

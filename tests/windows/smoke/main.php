<?php

function requireWindowsCondition(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

// Regression for #209, where cl.exe exhausted its stack in project mode.
function layered(int $base): Closure
{
    return fn (int $a) => fn (int $b) => fn (int $c) => $base + $a + $b + $c;
}

function main(int $argc, array $argv): void
{
    requireWindowsCondition($argc === 2 || $argc === 3, 'Expected the thread-safety mode argument');
    requireWindowsCondition(layered(1)(2)(3)(4) === 10, 'Nested closure capture failed');
    requireWindowsCondition(
        hash('sha3-256', 'abc') === '3a985da74fe225b2045c172d6bd390bd855f086e3e9d525b46bfe24511431532',
        'SHA3-256 digest mismatch',
    );

    $expectedZts = $argv[1] === 'zts';
    requireWindowsCondition(PHP_OS_FAMILY === 'Windows', 'Expected PHP_OS_FAMILY=Windows');
    requireWindowsCondition(DIRECTORY_SEPARATOR === '\\', 'Expected the Windows directory separator');
    // PHP exposes PHP_ZTS as either an integer-like or boolean-like constant,
    // depending on how the runtime constants were imported. Test its meaning,
    // rather than its representation.
    $runtimeZts = PHP_ZTS !== 0 && PHP_ZTS !== false;
    requireWindowsCondition($runtimeZts === $expectedZts, 'PHP_ZTS does not match the CI matrix');
    requireWindowsCondition(windows_php_is_zts() === $expectedZts, 'The native ZTS macro does not match PHP_ZTS');
    requireWindowsCondition(windows_current_process_id() > 0, 'GetCurrentProcessId() failed');
    requireWindowsCondition(windows_has_module_handle(), 'GetModuleHandleW() failed');
    requireWindowsCondition(windows_logical_processor_count() > 0, 'GetNativeSystemInfo() returned no processors');

    $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR
        . 'typephp-windows-smoke-' . windows_current_process_id() . '.txt';
    requireWindowsCondition(file_put_contents($path, 'windows-file-api') === 16, 'Windows file write failed');
    requireWindowsCondition(file_get_contents($path) === 'windows-file-api', 'Windows file read failed');
    requireWindowsCondition(unlink($path), 'Windows file cleanup failed');

    if ($argc === 3) {
        requireWindowsCondition($argv[2] === 'nano', 'Unexpected Windows smoke mode');
        $blockedFunction = 'exec';
        call_user_func($blockedFunction, 'echo typephp-nano-policy-bypass');
        requireWindowsCondition(false, 'Nano dynamic call reached exec()');
    }

    echo 'windows-smoke-ok:', $expectedZts ? 'zts' : 'nts';
}

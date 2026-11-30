<?php

function hasIntCurrent(int $value): bool { return in_array($value, [1, 2, 6, 15], true); }
function hasIntDirect(int $value): bool { return $value === 1 || $value === 2 || $value === 6 || $value === 15; }
function hasStringCurrent(string $value): bool { return in_array($value, ['move', 'attack', 'guard'], true); }
function hasStringDirect(string $value): bool { return $value === 'move' || $value === 'attack' || $value === 'guard'; }
function hasMixedCurrent(mixed $value): bool { return in_array($value, [1, 2, 6, 15], true); }
function stringChain(string $value, int $offset): int { return strlen(substr($value, $offset, 7)); }
function arrayChain(array $value): int { return strlen(implode('|', array_values($value))); }
function foreachExpression(array $rows): int {
    $sum = 0;
    foreach (array_values($rows) as $value) { $sum += (int)$value; }
    return $sum;
}
function foreachLocal(array $rows): int {
    $values = array_values($rows);
    $sum = 0;
    foreach ($values as $value) { $sum += (int)$value; }
    return $sum;
}
function foreachKeyValue(array $rows): int {
    $sum = 0;
    foreach (array_values($rows) as $key => $value) { $sum += (int)$key + (int)$value; }
    return $sum;
}
function runAudit(string $case, int $iterations): int {
    $sum = 0;
    switch ($case) {
        case 'int_current':
            for ($i = 0; $i < $iterations; $i++) { $sum += (int)hasIntCurrent($i & 15); }
            break;
        case 'int_direct':
            for ($i = 0; $i < $iterations; $i++) { $sum += (int)hasIntDirect($i & 15); }
            break;
        case 'mixed_current':
            for ($i = 0; $i < $iterations; $i++) { $sum += (int)hasMixedCurrent($i & 15); }
            break;
        case 'string_current':
            $needles = ['move', 'attack', 'guard', 'missing'];
            for ($i = 0; $i < $iterations; $i++) { $sum += (int)hasStringCurrent((string)$needles[$i & 3]); }
            break;
        case 'string_direct':
            $needles = ['move', 'attack', 'guard', 'missing'];
            for ($i = 0; $i < $iterations; $i++) { $sum += (int)hasStringDirect((string)$needles[$i & 3]); }
            break;
        case 'foreach_expression':
            $rows = [0, 1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 14, 15];
            for ($i = 0; $i < $iterations; $i++) { $sum += foreachExpression($rows); }
            break;
        case 'foreach_local':
            $rows = [0, 1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 14, 15];
            for ($i = 0; $i < $iterations; $i++) { $sum += foreachLocal($rows); }
            break;
        case 'foreach_key_value':
            $rows = [0, 1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 14, 15];
            for ($i = 0; $i < $iterations; $i++) { $sum += foreachKeyValue($rows); }
            break;
        case 'string_chain':
            $value = 'abcdefghijklmnopqrstuvwxyz';
            for ($i = 0; $i < $iterations; $i++) { $sum += stringChain($value, $i & 7); }
            break;
        case 'array_chain':
            $values = ['a', 'bb', 'ccc', 'dddd'];
            for ($i = 0; $i < $iterations; $i++) { $sum += arrayChain($values); }
            break;
        default:
            throw new RuntimeException('Unknown case');
    }
    return $sum;
}
function auditCpuNs(): int {
    $usage = getrusage();
    return ((int)$usage['ru_utime.tv_sec'] + (int)$usage['ru_stime.tv_sec']) * 1000000000
        + ((int)$usage['ru_utime.tv_usec'] + (int)$usage['ru_stime.tv_usec']) * 1000;
}
function main(int $argc, array $argv): void {
    $case = $argv[1];
    $iterations = (int)$argv[2];
    runAudit($case, 1000);
    $cpuStart = auditCpuNs();
    $start = hrtime(true);
    $checksum = runAudit($case, $iterations);
    $elapsed = hrtime(true) - $start;
    $cpuElapsed = auditCpuNs() - $cpuStart;
    echo json_encode(['case' => $case, 'iterations' => $iterations, 'ns' => $elapsed, 'cpu_ns' => $cpuElapsed, 'checksum' => $checksum]), "\n";
}

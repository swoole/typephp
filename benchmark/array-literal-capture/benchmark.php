<?php
function payloadRecord(mixed $value): array {
    return ['a' => $value, 'b' => $value, 'c' => $value, 'd' => $value,
        'e' => $value, 'f' => $value, 'g' => $value, 'h' => $value];
}
function payloadMake(string $kind): mixed {
    if ($kind === 'string') { return str_repeat('payload', 8); }
    if ($kind === 'array') { return [1, 2, 3]; }
    if ($kind === 'object') { return (object)['id' => 1]; }
    return 42;
}
function payloadWork(mixed $value, int $iterations): int {
    $sum = 0;
    for ($i = 0; $i < $iterations; ++$i) {
        $row = payloadRecord($value);
        $sum += count($row);
    }
    return $sum;
}
function payloadCpu(): int {
    $usage = getrusage();
    return ((int)$usage['ru_utime.tv_sec'] + (int)$usage['ru_stime.tv_sec']) * 1000000000
        + ((int)$usage['ru_utime.tv_usec'] + (int)$usage['ru_stime.tv_usec']) * 1000;
}
function main(int $argc, array $argv): void {
    $kind = $argv[1]; $iterations = (int)$argv[2];
    $value = payloadMake($kind);
    $probe = payloadRecord($value);
    $valid = $probe['a'] === $value && $probe['h'] === $value && count($probe) === 8;
    unset($probe);
    payloadWork($value, 65536);
    $cpu = payloadCpu(); $wall = hrtime(true);
    $checksum = payloadWork($value, $iterations);
    $wall = hrtime(true) - $wall; $cpu = payloadCpu() - $cpu;
    echo json_encode(['case' => $kind, 'iterations' => $iterations, 'checksum' => $checksum,
        'valid' => $valid, 'cpu_ns' => $cpu, 'wall_ns' => $wall]), "\n";
}

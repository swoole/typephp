<?php
function capacityFor(int $size): array {
    $out = [];
    for ($i = 0; $i < $size; ++$i) { $out[] = $i * 3 + 1; }
    return $out;
}
function capacityForeach(array $input): array {
    $out = [];
    foreach ($input as $value) { $out[] = $value * 3 + 1; }
    return $out;
}
function capacityFiltered(array $input): array {
    $out = [];
    foreach ($input as $value) { if (($value & 1) === 0) { $out[] = $value; } }
    return $out;
}
function capacityLiteral(int $value): array {
    return [0 => $value, 'a' => $value + 1, 'b' => $value + 2, 3 => $value + 3,
        'd' => $value + 4, 'e' => $value + 5, 6 => $value + 6, 'g' => $value + 7,
        'h' => $value + 8, 9 => $value + 9, 'j' => $value + 10, 'k' => $value + 11];
}
function capacityWork(string $case, int $size, int $repeats, array $input): int {
    $sum = 0;
    for ($round = 0; $round < $repeats; ++$round) {
        if ($case === 'foreach') { $rows = capacityForeach($input); }
        elseif ($case === 'filtered') { $rows = capacityFiltered($input); }
        elseif ($case === 'literal') { $rows = capacityLiteral($round & 31); }
        else { $rows = capacityFor($size); }
        $sum += count($rows) + (int)$rows[0];
    }
    return $sum;
}
function capacityCpu(): int {
    $u = getrusage();
    return ((int)$u['ru_utime.tv_sec'] + (int)$u['ru_stime.tv_sec']) * 1000000000
        + ((int)$u['ru_utime.tv_usec'] + (int)$u['ru_stime.tv_usec']) * 1000;
}
function main(int $argc, array $argv): void {
    $case = $argv[1]; $size = (int)$argv[2]; $repeats = (int)$argv[3];
    $input = range(0, $size - 1);
    $warmups = intdiv(2097152, $size);
    if ($warmups < 16) { $warmups = 16; }
    capacityWork($case, $size, $warmups, $input);
    $cpu = capacityCpu(); $wall = hrtime(true);
    $checksum = capacityWork($case, $size, $repeats, $input);
    $wall = hrtime(true) - $wall; $cpu = capacityCpu() - $cpu;
    echo json_encode(['case' => $case, 'size' => $size, 'repeats' => $repeats,
        'checksum' => $checksum, 'cpu_ns' => $cpu, 'ns' => $wall]), "\n";
}

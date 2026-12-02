<?php
function anatomyScan(array $input): int {
    $sum = 0;
    foreach ($input as $value) { $sum += (int)$value; }
    return $sum;
}
function anatomyMath(array $input): int {
    $sum = 0;
    foreach ($input as $value) { $sum += (int)($value * 3 + 1); }
    return $sum;
}
function anatomyAppend(array $input): array {
    $out = [];
    foreach ($input as $value) { $out[] = $value; }
    return $out;
}
function anatomyAppendInt(array $input): array {
    $out = [];
    foreach ($input as $value) { $out[] = (int)$value; }
    return $out;
}
function anatomyMap(array $input): array {
    $out = [];
    foreach ($input as $value) { $out[] = $value * 3 + 1; }
    return $out;
}
// Diagnostic only: casting before arithmetic changes general PHP semantics.
function anatomyMapInt(array $input): array {
    $out = [];
    foreach ($input as $value) { $out[] = (int)$value * 3 + 1; }
    return $out;
}
function anatomyKeys(array $input): int {
    $sum = 0;
    foreach ($input as $key => $value) { $sum += (int)$key + (int)$value; }
    return $sum;
}
function anatomyFor(int $size): array {
    $out = [];
    for ($i = 0; $i < $size; ++$i) { $out[] = $i * 3 + 1; }
    return $out;
}
function anatomyWork(string $case, int $size, int $repeats, array $input): int {
    $sum = 0;
    for ($round = 0; $round < $repeats; ++$round) {
        if ($case === 'scan') { $sum += anatomyScan($input); }
        elseif ($case === 'math') { $sum += anatomyMath($input); }
        elseif ($case === 'keys') { $sum += anatomyKeys($input); }
        else {
            if ($case === 'append') { $rows = anatomyAppend($input); }
            elseif ($case === 'append_int') { $rows = anatomyAppendInt($input); }
            elseif ($case === 'map_int') { $rows = anatomyMapInt($input); }
            elseif ($case === 'for') { $rows = anatomyFor($size); }
            else { $rows = anatomyMap($input); }
            $sum += count($rows) + (int)$rows[0] + (int)$rows[$size - 1];
        }
    }
    return $sum;
}
function anatomyCpu(): int {
    $u = getrusage();
    return ((int)$u['ru_utime.tv_sec'] + (int)$u['ru_stime.tv_sec']) * 1000000000
        + ((int)$u['ru_utime.tv_usec'] + (int)$u['ru_stime.tv_usec']) * 1000;
}
function main(int $argc, array $argv): void {
    $case = $argv[1]; $size = (int)$argv[2]; $repeats = (int)$argv[3];
    $input = range(0, $size - 1);
    anatomyWork($case, $size, max(16, intdiv(2097152, $size)), $input);
    $cpu = anatomyCpu(); $wall = hrtime(true);
    $checksum = anatomyWork($case, $size, $repeats, $input);
    $wall = hrtime(true) - $wall; $cpu = anatomyCpu() - $cpu;
    echo json_encode(['case' => $case, 'size' => $size, 'repeats' => $repeats,
        'checksum' => $checksum, 'cpu_ns' => $cpu, 'ns' => $wall]), "\n";
}

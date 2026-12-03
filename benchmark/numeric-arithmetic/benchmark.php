<?php
class RuntimePayload {
    public int $id;
    public function __construct(int $id) { $this->id = $id; }
}
function runtimeScan(array $input): int {
    $sum = 0;
    foreach ($input as $value) { if ($value !== null) { ++$sum; } }
    return $sum;
}
function runtimeKeys(array $input): int {
    $sum = 0;
    foreach ($input as $key => $value) {
        if ($value !== null) { ++$sum; }
        if (is_int($key)) { ++$sum; }
    }
    return $sum;
}
function runtimeCopy(array $input): array {
    $out = [];
    foreach ($input as $value) { $out[] = $value; }
    return $out;
}
function runtimeFilter(array $input): array {
    $out = [];
    $take = true;
    foreach ($input as $value) {
        if ($take) { $out[] = $value; }
        $take = !$take;
    }
    return $out;
}
function runtimeMap(array $input): array {
    $out = [];
    foreach ($input as $value) { $out[] = $value * 5 - 2; }
    return $out;
}
function runtimeReduce(array $input): float {
    $sum = 0.0;
    foreach ($input as $value) { $sum += (float)$value; }
    return $sum;
}
function runtimeAssign(array $input, int $size): int {
    $left = null;
    $right = null;
    for ($i = 0; $i < $size; ++$i) {
        $left = $input[$i % $size];
        $right = $left;
    }
    return $right !== null ? 1 : 0;
}
function runtimeControl(int $size): int {
    $sum = 0;
    for ($i = 0; $i < $size; ++$i) { $sum += $i + 1; }
    return $sum;
}
function runtimeMakePayload(string $kind, int $i): mixed {
    if ($kind === 'float') { return (float)$i + 0.5; }
    if ($kind === 'numeric-string') { return (string)$i; }
    if ($kind === 'numeric-float-string') { return (string)((float)$i + 0.5); }
    if ($kind === 'string') { return 'value_' . $i; }
    if ($kind === 'array') { return [$i, $i + 1]; }
    if ($kind === 'object') { return new RuntimePayload($i); }
    return $i;
}
function runtimeInput(string $kind, string $shape, int $size): array {
    $input = [];
    $used = $shape === 'holes' ? $size * 2 : $size;
    for ($i = 0; $i < $used; ++$i) {
        $value = runtimeMakePayload($kind, $i);
        if ($shape === 'mixed' && ($i & 1) !== 0) { $input['key_' . $i] = $value; }
        else { $input[$i] = $value; }
    }
    if ($shape === 'holes') {
        for ($i = 1; $i < $used; $i += 2) { unset($input[$i]); }
    }
    return $input;
}
function runtimeWork(string $case, int $size, int $repeats, array $input): int {
    $sum = 0;
    for ($round = 0; $round < $repeats; ++$round) {
        if ($case === 'scan') { $sum += runtimeScan($input); }
        elseif ($case === 'keys') { $sum += runtimeKeys($input); }
        elseif ($case === 'reduce') { $sum += (int)runtimeReduce($input); }
        elseif ($case === 'assign') { $sum += runtimeAssign($input, $size); }
        elseif ($case === 'control') { $sum += runtimeControl($size); }
        else {
            if ($case === 'filter') { $out = runtimeFilter($input); }
            elseif ($case === 'map') { $out = runtimeMap($input); }
            else { $out = runtimeCopy($input); }
            $sum += count($out) + (int)$out[0] + (int)$out[$size - 1];
        }
    }
    return $sum;
}
function runtimeCpu(): int {
    $u = getrusage();
    return ((int)$u['ru_utime.tv_sec'] + (int)$u['ru_stime.tv_sec']) * 1000000000
        + ((int)$u['ru_utime.tv_usec'] + (int)$u['ru_stime.tv_usec']) * 1000;
}
function main(int $argc, array $argv): void {
    $case = $argv[1]; $kind = $argv[2]; $shape = $argv[3];
    $size = (int)$argv[4]; $repeats = (int)$argv[5];
    $input = runtimeInput($kind, $shape, $size);
    runtimeWork($case, $size, max(16, intdiv(2097152, $size)), $input);
    $cpu = runtimeCpu(); $wall = hrtime(true);
    $checksum = runtimeWork($case, $size, $repeats, $input);
    $wall = hrtime(true) - $wall; $cpu = runtimeCpu() - $cpu;
    echo json_encode(['case' => $case, 'kind' => $kind, 'shape' => $shape,
        'size' => $size, 'repeats' => $repeats, 'checksum' => $checksum,
        'cpu_ns' => $cpu, 'wall_ns' => $wall]), "\n";
}

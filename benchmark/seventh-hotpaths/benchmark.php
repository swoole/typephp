<?php

final class SeventhState
{
    public bool $ready = true;
    public float $ratio;
    public array $rows = [1, 2, 3, 4];
    public function __construct(float $ratio) { $this->ratio = $ratio; }
}

function seventhFlag(SeventhState $state): bool { return $state->ready; }
function seventhRatio(SeventhState $state): float { return $state->ratio; }
function seventhCount(SeventhState $state): int { return count($state->rows); }
function seventhLocalCount(array $rows): int { return count($rows); }
function seventhMinFloat(float $left, float $right): float { return min($left, $right); }
function seventhMaxFloat(float $left, float $right): float { return max($left, $right); }
function seventhClamp(float $value, float $maximum): float { return max(0.0, min($value, $maximum)); }
function seventhMinInteger(int $left, int $right): int { return min($left, $right); }
function seventhMaxInteger(int $left, int $right): int { return max($left, $right); }
function seventhScalar(int $value): int { return $value; }

function runSeventhAudit(string $case, int $iterations): int
{
    $state = new SeventhState(2.5);
    $sum = 0;
    switch ($case) {
        case 'read_bool':
            for ($i = 0; $i < $iterations; ++$i) { $sum += (int)seventhFlag($state); }
            break;
        case 'read_float':
            for ($i = 0; $i < $iterations; ++$i) { $sum += (int)seventhRatio($state); }
            break;
        case 'count_property':
            for ($i = 0; $i < $iterations; ++$i) { $sum += seventhCount($state); }
            break;
        case 'min_float':
            for ($i = 0; $i < $iterations; ++$i) { $sum += (int)seventhMinFloat(($i & 31) * 0.5, 7.25); }
            break;
        case 'max_float':
            for ($i = 0; $i < $iterations; ++$i) { $sum += (int)seventhMaxFloat(($i & 31) * 0.5, 7.25); }
            break;
        case 'clamp_float':
            for ($i = 0; $i < $iterations; ++$i) { $sum += (int)seventhClamp(($i & 31) * 0.5 - 3.0, 7.25); }
            break;
        case 'count_local_control':
            $rows = [1, 2, 3, 4];
            for ($i = 0; $i < $iterations; ++$i) { $sum += seventhLocalCount($rows); }
            break;
        case 'min_integer':
            for ($i = 0; $i < $iterations; ++$i) { $sum += seventhMinInteger($i & 31, 7); }
            break;
        case 'max_integer':
            for ($i = 0; $i < $iterations; ++$i) { $sum += seventhMaxInteger($i & 31, 7); }
            break;
        case 'scalar_control':
            for ($i = 0; $i < $iterations; ++$i) { $sum += seventhScalar($i & 31); }
            break;
    }
    return $sum;
}

function seventhCpuNs(): int
{
    $usage = getrusage();
    return ((int)$usage['ru_utime.tv_sec'] + (int)$usage['ru_stime.tv_sec']) * 1000000000
        + ((int)$usage['ru_utime.tv_usec'] + (int)$usage['ru_stime.tv_usec']) * 1000;
}
function main(int $argc, array $argv): void
{
    $case = $argv[1];
    $iterations = (int)$argv[2];
    runSeventhAudit($case, 1000);
    $cpu = seventhCpuNs();
    $wall = hrtime(true);
    $checksum = runSeventhAudit($case, $iterations);
    $wall = hrtime(true) - $wall;
    $cpu = seventhCpuNs() - $cpu;
    echo json_encode(['case' => $case, 'iterations' => $iterations, 'cpu_ns' => $cpu, 'ns' => $wall, 'checksum' => $checksum]), "\n";
}

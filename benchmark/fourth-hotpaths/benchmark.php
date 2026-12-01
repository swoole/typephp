<?php

function coalesceString(array $values): int { return (int)($values['score'] ?? 7); }
function coalesceInteger(array $values): int { return (int)($values[0] ?? 7); }
function issetString(array $values): int { return (int)isset($values['score']); }
function keyExistsString(array $values): int { return (int)array_key_exists('score', $values); }
function associativeThree(int $value): array { return ['score' => $value, 'health' => $value + 1, 'mana' => $value + 2]; }
function associativeEight(int $value): array {
    return ['score' => $value, 'health' => $value + 1, 'mana' => $value + 2, 'level' => $value + 3,
        'north' => $value + 4, 'south' => $value + 5, 'east' => $value + 6, 'west' => $value + 7];
}
function appendSixteen(int $value): array {
    $values = [];
    for ($i = 0; $i < 16; ++$i) { $values[] = $value; }
    return $values;
}
function fillSixteen(int $value): array { return array_fill(0, 16, $value); }
function overwriteString(int $value): array {
    $values = ['score' => $value];
    for ($i = 0; $i < 16; ++$i) { $values['score'] = $i; }
    return $values;
}
function overwriteInteger(int $value): array {
    $values = [$value];
    for ($i = 0; $i < 16; ++$i) { $values[0] = $i; }
    return $values;
}
function scalarControl(int $value): int { return $value + 1; }

function runFourthAudit(string $case, int $iterations): int
{
    $sum = 0;
    switch ($case) {
        case 'coalesce_string':
            $inputs = [['score' => 11], ['score' => null], [], ['score' => 0]];
            for ($i = 0; $i < $iterations; ++$i) { $sum += coalesceString($inputs[$i & 3]); }
            break;
        case 'coalesce_integer':
            $inputs = [[11], [null], [], [0]];
            for ($i = 0; $i < $iterations; ++$i) { $sum += coalesceInteger($inputs[$i & 3]); }
            break;
        case 'isset_string':
            $inputs = [['score' => 11], ['score' => null], [], ['score' => 0]];
            for ($i = 0; $i < $iterations; ++$i) { $sum += issetString($inputs[$i & 3]); }
            break;
        case 'key_exists_string':
            $inputs = [['score' => 11], ['score' => null], [], ['score' => 0]];
            for ($i = 0; $i < $iterations; ++$i) { $sum += keyExistsString($inputs[$i & 3]); }
            break;
        case 'associative_three':
            for ($i = 0; $i < $iterations; ++$i) { $values = associativeThree($i & 15); $sum += (int)$values['health']; }
            break;
        case 'associative_eight':
            for ($i = 0; $i < $iterations; ++$i) { $values = associativeEight($i & 15); $sum += (int)$values['west']; }
            break;
        case 'append_sixteen':
            for ($i = 0; $i < $iterations; ++$i) { $values = appendSixteen($i & 15); $sum += (int)$values[15]; }
            break;
        case 'fill_sixteen_control':
            for ($i = 0; $i < $iterations; ++$i) { $values = fillSixteen($i & 15); $sum += (int)$values[15]; }
            break;
        case 'overwrite_string':
            for ($i = 0; $i < $iterations; ++$i) { $values = overwriteString($i & 15); $sum += (int)$values['score']; }
            break;
        case 'overwrite_integer':
            for ($i = 0; $i < $iterations; ++$i) { $values = overwriteInteger($i & 15); $sum += (int)$values[0]; }
            break;
        case 'scalar_control':
            for ($i = 0; $i < $iterations; ++$i) { $sum += scalarControl($i & 15); }
            break;
        default:
            throw new RuntimeException('Unknown fourth audit case');
    }
    return $sum;
}
function fourthCpuNs(): int
{
    $usage = getrusage();
    return ((int)$usage['ru_utime.tv_sec'] + (int)$usage['ru_stime.tv_sec']) * 1000000000
        + ((int)$usage['ru_utime.tv_usec'] + (int)$usage['ru_stime.tv_usec']) * 1000;
}
function main(int $argc, array $argv): void
{
    $case = $argv[1];
    $iterations = (int)$argv[2];
    runFourthAudit($case, 1000);
    $cpuStart = fourthCpuNs();
    $start = hrtime(true);
    $checksum = runFourthAudit($case, $iterations);
    $wall = hrtime(true) - $start;
    $cpu = fourthCpuNs() - $cpuStart;
    echo json_encode(['case' => $case, 'iterations' => $iterations, 'ns' => $wall,
        'cpu_ns' => $cpu, 'checksum' => $checksum]), "\n";
}

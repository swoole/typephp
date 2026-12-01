<?php

function mixedStringPresence(array $values, string $key): mixed { return $values[$key] ?? 7; }
function mixedIntegerPresence(array $values, int $key): mixed { return $values[$key] ?? 7; }
function variableStringIsset(array $values, string $key): int { return (int)isset($values[$key]); }
function numericStringIsset(array $values): int { return (int)isset($values['0']); }
function runPresenceEdge(string $case, int $iterations): int {
    $sum = 0;
    switch ($case) {
        case 'mixed_string':
            $inputs = [['score' => 11], ['score' => null], [], ['score' => 0]];
            for ($i = 0; $i < $iterations; ++$i) { $sum += (int)mixedStringPresence($inputs[$i & 3], 'score'); }
            break;
        case 'mixed_integer':
            $inputs = [[11], [null], [], [0]];
            for ($i = 0; $i < $iterations; ++$i) { $sum += (int)mixedIntegerPresence($inputs[$i & 3], 0); }
            break;
        case 'variable_isset':
            $inputs = [['score' => 11], ['score' => null], [], ['score' => 0]];
            for ($i = 0; $i < $iterations; ++$i) { $sum += variableStringIsset($inputs[$i & 3], 'score'); }
            break;
        case 'numeric_string_isset':
            $inputs = [[11], [null], [], [0]];
            for ($i = 0; $i < $iterations; ++$i) { $sum += numericStringIsset($inputs[$i & 3]); }
            break;
        default: throw new RuntimeException('Unknown presence edge case');
    }
    return $sum;
}
function presenceEdgeCpuNs(): int {
    $usage = getrusage();
    return ((int)$usage['ru_utime.tv_sec'] + (int)$usage['ru_stime.tv_sec']) * 1000000000
        + ((int)$usage['ru_utime.tv_usec'] + (int)$usage['ru_stime.tv_usec']) * 1000;
}
function main(int $argc, array $argv): void {
    $case = $argv[1];
    $iterations = (int)$argv[2];
    runPresenceEdge($case, 1000);
    $cpu = presenceEdgeCpuNs();
    $wall = hrtime(true);
    $checksum = runPresenceEdge($case, $iterations);
    $wall = hrtime(true) - $wall;
    $cpu = presenceEdgeCpuNs() - $cpu;
    echo json_encode(['case' => $case, 'iterations' => $iterations, 'ns' => $wall,
        'cpu_ns' => $cpu, 'checksum' => $checksum]), "\n";
}

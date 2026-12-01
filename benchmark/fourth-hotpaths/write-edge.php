<?php

function insertIntegerSlots(int $value): array {
    $values = [];
    for ($i = 0; $i < 16; ++$i) { $values[$i] = $value; }
    return $values;
}
function insertStringSlots(int $value): array {
    $values = [];
    $values['score'] = $value;
    $values['health'] = $value;
    $values['mana'] = $value;
    return $values;
}
function runWriteEdge(string $case, int $iterations): int {
    $sum = 0;
    switch ($case) {
        case 'insert_integer':
            for ($i = 0; $i < $iterations; ++$i) { $values = insertIntegerSlots($i & 15); $sum += (int)$values[15]; }
            break;
        case 'insert_string':
            for ($i = 0; $i < $iterations; ++$i) { $values = insertStringSlots($i & 15); $sum += (int)$values['mana']; }
            break;
        default: throw new RuntimeException('Unknown write edge case');
    }
    return $sum;
}
function writeEdgeCpuNs(): int {
    $usage = getrusage();
    return ((int)$usage['ru_utime.tv_sec'] + (int)$usage['ru_stime.tv_sec']) * 1000000000
        + ((int)$usage['ru_utime.tv_usec'] + (int)$usage['ru_stime.tv_usec']) * 1000;
}
function main(int $argc, array $argv): void {
    $case = $argv[1];
    $iterations = (int)$argv[2];
    runWriteEdge($case, 1000);
    $cpu = writeEdgeCpuNs();
    $wall = hrtime(true);
    $checksum = runWriteEdge($case, $iterations);
    $wall = hrtime(true) - $wall;
    $cpu = writeEdgeCpuNs() - $cpu;
    echo json_encode(['case' => $case, 'iterations' => $iterations, 'ns' => $wall,
        'cpu_ns' => $cpu, 'checksum' => $checksum]), "\n";
}

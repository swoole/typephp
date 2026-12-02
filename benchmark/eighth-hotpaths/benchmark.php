<?php

function eighthLocalPacked(int $value): int {
    $rows = [$value, $value + 1, $value + 2];
    return count($rows) + (int)$rows[0];
}
function eighthEmpty(): array { return []; }
function eighthEmptyWrite(int $value): int {
    $rows = [];
    $rows[] = $value;
    return count($rows) + (int)$rows[0];
}
function eighthFill(int $count, int $value): int { return count(array_fill(0, $count, $value)); }
function eighthSlice(string $value, int $offset, int $length): string { return substr($value, $offset, $length); }
function eighthTail(string $value, int $offset): string { return substr($value, $offset); }
function eighthHex(string $value): string { return bin2hex($value); }
function eighthScalar(int $value): int { return $value; }

function runEighthAudit(string $case, int $iterations): int {
    $sum = 0;
    $text = str_repeat('0123456789abcdef', 8);
    $binary = "\x00\x01\x02\x03abcd\x80\x81\xfe\xffWXYZ";
    switch ($case) {
        case 'local_packed':
            for ($i = 0; $i < $iterations; ++$i) { $sum += eighthLocalPacked($i & 31); }
            break;
        case 'empty_return':
            for ($i = 0; $i < $iterations; ++$i) { $sum += count(eighthEmpty()); }
            break;
        case 'empty_write':
            for ($i = 0; $i < $iterations; ++$i) { $sum += eighthEmptyWrite($i & 31); }
            break;
        case 'fill_zero':
            for ($i = 0; $i < $iterations; ++$i) { $sum += eighthFill(0, $i & 31); }
            break;
        case 'fill_eight':
            for ($i = 0; $i < $iterations; ++$i) { $sum += eighthFill(8, $i & 31); }
            break;
        case 'fill_sixtyfour':
            for ($i = 0; $i < $iterations; ++$i) { $sum += eighthFill(64, $i & 31); }
            break;
        case 'fill_256':
            for ($i = 0; $i < $iterations; ++$i) { $sum += eighthFill(256, $i & 31); }
            break;
        case 'substr_slice':
            for ($i = 0; $i < $iterations; ++$i) { $sum += strlen(eighthSlice($text, ($i & 15) + 1, 8)); }
            break;
        case 'substr_tail':
            for ($i = 0; $i < $iterations; ++$i) { $sum += strlen(eighthTail($text, ($i & 15) + 1)); }
            break;
        case 'substr_whole':
            for ($i = 0; $i < $iterations; ++$i) { $sum += strlen(eighthSlice($text, 0, 128)); }
            break;
        case 'hex_sixteen':
            for ($i = 0; $i < $iterations; ++$i) { $sum += strlen(eighthHex($binary)); }
            break;
        case 'hex_128':
            for ($i = 0; $i < $iterations; ++$i) { $sum += strlen(eighthHex($text)); }
            break;
        case 'scalar_control':
            for ($i = 0; $i < $iterations; ++$i) { $sum += eighthScalar($i & 31); }
            break;
    }
    return $sum;
}
function eighthCpuNs(): int {
    $usage = getrusage();
    return ((int)$usage['ru_utime.tv_sec'] + (int)$usage['ru_stime.tv_sec']) * 1000000000
        + ((int)$usage['ru_utime.tv_usec'] + (int)$usage['ru_stime.tv_usec']) * 1000;
}
function main(int $argc, array $argv): void {
    $case = $argv[1];
    $iterations = (int)$argv[2];
    runEighthAudit($case, 1000);
    $cpu = eighthCpuNs();
    $wall = hrtime(true);
    $checksum = runEighthAudit($case, $iterations);
    $wall = hrtime(true) - $wall;
    $cpu = eighthCpuNs() - $cpu;
    echo json_encode(['case' => $case, 'iterations' => $iterations, 'cpu_ns' => $cpu, 'ns' => $wall, 'checksum' => $checksum]), "\n";
}

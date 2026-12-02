<?php

function sixthIntdiv(int $value, int $divisor): int { return intdiv($value, $divisor); }
function sixthIntdivConstant(int $value): int { return intdiv($value, 32); }
function sixthRound(float $value): float { return round($value, 2); }
function sixthFinite(float $value): int { return (int)is_finite($value); }
function sixthLooseInteger(mixed $value, int $other): int { return (int)($value == $other); }
function sixthLooseFloat(mixed $value, float $other): int { return (int)($value == $other); }
function sixthLooseString(string $value, string $other): int { return (int)($value == $other); }
function sixthOrderString(string $value, string $other): int { return (int)($value < $other); }
function sixthStringContains(string $value, string $needle): int { return (int)str_contains($value, $needle); }
function sixthScalar(int $value): int { return $value; }

function runSixthAudit(string $case, int $iterations): int
{
    $sum = 0;
    switch ($case) {
        case 'intdiv_dynamic':
            for ($i = 0; $i < $iterations; ++$i) { $sum += sixthIntdiv(($i & 1023) - 512, ($i & 7) + 1); }
            break;
        case 'intdiv_constant':
            for ($i = 0; $i < $iterations; ++$i) { $sum += sixthIntdivConstant(($i & 1023) - 512); }
            break;
        case 'round_float':
            for ($i = 0; $i < $iterations; ++$i) { $sum += (int)(sixthRound((float)($i & 1023) / 8.0 - 64.0) * 100.0); }
            break;
        case 'finite_float':
            $inputs = [0.0, NAN, INF, -INF];
            for ($i = 0; $i < $iterations; ++$i) { $sum += sixthFinite($inputs[$i & 3]); }
            break;
        case 'loose_integer':
            $inputs = [3, -2, 0, 11];
            for ($i = 0; $i < $iterations; ++$i) { $sum += sixthLooseInteger($inputs[$i & 3], 3); }
            break;
        case 'loose_integer_edge':
            $inputs = [3.0, '3', 'word', true, false, null, [], -2];
            for ($i = 0; $i < $iterations; ++$i) { $sum += sixthLooseInteger($inputs[$i & 7], 3); }
            break;
        case 'loose_float':
            $inputs = [2.5, -2, 0, 11.5];
            for ($i = 0; $i < $iterations; ++$i) { $sum += sixthLooseFloat($inputs[$i & 3], 2.5); }
            break;
        case 'loose_float_edge':
            $inputs = [NAN, INF, -INF, '2.5', true, false, null, []];
            for ($i = 0; $i < $iterations; ++$i) { $sum += sixthLooseFloat($inputs[$i & 7], 2.5); }
            break;
        case 'string_equal':
            $inputs = ['delta', 'alpha', 'delta', 'longer-string-value'];
            for ($i = 0; $i < $iterations; ++$i) { $sum += sixthLooseString($inputs[$i & 3], 'delta'); }
            break;
        case 'string_equal_numeric':
            $inputs = ['01', '1.0', '1e0', '1'];
            for ($i = 0; $i < $iterations; ++$i) { $sum += sixthLooseString($inputs[$i & 3], '1'); }
            break;
        case 'string_less':
            $inputs = ['alpha', 'delta', '01', '1e0'];
            for ($i = 0; $i < $iterations; ++$i) { $sum += sixthOrderString($inputs[$i & 3], 'beta'); }
            break;
        case 'contains_control':
            $inputs = ['alpha', 'delta', 'value-tail', 'other'];
            for ($i = 0; $i < $iterations; ++$i) { $sum += sixthStringContains($inputs[$i & 3], 'ta'); }
            break;
        case 'scalar_control':
            for ($i = 0; $i < $iterations; ++$i) { $sum += sixthScalar($i & 15); }
            break;
        default: throw new RuntimeException('Unknown sixth audit case');
    }
    return $sum;
}

function sixthAuditCpuNs(): int
{
    $usage = getrusage();
    return ((int)$usage['ru_utime.tv_sec'] + (int)$usage['ru_stime.tv_sec']) * 1000000000
        + ((int)$usage['ru_utime.tv_usec'] + (int)$usage['ru_stime.tv_usec']) * 1000;
}

function main(int $argc, array $argv): void
{
    $case = $argv[1];
    $iterations = (int)$argv[2];
    runSixthAudit($case, 1000);
    $cpu = sixthAuditCpuNs();
    $wall = hrtime(true);
    $checksum = runSixthAudit($case, $iterations);
    $elapsed = hrtime(true) - $wall;
    $cpu = sixthAuditCpuNs() - $cpu;
    echo json_encode(['case' => $case, 'iterations' => $iterations, 'cpu_ns' => $cpu, 'ns' => $elapsed, 'checksum' => $checksum]), "\n";
}

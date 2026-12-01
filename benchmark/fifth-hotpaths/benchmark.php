<?php

final class FifthAuditBox { public int $score = 0; public float $ratio = 0.0; public bool $active = false; }
function fifthReadLiteral(array $values): int { return (int)$values['score']; }
function fifthReadString(array $values, string $key): int { return (int)$values[$key]; }
function fifthReadInteger(array $values, int $key): int { return (int)$values[$key]; }
function fifthStoreInteger(FifthAuditBox $box, int $value): int { $box->score = $value; return $value; }
function fifthStoreFloat(FifthAuditBox $box, float $value): int { $box->ratio = $value; return (int)$value; }
function fifthStoreBoolean(FifthAuditBox $box, bool $value): int { $box->active = $value; return (int)$value; }
function fifthMixedAdd(mixed $value, int $delta): int { return (int)($value + $delta); }
function fifthMixedLess(mixed $value, int $limit): int { return (int)($value < $limit); }
function fifthArrayLess(array $values, int $limit): int { return (int)($values['score'] < $limit); }
function fifthInterpolate(string $first, string $second, string $third): string { return "$first:$second:$third"; }
function fifthInstanceOf(mixed $value): int { return (int)($value instanceof FifthAuditBox); }
function fifthScalar(int $value): int { return $value; }

function runFifthAudit(string $case, int $iterations): int {
    $sum = 0;
    switch ($case) {
        case 'read_literal':
            $inputs = [['score' => 11], ['score' => -3], ['score' => 0], ['score' => 7]];
            for ($i = 0; $i < $iterations; ++$i) { $sum += fifthReadLiteral($inputs[$i & 3]); }
            break;
        case 'read_string':
            $inputs = [['score' => 11], ['score' => -3], ['score' => 0], ['score' => 7]];
            for ($i = 0; $i < $iterations; ++$i) { $sum += fifthReadString($inputs[$i & 3], 'score'); }
            break;
        case 'read_integer':
            $inputs = [[11], [-3], [0], [7]];
            for ($i = 0; $i < $iterations; ++$i) { $sum += fifthReadInteger($inputs[$i & 3], 0); }
            break;
        case 'read_mixed_payload':
            $inputs = [[11], ['12'], [null], [3.9]];
            for ($i = 0; $i < $iterations; ++$i) { $sum += fifthReadInteger($inputs[$i & 3], 0); }
            break;
        case 'store_integer':
            $box = new FifthAuditBox();
            for ($i = 0; $i < $iterations; ++$i) { $sum += fifthStoreInteger($box, $i & 15); }
            $sum += $box->score;
            break;
        case 'store_float':
            $box = new FifthAuditBox();
            for ($i = 0; $i < $iterations; ++$i) { $sum += fifthStoreFloat($box, ($i & 15) + 0.5); }
            $sum += (int)$box->ratio;
            break;
        case 'store_boolean':
            $box = new FifthAuditBox();
            for ($i = 0; $i < $iterations; ++$i) { $sum += fifthStoreBoolean($box, ($i & 1) !== 0); }
            $sum += (int)$box->active;
            break;
        case 'mixed_add':
            $inputs = [11, -3, 0, 7];
            for ($i = 0; $i < $iterations; ++$i) { $sum += fifthMixedAdd($inputs[$i & 3], 3); }
            break;
        case 'mixed_add_edge':
            $inputs = [3.5, '3', false, null, -2, 8.0, '12.5', 4];
            for ($i = 0; $i < $iterations; ++$i) { $sum += fifthMixedAdd($inputs[$i & 7], 3); }
            break;
        case 'mixed_less':
            $inputs = [11, -3, 0, 7];
            for ($i = 0; $i < $iterations; ++$i) { $sum += fifthMixedLess($inputs[$i & 3], 5); }
            break;
        case 'mixed_less_edge':
            $inputs = [3.5, '3', false, null, [], 8.0, 'word', 4];
            for ($i = 0; $i < $iterations; ++$i) { $sum += fifthMixedLess($inputs[$i & 7], 5); }
            break;
        case 'array_less':
            $inputs = [['score' => 11], ['score' => -3], ['score' => 0], ['score' => 7]];
            for ($i = 0; $i < $iterations; ++$i) { $sum += fifthArrayLess($inputs[$i & 3], 5); }
            break;
        case 'interpolation':
            $inputs = ['alpha', 'beta', 'gamma', 'delta'];
            for ($i = 0; $i < $iterations; ++$i) { $text = fifthInterpolate($inputs[$i & 3], 'name', 'tail'); $sum += strlen($text); }
            break;
        case 'instanceof':
            $inputs = [new FifthAuditBox(), null, 3, 'word'];
            for ($i = 0; $i < $iterations; ++$i) { $sum += fifthInstanceOf($inputs[$i & 3]); }
            break;
        case 'scalar_control':
            for ($i = 0; $i < $iterations; ++$i) { $sum += fifthScalar($i & 15); }
            break;
        default: throw new RuntimeException('Unknown fifth audit case');
    }
    return $sum;
}
function fifthAuditCpuNs(): int {
    $usage = getrusage();
    return ((int)$usage['ru_utime.tv_sec'] + (int)$usage['ru_stime.tv_sec']) * 1000000000
        + ((int)$usage['ru_utime.tv_usec'] + (int)$usage['ru_stime.tv_usec']) * 1000;
}
function main(int $argc, array $argv): void {
    $case = $argv[1]; $iterations = (int)$argv[2];
    runFifthAudit($case, 1000);
    $cpuStart = fifthAuditCpuNs(); $start = hrtime(true);
    $checksum = runFifthAudit($case, $iterations);
    $wall = hrtime(true) - $start; $cpu = fifthAuditCpuNs() - $cpuStart;
    echo json_encode(['case' => $case, 'iterations' => $iterations, 'ns' => $wall,
        'cpu_ns' => $cpu, 'checksum' => $checksum]), "\n";
}

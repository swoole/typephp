<?php

function ninthTuple2(mixed $value): array { return [$value, $value]; }
function ninthTuple4(mixed $value): array { return [$value, $value, $value, $value]; }
function ninthTuple8(mixed $value): array { return [$value, $value, $value, $value, $value, $value, $value, $value]; }
function ninthPacked2(mixed $value): array { $result = [$value, $value]; return $result; }
function ninthPacked4(mixed $value): array { $result = [$value, $value, $value, $value]; return $result; }
function ninthPacked8(mixed $value): array { $result = [$value, $value, $value, $value, $value, $value, $value, $value]; return $result; }
function ninthStrictFalse(mixed $value): int { return (int)($value === false); }
function ninthStrictTrue(mixed $value): int { return (int)($value !== true); }
function ninthStrictInteger(mixed $value, int $expected): int { return (int)($value === $expected); }
function ninthStrictString(mixed $value, string $expected): int { return (int)($value === $expected); }
function ninthStrictStringPair(string $value, string $expected): int { return (int)($value === $expected); }
function ninthCondition(mixed $value): int { return $value ? 1 : 0; }
function ninthScalar(int $value): int { return $value; }
function ninthFloor(float $value): float { return floor($value); }
function ninthCeil(float $value): float { return ceil($value); }
function ninthSqrt(float $value): float { return sqrt($value); }
function ninthByte(string $bytes, int $offset): int { return ord($bytes[$offset]); }
function ninthWord(string $bytes, int $offset): int { return ord($bytes[$offset]) | (ord($bytes[$offset + 1]) << 8); }
function ninthByteEqual(string $bytes, int $offset): int { return (int)($bytes[$offset] === 'Q'); }
function ninthStringElement(array $values, int $offset): string { return (string)$values[$offset]; }

function ninthPayload(string $case): mixed
{
    if (str_ends_with($case, '_array')) { return [1, 2, 3]; }
    if (str_ends_with($case, '_object')) { return (object)['id' => 1]; }
    if (str_ends_with($case, '_int')) { return 42; }
    return str_repeat('payload', 8);
}

function ninthRun(string $case, int $iterations): int
{
    $sum = 0;
    if (str_starts_with($case, 'packed') || str_starts_with($case, 'tuple')) {
        $payload = ninthPayload($case);
        if (str_starts_with($case, 'tuple2_')) {
            for ($i = 0; $i < $iterations; ++$i) { $values = ninthTuple2($payload); $sum += count($values); }
        } elseif (str_starts_with($case, 'tuple4_')) {
            for ($i = 0; $i < $iterations; ++$i) { $values = ninthTuple4($payload); $sum += count($values); }
        } elseif (str_starts_with($case, 'tuple8_')) {
            for ($i = 0; $i < $iterations; ++$i) { $values = ninthTuple8($payload); $sum += count($values); }
        } elseif (str_starts_with($case, 'packed2_')) {
            for ($i = 0; $i < $iterations; ++$i) { $values = ninthPacked2($payload); $sum += count($values); }
        } elseif (str_starts_with($case, 'packed4_')) {
            for ($i = 0; $i < $iterations; ++$i) { $values = ninthPacked4($payload); $sum += count($values); }
        } else {
            for ($i = 0; $i < $iterations; ++$i) { $values = ninthPacked8($payload); $sum += count($values); }
        }
        return $sum;
    }
    $inputs = [false, true, 0, 1, 'value', '', null, []];
    switch ($case) {
        case 'floor_float':
            for ($i = 0; $i < $iterations; ++$i) { $sum += (int)ninthFloor((float)($i & 1023) / 8.0 - 64.0); }
            break;
        case 'ceil_float':
            for ($i = 0; $i < $iterations; ++$i) { $sum += (int)ninthCeil((float)($i & 1023) / 8.0 - 64.0); }
            break;
        case 'sqrt_float':
            for ($i = 0; $i < $iterations; ++$i) { $sum += (int)ninthSqrt((float)($i & 1023)); }
            break;
        case 'byte_ord':
            $bytes = str_repeat("Qz\0\xff1234", 32);
            for ($i = 0; $i < $iterations; ++$i) { $sum += ninthByte($bytes, $i & 255); }
            break;
        case 'byte_equal':
            $bytes = str_repeat("Qz\0\xff1234", 32);
            for ($i = 0; $i < $iterations; ++$i) { $sum += ninthByteEqual($bytes, $i & 255); }
            break;
        case 'byte_pair':
            $bytes = str_repeat("Qz\0\xff1234", 32);
            for ($i = 0; $i < $iterations; ++$i) { $sum += ninthWord($bytes, ($i & 127) << 1); }
            break;
        case 'string_element':
            $texts = [str_repeat('alpha', 8), str_repeat('beta', 8), str_repeat('gamma', 8), str_repeat('delta', 8)];
            for ($i = 0; $i < $iterations; ++$i) { $text = ninthStringElement($texts, $i & 3); $sum += strlen($text); }
            break;
        case 'strict_false':
            for ($i = 0; $i < $iterations; ++$i) { $sum += ninthStrictFalse($inputs[$i & 7]); }
            break;
        case 'strict_true':
            for ($i = 0; $i < $iterations; ++$i) { $sum += ninthStrictTrue($inputs[$i & 7]); }
            break;
        case 'strict_integer':
            $inputs = [3, 3.0, '3', true, false, null, [], -2];
            for ($i = 0; $i < $iterations; ++$i) { $sum += ninthStrictInteger($inputs[$i & 7], 3); }
            break;
        case 'strict_string':
            $inputs = ['value', 'other', 3, true, 'value', false, null, []];
            for ($i = 0; $i < $iterations; ++$i) { $sum += ninthStrictString($inputs[$i & 7], 'value'); }
            break;
        case 'strict_string_pair':
            $words = ['value', 'other', 'same-length', 'longer-value'];
            for ($i = 0; $i < $iterations; ++$i) { $sum += ninthStrictStringPair($words[$i & 3], 'value'); }
            break;
        case 'condition':
            for ($i = 0; $i < $iterations; ++$i) { $sum += ninthCondition($inputs[$i & 7]); }
            break;
        case 'scalar_control':
            for ($i = 0; $i < $iterations; ++$i) { $sum += ninthScalar($i & 15); }
            break;
        default: throw new RuntimeException('Unknown ninth audit case');
    }
    return $sum;
}

function ninthCpu(): int
{
    $usage = getrusage();
    return ((int)$usage['ru_utime.tv_sec'] + (int)$usage['ru_stime.tv_sec']) * 1000000000
        + ((int)$usage['ru_utime.tv_usec'] + (int)$usage['ru_stime.tv_usec']) * 1000;
}

function ninthObservations(): array
{
    $bytes = '';
    for ($i = 0; $i < 256; ++$i) { $bytes .= chr($i); }
    $values = [];
    for ($i = 0; $i < 256; ++$i) {
        $values[] = ninthByte($bytes, $i);
        $values[] = ninthByte($bytes, $i - 256);
        if ($i < 255) {
            $values[] = ninthWord($bytes, $i);
            $values[] = ninthWord($bytes, $i - 256);
        }
    }
    $values[] = ninthWord($bytes, -1);
    return $values;
}

function main(int $argc, array $argv): void
{
    $case = $argv[1];
    if ($case === 'semantics') {
        echo json_encode(ninthObservations()), "\n";
        return;
    }
    $iterations = (int)$argv[2];
    ninthRun($case, 65536);
    $cpu = ninthCpu();
    $wall = hrtime(true);
    $checksum = ninthRun($case, $iterations);
    $wall = hrtime(true) - $wall;
    $cpu = ninthCpu() - $cpu;
    echo json_encode(['case' => $case, 'iterations' => $iterations, 'checksum' => $checksum,
        'cpu_ns' => $cpu, 'ns' => $wall]), "\n";
}

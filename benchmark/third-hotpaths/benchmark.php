<?php

function strictWord(string $word): int { return (int)($word === 'player'); }
function strictWordControl(string $word): int { return (int)(strcmp($word, 'player') === 0); }
function strictEmpty(string $word): int { return (int)($word !== ''); }
function strictEmptyControl(string $word): int { return (int)(strlen($word) !== 0); }
function strictInteger(mixed $value): int { return (int)($value === 7); }
function strictIntegerControl(mixed $value): int { return (int)(is_int($value) && (int)$value === 7); }
function strictMixedWord(mixed $value): int { return (int)($value === 'player'); }
function strictMixedWordControl(mixed $value): int {
    return (int)(is_string($value) && strcmp((string)$value, 'player') === 0);
}

class AuditConditions
{
    public int $score = 7;
    public bool $enabled = true;
}

function propertyCompare(AuditConditions $object, int $limit): int {
    return (int)($object->score < $limit && $object->score !== 0);
}
function propertyCompareControl(AuditConditions $object, int $limit): int {
    return (int)((int)$object->score < $limit && (int)$object->score !== 0);
}
function propertyCondition(AuditConditions $object, int $value): int {
    return $object->enabled ? $value : 0;
}
function propertyConditionControl(AuditConditions $object, int $value): int {
    return (bool)$object->enabled ? $value : 0;
}
function arrayType(array $values, int $value): int { return is_array($values) ? $value : 0; }
function arrayTypeControl(array $values, int $value): int { return $value; }
function threeStrings(string $left, string $right): string { return $left . ':' . $right; }
function packedDynamic(int $value): array { return [$value, $value + 1, $value + 2]; }
function offsetByte(string $word, int $index): int { return ord($word[$index & 3]); }

function runThirdAudit(string $case, int $iterations): int
{
    $sum = 0;
    switch ($case) {
        case 'strict_string':
            for ($i = 0; $i < $iterations; ++$i) { $sum += strictWord(($i & 1) ? 'player' : 'enemy'); }
            break;
        case 'strict_string_control':
            for ($i = 0; $i < $iterations; ++$i) { $sum += strictWordControl(($i & 1) ? 'player' : 'enemy'); }
            break;
        case 'strict_empty':
            for ($i = 0; $i < $iterations; ++$i) { $sum += strictEmpty(($i & 1) ? 'player' : ''); }
            break;
        case 'strict_empty_control':
            for ($i = 0; $i < $iterations; ++$i) { $sum += strictEmptyControl(($i & 1) ? 'player' : ''); }
            break;
        case 'strict_mixed_int':
            $values = [7, 7.0, '7', null];
            for ($i = 0; $i < $iterations; ++$i) { $sum += strictInteger($values[$i & 3]); }
            break;
        case 'strict_mixed_int_control':
            $values = [7, 7.0, '7', null];
            for ($i = 0; $i < $iterations; ++$i) { $sum += strictIntegerControl($values[$i & 3]); }
            break;
        case 'strict_mixed_string':
            $values = ['player', 7, 'enemy', null];
            for ($i = 0; $i < $iterations; ++$i) { $sum += strictMixedWord($values[$i & 3]); }
            break;
        case 'strict_mixed_string_control':
            $values = ['player', 7, 'enemy', null];
            for ($i = 0; $i < $iterations; ++$i) { $sum += strictMixedWordControl($values[$i & 3]); }
            break;
        case 'property_compare':
            $object = new AuditConditions();
            for ($i = 0; $i < $iterations; ++$i) { $sum += propertyCompare($object, $i & 15); }
            break;
        case 'property_compare_control':
            $object = new AuditConditions();
            for ($i = 0; $i < $iterations; ++$i) { $sum += propertyCompareControl($object, $i & 15); }
            break;
        case 'property_bool':
            $object = new AuditConditions();
            for ($i = 0; $i < $iterations; ++$i) { $sum += propertyCondition($object, $i & 15); }
            break;
        case 'property_bool_control':
            $object = new AuditConditions();
            for ($i = 0; $i < $iterations; ++$i) { $sum += propertyConditionControl($object, $i & 15); }
            break;
        case 'is_array':
            $values = [1, 2, 3];
            for ($i = 0; $i < $iterations; ++$i) { $sum += arrayType($values, $i & 15); }
            break;
        case 'is_array_control':
            $values = [1, 2, 3];
            for ($i = 0; $i < $iterations; ++$i) { $sum += arrayTypeControl($values, $i & 15); }
            break;
        case 'concat_three':
            for ($i = 0; $i < $iterations; ++$i) { $sum += strlen(threeStrings(($i & 1) ? 'alpha' : 'beta', 'omega')); }
            break;
        case 'packed_dynamic':
            for ($i = 0; $i < $iterations; ++$i) { $values = packedDynamic($i & 15); $sum += (int)$values[1]; }
            break;
        case 'ord_offset':
            for ($i = 0; $i < $iterations; ++$i) { $sum += offsetByte('abcd', $i); }
            break;
        default:
            throw new RuntimeException('Unknown case');
    }
    return $sum;
}

function thirdAuditCpuNs(): int
{
    $usage = getrusage();
    return ((int)$usage['ru_utime.tv_sec'] + (int)$usage['ru_stime.tv_sec']) * 1000000000
        + ((int)$usage['ru_utime.tv_usec'] + (int)$usage['ru_stime.tv_usec']) * 1000;
}

function main(int $argc, array $argv): void
{
    $case = $argv[1];
    $iterations = (int)$argv[2];
    runThirdAudit($case, 1000);
    $cpuStart = thirdAuditCpuNs();
    $start = hrtime(true);
    $checksum = runThirdAudit($case, $iterations);
    $elapsed = hrtime(true) - $start;
    $cpuElapsed = thirdAuditCpuNs() - $cpuStart;
    echo json_encode(['case' => $case, 'iterations' => $iterations, 'ns' => $elapsed,
        'cpu_ns' => $cpuElapsed, 'checksum' => $checksum]), "\n";
}

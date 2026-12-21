<?php
function computedClamp(int $value, int $offset): int { return min(255, max(0, $value + $offset)); }
function mixedClamp(mixed $value): mixed { return max($value + 1, 0); }
class ArithmeticProperties { public int $value = 1; public int $scale = 2; public ?int $nullable = null; }
function typedPropertyMath(ArithmeticProperties $object, int $value): int { return ($object->value + $value) * $object->scale; }
function nullablePropertyMath(ArithmeticProperties $object): mixed { return $object->nullable + 1; }
function accumulateMixed(float $sum, mixed $value, mixed $row): float
{
    $sum += $value;
    $sum += $row->amount;
    $sum += $row['amount'];
    return $sum;
}
function accumulateDynamic(mixed $sum, mixed $value): mixed { return $sum += $value; }
function accumulateCount(int $sum, mixed $row): int { return $sum += $row->count; }
function main(): void {}

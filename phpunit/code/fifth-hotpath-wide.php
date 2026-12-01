<?php
use bigint_types;
use decimal_types;
class FifthWideBox { public float $ratio = 0.0; }
function widenedMixedAdd(mixed $value, int $right): mixed { return $value + $right; }
function widenedMixedLess(mixed $value, float $right): bool { return $value < $right; }
function widenedFloatStore(FifthWideBox $box, float $right): void { $box->ratio = $right; }
function widenedBigLiteral(mixed $value): mixed { return $value + 1; }
function widenedDecimalLiteral(mixed $value): bool { return $value < 1.5; }
function main(): void {}

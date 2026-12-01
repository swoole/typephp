<?php
class FifthStoreBox {
    public bool $flag = false;
    public float $ratio = 0.0;
    public ?float $optional = null;
    public int $integer = 0;
    public readonly bool $once;
    public function initReadonly(bool $value): void { $this->once = $value; }
}
function mixedAdd(mixed $value, int $right): mixed { return $value + $right; }
function mixedSub(mixed $value, int $right): mixed { return $value - $right; }
function mixedMul(mixed $value, int $right): mixed { return $value * $right; }
function mixedLess(mixed $value, int $right): bool { return $value < $right; }
function mixedFloatLess(mixed $value, float $right): bool { return $value < $right; }
function mixedEqual(mixed $value, float $right): bool { return $value == $right; }
function mixedBoolean(mixed $value, bool $right): bool { return $value < $right; }
function mixedFloatAdd(mixed $value, float $right): mixed { return $value + $right; }
function mixedUnknown(mixed $value, mixed $right): mixed { return $value + $right; }
function mixedRef(mixed $value, int &$right): mixed { return $value + $right; }
function writeBoolean(FifthStoreBox $box, bool $value): bool { return $box->flag = $value; }
function writeFloat(FifthStoreBox $box, float $value): float { return $box->ratio = $value; }
function writeFloatInteger(FifthStoreBox $box, int $value): void { $box->ratio = $value; }
function writeNullable(FifthStoreBox $box, float $value): void { $box->optional = $value; }
function writeInteger(FifthStoreBox $box, int $value): void { $box->integer = $value; }
function writeUnknown(FifthStoreBox $box, mixed $value): void { $box->flag = $value; }
function nextFloat(): float { return 1.5; }
function writeCall(FifthStoreBox $box): void { $box->ratio = nextFloat(); }
function main(): void {}

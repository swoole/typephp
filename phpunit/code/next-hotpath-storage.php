<?php
function computedClamp(int $value, int $offset): int { return min(255, max(0, $value + $offset)); }
function mixedClamp(mixed $value): mixed { return max($value + 1, 0); }
function sharedLiteral(): array { return ['nested' => [1, 2], 'name' => 'literal']; }
function localLiteral(): int { $value = ['nested' => [1, 2]]; return (int)$value['nested'][0]; }
function dynamicLiteral(int $value): array { return [$value]; }
class LayoutDefaults {
    public const KEY = 'size';
    public const UNIT = 16;
    public static function late(): array { return [static::UNIT]; }
}
function layoutLiteral(): array { return [LayoutDefaults::KEY => [0, LayoutDefaults::UNIT], LayoutDefaults::class]; }
function dynamicClassLiteral(string $class): array { return [$class::UNIT]; }
function dynamicNameLiteral(string $name): array { return [LayoutDefaults::{$name}]; }
class ArithmeticProperties { public int $value = 1; public int $scale = 2; public ?int $nullable = null; }
function typedPropertyMath(ArithmeticProperties $object, int $value): int { return ($object->value + $value) * $object->scale; }
function nullablePropertyMath(ArithmeticProperties $object): mixed { return $object->nullable + 1; }
function main(): void {}
function foldedPrefix(int $index): int { $rows = ['north' => [3, 5], 'south' => [7, 9]]; return (int)$rows['north'][$index & 1]; }
function dynamicPrefix(string $key): int { $rows = ['north' => [3, 5], 'south' => [7, 9]]; return (int)$rows[$key][0]; }
function compactPrefix(): array { $rows = ['north' => [3, 5]]; return compact('rows'); }

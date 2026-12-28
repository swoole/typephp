<?php

final class ThirdHotpathBox {
    public string $word = 'box';
    public function path(): string { return 'root'; }
}
final class ThirdHotpathRoot {
    private ThirdHotpathBox $box;
    public function __construct(ThirdHotpathBox $box) { $this->box = $box; }
    public function concatMethod(string $name): string { return $this->box->path() . '/' . $name . '.php'; }
}
function concatPair(mixed $value): string { return '?q=' . urlencode($value); }
function concatProven(string $left, string $right): string { return $left . ':' . $right; }
function concatNativeResult(string $left, string $right): string { return strtolower($left) . ':' . $right; }
function concatSliceEffect(string $left): string { return substr($left, 1) . ':' . ($left = 'changed'); }
function concatSlice(string $left, string $right): string { return substr($left, 1) . ':' . $right; }
function concatMixed(mixed $left, string $right): string { return $left . ':' . $right; }
function concatAffix(mixed $value): string { return 'a' . "b\0" . $value . '.php'; }
function interpolateAffix(mixed $value): string { return "[$value]"; }
function interpolateMixed(mixed $left, mixed $right): string { return "$left/$right"; }
function concatEffect(mixed $value): string { return $value . '/' . ($value = 'changed'); }
function appendMixed(mixed $value): string {
    $out = '';
    $out .= '<' . $value . '>';
    $out .= "[$value]";
    return $out;
}
function concatProperty(ThirdHotpathBox $box, string $right): string { return $box->word . ':' . $right; }
function concatGlobal(string $right): string { global $word; return $word . ':' . $right; }
function concatStatic(string $right): string { static $word = 'static'; return $word . ':' . $right; }
function literalInteger(mixed $value): bool { return $value === 7; }
function literalString(mixed $value, string $left, string $right): bool { return $value === ($left . $right); }
function literalStringDirect(mixed $value): bool { return $value === "a\0b"; }
function reverseLiteralString(mixed $value): bool { return "a\0b" !== $value; }
function main(): void { global $word; $word = 'global'; }

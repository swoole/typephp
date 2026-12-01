<?php

class ThirdHotpathBox { public string $word = 'box'; }
function concatProven(string $left, string $right): string { return $left . ':' . $right; }
function concatNativeResult(string $left, string $right): string { return substr($left, 1) . ':' . $right; }
function concatMixed(mixed $left, string $right): string { return $left . ':' . $right; }
function concatProperty(ThirdHotpathBox $box, string $right): string { return $box->word . ':' . $right; }
function concatGlobal(string $right): string { global $word; return $word . ':' . $right; }
function concatStatic(string $right): string { static $word = 'static'; return $word . ':' . $right; }
function literalInteger(mixed $value): bool { return $value === 7; }
function literalString(mixed $value, string $left, string $right): bool { return $value === ($left . $right); }
function literalStringDirect(mixed $value): bool { return $value === "a\0b"; }
function reverseLiteralString(mixed $value): bool { return "a\0b" !== $value; }
function main(): void { global $word; $word = 'global'; }


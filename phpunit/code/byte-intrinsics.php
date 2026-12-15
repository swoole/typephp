<?php

function byteNative(string $bytes, int $index): int { return ord($bytes[$index]); }
function bytePair(string $bytes, int $index): int { return ord($bytes[$index]) | (ord($bytes[$index + 1]) << 8); }
function bytePostfix(string $bytes, int $index): int { return ord($bytes[$index++]); }
function byteMixed(mixed $bytes, int $index): int { return ord($bytes[$index]); }
function byteMixedPostfix(mixed $bytes, int $index): int { return ord($bytes[$index++]); }
function byteArray(array $bytes, int $index): int { return ord($bytes[$index]); }
function byteReference(string &$bytes, int $index): int { return ord($bytes[$index]); }
function byteGlobal(int $index): int { global $byteText; return ord($byteText[$index]); }
function byteStatic(int $index): int { static $bytes = 'abc'; return ord($bytes[$index]); }
function byteDynamicIndex(string $bytes, mixed $index): int { return ord($bytes[$index]); }
function byteNamed(string $bytes, int $index): int { return ord(character: $bytes[$index]); }
function chrNative(int $value): string { return chr($value); }
function chrMixed(mixed $value): string { return chr($value); }
function chrNamed(mixed $value): string { return chr(codepoint: $value); }
function chrUnpacked(array $values): string { return chr(...$values); }

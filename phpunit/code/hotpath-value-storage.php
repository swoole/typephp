<?php

function setInt(int $value): bool { return in_array($value, [1, 2, 6, 15], true); }
function setString(string $value): bool { return in_array($value, ['a', 'b', 'c'], true); }
function setMixed(mixed $value): bool { return in_array($value, [1, '1', 'x'], true); }
function setMixedRead(array $row): bool { return in_array($row['needle'], [1, 'x'], true); }
function setLoose(string $value): bool { return in_array($value, [1, 2], false); }
function setLarge(int $value): bool { return in_array($value, [0, 1, 2, 3, 4, 5, 6, 7, 8], true); }
function setNamed(int $value): bool { return in_array(needle: $value, haystack: [1, 2], strict: true); }
function storedSubstring(string $value): int { return strlen(substr($value, 1, 3)); }
function storedHash(string $value): int { return strlen(md5($value)); }
function storedArray(array $value): string { return implode('-', array_values($value)); }
function storedNativeString(): string { return 'text'; }
function useNativeString(): int { return strlen(storedNativeString()); }
function storedNativeArray(): array { return [1, 2]; }
function expressionValues(array $rows): int {
    $sum = 0;
    foreach (array_values($rows) as $value) { $sum += (int)$value; }
    return $sum;
}
function expressionKeys(array $rows): int {
    $sum = 0;
    foreach (array_values($rows) as $key => $value) { $sum += (int)$key + (int)$value; }
    return $sum;
}
function nativeExpression(): int {
    $sum = 0;
    foreach (storedNativeArray() as $value) { $sum += (int)$value; }
    return $sum;
}
function dynamicExpression(callable $rows): int {
    $sum = 0;
    foreach ($rows() as $value) { $sum += (int)$value; }
    return $sum;
}

function looseString(string $value): bool { return in_array($value, ['tag', 'page']); }
function looseInt(int $value): bool { return in_array($value, [200, 404], false); }
function looseField(mixed $row): bool { return in_array($row['type'], ['tag', 'page']); }
function looseProperty(mixed $row): bool { return in_array($row->status, [200, 404]); }
function looseNumeric(mixed $value): bool { return in_array($value, ['0e123', '01']); }
function looseHeterogeneous(mixed $value): bool { return in_array($value, ['tag', 1]); }
function looseLower(mixed $value): bool { return in_array(strtolower($value), ['tag', 'page']); }

<?php

function directIntegerStore(array $values, int $index, string $key, int $value): array {
    $values[$index] = $value;
    $values[$key] = $value;
    return $values;
}
function mixedIntegerStore(array $values, mixed $key, mixed $value): array { $values[$key] = $value; return $values; }
function mixedKeyCounter(array $values, mixed $key): array {
    $values[$key] = ($values[$key] ?? 0) + 1;
    return $values;
}
function mixedReceiverStore(mixed $values, string $key, int $value): mixed { $values[$key] = $value; return $values; }
function assignedStore(array $values, string $key, int $value): int { return $values[$key] = $value; }
function literalStore(array $values, string $name): array { $values['name'] = $name; return $values; }
function numericStringStore(array $values, string $name): array { $values['1'] = $name; return $values; }
function computedStore(mixed $values, string $name): mixed { $values[computedPresenceKey()] = $name; return $values; }
function directPresence(array $values, int $index, string $key): bool { return isset($values[$index], $values[$key]); }
function directCoalesce(array $values, string $key): int { return (int)($values[$key] ?? 7); }
function directMixedCoalesce(array $values, string $key): mixed { return $values[$key] ?? 7; }
function literalPresence(array $values): bool { return isset($values['score']); }
function literalCoalesce(array $values): int { return (int)($values['score'] ?? 7); }
function numericLiteralCoalesce(array $values): int { return (int)($values['2'] ?? 7); }
function mixedDefaultCoalesce(array $values, mixed $fallback): int { return (int)($values['score'] ?? $fallback); }
function mixedKeyCoalesce(array $values, mixed $key): mixed { return $values[$key] ?? 'missing'; }
function mixedReceiverPresence(mixed $values, string $key): bool { return isset($values[$key]); }
function computedPresenceKey(): string { return 'score'; }
function computedPresence(array $values): mixed { return $values[computedPresenceKey()] ?? 'missing'; }
function nestedEmpty(mixed $values, string $key): bool { return empty($values['sub'][$key]); }
function mixedInteger(mixed $values): int { return (int)($values['score'] ?? 7); }
function mixedLength(mixed $values): int { return strlen($values['name'] ?? 'foo'); }
function mixedEquals(mixed $values): bool { return $values['name'] === 'foo'; }
function main(): void {}

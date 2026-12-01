<?php

function directIntegerStore(array $values, int $index, string $key, int $value): array {
    $values[$index] = $value;
    $values[$key] = $value;
    return $values;
}
function mixedIntegerStore(array $values, mixed $key, mixed $value): array { $values[$key] = $value; return $values; }
function mixedReceiverStore(mixed $values, string $key, int $value): mixed { $values[$key] = $value; return $values; }
function assignedStore(array $values, string $key, int $value): int { return $values[$key] = $value; }
function directPresence(array $values, int $index, string $key): bool { return isset($values[$index], $values[$key]); }
function directCoalesce(array $values, string $key): int { return (int)($values[$key] ?? 7); }
function mixedKeyCoalesce(array $values, mixed $key): mixed { return $values[$key] ?? 'missing'; }
function mixedReceiverPresence(mixed $values, string $key): bool { return isset($values[$key]); }
function computedPresenceKey(): string { return 'score'; }
function computedPresence(array $values): mixed { return $values[computedPresenceKey()] ?? 'missing'; }
function main(): void {}

<?php
use varint_types;
function widenedArrayStore(array $values, int $index, int $value): array { $values[$index] = $value; return $values; }
function widenedPresence(array $values, int $index): bool { return isset($values[$index]); }
function widenedCoalesce(array $values): int { return (int)($values['score'] ?? 7); }
function main(): void {}

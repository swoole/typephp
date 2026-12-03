<?php
function capturedStringMap(mixed $value): array { return ['first' => $value, 'second' => 2]; }
function duplicateStringMap(mixed $value): array { return ['same' => $value, 'same' => 2]; }
function constantStringMap(): array { return ['first' => 1, 'second' => 2]; }
function referencedStringMap(mixed &$value): array { return ['value' => &$value]; }
function computedStringMap(string $key, mixed $value): array { return [$key => $value]; }
function mixedKeyMap(mixed $value): array { return ['first' => $value, 1 => 2]; }

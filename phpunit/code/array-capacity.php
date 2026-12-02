<?php
function predictedFor(int $size): array { $out = []; for ($i = 0; $i < $size; ++$i) { $out[] = $i * 2; } return $out; }
function predictedConstant(): array { $out = []; for ($i = 0; $i < 64; $i++) { $out[] = $i; } return $out; }
function predictedForeach(array $input): array { $out = []; foreach ($input as $value) { $out[] = (int)$value + 1; } return $out; }
function filteredForeach(array $input): array { $out = []; foreach ($input as $value) { if ($value) { $out[] = $value; } } return $out; }
function effectfulFor(int $size): array { $out = []; for ($i = 0; $i < $size; ++$i) { $out[] = abs($i); } return $out; }
function changedBound(int $size): array { $out = []; for ($i = 0; $i < $size; ++$i) { $out[] = --$size; } return $out; }
function mixedInput(mixed $input): array { $out = []; foreach ($input as $value) { $out[] = $value; } return $out; }
function referenceBound(int &$size): array { $out = []; for ($i = 0; $i < $size; ++$i) { $out[] = $i; } return $out; }
function tinyConstant(): array { $out = []; for ($i = 0; $i < 8; ++$i) { $out[] = $i; } return $out; }
function capacityMixed(int $value): array { return ['a' => $value, 1 => $value, 'c' => $value, 3 => $value, 'e' => $value, 5 => $value, 'g' => $value, 7 => $value, 'i' => $value]; }
function unpacked(array $input): array { return [1,2,3,4,5,6,7,8,...$input]; }

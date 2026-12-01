<?php
use varint_types;
function widenedMixedAdd(mixed $value, int $right): mixed { return $value + $right; }
function widenedLiteral(mixed $value): mixed { return $value + 1; }
function main(): void {}

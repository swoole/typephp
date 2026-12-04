<?php
use varint_types;

function byteBoxedIndex(string $bytes, int $index): int { return ord($bytes[$index]); }

<?php

function unchangedStrings(int $count): array
{
    $prefix = "head\0";
    $suffix = '.tail';
    $out = '';
    $sum = 0;
    for ($i = 0; $i < $count; $i++) {
        $out = $prefix . $suffix;
        $sum += strlen($out);
    }
    return [$out, $sum];
}

function changingString(int $count): string
{
    $prefix = 'a';
    $out = '';
    for ($i = 0; $i < $count; $i++) {
        $out = $prefix . '!';
        $prefix = 'b';
    }
    return $out;
}

function runtimeStrings(string $prefix, string $suffix): string
{
    return $prefix . $suffix;
}

function usedStringAssignment(string $prefix, string $suffix): string
{
    $out = '';
    return ($out = $prefix . $suffix);
}

function integerStrings(string $prefix, int $id, string $suffix): array
{
    return [$prefix . (string) ($id & 255) . $suffix, "item{$id}.bin"];
}

function mixedIntegerStrings(string $prefix, mixed $id, string $suffix): string
{
    return $prefix . (string) $id . $suffix;
}

function mergedStrings(bool $flag): array
{
    if ($flag) { $value = 'one'; } else { $value = 'two'; }
    return [$value, strlen($value)];
}

function foreachStrings(array $items): string
{
    $prefix = 'x';
    $out = '';
    foreach ($items as $item) {
        $out = "{$prefix}!";
    }
    return $out;
}

function mixedStrings(string $suffix): string
{
    $prefix = 'x';
    $path = 'y';
    return $prefix . $path . '/' . $suffix;
}

function main(): void
{
    var_dump(unchangedStrings(2), changingString(2), runtimeStrings('x', 'y'));
}

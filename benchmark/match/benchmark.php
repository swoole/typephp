<?php

function nestedSmall(int $x): int
{
    return match ($x) {
        match ($x) { 0 => 0, 1 => 1, default => -1 } => 11,
        match ($x) { 2 => 2, 3 => 3, default => -1 } => 22,
        default => 33,
    };
}

function nestedExpr(int $x): int
{
    return match ($x & 7) {
        match ($x & 7) { 0 => 0, 1 => 1, default => -1 } => 11,
        match ($x & 7) { 2 => 2, 3 => 3, default => -1 } => 22,
        default => 33,
    };
}

function nestedMixed(mixed $x): int
{
    return match ($x) {
        match ($x) { 0 => 0, 1 => 1, default => -1 } => 11,
        match ($x) { 2 => 2, 3 => 3, default => -1 } => 22,
        default => 33,
    };
}

function flatWide(int $selector): int
{
    return match ($selector) {
        0 => 1, 1 => 0, 2 => 2, 3 => 2, 4 => 2, 5 => 0, 6 => 1, 7 => 2,
        8 => 0, 9 => 1, 10 => 0, 11 => 1, 12 => 2, 13 => 3, 14 => 2, 15 => 0,
        16 => 0, 17 => 0, 18 => 1, 19 => 3, 20 => 2, 21 => 1, 22 => 1, 23 => 0,
        24 => 1, 25 => 1, 26 => 2, 27 => 0, 28 => 2, 29 => 2, 30 => 2, 31 => 1,
        32 => 0, 33 => 2, 34 => 3, 35 => 2, 36 => 1, 37 => 2, 38 => 0, 39 => 2,
        40 => 0, 41 => 3, 42 => 1, 43 => 3, 44 => 1, 45 => 1, 46 => 0, 47 => 3,
        48 => 1, 49 => 0, 50 => 0, 51 => 0, 52 => 3, 53 => 3, 54 => 1, 55 => 2,
        56 => 1, 57 => 3, 58 => 2, 59 => 1, 60 => 0, 61 => 2, 62 => 1, 63 => 1,
        default => -1,
    };
}

function nestedWide(int $x): int
{
    $subject = $x & 3;
    $selector = ($x >> 2) & 63;
    return match ($subject) {
        match ($selector) {
            0 => 1, 1 => 0, 2 => 2, 3 => 2, 4 => 2, 5 => 0, 6 => 1, 7 => 2,
            8 => 0, 9 => 1, 10 => 0, 11 => 1, 12 => 2, 13 => 3, 14 => 2, 15 => 0,
            16 => 0, 17 => 0, 18 => 1, 19 => 3, 20 => 2, 21 => 1, 22 => 1, 23 => 0,
            24 => 1, 25 => 1, 26 => 2, 27 => 0, 28 => 2, 29 => 2, 30 => 2, 31 => 1,
            32 => 0, 33 => 2, 34 => 3, 35 => 2, 36 => 1, 37 => 2, 38 => 0, 39 => 2,
            40 => 0, 41 => 3, 42 => 1, 43 => 3, 44 => 1, 45 => 1, 46 => 0, 47 => 3,
            48 => 1, 49 => 0, 50 => 0, 51 => 0, 52 => 3, 53 => 3, 54 => 1, 55 => 2,
            56 => 1, 57 => 3, 58 => 2, 59 => 1, 60 => 0, 61 => 2, 62 => 1, 63 => 1,
            default => -1,
        } => 11,
        default => 7,
    };
}

function runCase(string $case, int $iterations): int
{
    $sum = 0;
    // Dispatch outside the loops so each iteration contains a direct AOT call.
    switch ($case) {
        case 'match_nested_small':
            for ($i = 0; $i < $iterations; $i++) { $sum += nestedSmall($i & 7); }
            break;
        case 'match_nested_expr':
            for ($i = 0; $i < $iterations; $i++) { $sum += nestedExpr($i); }
            break;
        case 'match_nested_mixed':
            for ($i = 0; $i < $iterations; $i++) { $sum += nestedMixed($i & 7); }
            break;
        case 'match_nested_64':
            for ($i = 0; $i < $iterations; $i++) { $sum += nestedWide($i & 255); }
            break;
        case 'match_flat_64':
            for ($i = 0; $i < $iterations; $i++) { $sum += flatWide($i & 63); }
            break;
        default:
            throw new RuntimeException('Unknown benchmark case');
    }
    return $sum;
}

function main(int $argc, array $argv): void
{
    $case = $argc > 1 ? $argv[1] : 'match_nested_expr';
    $iterations = $argc > 2 ? (int) $argv[2] : 10000000;
    runCase($case, 2000);
    $start = hrtime(true);
    $checksum = runCase($case, $iterations);
    $elapsed = hrtime(true) - $start;
    echo json_encode(['case' => $case, 'iterations' => $iterations, 'ns' => $elapsed, 'checksum' => $checksum]), "\n";
}

<?php

final class MatchLabels
{
    public const ZERO = 0;
    public const TWO = 2;
}

function matchInteger(int $value): int
{
    return match ($value & 7) {
        MatchLabels::ZERO, 1 => 10,
        MatchLabels::TWO => 20,
        default => 30,
    };
}

function matchMixed(mixed $value): int
{
    return match ($value) { 0 => 10, 1 => 20, default => 30 };
}

function matchDuplicate(int $value): int
{
    return match ($value) { 1 => 10, 1 => 20, default => 30 };
}

function matchStrict(int $value): int
{
    return match ($value) {
        match (true) { true => 2.0 } => 10,
        2 => 20,
        default => 30,
    };
}

function matchFloat(float $value): int
{
    return match ($value + 0.5) { 1.5 => 10, default => 20 };
}

function matchBoolean(bool $value): int
{
    return match (!$value) { true => 10, default => 20 };
}

function matchDeclaredZendProperty(object $value): int
{
    return match ($value->number) { 0 => 10, 1 => 20, default => 30 };
}

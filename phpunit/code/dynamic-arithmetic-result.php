<?php
function dynamicResult(array $values, int $divisor): array
{
    return [$values['x'] / $divisor];
}
function nativeIntResult(int $left, int $right): int
{
    return $left / $right;
}
function nativeFloatResult(float $left, float $right): float
{
    return $left / $right;
}

class ArithmeticInput
{
    protected int $fee;
}

class ArithmeticResult extends ArithmeticInput
{
    public function total($x)
    {
        return $x + $this->fee + 5;
    }

    public function ratio(mixed $x, mixed $y): mixed
    {
        return $x / $y;
    }

    public function optional(mixed $x = 1): mixed
    {
        return $x;
    }
}

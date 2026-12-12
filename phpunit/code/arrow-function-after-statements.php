<?php

class ArrowAfterBox
{
    public int $count = 1;
}

function arrow_after_inc_ref(int &$value): int
{
    $value += 5;
    return $value;
}

function arrow_after_noop(): void
{
}

function arrow_after_compiled_post_inc(ArrowAfterBox $box): Closure
{
    return fn (): int => $box->count++;
}

function arrow_after_local_post_inc(ArrowAfterBox $box): int
{
    $inc = fn (): int => $box->count++;
    return $inc();
}

function arrow_after_error_suppress_var(array $items): Closure
{
    return fn (): mixed => @$items['missing'];
}

function arrow_after_error_suppress_checked(array $items): Closure
{
    return fn (): int => @$items['missing'];
}

function arrow_after_error_suppress_scalar(int $x): Closure
{
    return fn (): int => @intdiv($x, 2);
}

function arrow_after_error_suppress_void(): Closure
{
    return fn () => @arrow_after_noop();
}

function arrow_after_ref_bridge(ArrowAfterBox $box): Closure
{
    return fn (): int => arrow_after_inc_ref($box->count);
}

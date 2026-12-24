<?php

#[Native]
final class NativeSubscriptArgItem
{
    public int $value = 1;
}

function native_subscript_arg_read(NativeSubscriptArgItem $item): int
{
    return $item->value;
}

function native_subscript_arg_sum(std::vector<NativeSubscriptArgItem> $items): int
{
    return native_subscript_arg_read($items[0]);
}

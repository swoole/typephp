<?php

#[Native]
class NativeItem
{
    public int $value;
}

function show_item(#[StdMap(Type::String, NativeItem::class)] $map): void
{
    echo $map['user']->value;
}

function main(): void
{
    $map = std::map(Type::String, NativeItem::class);
    $obj = new NativeItem();
    $obj->value = 2009;
    $map['user'] = $obj;
    show_item($map);
}

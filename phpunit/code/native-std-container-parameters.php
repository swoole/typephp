<?php

#[Native]
class NativeItem
{
    public int $value;
}

function show_item(std::map<string, NativeItem> $map): void
{
    echo $map['user']->value;
}

function main(): void
{
    $map = std::map<string, NativeItem>();
    $obj = new NativeItem();
    $obj->value = 2009;
    $map['user'] = $obj;
    show_item($map);
}

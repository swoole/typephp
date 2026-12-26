<?php

#[Native]
class NativeCounter
{
    public int $value = 10;
    public function add(int $delta): int {}
}

#[Native, CxxInclude(["reader.h"]), CxxExtends("lib::Reader<int, 4>")]
class NativeReader
{
    public function __construct(int $value) {}
    public function read(): int {}
    public function __destruct() {}
}

#[Native, CxxInclude(["<string>"])]
class NativeLabel
{
    #[CxxType(std\string::class)]
    private $bytes = "a\0b";
    public string $name = "ready";
    public function length(): int {}
}

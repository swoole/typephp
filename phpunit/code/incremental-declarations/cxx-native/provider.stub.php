<?php

#[Native]
function storeReader(std::map<string, NativeReader> $items, NativeReader $reader): void {}

#[Native]
function copyReaders(std::map<string, NativeReader> $items): std::map<string, NativeReader> {}

#[Native]
class NativeCounter
{
    public int $value = 10;
    public function add(int $delta): int {}
    public function collect(bool $release): int {}
    public function readFirst(std::vector<NativeReader> $items): int {}
    public function readers(NativeReader $reader, bool $fail = false): std::vector<NativeReader> {}
}

#[Native, CxxInclude(["reader.h"]), CxxExtends("lib::Reader<int, 4>")]
class NativeReader
{
    public function __construct(int $value) {}
    public static function checked(int $value = 38): int {}
    public static function fromArray(std::array<NativeReader, [2]> $items): NativeReader {}
    public function save(std::orderedMap<int, NativeReader> $items): void {}
    public function indexed(): std::orderedMap<int, NativeReader> {}
    public static function pair(NativeReader $reader): std::array<NativeReader, [2]> {}
    public function read(): int {}
    public function __destruct() {}
}

#[Native, CxxInclude(["<string>", "<array>"])]
class NativeLabel
{
    #[CxxType(std\string::class)]
    private $bytes = "a\0b";
    #[CxxType("std::array<std::array<int, 2>, 2>")]
    private $matrix = [[1, 2], [3, 4]];
    public string $name = "ready";
    public function length(): int {}
    public function last(): int {}
}

#[Native, CxxInclude(["reader.h"]), CxxExtends("lib::Resource<3>")]
class NativeLifetime
{
    #[CxxType("lib::Resource<1>")]
    private $first;
    #[CxxType("lib::Resource<2>")]
    private $second;
    public function __construct(bool $fail) {}
    public function __destruct() {}
}

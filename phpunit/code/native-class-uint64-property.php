<?php

#[Native]
class NativeUint64Property
{
    public uint64 $value;

    public function __construct(public uint64 $promoted = 0)
    {
    }

    public function assign(int $input): int
    {
        $this->value = $input;
        return $this->value;
    }
}

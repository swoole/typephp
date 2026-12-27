<?php

use Std\Bin;
use Std\ReadBuffer;
use Std\WriteBuffer;

function editBytes(WriteBuffer $w, ReadBuffer $r, int $value, float $real): int
{
    $w->writeByte($value);
    $w->fill(0, 4);
    $w->writeInt($value, Bin::UInt32BE);
    $w->writeFloat($real, Bin::Float64LE);
    $w->writeInt($w->length() - 4, Bin::UInt32BE);
    $w->writeFloat(format: Bin::Float32BE, value: 1.25);
    $w->writeInt(std::readBuffer('A')->readInt(Bin::UInt8), Bin::UInt8);
    $r->readFloat(Bin::Float32);
    return $r->readInt(Bin::Int16LE);
}

<?php

class TypedArrayPropertyInclusiveUpperBound
{
    public std::list<string> $values = [];
}

function writeTypedArrayPropertyInclusiveUpperBound(TypedArrayPropertyInclusiveUpperBound $box, int $index): void
{
    $box->values[$index] = 'indexed';
    $box->values[count($box->values)] = 'counted';
}

<?php
class TypedArrayPropertyMapAppend
{
    public std::dict<int, string> $value = [];
}
function typedArrayPropertyMapAppend(TypedArrayPropertyMapAppend $box): void
{
    $box->value[] = 'bad';
}

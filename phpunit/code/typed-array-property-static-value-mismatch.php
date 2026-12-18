<?php
#[Native]
class TypedArrayPropertyStaticValueMismatch
{
    public std::list<string> $value = [];
}
function typedArrayPropertyStaticValueMismatch(TypedArrayPropertyStaticValueMismatch $box): void
{
    $box->value[] = 123;
}

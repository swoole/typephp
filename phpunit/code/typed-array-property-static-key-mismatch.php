<?php
class TypedArrayPropertyStaticKeyMismatch
{
    public std::dict<int, string> $value = [];
}
function typedArrayPropertyStaticKeyMismatch(TypedArrayPropertyStaticKeyMismatch $box): void
{
    $box->value['bad'] = 'value';
}

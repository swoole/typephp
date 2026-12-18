<?php

class TypedArrayPropertyReferenceBox
{
    public std::list<int> $numbers = [1];
}

function typedArrayPropertyElementReference(TypedArrayPropertyReferenceBox $box): void
{
    $reference =& $box->numbers[0];
}

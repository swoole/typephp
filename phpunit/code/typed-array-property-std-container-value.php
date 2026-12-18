<?php
class TypedArrayPropertyStdContainerValueBox
{
    public std::list<int> $values = [];
}
function typedArrayPropertyStdContainerValue(TypedArrayPropertyStdContainerValueBox $box): void
{
    $values = std::vector<int>();
    $box->values[] = $values;
}

<?php

#[Native]
class NativeConvertedContainerValue
{
    public int $value;
}

function native_container_conversion(): array
{
    $values = std::vector<NativeConvertedContainerValue>();
    return $values->toArray();
}

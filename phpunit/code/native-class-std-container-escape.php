<?php

#[Native]
class NativeStdContainerEscapeValue {}

function native_std_container_escape(): void
{
    $vector = std::vector<NativeStdContainerEscapeValue>();
    $vector[] = new NativeStdContainerEscapeValue();
    $alias = $vector;
    $phpArray = (array) $alias;
}

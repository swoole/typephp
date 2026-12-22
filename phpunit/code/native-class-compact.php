<?php

#[Native]
class NativeCompactElement
{
    public int $value = 1;
}

function compactNativeReceiver(): array
{
    for ($i = 0; $i < 2; $i++) {
        $entry = new NativeCompactElement();
        $entry->value++;
    }
    return compact([['entry']]);
}

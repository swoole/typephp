<?php

#[Native]
final class NativeForeachMethodItem
{
    public int $value = 1;

    public function doubled(): int
    {
        return $this->value * 2;
    }
}

function native_foreach_method_sum(std::vector<NativeForeachMethodItem> $items): int
{
    $total = 0;
    foreach ($items as $item) {
        $total += $item->value;
        $total += $item->doubled();
    }
    return $total;
}

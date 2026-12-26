<?php

namespace Gui;

final class ChartAxis
{
    public function rangeLabel(array $values): string
    {
        if ($values === []) {
            return 'empty';
        }
        return min($values) . '..' . max($values);
    }
}

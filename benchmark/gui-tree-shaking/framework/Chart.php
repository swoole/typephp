<?php

namespace Gui;

final class Chart extends Widget
{
    private array $values = [];

    public function sample(int $value): void
    {
        $this->values[] = $value;
    }

    public function paint(): string
    {
        $axis = new ChartAxis();
        return $this->caption . ' ' . $axis->rangeLabel($this->values);
    }
}

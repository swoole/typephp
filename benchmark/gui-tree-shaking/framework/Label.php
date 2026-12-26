<?php

namespace Gui;

final class Label extends Widget
{
    private int $value = 0;

    public function setValue(int $value): void
    {
        $this->value = $value;
    }

    public function paint(): string
    {
        return $this->caption . ': ' . $this->value;
    }
}

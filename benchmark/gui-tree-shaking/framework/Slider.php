<?php

namespace Gui;

final class Slider extends Widget
{
    private int $position = 0;

    public function drag(int $x, int $width): void
    {
        $this->position = intdiv(100 * max(0, min($width, $x)), max(1, $width));
    }

    public function paint(): string
    {
        return $this->caption . ' <' . $this->position . '>';
    }
}

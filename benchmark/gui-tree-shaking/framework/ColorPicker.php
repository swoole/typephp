<?php

namespace Gui;

final class ColorPicker extends Widget
{
    private int $rgb = 0;

    public function select(int $red, int $green, int $blue): void
    {
        $this->rgb = ($red << 16) | ($green << 8) | $blue;
    }

    public function paint(): string
    {
        return $this->caption . ' ' . sprintf('#%06X', $this->rgb);
    }
}

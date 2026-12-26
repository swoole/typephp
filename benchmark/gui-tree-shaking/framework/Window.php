<?php

namespace Gui;

final class Window
{
    public function __construct(private string $title, private int $width)
    {
    }

    public function draw(Label $label, Button $plus, Button $minus): string
    {
        $layout = new Column($this->width);
        return 'WINDOW ' . $this->title . ' ' . $this->width . "px\n"
            . $layout->row($label, 0)
            . $layout->row($plus, 1)
            . $layout->row($minus, 2);
    }
}

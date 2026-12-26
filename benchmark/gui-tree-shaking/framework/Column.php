<?php

namespace Gui;

final class Column
{
    public function __construct(private int $width)
    {
    }

    public function row(Widget $widget, int $index): string
    {
        $y = Theme::PADDING + $index * Theme::ROW_HEIGHT;
        $inner = $this->width - 2 * Theme::PADDING;
        return '  y=' . $y . ' w=' . $inner . ' ' . $widget->paint() . "\n";
    }
}

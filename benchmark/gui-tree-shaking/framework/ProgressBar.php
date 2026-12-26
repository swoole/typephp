<?php

namespace Gui;

final class ProgressBar extends Widget
{
    private int $percent = 0;

    public function update(int $value): void
    {
        $this->percent = max(0, min(100, $value));
    }

    public function paint(): string
    {
        return $this->caption . ' ' . str_repeat('#', intdiv($this->percent, 10)) . ' ' . $this->percent . '%';
    }
}

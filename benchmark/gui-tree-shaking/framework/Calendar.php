<?php

namespace Gui;

final class Calendar extends Widget
{
    private int $day = 1;

    public function selectDay(int $day): void
    {
        $this->day = min(31, max(1, $day));
    }

    public function paint(): string
    {
        return $this->caption . ' day ' . $this->day;
    }
}

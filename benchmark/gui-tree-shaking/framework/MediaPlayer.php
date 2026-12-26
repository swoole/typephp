<?php

namespace Gui;

final class MediaPlayer extends Widget
{
    private int $position = 0;

    public function seek(int $seconds): void
    {
        $this->position = max(0, $seconds);
    }

    public function paint(): string
    {
        $clock = new MediaClock();
        return $this->caption . ' ' . $clock->format($this->position);
    }
}

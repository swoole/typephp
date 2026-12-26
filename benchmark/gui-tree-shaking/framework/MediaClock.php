<?php

namespace Gui;

final class MediaClock
{
    public function format(int $seconds): string
    {
        return sprintf('%02d:%02d', intdiv($seconds, 60), $seconds % 60);
    }
}

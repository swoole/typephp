<?php

namespace Gui;

final class BrowserEngine
{
    public function pageTitle(string $url): string
    {
        return 'Page: ' . substr($url, 0, 48);
    }
}

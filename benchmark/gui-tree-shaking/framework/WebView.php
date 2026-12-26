<?php

namespace Gui;

final class WebView extends Widget
{
    private string $url = 'about:blank';

    public function navigate(string $url): void
    {
        $this->url = $url;
    }

    public function paint(): string
    {
        $engine = new BrowserEngine();
        return $this->caption . ' ' . $engine->pageTitle($this->url);
    }
}

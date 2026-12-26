<?php

namespace Gui;

final class TextBox extends Widget
{
    private string $text = '';

    public function insert(string $text): void
    {
        $this->text .= $text;
    }

    public function paint(): string
    {
        return $this->caption . ' > ' . $this->text . '|';
    }
}

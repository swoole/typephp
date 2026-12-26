<?php

namespace Gui;

final class TreeView extends Widget
{
    private array $branches = [];

    public function add(string $label, int $depth): void
    {
        $this->branches[] = str_repeat('  ', $depth) . '+ ' . $label;
    }

    public function paint(): string
    {
        return $this->caption . ' ' . implode(' / ', $this->branches);
    }
}

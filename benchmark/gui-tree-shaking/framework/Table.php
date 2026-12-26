<?php

namespace Gui;

final class Table extends Widget
{
    private array $rows = [];

    public function append(string $key, string $value): void
    {
        $this->rows[] = $key . ' | ' . $value;
    }

    public function paint(): string
    {
        return $this->caption . ' ' . implode('; ', $this->rows);
    }
}

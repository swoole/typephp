<?php

namespace Gui;

final class CheckBox extends Widget
{
    private bool $checked = false;

    public function toggle(): void
    {
        $this->checked = !$this->checked;
    }

    public function paint(): string
    {
        return ($this->checked ? '[x] ' : '[ ] ') . $this->caption;
    }
}

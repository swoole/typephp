<?php

namespace Gui;

abstract class Widget
{
    public function __construct(protected string $caption)
    {
    }

    abstract public function paint(): string;
}

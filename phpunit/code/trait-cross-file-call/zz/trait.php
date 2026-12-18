<?php

namespace CrossFileTrait;

trait AttributeLookup
{
    public function sourcePaths(): array
    {
        return [__DIR__, __FILE__];
    }

    public function getAttribute(string $class = 'default'): string
    {
        return 'attribute:' . $class;
    }
}

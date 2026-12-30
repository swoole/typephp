<?php

namespace TypePhp\Context;

class ScopeContext
{
    /** @var array<string, true> Boxed locals proven bound in this straight-line block. */
    public array $boundStdContainers = [];
}

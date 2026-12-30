<?php

namespace TypePhp\Context;

class ScopeContext
{
    /** @var array<string, true> Std container locals proven bound on the current path. */
    public array $boundStdContainers = [];
}

<?php

namespace TypePhp\Analysis\ValueFlow;

final class Block
{
    public int $id;
    public array $predecessors = [];
    public array $successors = [];
    public array $instructions = [];
    /** Phi functions and unknown inputs defined at block entry. */
    public array $entryValues = [];
    public array $definitions = [];
    public array $incompletePhis = [];
    public bool $sealed = false;

    public function __construct(int $id)
    {
        $this->id = $id;
    }
}

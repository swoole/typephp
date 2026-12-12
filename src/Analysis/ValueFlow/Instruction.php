<?php

namespace TypePhp\Analysis\ValueFlow;

final class Instruction
{
    public const string CONSTANT = 'constant';
    public const string UNKNOWN = 'unknown';
    public const string PHI = 'phi';
    public const string ASSIGN = 'assign';
    public const string CONCAT = 'concat';
    public const string STRLEN = 'strlen';
    public const string IDENTICAL = 'identical';
    public const string BOOLEAN_NOT = 'boolean_not';
    public const string JUMP = 'jump';
    public const string BRANCH = 'branch';
    public const string TERMINATE = 'terminate';

    public int $id;
    public int $block;
    public string $operation;
    /** SSA instruction IDs; phi operands are indexed by incoming edge ID. */
    public array $operands;
    public mixed $data;

    public function __construct(int $id, int $block, string $operation, array $operands, mixed $data)
    {
        $this->id = $id;
        $this->block = $block;
        $this->operation = $operation;
        $this->operands = $operands;
        $this->data = $data;
    }
}

<?php

namespace TypePhp\Analysis\ValueFlow;

/** SCCP over SSA uses and executable CFG edges; analysis never executes user code. */
final class SparseConstantPropagation
{
    // A short chain of $s = $s . $s can otherwise exhaust the compiler's heap.
    private const int MAX_STRING_BYTES = 65536;
    private const int FUNCTION_STRING_BYTES = 1048576;
    private int $remainingBytes;
    private Graph $graph;
    private array $values = [];
    private array $users = [];
    private array $executableBlocks = [];
    private array $feasibleEdges = [];
    private array $worklist = [];
    private array $queued = [];

    /** @return array<int, LatticeValue> */
    public function solve(Graph $graph): array
    {
        $this->graph = $graph;
        $this->remainingBytes = self::FUNCTION_STRING_BYTES;
        $this->values = [];
        $this->users = $graph->users();
        $this->executableBlocks = [];
        $this->feasibleEdges = [];
        $this->worklist = [];
        $this->queued = [];
        foreach ($graph->instructions as $instruction) {
            $this->values[$instruction->id] = new LatticeValue();
        }
        $this->activateBlock(0);
        for ($head = 0; $head < count($this->worklist); ++$head) {
            $id = $this->worklist[$head];
            unset($this->queued[$id]);
            $instruction = $graph->instructions[$id];
            if ($instruction->operation === Instruction::JUMP) {
                $this->activateEdge($instruction->data[0]);
                continue;
            }
            if ($instruction->operation === Instruction::BRANCH) {
                $condition = $this->values[$instruction->operands[0]];
                if ($condition->state === LatticeValue::CONSTANT) {
                    $this->activateEdge($instruction->data[$condition->value ? 0 : 1]);
                } elseif ($condition->state !== LatticeValue::UNSEEN) {
                    // Even a one-byte string can be either "0" or a truthy byte.
                    foreach ($instruction->data as $edge) {
                        $this->activateEdge($edge);
                    }
                }
                continue;
            }
            if ($this->values[$id]->state !== LatticeValue::OVERDEFINED
                && $this->values[$id]->merge($this->evaluate($instruction))) {
                foreach ($this->users[$id] as $user) {
                    if (isset($this->executableBlocks[$graph->instructions[$user]->block])) {
                        $this->enqueue($user);
                    }
                }
            }
        }
        return $this->values;
    }

    private function enqueue(int $instruction): void
    {
        if (!isset($this->queued[$instruction])) {
            $this->queued[$instruction] = true;
            $this->worklist[] = $instruction;
        }
    }

    private function activateBlock(int $block): void
    {
        if (isset($this->executableBlocks[$block])) {
            return;
        }
        $this->executableBlocks[$block] = true;
        foreach (array_merge($this->graph->blocks[$block]->entryValues, $this->graph->blocks[$block]->instructions) as $id) {
            $this->enqueue($id);
        }
    }

    private function activateEdge(int $edge): void
    {
        if (isset($this->feasibleEdges[$edge])) {
            return;
        }
        $this->feasibleEdges[$edge] = true;
        $target = $this->graph->edges[$edge]['to'];
        if (!isset($this->executableBlocks[$target])) {
            $this->activateBlock($target);
            return;
        }
        foreach ($this->graph->blocks[$target]->entryValues as $phi) {
            $this->enqueue($phi);
        }
    }

    private function evaluate(Instruction $instruction): LatticeValue
    {
        if ($instruction->operation === Instruction::CONSTANT) {
            return new LatticeValue(LatticeValue::CONSTANT, $instruction->data);
        }
        if ($instruction->operation === Instruction::UNKNOWN || $instruction->operation === Instruction::TERMINATE) {
            return new LatticeValue(LatticeValue::OVERDEFINED);
        }
        if ($instruction->operation === Instruction::PHI) {
            $result = new LatticeValue();
            foreach ($instruction->operands as $edge => $operand) {
                if (isset($this->feasibleEdges[$edge])) {
                    $result->merge($this->values[$operand]);
                    if ($result->state === LatticeValue::OVERDEFINED) {
                        break;
                    }
                }
            }
            return $result;
        }
        if ($instruction->operation === Instruction::ASSIGN) {
            // The prior value is a lifetime dependency, not the assigned value.
            return $this->values[$instruction->operands[0]];
        }
        $unseen = false;
        foreach ($instruction->operands as $operand) {
            $state = $this->values[$operand]->state;
            if ($state === LatticeValue::OVERDEFINED) {
                return new LatticeValue(LatticeValue::OVERDEFINED);
            }
            $unseen = $unseen || $state === LatticeValue::UNSEEN;
        }
        if ($unseen) {
            return new LatticeValue();
        }
        if ($instruction->operation === Instruction::CONCAT) {
            return $this->concatenate($instruction);
        }
        if ($instruction->operation === Instruction::STRLEN) {
            $length = $this->values[$instruction->operands[0]]->stringLength();
            return $length === null ? new LatticeValue(LatticeValue::OVERDEFINED)
                : new LatticeValue(LatticeValue::CONSTANT, $length);
        }
        foreach ($instruction->operands as $operand) {
            if ($this->values[$operand]->state !== LatticeValue::CONSTANT) {
                return new LatticeValue(LatticeValue::OVERDEFINED);
            }
        }
        $left = $this->values[$instruction->operands[0]]->value;
        $right = isset($instruction->operands[1]) ? $this->values[$instruction->operands[1]]->value : null;
        return match ($instruction->operation) {
            Instruction::IDENTICAL => new LatticeValue(LatticeValue::CONSTANT, $left === $right),
            Instruction::BOOLEAN_NOT => new LatticeValue(LatticeValue::CONSTANT, !$left),
            default => new LatticeValue(LatticeValue::OVERDEFINED),
        };
    }

    private function concatenate(Instruction $instruction): LatticeValue
    {
        $bytes = 0;
        $exact = true;
        $parts = [];
        foreach ($instruction->operands as $operand) {
            $part = $this->values[$operand];
            $length = $part->stringLength();
            if ($length === null || $length > self::MAX_STRING_BYTES - $bytes) {
                return new LatticeValue(LatticeValue::OVERDEFINED);
            }
            $bytes += $length;
            $exact = $exact && $part->state === LatticeValue::CONSTANT;
            if ($exact) {
                $parts[] = $part->value;
            }
        }
        if (!$exact || $bytes > $this->remainingBytes) {
            return new LatticeValue(LatticeValue::STRING_LENGTH, $bytes);
        }
        $this->remainingBytes -= $bytes;
        return new LatticeValue(LatticeValue::CONSTANT, implode('', $parts));
    }
}

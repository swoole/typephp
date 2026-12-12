<?php

namespace TypePhp\Analysis\ValueFlow;

use PhpParser\Node;
use SplObjectStorage;

/** Analysis IR only: each instruction defines one SSA value. The source AST stays intact. */
final class Graph
{
    /** @var Block[] */
    public array $blocks = [];
    /** @var Instruction[] */
    public array $instructions = [];
    /** @var array<int, array{from: int, to: int}> */
    public array $edges = [];
    /** @var SplObjectStorage<Node, int> */
    public SplObjectStorage $expressions;

    public function __construct()
    {
        $this->expressions = new SplObjectStorage();
        $this->addBlock();
    }

    public function addBlock(): int
    {
        $id = count($this->blocks);
        $this->blocks[$id] = new Block($id);
        return $id;
    }

    public function addEdge(int $from, int $to): int
    {
        $id = count($this->edges);
        $this->edges[$id] = ['from' => $from, 'to' => $to];
        $this->blocks[$from]->successors[] = $id;
        $this->blocks[$to]->predecessors[] = $id;
        return $id;
    }

    public function addInstruction(int $block, string $operation, array $operands = [], mixed $data = null): int
    {
        $id = count($this->instructions);
        $this->instructions[$id] = new Instruction($id, $block, $operation, $operands, $data);
        if ($operation === Instruction::PHI) {
            $this->blocks[$block]->entryValues[] = $id;
        } else {
            $this->blocks[$block]->instructions[] = $id;
        }
        return $id;
    }

    public function readVariable(int $block, string $name): int
    {
        $scope = $this->blocks[$block];
        if (isset($scope->definitions[$name])) {
            return $scope->definitions[$name];
        }
        if (!$scope->sealed) {
            $phi = $this->addInstruction($block, Instruction::PHI);
            $scope->definitions[$name] = $phi;
            $scope->incompletePhis[$name] = $phi;
            return $phi;
        }
        if ($scope->predecessors === []) {
            return $scope->definitions[$name] = $this->addInstruction($block, Instruction::UNKNOWN);
        }
        if (count($scope->predecessors) === 1) {
            $predecessor = $this->edges[$scope->predecessors[0]]['from'];
            return $scope->definitions[$name] = $this->readVariable($predecessor, $name);
        }
        // Install the definition before following back edges, which may read it.
        $phi = $this->addInstruction($block, Instruction::PHI);
        $scope->definitions[$name] = $phi;
        $this->fillPhi($block, $name, $phi);
        return $phi;
    }

    public function seal(): void
    {
        foreach ($this->blocks as $block) {
            $block->sealed = true;
            foreach ($block->incompletePhis as $name => $phi) {
                $this->fillPhi($block->id, $name, $phi);
            }
            $block->incompletePhis = [];
        }
    }

    private function fillPhi(int $block, string $name, int $phi): void
    {
        foreach ($this->blocks[$block]->predecessors as $edge) {
            $this->instructions[$phi]->operands[$edge] = $this->readVariable($this->edges[$edge]['from'], $name);
        }
        if ($this->blocks[$block]->predecessors === []) {
            $this->instructions[$phi]->operation = Instruction::UNKNOWN;
        }
    }

    /** @return array<int, list<int>> Def-use chains, including phi and branch users. */
    public function users(): array
    {
        $users = array_fill(0, count($this->instructions), []);
        foreach ($this->instructions as $instruction) {
            foreach (array_unique($instruction->operands) as $operand) {
                $users[$operand][] = $instruction->id;
            }
        }
        return $users;
    }
}

<?php

namespace TypePhp\Analysis;

use PhpParser\Node\Expr;
use SplObjectStorage;
use TypePhp\Analysis\ValueFlow\Graph;
use TypePhp\Analysis\ValueFlow\Instruction;
use TypePhp\Analysis\ValueFlow\LatticeValue;

/** Only export facts usable by lowering, without retaining the analysis graph. */
final class LocalStringFacts
{
    /** @var SplObjectStorage<Expr, string|int> Exact bytes or just a proven byte length. */
    private SplObjectStorage $reads;
    /** @var SplObjectStorage<Expr\Assign, string> */
    private SplObjectStorage $repeatedStores;

    public function __construct()
    {
        $this->reads = new SplObjectStorage();
        $this->repeatedStores = new SplObjectStorage();
    }

    /** @param array<int, LatticeValue> $values */
    public static function fromGraph(Graph $graph, array $values): self
    {
        $facts = new self();
        foreach ($graph->expressions as $expression) {
            $id = $graph->expressions[$expression];
            $value = $values[$id];
            $length = $value->stringLength();
            if ($length === null) {
                continue;
            }
            if ($expression instanceof Expr\Assign) {
                // Assignments are never pure reads, even if their result is constant.
                if ($value->state === LatticeValue::CONSTANT && self::reachesOwnStore($graph, $id)) {
                    $facts->repeatedStores[$expression] = $value->value;
                }
            } elseif ($expression instanceof Expr) {
                $facts->reads[$expression] = $value->state === LatticeValue::CONSTANT ? $value->value : $length;
            }
        }
        return $facts;
    }

    public function constant(Expr $expression): ?string
    {
        $fact = $this->reads[$expression] ?? null;
        return is_string($fact) ? $fact : null;
    }

    public function length(Expr $expression): ?int
    {
        $fact = $this->reads[$expression] ?? null;
        return is_string($fact) ? strlen($fact) : $fact;
    }

    public function repeatedStore(Expr\Assign $assignment): ?string
    {
        return $this->repeatedStores[$assignment] ?? null;
    }

    // A store may reach itself through loop phis without an intervening write.
    // This is a profitability test only. Other incoming edges may carry any
    // value, so lowering must still test identity at the actual write site.
    private static function reachesOwnStore(Graph $graph, int $id): bool
    {
        $pending = [$graph->instructions[$id]->operands[1]];
        $seen = [];
        while ($pending !== []) {
            $previous = array_pop($pending);
            if ($previous === $id) {
                return true;
            }
            $definition = $graph->instructions[$previous];
            if ($definition->operation === Instruction::PHI && !isset($seen[$previous])) {
                $seen[$previous] = true;
                foreach ($definition->operands as $input) {
                    $pending[] = $input;
                }
            }
        }
        return false;
    }
}

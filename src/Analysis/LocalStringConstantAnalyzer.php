<?php

namespace TypePhp\Analysis;

use Closure;
use PhpParser\Node\Expr;
use TypePhp\Analysis\ValueFlow\Builder;
use TypePhp\Analysis\ValueFlow\SparseConstantPropagation;

/** Adapts shared scalar SSA facts to the string optimizations currently emitted. */
final class LocalStringConstantAnalyzer
{
    private Closure $argumentIsReadOnly;
    private Closure $foldableCall;

    public function __construct(callable $argumentIsReadOnly, ?callable $foldableCall = null)
    {
        $this->argumentIsReadOnly = Closure::fromCallable($argumentIsReadOnly);
        $this->foldableCall = $foldableCall === null
            ? static fn (Expr\FuncCall $call): ?string => null : Closure::fromCallable($foldableCall);
    }

    public function analyze(array $statements, array $referenceParameters = [], array $stringParameters = []): LocalStringFacts
    {
        $builder = new Builder($this->argumentIsReadOnly, $this->foldableCall);
        $graph = $builder->build($statements, $referenceParameters, $stringParameters);
        if ($graph === null) {
            return new LocalStringFacts();
        }
        return LocalStringFacts::fromGraph($graph, (new SparseConstantPropagation())->solve($graph));
    }
}

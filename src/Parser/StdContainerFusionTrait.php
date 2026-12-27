<?php

namespace TypePhp\Parser;

use PhpParser\Node;
use PhpParser\Node\Expr;
use TypePhp\Analysis\NativeContainerSlotAnalyzer;
use TypePhp\Syntax\GenericLowering;
use TypePhp\Type;

/** Combine adjacent, non-escaping container stages before lowering their receivers. */
trait StdContainerFusionTrait
{
    private const array STD_FUSION_STAGES = ['filter', 'map', 'slice', 'keys', 'values'];
    private const array STD_FUSION_METHODS = [
        'filter', 'map', 'slice', 'keys', 'values', 'reduce', 'count', 'first', 'last', 'isempty', 'contains', 'indexof',
        'getordefault', 'keyexists',
    ];

    /** Analyze only named, locally constructed containers, never parameters or fields. */
    protected function prepareNativeContainerSlots(array $stmts): void
    {
        $factories = [];
        foreach ($stmts as $stmt) {
            if (!$stmt instanceof Node\Stmt\Expression || !$stmt->expr instanceof Expr\Assign
                || !$stmt->expr->var instanceof Expr\Variable || !is_string($stmt->expr->var->name)
                || !$stmt->expr->expr instanceof Expr\StaticCall) {
                continue;
            }
            $factory = $stmt->expr->expr;
            $contract = $factory->getAttribute(GenericLowering::FACTORY);
            $name = $stmt->expr->var->name;
            if ($contract === null || !$factory->name instanceof Node\Identifier
                || !in_array($factory->name->toLowerString(), ['vector', 'array', 'map', 'orderedmap'], true)
                || $this->hasVar($this->escapeVarName($name))) {
                continue;
            }
            $info = $this->parseStdContract($contract);
            if (isset($info['decl']) && $this->isNativePointerClass($info['class'] ?? '')
                && count($info['dimensions'] ?? []) <= 1) {
                $factories[$name] = ['assignment' => $stmt->expr, 'size' => $info['dimensions'][0] ?? 0];
            }
        }
        if (!$factories) {
            return;
        }
        foreach ($this->useFunctions as $import) {
            if (in_array(strtolower(ltrim($import, '\\')), ['compact', 'get_defined_vars', 'extract'], true)) {
                return;
            }
        }
        // Only parameter bindings guarded by genNativeObjectParameterChecks()
        // hold at entry. Local receiver facts can depend on a later assignment.
        $parameters = [];
        foreach ($this->functionDef->argInfoList as $argument) {
            if (!$argument->nullable && !$argument->variadic && !$argument->byRef
                && $this->isNativePointerClass($argument->declaredClass ?: $argument->class)) {
                $parameters[$argument->phpName ?: $argument->name] = true;
            }
        }
        $this->context->nonNullNativeSlots = (new NativeContainerSlotAnalyzer($factories))->analyze($stmts, $parameters);
    }

    /**
     * Find adjacent consumers only in a complete function body.
     * @return array<int, list<Node\Stmt>> One or two consumers by producer index.
     */
    private function stdPipelineConsumers(array $stmts): array
    {
        if ($this->debug || $this->inGeneratorBody || $this->context->inClosure
            || $this->context->scopeLevel !== 1 || $this->functionDef === null || count($stmts) < 2) {
            return [];
        }
        $next = [];
        $uses = [];
        $previous = null;
        foreach ($stmts as $i => $stmt) {
            if ($previous !== null && ($stmt instanceof Node\Stmt\Return_ || $stmt instanceof Node\Stmt\Foreach_
                || ($stmt instanceof Node\Stmt\Expression && $stmt->expr instanceof Expr\Assign))) {
                $next[$previous] = $stmt;
            }
            $previous = null;
            if ($stmt instanceof Node\Stmt\Expression && $stmt->expr instanceof Expr\Assign
                && $stmt->expr->var instanceof Expr\Variable && is_string($stmt->expr->var->name)
                && $stmt->expr->expr instanceof Expr\MethodCall && $stmt->expr->expr->name instanceof Node\Identifier
                && in_array($stmt->expr->expr->name->toLowerString(), self::STD_FUSION_STAGES, true)) {
                $previous = $i;
                $uses[$stmt->expr->var->name] = 0;
            }
        }
        if (!$next) {
            return [];
        }
        $dynamic = ['compact', 'get_defined_vars', 'extract'];
        foreach ($this->useFunctions as $import) {
            if (in_array(strtolower(ltrim($import, '\\')), $dynamic, true)) {
                return [];
            }
        }
        // Count writes as well as reads, including references, closure captures
        // and nested blocks. A name-based lookup can observe an unmentioned local.
        $unsafe = (new \PhpParser\NodeFinder())->findFirst($stmts, static function (Node $node) use (&$uses, $dynamic): bool {
            if ($node instanceof Expr\Variable) {
                if (!is_string($node->name)) {
                    return true;
                }
                if (isset($uses[$node->name])) {
                    ++$uses[$node->name];
                }
            }
            return $node instanceof Node\Stmt\Goto_ || $node instanceof Node\Stmt\Label
                || $node instanceof Expr\Eval_ || $node instanceof Expr\Include_
                || ($node instanceof Expr\FuncCall && (!$node->name instanceof Node\Name
                    || in_array(strtolower($node->name->getLast()), $dynamic, true)));
        });
        if ($unsafe !== null) {
            return [];
        }
        $linear = array_is_list($stmts);
        foreach ($next as $i => $stmt) {
            $occurrences = $uses[$stmts[$i]->expr->var->name];
            if ($occurrences === 2) {
                $next[$i] = [$stmt];
            } elseif ($occurrences === 3 && $linear && isset($stmts[$i + 2])) {
                $next[$i] = [$stmt, $stmts[$i + 2]];
            } else {
                unset($next[$i]);
            }
        }
        return $next;
    }

    /**
     * Only a fresh local followed immediately by two independent scalar
     * assignments is eligible. Complete all checks before emitting either one.
     */
    private function tryFuseStdPair(Node\Stmt\Expression $stmt, array $uses): ?array
    {
        $name = $stmt->expr->var->name;
        $producer = $stmt->expr->expr;
        if ($name === 'this' || $this->isSuperGlobal($name) || $this->hasVar($this->escapeVarName($name))) {
            return null;
        }
        $first = $producer;
        while ($first->var instanceof Expr\MethodCall) {
            $first = $first->var;
        }
        if (!$first->var instanceof Expr\Variable || !is_string($first->var->name)) {
            return null;
        }
        $source = $this->escapeVarName($first->var->name);
        if (!$this->isStdVector($source) && !$this->isStdArray($source)) {
            return null;
        }

        $targets = [$name => true];
        $calls = [];
        foreach ($uses as $use) {
            if (!$use instanceof Node\Stmt\Expression || !$use->expr instanceof Expr\Assign) {
                return null;
            }
            $target = $use->expr->var;
            if (!$target instanceof Expr\Variable || !is_string($target->name) || isset($targets[$target->name])
                || $target->name === 'this' || $this->isSuperGlobal($target->name)
                || $this->hasVar($this->escapeVarName($target->name))) {
                return null;
            }
            $targets[$target->name] = true;
            $call = $use->expr->expr;
            if ($call instanceof Expr\FuncCall && $this->isContextBuiltinCall($call, 'count', 1, 1)) {
                $call = new Expr\MethodCall($call->args[0]->value, 'count');
            }
            if (!$call instanceof Expr\MethodCall || !$call->var instanceof Expr\Variable
                || $call->var->name !== $name || !$call->name instanceof Node\Identifier) {
                return null;
            }
            $method = $call->name->toLowerString();
            if (!in_array($method, ['count', 'reduce'], true) || $this->stdMethodArgumentError($call, $method) !== null) {
                return null;
            }
            $calls[] = $method === 'count' ? null : $call;
        }

        // Reuse the guarded foreach plan: the shared loop needs every mapped
        // value, even when one of the consumers only counts the matches.
        if ($calls === [null, null]) {
            return null;
        }
        $plan = $this->planStdFusion($producer, 'foreach', false);
        if ($plan === null || $plan[0] !== $first) {
            return null;
        }
        $reductions = [];
        foreach ($calls as $call) {
            if ($call === null) {
                $reductions[] = null;
                continue;
            }
            // Neither result exists yet. Reject dependencies before resolving
            // the signature, but allow a shadowing callback parameter.
            $callback = $call->args[0]->value;
            $seed = $call->args[1]->value;
            if (!$callback instanceof Expr\ArrowFunction && !$callback instanceof Expr\Closure) {
                return null;
            }
            if ($seed instanceof Expr\Variable) {
                if (!is_string($seed->name) || isset($targets[$seed->name])) {
                    return null;
                }
            } elseif (!$seed instanceof Node\Scalar && !$this->isScalarBool($seed)
                && !(($seed instanceof Expr\UnaryMinus || $seed instanceof Expr\UnaryPlus)
                    && $seed->expr instanceof Node\Scalar)) {
                return null;
            }
            foreach ($this->collectClosureUses($callback) as $capture) {
                if (!is_string($capture->var->name) || isset($targets[$capture->var->name])) {
                    return null;
                }
            }
            $signature = $this->prepareStdReduction($call, $plan[3], $plan[8]);
            if ($signature === null || !$this->canSkipStdCallback($callback, $signature, true, $plan[8])) {
                return null;
            }
            $reductions[] = $signature;
        }

        $outputs = [];
        $assignments = [];
        foreach ($uses as $index => $use) {
            $output = $this->addTmpVar($reductions[$index]['result'] ?? Type::INT);
            $outputs[] = $output;
            $assignment = clone $use;
            $assignment->expr = clone $use->expr;
            $assignment->expr->expr = new Expr\Variable($output);
            $assignments[] = $assignment;
        }
        $code = $this->withIndentedBlock(function () use ($source, $plan, $calls, $reductions, $outputs): string {
            [$loop, $before, $after] = $this->captureStmtLines(
                fn() => $this->emitStdPairLoop($source, $plan, $calls, $reductions, $outputs),
            );
            return '{' . PHP_EOL . $this->formatCapturedStmtLines($before) . $this->getIndent() . $loop . PHP_EOL
                . $this->formatCapturedStmtLines($after) . $this->getIndent(0) . '}';
        });
        return [$code, $assignments[0], $assignments[1]];
    }

    private function emitStdPairLoop(string $source, array $plan, array $calls, array $reductions, array $outputs): string
    {
        [$head, , $value] = $this->emitStdFusionLoopHead($source, $plan);
        $tail = '';
        foreach ($calls as $index => $call) {
            $output = $outputs[$index];
            if ($call === null) {
                $this->addBeforeStmtLine("$output = 0;");
                $head .= $this->getIndent(2) . "++$output;" . PHP_EOL;
                continue;
            }
            $signature = $reductions[$index];
            $callback = $this->stdAlgorithmCallback(
                $call->args[0]->value, $signature, $this->stdValueStorage($plan[3]), true, borrow: true,
            );
            // Keep the accumulator in its declared storage even for an empty
            // input. Promote it to its PHP scalar type only after the loop.
            $info = ['type' => $signature['result'], 'class' => null, 'valueStorage' => $signature['widths'][0] ?? null];
            $initial = $this->stdMethodValue($info, $call->args[1]->value);
            $type = $this->getStdContainerElementType($this->stdValueStorage($info), null);
            $acc = $this->genTmpVarName();
            $this->addBeforeStmtLine("$type $acc = $initial;");
            $head .= $this->getIndent(2) . "$acc = $callback($acc, $value);" . PHP_EOL;
            $tail .= PHP_EOL . $this->getIndent() . "$output = " . $this->promoteStdValue($info, $acc) . ';';
        }
        return $head . $this->getIndent() . '}' . $tail;
    }

    /** Clone just the receiver path. Other uses and the original AST stay intact. */
    private function joinStdReceiver(Expr $expr, string $name, Expr\MethodCall $producer): ?Expr
    {
        if ($expr instanceof Expr\Variable && $expr->name === $name) {
            return $producer;
        }
        if (!$expr instanceof Expr\MethodCall || !$expr->name instanceof Node\Identifier
            || !in_array($expr->name->toLowerString(), self::STD_FUSION_STAGES, true)) {
            return null;
        }
        $receiver = $this->joinStdReceiver($expr->var, $name, $producer);
        if ($receiver === null) {
            return null;
        }
        $copy = clone $expr;
        $copy->var = $receiver;
        return $copy;
    }

    private function forwardStdTemporary(Node\Stmt\Expression $stmt, Node\Stmt $next): ?Node\Stmt
    {
        $name = $stmt->expr->var->name;
        $producer = $stmt->expr->expr;
        if ($name === 'this' || $this->hasVar($this->escapeVarName($name))) {
            return null;
        }
        $first = $producer;
        while ($first->var instanceof Expr\MethodCall) {
            $first = $first->var;
        }
        if (!$first->var instanceof Expr\Variable || !is_string($first->var->name)
            || !$this->isStdContainer($this->escapeVarName($first->var->name))) {
            return null;
        }

        $assign = $next instanceof Node\Stmt\Expression && $next->expr instanceof Expr\Assign;
        $loop = $next instanceof Node\Stmt\Foreach_ && !$next->byRef;
        if ($assign) {
            $target = $next->expr->var;
            if (!$target instanceof Expr\Variable || !is_string($target->name)
                || $this->hasVar($this->escapeVarName($target->name))) {
                return null;
            }
            $use = $next->expr->expr;
        } elseif ($loop || ($next instanceof Node\Stmt\Return_ && !$this->functionDef->returnsByRef)) {
            $use = $next->expr;
        } else {
            return null;
        }
        if ($loop) {
            $call = $this->joinStdReceiver($use, $name, $producer);
            if ($call === null || !($plan = $this->planStdFusion($call, 'foreach', false))
                || $plan[0] !== $first || !$this->canStreamStdForeach($next, $plan[3])) {
                return null;
            }
        } else {
            $comparison = null;
            if ($use instanceof Expr\BinaryOp) {
                $parts = $this->stdCountComparison($use);
                if ($parts === null) {
                    return null;
                }
                $comparison = clone $use;
                [$use, , , $side] = $parts;
            } elseif ($use instanceof Expr\FuncCall && $this->isContextBuiltinCall($use, 'count', 1, 1)) {
                $use = new Expr\MethodCall($use->args[0]->value, 'count');
            }
            if ($use instanceof Expr\ArrayDimFetch && $use->dim !== null) {
                $method = 'offsetget';
            } elseif ($use instanceof Expr\MethodCall && $use->name instanceof Node\Identifier) {
                $method = $use->name->toLowerString();
                if (!in_array($method, self::STD_FUSION_METHODS, true)
                    || $this->stdMethodArgumentError($use, $method) !== null) {
                    return null;
                }
            } else {
                return null;
            }
            $receiver = $this->joinStdReceiver($use->var, $name, $producer);
            if ($receiver === null) {
                return null;
            }
            $call = clone $use;
            $call->var = $receiver;
            $plan = $this->prepareStdTransforms($call, $method, $comparison !== null);
            // A hash-map rebuild may split the chain. Only forward through
            // a plan that consumes the original producer.
            if ($plan === null || $plan[0] !== $first) {
                return null;
            }
            if ($comparison !== null) {
                $comparison->$side = $call;
                $call = $comparison;
            }
        }
        $result = clone $next;
        if ($assign) {
            $result->expr = clone $next->expr;
            $result->expr->expr = $call;
        } else {
            $result->expr = $call;
        }
        return $result;
    }

    /** Validate the full chain before evaluating the source or emitting any captures. */
    private function planStdFusion(
        Expr\MethodCall|Expr\ArrayDimFetch $call,
        string $method,
        bool $terminal,
        bool $bounded = false,
    ): ?array
    {
        $lookup = $method === 'getordefault' || $method === 'keyexists' || $method === 'offsetget';
        $orderIndependent = $lookup || in_array($method, ['count', 'isempty', 'contains'], true);
        $chain = [];
        $cursor = $terminal ? $call->var : $call;
        while ($cursor instanceof Expr\MethodCall && $cursor->name instanceof Node\Identifier) {
            $op = $cursor->name->toLowerString();
            // A factory such as $store->values() can share a method name
            // with a container algorithm. Stop at its returned container.
            if ($chain && $method === 'foreach' && $this->stdMethodReceiver($cursor) === null) {
                break;
            }
            if ($op === 'keys' || $op === 'values') {
                // After projection a lookup refers to an iteration position.
                if ($lookup) {
                    $orderIndependent = false;
                }
                if ($cursor->args) {
                    return null;
                }
            } elseif ($op === 'slice') {
                // Even count() or contains() observes which entries a slice selects.
                $orderIndependent = false;
                if (count($cursor->args) < 1 || count($cursor->args) > 2) {
                    return null;
                }
                foreach ($cursor->args as $arg) {
                    if (!$arg instanceof Node\Arg || $arg->unpack || $arg->byRef || $arg->name !== null) {
                        return null;
                    }
                }
            } elseif ($op === 'filter' || $op === 'map') {
                $arg = $cursor->args[0] ?? null;
                if (count($cursor->args) !== 1 || !$arg instanceof Node\Arg || $arg->unpack || $arg->byRef
                    || $arg->name !== null || (!$arg->value instanceof Expr\ArrowFunction && !$arg->value instanceof Expr\Closure)) {
                    return null;
                }
            } else {
                break;
            }
            $chain[] = $cursor;
            // Materialize the required hash-map rebuild but still fuse the
            // projection and later stages in its new iteration order.
            if (!$orderIndependent && ($op === 'keys' || $op === 'values')
                && $cursor->var instanceof Expr\MethodCall && ($this->stdMethodReceiver($cursor)['kind'] ?? '') === 'map') {
                break;
            }
            $cursor = $cursor->var;
        }
        if (count($chain) < ($terminal || $method === 'foreach' ? 1 : 2)) {
            return null;
        }
        $chain = array_reverse($chain);
        $first = $chain[0];
        $source = $this->stdMethodReceiver($first);
        if (!isset($source['decl']) || !in_array($source['kind'], ['vector', 'array', 'map', 'ordered_map'], true)
            || count($source['dimensions'] ?? []) > 1 || !$this->isFusionElement($source)) {
            return null;
        }
        // A lookup may visit just one key, or no entries at all. Check the
        // first Native callback's input even when keyExists discards its map.
        $nativeQuery = $source['type'] === Type::OBJECT
            && ($lookup || in_array($method, ['first', 'last', 'isempty', 'contains', 'indexof'], true));
        $shortCircuit = $bounded || $nativeQuery || $method === 'foreach' || $method === 'offsetget';
        // Rebuilding a hash map can reorder entries. A projection made before
        // any transform freezes the original iteration order as a sequence.
        $unordered = $source['kind'] === 'map';
        $input = $source;
        $stages = [];
        $earlyFilter = false;
        $nativeCallback = false;
        $sequence = $source;
        $slices = [];
        $windows = 0;
        foreach ($chain as $stage) {
            $op = $stage->name->toLowerString();
            if ($op === 'slice') {
                // Map positions exist only after keys()/values().
                if (isset($input['keyType'])) {
                    return null;
                }
                // Source slices narrow the range checked for empty slots. A
                // slice after a Native callback must instead use a window,
                // even if the preceding map preserves the number of elements.
                $windowed = $earlyFilter || $nativeCallback;
                $signed = false;
                foreach ($stage->args as $arg) {
                    $bound = $arg->value;
                    if (!$this->isStdPageBound($bound) && ($windowed || !$this->isPureStdArgument($bound, Type::INT))) {
                        return null;
                    }
                    if (!$bound instanceof Node\Scalar\Int_ || $bound->value < 0) {
                        $signed = true;
                    }
                }
                // A tail may replay its prefix. A bounded Native window may
                // skip it altogether after slot validation. Short-circuit
                // consumers check the entire pipeline below.
                if ($windowed && !$shortCircuit && ($signed || $nativeCallback)
                    && !$this->canShortCircuitStdStages($stages, $nativeCallback)) {
                    return null;
                }
                $slot = $windowed ? $windows++ : -1;
                $stages[] = ['slice', $slot, $signed];
                $slices[] = [$stage, $slot];
                $input = $this->stdAlgorithmResult($stage, $input);
                continue;
            }
            if ($op === 'keys' || $op === 'values') {
                $projection = $this->stdMethodContainerResult($stage, $input);
                if ($projection === null || !$this->isFusionElement($projection)) {
                    return null;
                }
                $input = $projection;
                $sequence = $projection;
                $stages[] = [$op, $this->stdValueStorage($projection)];
                continue;
            }
            if ($unordered && isset($input['keyType']) && !$orderIndependent) {
                return null;
            }
            $closure = $stage->args[0]->value;
            $signature = $this->stdAlgorithmSignature($stage, $input);
            if (!$this->isPureStdTransform($closure, $signature)) {
                return null;
            }
            $nativeCallback = $nativeCallback || $input['type'] === Type::OBJECT;
            $storage = $this->stdValueStorage($input);
            if ($op === 'filter' && $stage !== $call) {
                $earlyFilter = true;
            }
            $input = $this->stdAlgorithmResult($stage, $input, $signature);
            $stages[] = [$op, $closure, $signature, $storage];
        }
        // A static proof and an eager scan both discharge callback checks.
        // Keep the proof on this plan, never on shared container metadata.
        $source['provenSlots'] = $nativeCallback && isset($this->context->nonNullNativeSlots[spl_object_id($first->var)]);
        $checkSlots = $nativeCallback && ($source['provenSlots'] || $shortCircuit || $windows > 0);
        if ($shortCircuit && !$this->canShortCircuitStdStages($stages, $checkSlots)) {
            return null;
        }
        $stages = $this->pruneUnusedStdMaps($stages, $method, $checkSlots);
        $lookupMode = '';
        if ($lookup) {
            // Projection preserves size, but reading a projected value by
            // position requires walking map entries in iteration order.
            $scan = $earlyFilter || $windows > 0 || ($method !== 'keyexists' && isset($source['keyType']));
            $lookupMode = isset($input['keyType']) ? 'Key' : ($scan ? 'Sequence' : 'Index');
        }
        // Avoid full-length allocations for wider elements after filtering.
        $reserve = !$terminal && $input['kind'] === 'vector' && (!$earlyFilter || $input['type'] === Type::BOOL
            || ($sequence['type'] !== Type::BOOL && $this->getStdValueTypeBytes($input) <= $this->getStdValueTypeBytes($sequence)));
        return [$first, $source, $stages, $input, $reserve, $slices, $windows, $lookupMode, $checkSlots];
    }

    // Run after signature and purity checks. Slices and size queries depend
    // on positions, whereas a filter consumes the value at its own stage.
    private function pruneUnusedStdMaps(array $stages, string $method, bool $checkSlots): array
    {
        $needsValue = !in_array($method, ['count', 'isempty', 'keyexists'], true);
        for ($i = count($stages) - 1; $i >= 0; --$i) {
            $stage = $stages[$i];
            // Source slices are folded into the range. Values are already
            // the default projection when processing map entries.
            if ($stage[0] === 'values' || ($stage[0] === 'slice' && $stage[1] < 0)) {
                unset($stages[$i]);
                continue;
            }
            if ($stage[0] === 'slice') {
                continue;
            }
            if ($stage[0] === 'keys') {
                if (!$needsValue) {
                    unset($stages[$i]);
                }
                // A keys() projection discards the incoming values.
                $needsValue = false;
                continue;
            }
            if (!$needsValue && $stage[0] === 'map' && $this->canSkipStdCallback($stage[1], $stage[2], checkedNative: $checkSlots)) {
                unset($stages[$i]);
                continue;
            }
            $needsValue = true;
        }
        return $stages;
    }

    private function canSkipStdCallback(
        Expr\Closure|Expr\ArrowFunction $closure,
        array $signature,
        bool $stream = false,
        bool $checkedNative = false,
    ): bool {
        // Native object parameters check for uninitialized slots. Native
        // division and remainder can trap even when their result is unused.
        if ((!$checkedNative && $signature['params'][0] === Type::OBJECT) || $closure->params[0]->attrGroups) {
            return false;
        }
        $expr = $closure instanceof Expr\Closure ? $closure->stmts[0]->expr : $closure->expr;
        return (new \PhpParser\NodeFinder())->findFirst($expr, static fn(Node $node): bool =>
            ($node instanceof Expr\BinaryOp\Div || $node instanceof Expr\BinaryOp\Mod)
            && !($stream && $node->right instanceof Node\Scalar\Int_ && $node->right->value > 0)
        ) === null;
    }

    private function canShortCircuitStdStages(array $stages, bool $checkedNative = false): bool
    {
        foreach ($stages as $stage) {
            if (($stage[0] === 'map' || $stage[0] === 'filter')
                && !$this->canSkipStdCallback($stage[1], $stage[2], true, $checkedNative)) {
                return false;
            }
        }
        return true;
    }

    /** Normalize a comparison to count(pipeline) OP literal, without evaluating either side. */
    private function stdCountComparison(Expr\BinaryOp $expr): ?array
    {
        $reversed = $expr->left instanceof Node\Scalar\Int_;
        $limit = $reversed ? $expr->left : $expr->right;
        $call = $reversed ? $expr->right : $expr->left;
        if (!$limit instanceof Node\Scalar\Int_ || $limit->value < 0
            || (!$call instanceof Expr\MethodCall && !$call instanceof Expr\FuncCall)) {
            return null;
        }
        $op = match ($expr->getOperatorSigil()) {
            '==', '===' => '==',
            '!=', '!==' => '!=',
            '<' => $reversed ? '>' : '<',
            '<=' => $reversed ? '>=' : '<=',
            '>' => $reversed ? '<' : '>',
            '>=' => $reversed ? '<=' : '>=',
            default => null,
        };
        if ($op === null) {
            return null;
        }
        if ($call instanceof Expr\FuncCall && $this->isContextBuiltinCall($call, 'count', 1, 1)) {
            $call = new Expr\MethodCall($call->args[0]->value, 'count');
        }
        if (!$call instanceof Expr\MethodCall || !$call->name instanceof Node\Identifier
            || $call->name->toLowerString() !== 'count' || $call->args) {
            return null;
        }
        return [$call, $op, $limit->value, $reversed ? 'right' : 'left'];
    }

    protected function tryFuseStdCountComparison(Expr\BinaryOp $expr): ?string
    {
        $comparison = $this->stdCountComparison($expr);
        if ($comparison === null) {
            return null;
        }
        [$call, $op, $limit] = $comparison;
        if (!$call->var instanceof Expr\MethodCall || !isset($this->stdMethodReceiver($call)['decl'])) {
            return null;
        }
        // A saturated count has the same comparison result. Equality needs
        // one more match to disprove it. Never compute limit + 1 (INT_MAX).
        $literal = $limit . $this->getPlatform()->getIntegerLiteralSuffix();
        $inclusive = $op === '>=' || $op === '<';
        $stop = ($inclusive ? '>= ' : '> ') . $literal;
        $count = $this->tryFuseStdTransforms($call, 'count', $stop);
        return $count === null ? null : "($count $op $literal)";
    }

    private function tryFuseStdOffsetGet(Expr\ArrayDimFetch $node): ?string
    {
        if ($node->dim === null || !$node->var instanceof Expr\MethodCall) {
            return null;
        }
        return $this->tryFuseStdTransforms($node, 'offsetget');
    }

    private function prepareStdReduction(Expr\MethodCall $call, array $input, bool $checkSlots): ?array
    {
        $reducer = $call->args[0]->value;
        if (!$reducer instanceof Expr\ArrowFunction && !$reducer instanceof Expr\Closure) {
            return null;
        }
        $reduction = $this->stdAlgorithmSignature($call, $input);
        if ($checkSlots && $input['type'] === Type::OBJECT) {
            // Only identity maps and filters can forward an object to this reducer.
            $reduction['checkedNative'] = true;
        }
        // A seed expression that mutates the source must run after the transforms.
        if (!$this->isFusionScalar($reduction['result']) || !$this->isPureStdTransform($reducer, $reduction)
            || !$this->isPureStdArgument($call->args[1]->value, $reduction['result'])) {
            return null;
        }
        return $reduction;
    }

    /** Shared by speculative forwarding and emission. Never evaluate a receiver or capture here. */
    private function prepareStdTransforms(
        Expr\MethodCall|Expr\ArrayDimFetch $call,
        string $method,
        bool $bounded = false,
    ): ?array
    {
        $terminal = !in_array($method, self::STD_FUSION_STAGES, true);
        $plan = $this->planStdFusion($call, $method, $terminal, $bounded);
        if ($plan === null) {
            return null;
        }
        [, , , $input, , , , $lookupMode, $checkSlots] = $plan;
        if ($lookupMode !== '') {
            // Both operands are eager, even on a hit. A mutation in either
            // operand must see the completed intermediate container.
            $key = $call instanceof Expr\ArrayDimFetch ? $call->dim : $call->args[0]->value;
            $keyType = $input['keyType'] ?? Type::INT;
            if (!$this->isPureStdArgument($key, $keyType)
                && !($keyType === Type::INT && $this->isStdPageBound($key))) {
                return null;
            }
            if ($method === 'getordefault' && !$this->isPureStdArgument($call->args[1]->value, $input['type'])) {
                return null;
            }
        }
        $reduction = null;
        if ($method === 'reduce') {
            $reduction = $this->prepareStdReduction($call, $input, $checkSlots);
            if ($reduction === null) {
                return null;
            }
        }
        // In staged code the needle is evaluated after the transforms. Never
        // move a call, mutation or dynamic conversion ahead of the traversal.
        if (($method === 'contains' || $method === 'indexof')
            && !$this->isPureStdArgument($call->args[0]->value, $input['type'])) {
            return null;
        }
        $plan[] = $terminal;
        $plan[] = $reduction;
        return $plan;
    }

    private function tryFuseStdTransforms(
        Expr\MethodCall|Expr\ArrayDimFetch $call,
        string $method,
        ?string $stop = null,
    ): ?string
    {
        $plan = $this->prepareStdTransforms($call, $method, $stop !== null);
        if ($plan === null) {
            return null;
        }
        [$first, $source, $stages, $input, $reserve, $slices, $windows, $lookupMode, $checkSlots, $terminal, $reduction] = $plan;
        $emit = function (string $name) use (
            $call, $method, $first, $source, $stages, $input, $reserve, $terminal, $reduction,
            $slices, $windows, $lookupMode, $checkSlots, $stop, $plan,
        ): string {
            if ($stop !== null && $stages) {
                // Use the same guarded traversal and slice counters as foreach.
                // Only entries surviving every stage advance the count.
                [$head, , $value] = $this->emitStdFusionLoopHead($name, $plan);
                $seen = $this->genTmpVarName();
                $this->addBeforeStmtLine("php::Int $seen = 0;");
                $this->addBeforeStmtLine($head . $this->getIndent(2) . "(void)$value; if (++$seen $stop) break;"
                    . PHP_EOL . $this->getIndent(1) . '}');
                return $seen;
            }
            $ref = $this->stdFusionReceiverRef($first, $name, $checkSlots);
            $bounds = [];
            if ($slices) {
                [$ref, $bounds] = $this->emitStdSliceRange($ref, $slices, $windows);
            }
            if ($checkSlots) {
                // Check before any key, fallback or size-only fast path.
                $this->emitStdNativeSlotChecks($source, $ref);
            }
            if (!$stages && ($method === 'count' || $method === 'isempty')) {
                return $method === 'count' ? "static_cast<php::Int>($ref.size())" : "($ref.size() == 0)";
            }
            $element = $this->getStdContainerElementType($this->stdValueStorage($source), $source['class'] ?? null);
            // Keyed lookups feed the value returned by findValue() directly.
            $entries = isset($source['keyType']) && $lookupMode !== 'Key';
            if (!$stages && !$slices && !$entries && $method === 'keyexists') {
                $key = $this->stdIndex($input, $call->args[0]->value);
                return "php::stdKeyExists($ref, $key)";
            }
            $item = $this->genTmpVarName();
            $value = $entries ? "$item.second" : $item;
            $out = $this->genTmpVarName();
            // A rejected element keeps the accumulator, continues a search
            // or skips insertion into the output container.
            $fold = $method === 'reduce' || $method === 'count';
            $param = $entries ? "const auto &$item" : "$element const &$item";
            $params = $fold ? "const auto &$out, $param" : "$param, auto &$out";
            $skip = $fold ? "return $out;" : ($terminal ? 'return false;' : 'return;');
            $body = "[&]($params) {" . PHP_EOL;
            [$steps, $value] = $this->emitStdFusionStages($stages, $item, $value, $ref, $skip, $bounds, $checkSlots);
            $body .= $steps;
            $end = PHP_EOL . $this->getIndent() . '}';
            // Use the read-only entry traversal for maps and Native sources.
            // It protects the entire source during a scalar reduction.
            $byEntry = $entries || $slices || $source['type'] === Type::OBJECT;
            if ($reduction !== null) {
                $reduce = $this->stdAlgorithmCallback(
                    $call->args[0]->value, $reduction, $this->stdValueStorage($input), true, borrow: true,
                );
                $body .= $this->getIndent(1) . "return $reduce($out, $value);" . $end;
                return $this->emitStdReduce($call, $reduction, $element, $ref, $body, $byEntry);
            }
            if ($method === 'count') {
                $body .= $this->getIndent(1) . "(void)$value; return $out + 1;" . $end;
                return $byEntry ? "php::stdReduceEntries<php::Int>($ref, $body, 0)"
                    : "php::stdReduce<$element, php::Int>($ref, $body, 0)";
            }
            if ($terminal) {
                $body .= $this->getIndent(1) . "return $out($value);" . $end;
                if ($lookupMode !== '') {
                    return $this->emitFusedStdLookup(
                        $call, $method, $input, $lookupMode, $ref, $body,
                    );
                }
                return $this->emitFusedStdQuery($call, $method, $input, $ref, $body);
            }
            $append = isset($input['keyType']) ? "$out.offsetSet($item.first, $value);" : "$out.push_back($value);";
            $body .= $this->getIndent(1) . $append . $end;
            $preallocate = $reserve ? 'true' : 'false';
            $root = $this->isNativePointerClass($input['class'] ?? '') ? ', true' : '';
            $expr = $entries ? "php::stdTransformEntries<{$input['decl']}, $preallocate$root>($ref, $body)"
                : "php::stdTransformFused<{$input['decl']}, $element, $preallocate$root>($ref, $body)";
            return $this->emitStdMethodContainerResult($call, $input, $expr);
        };
        // Native container returns write directly into the caller's slot.
        // Their captures use the normal void receiver cleanup below.
        $destination = $call->hasAttribute('nativeContainerDestination');
        if (!$destination && ($checkSlots || $method === 'offsetget' || $method === 'count')) {
            // Keep receiver evaluation, bounds and any throwing slot checks
            // inside the original expression, including conditional branches.
            [$value, $before, $after] = $this->captureStmtLines(
                fn() => $this->withStdMethodReceiver($first, $source, $emit),
            );
            if ($method === 'count' && !$before && !$after) {
                return $value;
            }
            $code = '[&]() {' . PHP_EOL . $this->formatCapturedStmtLines($before);
            return $this->finishStdValueLambda($code, $value, $after);
        }
        return $this->withStdMethodReceiver($first, $source, $emit, $destination);
    }

    private function stdFusionReceiverRef(Expr\MethodCall $first, string $name, bool $reused): string
    {
        // Resolve a row such as $rows[$i++] before reading $i in a bound
        // or callback. Bind a field once across multiple passes.
        $ref = $this->stdMethodReceiverRef($first, $name);
        if ($reused && ($first->var instanceof Expr\PropertyFetch || $first->var instanceof Expr\StaticPropertyFetch)) {
            $field = $this->genTmpVarName();
            $this->addBeforeStmtLine("auto &$field = $ref;");
            $ref = $field;
        }
        return $ref;
    }

    // Check the whole input of the first Native callback in source order,
    // before a consumer can exit early or search backwards. Later filters
    // and identity maps can only forward pointers from this range.
    private function emitStdNativeSlotChecks(array $source, string $ref): void
    {
        if ($source['provenSlots']) {
            return;
        }
        $item = $this->genTmpVarName();
        $value = isset($source['keyType']) ? "$item.second" : $item;
        $class = strtolower(ltrim($source['class'], '\\'));
        $check = $this->requireNativeValue($class, $value);
        $this->addBeforeStmtLine("php::detail::visitFusedEntries($ref, [](const auto &$item) {"
            . " if (UNEXPECTED(!$value)) $check; });");
    }

    /** Share stage conversions and slice positions across all consumers. */
    private function emitStdFusionStages(
        array $stages,
        string $item,
        string $value,
        string $ref,
        string $skip,
        array $bounds,
        bool $checkedNative = false,
    ): array {
        $body = '';
        // A signed window tests membership in its prefix. Reuse each typed
        // callback and its captures. Maps only matter if a later filter reads
        // their values. Earlier windows consume a private copy of the counters.
        $probe = '';
        $pending = '';
        $scan = '';
        foreach ($stages as $stage) {
            if ($stage[0] === 'slice') {
                [, $slot, $signed] = $stage;
                $args = $bounds[$slot];
                if ($signed) {
                    $match = "[&](auto &$scan, const auto &$item) { $probe" . 'return true; }';
                    $this->addBeforeStmtLine("$ref.filteredWindow($slot, $match, $args);");
                } else {
                    $this->addBeforeStmtLine("$ref.window($slot, $args);");
                }
                $body .= $this->getIndent(2) . "if (!$ref.take($slot)) $skip" . PHP_EOL;
                if ($scan === '') {
                    $scan = $this->genTmpVarName();
                }
                $probe .= "if (!$scan.take($slot)) return false; ";
                continue;
            }
            if ($stage[0] === 'keys') {
                $value = "$item.first";
                continue;
            }
            [$op, $closure, $signature, $storage] = $stage;
            if ($checkedNative && $signature['params'][0] === Type::OBJECT) {
                $signature['checkedNative'] = true;
            }
            $callback = $this->stdAlgorithmCallback($closure, $signature, $storage, false, borrow: true);
            $body .= $this->getIndent(2);
            if ($op === 'filter') {
                $test = "if (!$callback($value)) ";
                $body .= $test . $skip . PHP_EOL;
                $probe .= $pending . $test . 'return false; ';
                $pending = '';
            } else {
                // Each typed lambda narrows at its own return boundary, including float32.
                $mapped = $this->genTmpVarName();
                $line = "const auto $mapped = $callback($value);";
                $body .= $line . PHP_EOL;
                $pending .= $line . ' ';
                $value = $mapped;
            }
        }
        return [$body, $value];
    }

    /**
     * A temporary result normally isolates the loop from writes through any
     * alias of its source. Allow local scalars and read-only Native values.
     * Calls (including output handlers), references and indirect writes can
     * re-enter PHP or change the source even without mentioning it by name.
     */
    private function canStreamStdForeach(Node\Stmt\Foreach_ $loop, array $input): bool
    {
        $class = $input['type'] === Type::OBJECT ? $input['class'] : '';
        $native = [];
        $targets = [];
        foreach ([$loop->keyVar, $loop->valueVar] as $var) {
            if ($var === null) {
                continue;
            }
            if (!$var instanceof Expr\Variable || !is_string($var->name) || $this->isSuperGlobal($var->name)) {
                return false;
            }
            $name = $this->escapeVarName($var->name);
            if ($class !== '' && $var === $loop->valueVar) {
                if (isset($targets[$var->name]) || ($this->hasVar($name)
                    && (!$this->hasLocalVar($name) || $this->getNativeObjectVarClass($name) !== $class))) {
                    return false;
                }
                $native[$var->name] = $class;
            } elseif ($this->hasVar($name) && (!$this->hasLocalVar($name) || !$this->isFusionScalar($this->getRawVarType($name)))) {
                return false;
            }
            $targets[$var->name] = true;
        }
        return (new \PhpParser\NodeFinder())->findFirst($loop->stmts, function (Node $node) use ($targets, $native, $class): bool {
            if ($node instanceof Expr\PropertyFetch) {
                return $this->stdTransformExprType($node, [], $native) === null;
            }
            if ($node instanceof Expr\Assign || $node instanceof Expr\AssignOp
                || $node instanceof Expr\PreInc || $node instanceof Expr\PostInc
                || $node instanceof Expr\PreDec || $node instanceof Expr\PostDec) {
                // A later slot may contain the very same object. Never let a
                // write in the body change what a pending filter will read.
                $var = $node->var;
                return !$var instanceof Expr\Variable || !is_string($var->name) || isset($native[$var->name])
                    || ($class !== '' && $this->getNativeObjectVarClass($this->escapeVarName($var->name)) !== '');
            }
            if ($node instanceof Expr\Variable) {
                if (!is_string($node->name) || $this->isSuperGlobal($node->name)) {
                    return true;
                }
                if (isset($targets[$node->name])) {
                    return false;
                }
                $name = $this->escapeVarName($node->name);
                return !$this->hasLocalVar($name) || (!$this->isFusionScalar($this->getRawVarType($name))
                    && ($class === '' || $this->getNativeObjectVarClass($name) !== $class));
            }
            if ($node instanceof Node\Stmt) {
                return !($node instanceof Node\Stmt\Expression || $node instanceof Node\Stmt\If_
                    || $node instanceof Node\Stmt\ElseIf_ || $node instanceof Node\Stmt\Else_
                    || $node instanceof Node\Stmt\Break_ || $node instanceof Node\Stmt\Continue_
                    || $node instanceof Node\Stmt\Return_ || $node instanceof Node\Stmt\Nop);
            }
            return $node instanceof Expr && !($node instanceof Expr\BinaryOp || $node instanceof Expr\BooleanNot
                || $node instanceof Expr\UnaryMinus || $node instanceof Expr\UnaryPlus
                || $node instanceof Node\Scalar\Int_ || $node instanceof Node\Scalar\Float_
                || $node instanceof Node\Scalar\String_ || $this->isScalarBool($node));
        }) === null;
    }

    private function tryFuseStdForeach(Node\Stmt\Foreach_ $node): ?string
    {
        if ($node->byRef || !$node->expr instanceof Expr\MethodCall) {
            return null;
        }
        $plan = $this->planStdFusion($node->expr, 'foreach', false);
        if ($plan === null) {
            return null;
        }
        [$first, $source, , $input] = $plan;
        if (!$this->canStreamStdForeach($node, $input)) {
            return null;
        }
        // Own temporary receivers for the entire loop without placing the
        // user body in an expression lambda. A return still exits its function.
        return $this->withStdMethodReceiver(
            $first, $source, fn(string $name) => $this->renderFusedStdForeach($node, $name, $plan), loop: true,
        );
    }

    private function renderFusedStdForeach(Node\Stmt\Foreach_ $node, string $name, array $plan): string
    {
        return $this->withIndentedBlock(function () use ($node, $name, $plan): string {
            [$parts, $before, $after] = $this->captureStmtLines(
                fn() => $this->emitStdFusionLoopHead($name, $plan, $node->keyVar !== null),
            );
            [$head, $key, $value] = $parts;
            [$loop, $valueVar] = $this->context->withStdContainerIteration(
                $name, fn() => $this->renderStdForeachLoop($node, $plan[3], $head, $key, $value),
            );
            $this->context->forgetObjectDispatchClass($valueVar);
            return '{' . PHP_EOL . $this->formatCapturedStmtLines($before) . $this->getIndent() . $loop . PHP_EOL
                . $this->formatCapturedStmtLines($after) . $this->getIndent(0) . '}';
        });
    }

    private function emitStdFusionLoopHead(string $name, array $plan, bool $withKey = false): array
    {
        [$first, $source, $stages, $input, , $slices, $windows, , $checkSlots] = $plan;
        $ref = $this->stdFusionReceiverRef($first, $name, true);
        if (!$this->isStdArray($name)) {
            $guard = $this->genTmpVarName();
            $this->addBeforeStmtLine("auto $guard = $ref.iterationGuard();");
        }
        $bounds = [];
        if ($slices) {
            [$ref, $bounds] = $this->emitStdSliceRange($ref, $slices, $windows);
        }
        $item = $this->genTmpVarName();
        $value = isset($source['keyType']) ? "$item.second" : $item;
        if ($checkSlots) {
            $this->emitStdNativeSlotChecks($source, $ref);
        }
        [$steps, $value] = $this->emitStdFusionStages($stages, $item, $value, $ref, 'continue;', $bounds, $checkSlots);
        // A negative offset may move the first iterator during window setup.
        $it = $this->genTmpVarName();
        if ($slices) {
            $pos = $this->genTmpVarName();
            $this->addBeforeStmtLine("auto $it = $ref.firstIterator();");
            $head = "for (php::Int $pos = 0; $ref.hasPosition($pos); ++$pos, ++$it)";
        } else {
            $head = "for (auto $it = $ref.begin(); $it != $ref.end(); ++$it)";
        }
        $key = "$item.first";
        if ($withKey && !isset($input['keyType'])) {
            $index = $this->genTmpVarName();
            $this->addBeforeStmtLine("php::Int $index = 0;");
            $key = "$index++";
        }
        $head .= ' {' . PHP_EOL . $this->getIndent(2) . "const auto &$item = *$it;" . PHP_EOL;
        return [$head . $steps, $key, $value];
    }

    // Recognize page arithmetic without moving calls, increments or boxed
    // conversions across a filter. More general expressions stay staged.
    private function isStdPageBound(Expr $expr): bool
    {
        if ($expr instanceof Node\Scalar\Int_) {
            return true;
        }
        if ($expr instanceof Expr\Variable) {
            return $this->isPureStdArgument($expr, Type::INT);
        }
        if ($this->varIntTypes || $this->getNativeType(Type::INT) !== Type::INT) {
            return false;
        }
        if ($expr instanceof Expr\UnaryMinus) {
            return $this->isStdPageBound($expr->expr);
        }
        if ($expr instanceof Expr\Ternary && $expr->if !== null) {
            // Keep the conditional intact. Neither branch may depend on
            // effects or boxed conversions moved across a filter.
            return $this->isStdPageCondition($expr->cond)
                && $this->isStdPageBound($expr->if) && $this->isStdPageBound($expr->else);
        }
        if ($expr instanceof Expr\BinaryOp\Plus || $expr instanceof Expr\BinaryOp\Minus
            || $expr instanceof Expr\BinaryOp\Mul) {
            return $this->isStdPageBound($expr->left) && $this->isStdPageBound($expr->right);
        }
        return false;
    }

    private function isStdPageCondition(Expr $expr): bool
    {
        if ($expr instanceof Expr\BooleanNot) {
            return $this->isStdPageCondition($expr->expr);
        }
        if ($expr instanceof Expr\BinaryOp) {
            $op = $expr->getOperatorSigil();
            if ($op === '&&' || $op === '||') {
                return $this->isStdPageCondition($expr->left) && $this->isStdPageCondition($expr->right);
            }
            return in_array($op, ['<', '<=', '>', '>=', '==', '!=', '===', '!=='], true)
                && $this->isStdPageBound($expr->left) && $this->isStdPageBound($expr->right);
        }
        return $this->isScalarBool($expr)
            || ($expr instanceof Expr\Variable && $this->isPureStdArgument($expr, Type::BOOL));
    }

    /** Each bound is used once, either on the source or at its filtered stage. */
    private function emitStdSliceRange(string $ref, array $slices, int $windows): array
    {
        $range = $this->genTmpVarName();
        $this->addBeforeStmtLine("auto $range = php::stdSliceRange<$windows>($ref);");
        $windowBounds = [];
        foreach ($slices as [$slice, $slot]) {
            $args = [];
            foreach ($slice->args as $arg) {
                // Projection offsets are integer positions, never map keys.
                $args[] = $this->stdIndex([], $arg->value);
            }
            $bounds = implode(', ', $args);
            if ($slot >= 0) {
                $windowBounds[$slot] = $bounds;
            } else {
                $this->addBeforeStmtLine("$range.slice($bounds);");
            }
        }
        return [$range, $windowBounds];
    }

    private function emitFusedStdLookup(
        Expr\MethodCall|Expr\ArrayDimFetch $call,
        string $method,
        array $input,
        string $mode,
        string $ref,
        string $body,
    ): string {
        $key = $this->stdIndex($input, $call instanceof Expr\ArrayDimFetch ? $call->dim : $call->args[0]->value);
        if ($method === 'keyexists') {
            return "php::stdKeyExistsFused<php::StdLookup::$mode>($ref, $body, $key)";
        }
        $storage = $this->getStdContainerElementType($this->stdValueStorage($input), $input['class'] ?? null);
        if ($call instanceof Expr\ArrayDimFetch) {
            $expr = "php::stdOffsetGetFused<php::StdLookup::$mode, $storage>($ref, $body, $key)";
            return $this->promoteStdValue($input, $expr);
        }
        $key = $this->snapshotContainerKey($input, $key);
        $default = $this->stdMethodValue($input, $call->args[1]->value);
        $expr = "php::stdGetOrDefaultFused<php::StdLookup::$mode, $storage>($ref, $body, $key, $default)";
        return $this->promoteStdValue($input, $expr);
    }

    private function emitFusedStdQuery(
        Expr\MethodCall $call,
        string $method,
        array $input,
        string $ref,
        string $body,
    ): string {
        if ($method === 'isempty') {
            return "php::stdEmptyFused($ref, $body)";
        }
        $storage = $this->getStdContainerElementType($this->stdValueStorage($input), $input['class'] ?? null);
        if ($method === 'first' || $method === 'last') {
            $last = $method === 'last' ? 'true' : 'false';
            $expr = "php::stdEndpointFused<$last, $storage>($ref, $body)";
            return $this->promoteStdValue($input, $expr);
        }
        $needle = $this->stdMethodValue($input, $call->args[0]->value);
        $index = "php::stdIndexOfFused<$storage>($ref, $body, $needle)";
        return $method === 'contains' ? "($index >= 0)" : $index;
    }

    private function isFusionElement(array $info): bool
    {
        return $this->isFusionScalar($info['type'])
            || ($info['type'] === Type::OBJECT && $this->isNativePointerClass($info['class'] ?? ''));
    }

    private function isFusionScalar(string $type): bool
    {
        return in_array($type, [Type::INT, Type::FLOAT, Type::BOOL, Type::STR], true)
            && $this->getNativeType($type) === $type;
    }

    private function isPureStdArgument(Expr $argument, string $type): bool
    {
        if ($type === Type::OBJECT && $this->isNull($argument)) {
            return true;
        }
        if ($argument instanceof Expr\Variable && is_string($argument->name)) {
            $name = $this->parseIdentifier($argument);
            // stdMethodValue checks the concrete class of a Native needle or fallback.
            return $this->hasLocalVar($name) && ($type === Type::OBJECT
                ? $this->isNativeObjectVar($name) : $this->getRawVarType($name) === $type);
        }
        return $this->stdTransformExprType($argument, []) === $type;
    }

    private function isPureStdTransform(Expr\Closure|Expr\ArrowFunction $closure, array $signature): bool
    {
        if ($closure instanceof Expr\Closure) {
            if (count($closure->stmts) !== 1 || !$closure->stmts[0] instanceof Node\Stmt\Return_) {
                return false;
            }
            $expr = $closure->stmts[0]->expr;
        } else {
            $expr = $closure->expr;
        }
        if (!$expr instanceof Expr) {
            return false;
        }
        $types = [];
        $nativeParams = [];
        foreach ($closure->params as $index => $param) {
            $var = $param->var;
            if (!$var instanceof Expr\Variable || !is_string($var->name)) {
                return false;
            }
            $types[$var->name] = $signature['params'][$index];
            $class = $signature['classes'][$index + 1] ?? '';
            if ($this->isNativePointerClass($class)) {
                $nativeParams[$var->name] = $class;
            }
        }
        foreach ($this->collectClosureUses($closure) as $use) {
            if ($use->byRef || !is_string($use->var->name) || $use->var->name === 'this') {
                return false;
            }
            $name = $this->parseIdentifier($use->var);
            if ($nativeParams && $this->isNativePointerClass($this->getNativeObjectVarClass($name))) {
                // Captures may participate in identity checks, never property reads.
                $types[$use->var->name] = Type::OBJECT;
                continue;
            }
            if (!$this->hasLocalVar($name) || !$this->isFusionScalar($this->getRawVarType($name))) {
                return false;
            }
            $types[$use->var->name] = $this->getRawVarType($name);
        }
        if ($signature['result'] === Type::OBJECT) {
            // Only identity maps may produce objects. They keep the original
            // rooted pointer and cannot introduce a new GC allocation.
            return $expr instanceof Expr\Variable && is_string($expr->name)
                && isset($nativeParams[$expr->name])
                && $nativeParams[$expr->name] === ($signature['classes'][0] ?? '');
        }
        return $this->isFusionScalar($signature['result'])
            && $this->stdTransformExprType($expr, $types, $nativeParams) === $signature['result'];
    }

    /** A closed expression set avoids reordering effects, exceptions or dynamic conversions. */
    private function stdTransformExprType(Expr $expr, array $types, array $nativeParams = []): ?string
    {
        if ($expr instanceof Expr\PropertyFetch && $expr->name instanceof Node\Identifier
            && $expr->var instanceof Expr\Variable && is_string($expr->var->name)
            && isset($nativeParams[$expr->var->name])) {
            $field = $this->findNativeObjectProperty($nativeParams[$expr->var->name], $expr->name->name);
            if ($field === null || !$field->isPublic() || $field->isStatic() || $field->nullable
                || $field->virtual || $field->getter !== null || $field->cxxType !== null
                || !$this->isFusionScalar($field->type)) {
                return null;
            }
            return $field->type;
        }
        if ($expr instanceof Expr\Variable && is_string($expr->name)) {
            return $types[$expr->name] ?? null;
        }
        if ($expr instanceof Node\Scalar\Int_) {
            return Type::INT;
        }
        if ($expr instanceof Node\Scalar\Float_) {
            return Type::FLOAT;
        }
        if ($expr instanceof Node\Scalar\String_) {
            return Type::STR;
        }
        if ($this->isScalarBool($expr)) {
            return Type::BOOL;
        }
        if ($expr instanceof Expr\Ternary && $types !== []) {
            // Only inline callbacks supply a parameter environment. Check both
            // arms for purity, but let normal lowering select one at runtime.
            $condition = $this->stdTransformExprType($expr->cond, $types, $nativeParams);
            if ($condition === null || !$this->isFusionScalar($condition)) {
                return null;
            }
            $yes = $expr->if === null ? $condition : $this->stdTransformExprType($expr->if, $types, $nativeParams);
            if ($yes === null || !$this->isFusionScalar($yes)) {
                return null;
            }
            $no = $this->stdTransformExprType($expr->else, $types, $nativeParams);
            return $yes === $no ? $yes : null;
        }
        if ($expr instanceof Expr\BooleanNot || $expr instanceof Expr\UnaryMinus || $expr instanceof Expr\UnaryPlus
            || $expr instanceof Expr\Cast\Double || $expr instanceof Expr\Cast\Bool_) {
            $operand = $this->stdTransformExprType($expr->expr, $types, $nativeParams);
            if ($operand === null || $operand === Type::STR || $operand === Type::OBJECT) {
                return null;
            }
            return match (true) {
                $expr instanceof Expr\BooleanNot, $expr instanceof Expr\Cast\Bool_ => Type::BOOL,
                $expr instanceof Expr\Cast\Double => Type::FLOAT,
                default => $operand === Type::BOOL ? null : $operand,
            };
        }
        if (!$expr instanceof Expr\BinaryOp) {
            return null;
        }
        $left = $this->stdTransformExprType($expr->left, $types, $nativeParams);
        $right = $this->stdTransformExprType($expr->right, $types, $nativeParams);
        if ($left === null || $right === null) {
            return null;
        }
        $op = $expr->getOperatorSigil();
        if ($left === Type::OBJECT || $right === Type::OBJECT) {
            return $left === $right && ($op === '===' || $op === '!==') ? Type::BOOL : null;
        }
        if (in_array($op, ['<', '<=', '>', '>=', '==', '!=', '===', '!==', '&&', '||'], true)) {
            return Type::BOOL;
        }
        if ($op === '<=>') {
            return Type::INT;
        }
        // Leave native division and remainder to normal expression lowering.
        // Boxed arithmetic can throw, so its stages must retain their order.
        if (($op === '/' || $op === '%') && $this->varIntTypes) {
            return null;
        }
        if ($left === Type::INT && $right === Type::INT && in_array($op, ['&', '|', '^', '%'], true)) {
            return Type::INT;
        }
        if (in_array($op, ['+', '-', '*', '/'], true)
            && in_array($left, [Type::INT, Type::FLOAT], true) && in_array($right, [Type::INT, Type::FLOAT], true)) {
            return $left === Type::INT && $right === Type::INT ? Type::INT : Type::FLOAT;
        }
        return null;
    }
}

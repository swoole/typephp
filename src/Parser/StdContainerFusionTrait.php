<?php

namespace TypePhp\Parser;

use PhpParser\Node;
use PhpParser\Node\Expr;
use TypePhp\Type;

/** Combine adjacent, non-escaping container stages before lowering their receivers. */
trait StdContainerFusionTrait
{
    /** Validate the full chain before evaluating the source or emitting any captures. */
    private function planStdFusion(Expr\MethodCall|Expr\ArrayDimFetch $call, string $method, bool $terminal): ?array
    {
        $lookup = $method === 'getordefault' || $method === 'keyexists' || $method === 'offsetget';
        $orderIndependent = $lookup || in_array($method, ['count', 'isempty', 'contains'], true);
        $chain = [];
        $cursor = $terminal ? $call->var : $call;
        while ($cursor instanceof Expr\MethodCall && $cursor->name instanceof Node\Identifier) {
            $op = $cursor->name->toLowerString();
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
        // Native slots can be uninitialized. A short-circuit query must not
        // skip the inline parameter checks for later elements.
        if ($source['type'] === Type::OBJECT && $terminal && !in_array($method, ['count', 'reduce'], true)) {
            return null;
        }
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
        $dynamic = false;
        foreach ($chain as $stage) {
            $op = $stage->name->toLowerString();
            if ($op === 'slice') {
                // Map positions exist only after keys()/values(). A slice must
                // never skip preceding Native parameter checks on empty slots.
                if (isset($input['keyType']) || $nativeCallback) {
                    return null;
                }
                foreach ($stage->args as $arg) {
                    if (!$this->isStdPageBound($arg->value)) {
                        // Before filtering the size is known, even for negative bounds.
                        if ($earlyFilter || !$this->isPureStdArgument($arg->value, Type::INT)) {
                            return null;
                        }
                    } elseif ($earlyFilter && !$arg->value instanceof Node\Scalar\Int_) {
                        $dynamic = true;
                    }
                }
                $slot = $earlyFilter ? $windows++ : -1;
                $stages[] = ['slice', $slot, count($slices)];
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
            $stages[] = [$op, $closure, $signature, $storage, $input];
        }
        $stages = $this->pruneUnusedStdMaps($stages, $method, $dynamic);
        $lookupMode = '';
        if ($lookup) {
            // Projection preserves size, but reading a projected value by
            // position requires walking map entries in iteration order.
            $scan = $earlyFilter || ($method !== 'keyexists' && isset($source['keyType']));
            $lookupMode = isset($input['keyType']) ? 'Key' : ($scan ? 'Sequence' : 'Index');
        }
        // Avoid full-length allocations for wider elements after filtering.
        $reserve = !$terminal && $input['kind'] === 'vector' && (!$earlyFilter || $input['type'] === Type::BOOL
            || ($sequence['type'] !== Type::BOOL && $this->getStdValueTypeBytes($input) <= $this->getStdValueTypeBytes($sequence)));
        return [$first, $source, $stages, $input, $reserve, $slices, $windows, $dynamic, $lookupMode];
    }

    // Run after signature and purity checks. Slices and size queries depend
    // on positions, whereas a filter consumes the value at its own stage.
    private function pruneUnusedStdMaps(array $stages, string $method, bool $dynamic): array
    {
        $needsValue = !in_array($method, ['count', 'isempty', 'keyexists'], true);
        for ($i = count($stages) - 1; $i >= 0; --$i) {
            $stage = $stages[$i];
            // The negative-bound fallback replays projections and slices at
            // their original positions. Only filtered windows need a fast-path stage.
            if ($stage[0] === 'values' || $stage[0] === 'slice') {
                if (!$dynamic && ($stage[0] === 'values' || $stage[1] < 0)) {
                    unset($stages[$i]);
                }
                continue;
            }
            if ($stage[0] === 'keys') {
                if (!$needsValue && !$dynamic) {
                    unset($stages[$i]);
                }
                // A keys() projection discards the incoming values.
                $needsValue = false;
                continue;
            }
            if (!$needsValue && $stage[0] === 'map' && $this->canSkipStdCallback($stage[1], $stage[2])) {
                unset($stages[$i]);
                continue;
            }
            $needsValue = true;
        }
        return $stages;
    }

    private function canSkipStdCallback(Expr\Closure|Expr\ArrowFunction $closure, array $signature, bool $stream = false): bool
    {
        // Native object parameters check for uninitialized slots. Native
        // division and remainder can trap even when their result is unused.
        if ($signature['params'][0] === Type::OBJECT || $closure->params[0]->attrGroups) {
            return false;
        }
        $expr = $closure instanceof Expr\Closure ? $closure->stmts[0]->expr : $closure->expr;
        return (new \PhpParser\NodeFinder())->findFirst($expr, static fn(Node $node): bool =>
            ($node instanceof Expr\BinaryOp\Div || $node instanceof Expr\BinaryOp\Mod)
            && !($stream && $node->right instanceof Node\Scalar\Int_ && $node->right->value > 0)
        ) === null;
    }

    private function canShortCircuitStdStages(array $stages): bool
    {
        foreach ($stages as $stage) {
            if (($stage[0] === 'map' || $stage[0] === 'filter')
                && !$this->canSkipStdCallback($stage[1], $stage[2], true)) {
                return false;
            }
        }
        return true;
    }

    private function tryFuseStdOffsetGet(Expr\ArrayDimFetch $node): ?string
    {
        if ($node->dim === null || !$node->var instanceof Expr\MethodCall) {
            return null;
        }
        // Keep receiver evaluation, captures and bounds inside the original
        // expression, including short-circuit operands and conditional branches.
        [$value, $before, $after] = $this->captureStmtLines(
            fn() => $this->tryFuseStdTransforms($node, 'offsetget'),
        );
        if ($value === null) {
            return null;
        }
        $code = '[&]() {' . PHP_EOL . $this->formatCapturedStmtLines($before);
        return $this->finishStdValueLambda($code, $value, $after);
    }

    private function tryFuseStdTransforms(Expr\MethodCall|Expr\ArrayDimFetch $call, string $method): ?string
    {
        $terminal = !in_array($method, ['filter', 'map', 'slice', 'keys', 'values'], true);
        $plan = $this->planStdFusion($call, $method, $terminal);
        if ($plan === null) {
            return null;
        }
        [$first, $source, $stages, $input, $reserve, $slices, $windows, $dynamic, $lookupMode] = $plan;
        if ($lookupMode !== '') {
            // Both operands are eager, even on a hit. A mutation in either
            // operand must see the completed intermediate container.
            $key = $call instanceof Expr\ArrayDimFetch ? $call->dim : $call->args[0]->value;
            if ($call instanceof Expr\ArrayDimFetch && !$this->canShortCircuitStdStages($stages)) {
                return null;
            }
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
            $reducer = $call->args[0]->value;
            if (!$reducer instanceof Expr\ArrowFunction && !$reducer instanceof Expr\Closure) {
                return null;
            }
            $reduction = $this->stdAlgorithmSignature($call, $input);
            // A seed expression that mutates the source must run after the transforms.
            if (!$this->isFusionScalar($reduction['result']) || !$this->isPureStdTransform($reducer, $reduction)
                || !$this->isPureStdArgument($call->args[1]->value, $reduction['result'])) {
                return null;
            }
        }
        // In staged code the needle is evaluated after the transforms. Never
        // move a call, mutation or dynamic conversion ahead of the traversal.
        if (($method === 'contains' || $method === 'indexof')
            && !$this->isPureStdArgument($call->args[0]->value, $input['type'])) {
            return null;
        }
        $emit = function (string $name) use (
            $call, $method, $first, $source, $stages, $input, $reserve, $terminal, $reduction,
            $slices, $windows, $dynamic, $lookupMode,
        ): string {
            $ref = $this->stdMethodReceiverRef($first, $name);
            $fallback = $dynamic ? $ref : '';
            $negative = '';
            $sliceBounds = [];
            if ($slices) {
                [$ref, $negative, $sliceBounds] = $this->emitStdSliceRange($ref, $slices, $windows, $dynamic);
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
            [$steps, $value, $fallback] = $this->emitStdFusionStages(
                $stages, $item, $value, $ref, $skip, $element, $fallback, $sliceBounds,
            );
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
                $expr = $this->emitStdReduce($call, $reduction, $element, $ref, $body, $byEntry);
                if ($dynamic) {
                    $slow = $this->emitStdReduce($call, $reduction, $this->stdValueStorage($input), $fallback, $reduce);
                    return "($negative ? $slow : $expr)";
                }
                return $expr;
            }
            if ($method === 'count') {
                $body .= $this->getIndent(1) . "(void)$value; return $out + 1;" . $end;
                $expr = $byEntry ? "php::stdReduceEntries<php::Int>($ref, $body, 0)"
                    : "php::stdReduce<$element, php::Int>($ref, $body, 0)";
                return $dynamic ? "($negative ? static_cast<php::Int>($fallback.size()) : $expr)" : $expr;
            }
            if ($terminal) {
                $body .= $this->getIndent(1) . "return $out($value);" . $end;
                if ($lookupMode !== '') {
                    return $this->emitFusedStdLookup(
                        $call, $method, $input, $lookupMode, $ref, $body, $negative, $fallback,
                    );
                }
                return $this->emitFusedStdQuery($call, $method, $input, $ref, $body, $negative, $fallback);
            }
            $append = isset($input['keyType']) ? "$out.offsetSet($item.first, $value);" : "$out.push_back($value);";
            $body .= $this->getIndent(1) . $append . $end;
            $preallocate = $reserve ? 'true' : 'false';
            $root = $this->isNativePointerClass($input['class'] ?? '') ? ', true' : '';
            $expr = $entries ? "php::stdTransformEntries<{$input['decl']}, $preallocate$root>($ref, $body)"
                : "php::stdTransformFused<{$input['decl']}, $element, $preallocate$root>($ref, $body)";
            if ($dynamic) {
                $expr = "($negative ? $fallback : $expr)";
            }
            return $this->emitStdMethodContainerResult($call, $input, $expr);
        };
        return $this->withStdMethodReceiver($first, $source, $emit, $call->hasAttribute('nativeContainerDestination'));
    }

    /** Share stage conversions and slice positions across all consumers. */
    private function emitStdFusionStages(
        array $stages,
        string $item,
        string $value,
        string $ref,
        string $skip,
        string $element = '',
        string $fallback = '',
        array $sliceBounds = [],
    ): array {
        $dynamic = $fallback !== '';
        $body = '';
        // Negative dynamic bounds materialize the retained stages only.
        // A removed map may have changed the declared element width.
        $fallbackStorage = $element;
        foreach ($stages as $stage) {
            if ($stage[0] === 'slice') {
                $slot = $stage[1];
                if ($dynamic) {
                    $bounds = $sliceBounds[$stage[2]];
                    $fallback = $this->stagedStdStep("php::stdSlice<$fallbackStorage>($fallback, $bounds)");
                }
                if ($slot >= 0) {
                    $body .= $this->getIndent(2) . "if (!$ref.take($slot)) $skip" . PHP_EOL;
                }
                continue;
            }
            if ($stage[0] === 'keys' || $stage[0] === 'values') {
                $keys = $stage[0] === 'keys';
                if ($keys) {
                    $value = "$item.first";
                    $fallbackStorage = $stage[1];
                }
                if ($dynamic) {
                    $vector = Type::STD_VECTOR . "<$fallbackStorage>";
                    $projectKeys = $keys ? 'true' : 'false';
                    $fallback = $this->stagedStdStep("php::stdMapProjection<$vector, $projectKeys>($fallback)");
                }
                continue;
            }
            [$op, $closure, $signature, $storage, $output] = $stage;
            $callback = $this->stdAlgorithmCallback($closure, $signature, $storage, false, borrow: true);
            if ($dynamic) {
                $filter = $op === 'filter' ? 'true' : 'false';
                $fallback = $this->stagedStdStep(
                    "php::stdTransform<{$output['decl']}, $storage, $filter, false>($fallback, $callback)",
                );
                $fallbackStorage = $this->stdValueStorage($output);
            }
            $body .= $this->getIndent(2);
            if ($op === 'filter') {
                $body .= "if (!$callback($value)) $skip" . PHP_EOL;
            } else {
                // Each typed lambda narrows at its own return boundary, including float32.
                $mapped = $this->genTmpVarName();
                $body .= "const auto $mapped = $callback($value);" . PHP_EOL;
                $value = $mapped;
            }
        }
        return [$body, $value, $fallback];
    }

    /**
     * A temporary result normally isolates the loop from writes through any
     * alias of its source. Only stream when the body operates on local scalars.
     * Calls (including output handlers), references and indirect writes can
     * re-enter PHP or change the source even without mentioning it by name.
     */
    private function canStreamStdForeach(Node\Stmt\Foreach_ $loop): bool
    {
        $targets = [];
        foreach ([$loop->keyVar, $loop->valueVar] as $var) {
            if ($var === null) {
                continue;
            }
            if (!$var instanceof Expr\Variable || !is_string($var->name) || $this->isSuperGlobal($var->name)) {
                return false;
            }
            $name = $this->escapeVarName($var->name);
            if ($this->hasVar($name) && (!$this->hasLocalVar($name) || !$this->isFusionScalar($this->getRawVarType($name)))) {
                return false;
            }
            $targets[$var->name] = true;
        }
        return (new \PhpParser\NodeFinder())->findFirst($loop->stmts, function (Node $node) use ($targets): bool {
            if ($node instanceof Expr\Variable) {
                if (!is_string($node->name) || $this->isSuperGlobal($node->name)) {
                    return true;
                }
                if (isset($targets[$node->name])) {
                    return false;
                }
                $name = $this->escapeVarName($node->name);
                return !$this->hasLocalVar($name) || !$this->isFusionScalar($this->getRawVarType($name));
            }
            if ($node instanceof Node\Stmt) {
                return !($node instanceof Node\Stmt\Expression || $node instanceof Node\Stmt\If_
                    || $node instanceof Node\Stmt\ElseIf_ || $node instanceof Node\Stmt\Else_
                    || $node instanceof Node\Stmt\Break_ || $node instanceof Node\Stmt\Continue_
                    || $node instanceof Node\Stmt\Return_ || $node instanceof Node\Stmt\Nop);
            }
            return $node instanceof Expr && !($node instanceof Expr\Assign || $node instanceof Expr\AssignOp
                || $node instanceof Expr\PreInc || $node instanceof Expr\PostInc
                || $node instanceof Expr\PreDec || $node instanceof Expr\PostDec
                || $node instanceof Expr\BinaryOp || $node instanceof Expr\BooleanNot
                || $node instanceof Expr\UnaryMinus || $node instanceof Expr\UnaryPlus
                || $node instanceof Node\Scalar\Int_ || $node instanceof Node\Scalar\Float_
                || $node instanceof Node\Scalar\String_ || $this->isScalarBool($node));
        }) === null;
    }

    private function tryFuseStdForeach(Node\Stmt\Foreach_ $node): ?string
    {
        if ($node->byRef || !$node->expr instanceof Expr\MethodCall || !$this->canStreamStdForeach($node)) {
            return null;
        }
        $plan = $this->planStdFusion($node->expr, 'foreach', false);
        if ($plan === null) {
            return null;
        }
        [$first, $source, $stages, $input, , , , $dynamic] = $plan;
        // A break must never suppress a Native slot check. A negative
        // post-filter window needs the completed result to find its start.
        if ($dynamic || $source['type'] === Type::OBJECT || !$first->var instanceof Expr\Variable
            || ($name = $this->stdContainerOperand($first->var)) === null) {
            return null;
        }
        if (!$this->canShortCircuitStdStages($stages)) {
            return null;
        }
        // Keep the user body in its original C++ function. Only the pure
        // inline transforms are lambdas, with captures taken before binding.
        return $this->withIndentedBlock(function () use ($node, $name, $plan, $input): string {
            [$parts, $before, $after] = $this->captureStmtLines(
                fn() => $this->emitStdForeachHead($node, $name, $plan),
            );
            [$head, $key, $value] = $parts;
            [$loop, $valueVar] = $this->context->withStdContainerIteration(
                $name, fn() => $this->renderStdForeachLoop($node, $input, $head, $key, $value),
            );
            $this->context->forgetObjectDispatchClass($valueVar);
            return '{' . PHP_EOL . $this->formatCapturedStmtLines($before) . $this->getIndent() . $loop . PHP_EOL
                . $this->formatCapturedStmtLines($after) . $this->getIndent(0) . '}';
        });
    }

    private function emitStdForeachHead(Node\Stmt\Foreach_ $node, string $name, array $plan): array
    {
        [, $source, $stages, $input, , $slices, $windows] = $plan;
        $ref = $this->stdContainerRef($name);
        if (!$this->isStdArray($name)) {
            $guard = $this->genTmpVarName();
            $this->addBeforeStmtLine("auto $guard = $ref.iterationGuard();");
        }
        $it = $this->genTmpVarName();
        if ($slices) {
            [$ref] = $this->emitStdSliceRange($ref, $slices, $windows, false);
            $pos = $this->genTmpVarName();
            $this->addBeforeStmtLine("auto $it = $ref.firstIterator();");
            $head = "for (php::Int $pos = 0; $ref.hasPosition($pos); ++$pos, ++$it)";
        } else {
            $head = "for (auto $it = $ref.begin(); $it != $ref.end(); ++$it)";
        }
        $item = $this->genTmpVarName();
        $value = isset($source['keyType']) ? "$item.second" : $item;
        [$steps, $value] = $this->emitStdFusionStages($stages, $item, $value, $ref, 'continue;');
        $key = "$item.first";
        if ($node->keyVar && !isset($input['keyType'])) {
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
            return $expr->value >= 0;
        }
        if ($expr instanceof Expr\Variable) {
            return $this->isPureStdArgument($expr, Type::INT);
        }
        if ($this->varIntTypes || $this->getNativeType(Type::INT) !== Type::INT) {
            return false;
        }
        if ($expr instanceof Expr\BinaryOp\Plus || $expr instanceof Expr\BinaryOp\Minus
            || $expr instanceof Expr\BinaryOp\Mul) {
            return $this->isStdPageBound($expr->left) && $this->isStdPageBound($expr->right);
        }
        return false;
    }

    /** Bind the receiver and each slice argument once, before selecting a traversal. */
    private function emitStdSliceRange(string $ref, array $slices, int $windows, bool $dynamic): array
    {
        $range = $this->genTmpVarName();
        $this->addBeforeStmtLine("auto $range = php::stdSliceRange<$windows>($ref);");
        $tests = [];
        $windowBounds = [];
        $sliceBounds = [];
        foreach ($slices as [$slice, $slot]) {
            $args = [];
            foreach ($slice->args as $arg) {
                // Projection offsets are integer positions, never map keys.
                $value = $this->stdIndex([], $arg->value);
                if ($dynamic && !$arg->value instanceof Node\Scalar\Int_) {
                    $tmp = $this->genTmpVarName();
                    $this->addBeforeStmtLine("const php::Int $tmp = $value;");
                    $value = $tmp;
                    if ($slot >= 0) {
                        $tests[] = "$tmp < 0";
                    }
                }
                $args[] = $value;
            }
            $bounds = implode(', ', $args);
            $sliceBounds[] = $bounds;
            if ($slot >= 0) {
                $windowBounds[$slot] = $bounds;
            } else {
                $this->addBeforeStmtLine("$range.slice($bounds);");
            }
        }
        $negative = '';
        if ($dynamic) {
            $negative = $this->genTmpVarName();
            $this->addBeforeStmtLine("const bool $negative = " . implode(' || ', $tests) . ';');
        }
        foreach ($windowBounds as $slot => $bounds) {
            $guard = $dynamic ? "if (!$negative) " : '';
            $this->addBeforeStmtLine("$guard$range.window($slot, $bounds);");
        }
        return [$range, $negative, $sliceBounds];
    }

    // Each staged operation has its own full expression. Release its input
    // temporary before building the next Vector, even on long negative paths.
    private function stagedStdStep(string $expr): string
    {
        return "[&]() { return $expr; }()";
    }

    private function emitFusedStdLookup(
        Expr\MethodCall|Expr\ArrayDimFetch $call,
        string $method,
        array $input,
        string $mode,
        string $ref,
        string $body,
        string $negative,
        string $fallback,
    ): string {
        if ($call instanceof Expr\ArrayDimFetch) {
            $key = $this->stdIndex($input, $call->dim);
            $storage = $this->stdValueStorage($input);
            $expr = "php::stdOffsetGetFused<php::StdLookup::$mode, $storage>($ref, $body, $key)";
            if ($negative !== '') {
                // A staged vector<bool> yields a proxy. Copy to the declared
                // storage before the temporary disappears.
                $expr = "($negative ? static_cast<$storage>($fallback.offsetGet($key)) : $expr)";
            }
            return $this->promoteStdValue($input, $expr);
        }
        $key = $this->stdIndex($input, $call->args[0]->value);
        if ($method === 'keyexists') {
            $expr = "php::stdKeyExistsFused<php::StdLookup::$mode>($ref, $body, $key)";
            return $negative !== '' ? "($negative ? php::stdKeyExists($fallback, $key) : $expr)" : $expr;
        }
        $key = $this->snapshotContainerKey($input, $key);
        $default = $this->stdMethodValue($input, $call->args[1]->value);
        $storage = $this->stdValueStorage($input);
        $expr = "php::stdGetOrDefaultFused<php::StdLookup::$mode, $storage>($ref, $body, $key, $default)";
        if ($negative !== '') {
            $expr = "($negative ? php::stdGetOrDefault<$storage>($fallback, $key, $default) : $expr)";
        }
        return $this->promoteStdValue($input, $expr);
    }

    private function emitFusedStdQuery(
        Expr\MethodCall $call,
        string $method,
        array $input,
        string $ref,
        string $body,
        string $negative,
        string $fallback,
    ): string {
        if ($method === 'isempty') {
            $expr = "php::stdEmptyFused($ref, $body)";
            return $negative !== '' ? "($negative ? ($fallback.size() == 0) : $expr)" : $expr;
        }
        $storage = $this->stdValueStorage($input);
        if ($method === 'first' || $method === 'last') {
            $last = $method === 'last' ? 'true' : 'false';
            $expr = "php::stdEndpointFused<$last, $storage>($ref, $body)";
            if ($negative !== '') {
                $expr = "($negative ? php::stdEndpoint<$last>($fallback) : $expr)";
            }
            return $this->promoteStdValue($input, $expr);
        }
        $needle = $this->stdMethodValue($input, $call->args[0]->value);
        $index = "php::stdIndexOfFused<$storage>($ref, $body, $needle)";
        if ($negative !== '') {
            $index = "($negative ? php::stdIndexOf<$storage>($fallback, $needle) : $index)";
        }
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
        if ($argument instanceof Expr\Variable && is_string($argument->name)) {
            $name = $this->parseIdentifier($argument);
            return $this->hasLocalVar($name) && $this->getRawVarType($name) === $type;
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

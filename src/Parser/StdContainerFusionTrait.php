<?php

namespace TypePhp\Parser;

use PhpParser\Node;
use PhpParser\Node\Expr;
use TypePhp\Type;

/** Combine adjacent, non-escaping container stages before lowering their receivers. */
trait StdContainerFusionTrait
{
    /** Validate the full chain before evaluating the source or emitting any captures. */
    private function planStdFusion(Expr\MethodCall $call, string $method, bool $terminal): ?array
    {
        $orderIndependent = in_array($method, ['count', 'isempty', 'contains'], true);
        $chain = [];
        $cursor = $terminal ? $call->var : $call;
        while ($cursor instanceof Expr\MethodCall && $cursor->name instanceof Node\Identifier) {
            $op = $cursor->name->toLowerString();
            if ($op === 'keys' || $op === 'values') {
                if ($cursor->args) {
                    return null;
                }
            } elseif ($op === 'slice') {
                if (count($cursor->args) < 1 || count($cursor->args) > 2) {
                    return null;
                }
                foreach ($cursor->args as $arg) {
                    if (!$arg instanceof Node\Arg || $arg->unpack || $arg->byRef || $arg->name !== null
                        || !$this->isPureStdArgument($arg->value, Type::INT)) {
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
        if (count($chain) < ($terminal ? 1 : 2)) {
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
        $sequence = $source;
        $slices = [];
        $windows = 0;
        foreach ($chain as $stage) {
            $op = $stage->name->toLowerString();
            if ($op === 'slice') {
                // Slices are ranges over a random-access source. Retain all
                // preceding Native parameter checks, including empty slots.
                if (isset($source['keyType']) || ($source['type'] === Type::OBJECT && $stages)) {
                    return null;
                }
                if ($earlyFilter) {
                    // A negative bound needs the final survivor count.
                    foreach ($stage->args as $arg) {
                        if (!$arg->value instanceof Node\Scalar\Int_ || $arg->value->value < 0) {
                            return null;
                        }
                    }
                    $stages[] = ['slice', $windows];
                    $slices[] = [$stage, $windows++];
                } else {
                    $slices[] = [$stage, -1];
                }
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
                if ($op === 'keys') {
                    $stages[] = ['keys'];
                }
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
            $stages[] = [$op, $closure, $signature, $this->stdValueStorage($input)];
            if ($op === 'filter' && $stage !== $call) {
                $earlyFilter = true;
            }
            $input = $this->stdAlgorithmResult($stage, $input, $signature);
        }
        // Avoid full-length allocations for wider elements after filtering.
        $reserve = !$terminal && $input['kind'] === 'vector' && (!$earlyFilter || $input['type'] === Type::BOOL
            || ($sequence['type'] !== Type::BOOL && $this->getStdValueTypeBytes($input) <= $this->getStdValueTypeBytes($sequence)));
        return [$first, $source, $stages, $input, $reserve, $slices, $windows];
    }

    private function tryFuseStdTransforms(Expr\MethodCall $call, string $method): ?string
    {
        $terminal = !in_array($method, ['filter', 'map', 'slice', 'keys', 'values'], true);
        $plan = $this->planStdFusion($call, $method, $terminal);
        if ($plan === null) {
            return null;
        }
        [$first, $source, $stages, $input, $reserve, $slices, $windows] = $plan;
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
            $call, $method, $first, $source, $stages, $input, $reserve, $terminal, $reduction, $slices, $windows,
        ): string {
            if ($first->var instanceof Expr\ArrayDimFetch) {
                // Resolve a row such as $rows[$i++] before capturing $i or
                // evaluating a search argument. C++ call arguments are unordered.
                $row = $this->parseStdArrayDimFetch($first->var);
                $ref = $this->genTmpVarName();
                $this->addBeforeStmtLine("const auto &$ref = $row;");
            } else {
                $ref = $this->stdContainerRef($name);
            }
            if ($slices) {
                $range = $this->genTmpVarName();
                $this->addBeforeStmtLine("auto $range = php::stdSliceRange<$windows>($ref);");
                foreach ($slices as [$slice, $slot]) {
                    $bounds = $this->stdIndex($source, $slice->args[0]->value);
                    if (isset($slice->args[1])) {
                        $bounds .= ', ' . $this->stdIndex($source, $slice->args[1]->value);
                    }
                    $this->addBeforeStmtLine($slot < 0
                        ? "$range.slice($bounds);" : "$range.window($slot, $bounds);");
                }
                $ref = $range;
                if (!$stages && ($method === 'count' || $method === 'isempty')) {
                    return $method === 'count' ? "$ref.size()" : "($ref.size() == 0)";
                }
            }
            $element = $this->getStdContainerElementType($this->stdValueStorage($source), $source['class'] ?? null);
            $entries = isset($source['keyType']);
            if ($entries && $call->var === $first && ($method === 'count' || $method === 'isempty')
                && in_array($first->name->toLowerString(), ['keys', 'values'], true)) {
                return $method === 'count' ? "static_cast<php::Int>($ref.size())" : "($ref.size() == 0)";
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
            foreach ($stages as $stage) {
                if ($stage[0] === 'slice') {
                    $body .= $this->getIndent(1) . "if (!$ref.take({$stage[1]})) $skip" . PHP_EOL;
                    continue;
                }
                if ($stage[0] === 'keys') {
                    $value = "$item.first";
                    continue;
                }
                [$op, $closure, $signature, $storage] = $stage;
                $callback = $this->stdAlgorithmCallback($closure, $signature, $storage, false, borrow: true);
                $body .= $this->getIndent(1);
                if ($op === 'filter') {
                    $body .= "if (!$callback($value)) $skip" . PHP_EOL;
                } else {
                    // Each typed lambda narrows at its own return boundary, including float32.
                    $mapped = $this->genTmpVarName();
                    $body .= "const auto $mapped = $callback($value);" . PHP_EOL;
                    $value = $mapped;
                }
            }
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
        return $this->withStdMethodReceiver($first, $source, $emit, $call->hasAttribute('nativeContainerDestination'));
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
        $storage = $this->stdValueStorage($input);
        if ($method === 'first' || $method === 'last') {
            $last = $method === 'last' ? 'true' : 'false';
            return $this->promoteStdValue($input, "php::stdEndpointFused<$last, $storage>($ref, $body)");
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

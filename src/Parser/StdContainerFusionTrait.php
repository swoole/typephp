<?php

namespace TypePhp\Parser;

use PhpParser\Node;
use PhpParser\Node\Expr;
use TypePhp\Type;

/** Combine adjacent, non-escaping scalar filter/map stages before lowering their receivers. */
trait StdContainerFusionTrait
{
    private function tryFuseStdTransforms(Expr\MethodCall $call, string $method): ?string
    {
        $terminal = $method !== 'filter' && $method !== 'map';
        $chain = [];
        $cursor = $terminal ? $call->var : $call;
        while ($cursor instanceof Expr\MethodCall && $cursor->name instanceof Node\Identifier
            && in_array($cursor->name->toLowerString(), ['filter', 'map'], true)) {
            $arg = $cursor->args[0] ?? null;
            if (count($cursor->args) !== 1 || !$arg instanceof Node\Arg || $arg->unpack || $arg->byRef
                || $arg->name !== null || (!$arg->value instanceof Expr\ArrowFunction && !$arg->value instanceof Expr\Closure)) {
                return null;
            }
            $chain[] = $cursor;
            $cursor = $cursor->var;
        }
        if (count($chain) < ($terminal ? 1 : 2)) {
            return null;
        }
        $chain = array_reverse($chain);
        $first = $chain[0];
        $source = $this->stdMethodReceiver($first);
        if (!isset($source['decl']) || !in_array($source['kind'], ['vector', 'array'], true)
            || count($source['dimensions'] ?? []) > 1 || !$this->isFusionScalar($source['type'])) {
            return null;
        }

        // Prove the entire chain before emitting any captures or evaluating the base.
        $input = $source;
        $stages = [];
        $earlyFilter = false;
        foreach ($chain as $stage) {
            $closure = $stage->args[0]->value;
            $signature = $this->stdAlgorithmSignature($stage, $input);
            if (!$this->isFusionScalar($signature['result']) || !$this->isPureStdTransform($closure, $signature)) {
                return null;
            }
            $filter = $stage->name->toLowerString() === 'filter';
            $stages[] = [$closure, $signature, $this->stdValueStorage($input), $filter];
            if ($filter && $stage !== $call) {
                $earlyFilter = true;
            }
            $input = $this->stdAlgorithmResult($stage, $input, $signature);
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
            $call, $method, $first, $source, $stages, $input, $earlyFilter, $terminal, $reduction,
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
            $element = $this->stdValueStorage($source);
            $value = $this->genTmpVarName();
            $out = $this->genTmpVarName();
            // A rejected element keeps the accumulator, continues a search
            // or skips insertion into the output Vector.
            $fold = $method === 'reduce' || $method === 'count';
            $params = $fold ? "const auto &$out, const $element &$value" : "const $element &$value, auto &$out";
            $skip = $fold ? "return $out;" : ($terminal ? 'return false;' : 'return;');
            $body = "[&]($params) {" . PHP_EOL;
            foreach ($stages as [$closure, $signature, $storage, $filter]) {
                $callback = $this->stdAlgorithmCallback($closure, $signature, $storage, false, borrow: true);
                $body .= $this->getIndent(1);
                if ($filter) {
                    $body .= "if (!$callback($value)) $skip" . PHP_EOL;
                } else {
                    // Each typed lambda narrows at its own return boundary, including float32.
                    $mapped = $this->genTmpVarName();
                    $body .= "const auto $mapped = $callback($value);" . PHP_EOL;
                    $value = $mapped;
                }
            }
            $end = PHP_EOL . $this->getIndent() . '}';
            if ($reduction !== null) {
                $reduce = $this->stdAlgorithmCallback(
                    $call->args[0]->value, $reduction, $this->stdValueStorage($input), true, borrow: true,
                );
                $body .= $this->getIndent(1) . "return $reduce($out, $value);" . $end;
                return $this->emitStdReduce($call, $reduction, $element, $ref, $body);
            }
            if ($method === 'count') {
                $body .= $this->getIndent(1) . "(void)$value; return $out + 1;" . $end;
                return "php::stdReduce<$element, php::Int>($ref, $body, 0)";
            }
            if ($terminal) {
                $body .= $this->getIndent(1) . "return $out($value);" . $end;
                return $this->emitFusedStdQuery($call, $method, $input, $ref, $body);
            }
            $body .= $this->getIndent(1) . "$out.push_back($value);" . $end;
            // Avoid repeated reallocations for dense results. After an early filter
            // do not reserve the entire input length for wider output elements.
            $reserve = !$earlyFilter || $input['type'] === Type::BOOL
                || ($source['type'] !== Type::BOOL && $this->getStdValueTypeBytes($input) <= $this->getStdValueTypeBytes($source));
            $preallocate = $reserve ? 'true' : 'false';
            $expr = "php::stdTransformFused<{$input['decl']}, $element, $preallocate>($ref, $body)";
            return $this->emitStdMethodContainerResult($call, $input, $expr);
        };
        return $this->withStdMethodReceiver($first, $source, $emit, false);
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
        foreach ($closure->params as $index => $param) {
            $var = $param->var;
            if (!$var instanceof Expr\Variable || !is_string($var->name)) {
                return false;
            }
            $types[$var->name] = $signature['params'][$index];
        }
        foreach ($this->collectClosureUses($closure) as $use) {
            if ($use->byRef || !is_string($use->var->name) || $use->var->name === 'this') {
                return false;
            }
            $name = $this->parseIdentifier($use->var);
            if (!$this->hasLocalVar($name) || !$this->isFusionScalar($this->getRawVarType($name))) {
                return false;
            }
            $types[$use->var->name] = $this->getRawVarType($name);
        }
        return $this->stdTransformExprType($expr, $types) === $signature['result'];
    }

    /** A closed expression set avoids reordering effects, exceptions or dynamic conversions. */
    private function stdTransformExprType(Expr $expr, array $types): ?string
    {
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
            $operand = $this->stdTransformExprType($expr->expr, $types);
            if ($operand === null || $operand === Type::STR) {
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
        $left = $this->stdTransformExprType($expr->left, $types);
        $right = $this->stdTransformExprType($expr->right, $types);
        if ($left === null || $right === null) {
            return null;
        }
        $op = $expr->getOperatorSigil();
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

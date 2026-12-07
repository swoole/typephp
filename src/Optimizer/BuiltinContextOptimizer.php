<?php
/**
 * This file is part of TypePHP(AOT).
 *
 * @link     https://www.swoole.com/aot/
 * @contact  service@swoole.com
 */

namespace TypePhp\Optimizer;

use PhpParser\Node;
use PhpParser\Node\Expr;
use TypePhp\Analysis\BinaryFormat;
use TypePhp\Analysis\CharacterMask;
use TypePhp\Type;

/** Optimize proven builtin compositions while preserving evaluation boundaries. */
trait BuiltinContextOptimizer
{
    protected function genFilteredValues(string $name, Expr\FuncCall $expr, array $config): string|false
    {
        $filter = $expr->args[0]->value ?? null;
        if ($this->isWasiTarget() || count($expr->args) !== 1 || !$filter instanceof Expr
            || !$this->isContextBuiltinCall($filter, 'array_filter', 1, 2)
            || (isset($filter->args[1]) && !$this->isNull($filter->args[1]->value))
            || !$this->hasOptimizerSafeReflectedArguments('array_filter', $filter, [])
            || $this->detectTypeOfExpr($filter->args[0]->value) !== Type::ARRAY
            || ($filter->args[0]->value instanceof Expr\Variable
                && is_string($filter->args[0]->value->name)
                && $this->isStdContainer($filter->args[0]->value->name))
            || $this->isNativeObjectClass($this->detectClassOfExpr($filter->args[0]->value))) {
            return $this->dispatchFuncCall($name, $expr, $config);
        }
        // copyValue strips writable views/references at the argument's original
        // read point. Move the owned array into the consumer so the producer can
        // be released before array_values' single-reference normalization.
        $input = $this->binaryArgument($filter->args[0], Type::VAR);
        $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::ARRAY);
        return 'php::fn::filterValues(php::Array(std::move(' . $input . ')))';
    }

    private function isContextBuiltinCall(Expr $expr, string $name, int $min, int $max): bool
    {
        if (!$expr instanceof Expr\FuncCall || !$expr->name instanceof Node\Name
            || count($expr->args) < $min || count($expr->args) > $max) {
            return false;
        }
        foreach ($expr->args as $arg) {
            if (!$arg instanceof Node\Arg || $arg->name !== null || $arg->unpack) {
                return false;
            }
        }
        $target = $this->resolveStaticFunctionCallTarget($expr->name);
        return $target['definitelyGlobal'] && $target['lower'] === $name
            && $this->isInternalFunction($name)
            && $this->findNativeFunction($target['nativeLookup']) === false;
    }

    protected function genDirnameContext(string $name, Expr\FuncCall $expr, array $config): string|false
    {
        $input = $expr;
        $levels = 0;
        $calls = 0;
        while ($this->isContextBuiltinCall($input, 'dirname', 1, 2)) {
            $depth = $input->args[1]->value ?? null;
            if ($depth !== null && (!$depth instanceof Node\Scalar\Int_ || $depth->value < 1)) {
                return $this->dispatchFuncCall($name, $expr, $config);
            }
            // PHPX's existing dirname ABI accepts an int level count. Do not
            // introduce narrowing or overflow when combining constant levels.
            $amount = $depth === null ? 1 : $depth->value;
            if ($amount > 2147483647 - $levels) {
                return $this->dispatchFuncCall($name, $expr, $config);
            }
            $levels += $amount;
            $calls++;
            $input = $input->args[0]->value;
        }
        if ($calls < 2 || !$this->argumentAlreadyHasExactType($input, Type::STR)) {
            return $this->dispatchFuncCall($name, $expr, $config);
        }
        $rewritten = new Expr\FuncCall(new Node\Name\FullyQualified('dirname'), [
            new Node\Arg($input), new Node\Arg(new Node\Scalar\Int_($levels)),
        ], $expr->getAttributes());
        $code = $this->parseExpr($rewritten);
        $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::STR);
        return $code;
    }

    protected function genCountContext(string $name, Expr\FuncCall $expr, array $config): string|false
    {
        $keys = $expr->args[0]->value ?? null;
        if (count($expr->args) !== 1 || !$keys instanceof Expr
            || !$this->isContextBuiltinCall($keys, 'array_keys', 1, 1)) {
            return $this->genCount($name, $expr, $config);
        }
        $input = $keys->args[0]->value;
        if (!$this->argumentAlreadyHasExactType($input, Type::ARRAY)
            || ($input instanceof Expr\Variable && (
                $this->getRawVarType($input->name) !== Type::ARRAY
                || $this->hasScopeGlobalVar($input->name) || $this->hasStaticVar($input->name)
            ))) {
            return $this->genCount($name, $expr, $config);
        }
        $rewritten = new Expr\FuncCall(new Node\Name\FullyQualified('count'), [new Node\Arg($input)], $expr->getAttributes());
        return $this->parseExpr($rewritten);
    }

    protected function genUnpackContext(string $name, Expr\FuncCall $expr, array $config): string|false
    {
        $slice = $expr->args[1]->value ?? null;
        $format = $expr->args[0]->value ?? null;
        if ($this->isWasiTarget() || PHP_INT_SIZE !== 8 || !$this->usesNativeScalarStorage(Type::INT)
            || !$this->isContextBuiltinCall($expr, 'unpack', 2, 2)
            || !$slice instanceof Expr || !$this->isContextBuiltinCall($slice, 'substr', 2, 3)
            || !$format instanceof Node\Scalar\String_
            || ($ops = BinaryFormat::unpack($format->value)) === null) {
            return $this->genUnpack($name, $expr, $config);
        }
        $bound = $slice->args[2]->value ?? null;
        if ($bound !== null && (!$bound instanceof Node\Scalar\Int_ || $bound->value < 0
            || ($extent = BinaryFormat::unpackReadExtent($ops)) === null || $extent > $bound->value)) {
            return $this->genUnpack($name, $expr, $config);
        }
        $input = $slice->args[0]->value;
        $offset = $slice->args[1]->value;
        if (!$this->argumentAlreadyHasExactType($input, Type::STR)
            || ($input instanceof Expr\Variable && ($this->getRawVarType($input->name) !== Type::STR
                || $this->hasScopeGlobalVar($input->name) || $this->hasStaticVar($input->name)))
            || !$this->isUnpackContextOffset($offset)) {
            return $this->genUnpack($name, $expr, $config);
        }

        $normalized = $offset;
        if (!$offset instanceof Node\Scalar\Int_ || $offset->value !== 0) {
            // Only repeat reads of fixed local variables. Neither data nor
            // offset may be re-evaluated calls, properties or writable views.
            if (!$input instanceof Expr\Variable) {
                return $this->genUnpack($name, $expr, $config);
            }
            $length = new Expr\FuncCall(new Node\Name\FullyQualified('strlen'), [new Node\Arg(clone $input)]);
            if (!$this->isContextBuiltinCall($length, 'strlen', 1, 1)) {
                return $this->genUnpack($name, $expr, $config);
            }
            $positive = new Expr\Ternary(new Expr\BinaryOp\Smaller(clone $length, clone $offset),
                clone $length, clone $offset);
            if ($offset instanceof Node\Scalar\Int_) {
                $normalized = $positive;
            } else {
                // len + offset only executes for negative offsets, where
                // the sum cannot overflow. This also handles PHP_INT_MIN.
                $relative = new Expr\BinaryOp\Plus(clone $length, clone $offset);
                $negative = new Expr\Ternary(new Expr\BinaryOp\Smaller(clone $relative, new Node\Scalar\Int_(0)),
                    new Node\Scalar\Int_(0), $relative);
                $normalized = new Expr\Ternary(new Expr\BinaryOp\Smaller(clone $offset, new Node\Scalar\Int_(0)),
                    $negative, $positive);
            }
        }
        $rewritten = new Expr\FuncCall(new Node\Name\FullyQualified('unpack'), [
            new Node\Arg(clone $format), new Node\Arg($input), new Node\Arg($normalized),
        ], $expr->getAttributes());
        $code = $this->parseExpr($rewritten);
        $expr->setAttribute(self::ATTR_LOWERED_TYPE, $this->getLoweredExpressionType($rewritten));
        $expr->setAttribute(self::ATTR_KNOWN_RESULT_KINDS, $rewritten->getAttribute(self::ATTR_KNOWN_RESULT_KINDS));
        return $code;
    }

    private function isUnpackContextOffset(Expr $offset): bool
    {
        return $offset instanceof Node\Scalar\Int_ && $offset->value >= 0
            || ($offset instanceof Expr\Variable && is_string($offset->name) && $this->hasVar($offset->name)
                && $this->getRawVarType($offset->name) === Type::INT
                && !$this->hasScopeGlobalVar($offset->name) && !$this->hasStaticVar($offset->name));
    }

    protected function genUnserializeContext(string $name, Expr\FuncCall $expr, array $config): string|false
    {
        $slice = $expr->args[0]->value ?? null;
        $consumer = clone $expr;
        $consumer->args[0] = new Node\Arg(new Node\Scalar\String_(''));
        if ($this->isWasiTarget() || !$this->usesNativeScalarStorage(Type::INT)
            || !$this->isContextBuiltinCall($expr, 'unserialize', 1, 2)
            || !$slice instanceof Expr || !$this->isContextBuiltinCall($slice, 'substr', 2, 3)
            // The parser's scanner needs the original terminating NUL. Only
            // an omitted or literal-null length statically proves a suffix.
            || (isset($slice->args[2]) && !$this->isNull($slice->args[2]->value))
            || !$this->hasOptimizerSafeReflectedArguments('substr', $slice, [])
            || !$this->hasOptimizerSafeReflectedArguments($name, $consumer, $config)) {
            return $this->dispatchFuncCall($name, $expr, $config);
        }

        // Capture substr's operands before evaluating the consumer's options;
        // an option expression may replace the original input.
        $arguments = [
            $this->binaryArgument($slice->args[0], Type::STR, true),
            $this->binaryArgument($slice->args[1], Type::INT),
        ];
        if (isset($expr->args[1])) {
            $arguments[] = $this->binaryArgument($expr->args[1], Type::ARRAY);
        }
        $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::VAR);
        return 'php::fn::unserialize_substr(' . implode(', ', $arguments) . ')';
    }

    protected function genExplodeCountContext(string $name, Expr\FuncCall $expr, array $config): string|false
    {
        $split = $expr->args[0]->value ?? null;
        if ($this->isWasiTarget() || !$this->usesNativeScalarStorage(Type::INT)
            || count($expr->args) !== 1 || !$split instanceof Expr
            || !$this->isContextBuiltinCall($split, 'explode', 2, 3)
            || !$this->hasOptimizerSafeReflectedArguments('explode', $split, [])) {
            return $this->genCountContext($name, $expr, $config);
        }
        $arguments = [
            $this->binaryArgument($split->args[0], Type::STR, true),
            $this->binaryArgument($split->args[1], Type::STR, true),
        ];
        if (isset($split->args[2])) {
            $arguments[] = $this->binaryArgument($split->args[2], Type::INT);
        }
        $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::INT);
        return 'php::fn::explodeCount(' . implode(', ', $arguments) . ')';
    }

    protected function genExplodeJoinContext(string $name, Expr\FuncCall $expr, array $config): string|false
    {
        $split = $expr->args[1]->value ?? null;
        if ($this->isWasiTarget() || count($expr->args) !== 2
            || !$split instanceof Expr || !$this->isContextBuiltinCall($split, 'explode', 2, 2)
            || !$this->hasOptimizerSafeReflectedArguments('explode', $split, [])
            || !$this->argumentAlreadyHasExactType($expr->args[0]->value, Type::STR)) {
            return $this->dispatchFuncCall($name, $expr, $config);
        }
        // Frameless implode may read a CV glue after evaluating explode. Do
        // not turn that late read into an early snapshot when inner expressions
        // could mutate it; keep the existing call lowering for those cases.
        if (!$expr->args[0]->value instanceof Node\Scalar\String_) {
            foreach ($split->args as $arg) {
                $value = $arg->value;
                if ($value instanceof Node\Scalar\String_) {
                    continue;
                }
                if (!$value instanceof Expr\Variable || !is_string($value->name)) {
                    return $this->dispatchFuncCall($name, $expr, $config);
                }
                $local = $this->parseIdentifier($value);
                if ($this->getRawVarType($local) !== Type::STR
                    || $this->hasScopeGlobalVar($local) || $this->hasStaticVar($local)) {
                    return $this->dispatchFuncCall($name, $expr, $config);
                }
            }
        }
        // Literal glue or pure inner reads make this capture order unambiguous.
        $arguments = [
            $this->binaryArgument($expr->args[0], Type::STR, true),
            $this->binaryArgument($split->args[0], Type::STR, true),
            $this->binaryArgument($split->args[1], Type::STR, true),
        ];
        $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::STR);
        return 'php::fn::explodeJoin(' . implode(', ', $arguments) . ')';
    }

    protected function genTrimConsumer(string $name, Expr\FuncCall $expr, array $config): string|false
    {
        $trim = $expr->args[0]->value ?? null;
        if ($this->isWasiTarget() || count($expr->args) !== 1 || !$trim instanceof Expr
            || ($name === 'strlen' && !$this->usesNativeScalarStorage(Type::INT))) {
            return $this->dispatchFuncCall($name, $expr, $config);
        }
        $mode = 0;
        $mask = null;
        foreach (['ltrim' => 1, 'rtrim' => 2, 'trim' => 3] as $builtin => $candidate) {
            if ($this->isContextBuiltinCall($trim, $builtin, 1, 2)
                && $this->hasOptimizerSafeReflectedArguments($builtin, $trim, [])) {
                if (isset($trim->args[1])) {
                    $characters = $trim->args[1]->value;
                    if (($config['literalTrimMask'] ?? false) && PHP_VERSION_ID >= 80400 && $builtin === 'trim'
                        && $trim->args[0]->value instanceof Expr\Variable
                        && $this->shouldMaterializeOrderedOperand($characters)) {
                        // Frameless trim reads a bare CV after evaluating its
                        // second operand. Materialize that operand first, then
                        // keep the ordinary call with an already-pure mask read.
                        $maskValue = $this->binaryArgument($trim->args[1], Type::STR, true);
                        $inner = new Expr\FuncCall(new Node\Name\FullyQualified('trim'), [
                            clone $trim->args[0], new Node\Arg(new Expr\Variable($maskValue)),
                        ], $trim->getAttributes());
                        $rewritten = new Expr\FuncCall(clone $expr->name, [new Node\Arg($inner)], $expr->getAttributes());
                        $code = $this->parseExpr($rewritten);
                        $expr->setAttribute(self::ATTR_LOWERED_TYPE, $this->getLoweredExpressionType($rewritten));
                        return $code;
                    }
                    if (!($config['literalTrimMask'] ?? false) || !$characters instanceof Node\Scalar\String_
                        || ($mask = CharacterMask::parse($characters->value)) === null) {
                        break;
                    }
                }
                $mode = $candidate;
                break;
            }
        }
        if ($mode === 0) {
            return $this->dispatchFuncCall($name, $expr, $config);
        }
        // A fixed local String can be borrowed by this read-only unary helper:
        // neither trim nor case conversion can invoke a user callback. Other
        // expressions retain the producer's argument snapshot/cleanup boundary.
        $source = $trim->args[0]->value;
        if ($source instanceof Expr\Variable && is_string($source->name)
            && $this->hasVar($source->name) && $this->getRawVarType($source->name) === Type::STR
            && !$this->hasScopeGlobalVar($source->name) && !$this->hasStaticVar($source->name)) {
            $input = $this->parseExpr($source);
        } else {
            $input = $this->binaryArgument($trim->args[0], Type::STR, true);
        }
        $extra = '';
        if ($mask !== null) {
            // Literal masks have no argument effects or warnings. Constant
            // initialization needs neither a runtime parser nor a static guard.
            $words = [];
            for ($word = 0; $word < 4; $word++) {
                $words[] = 'UINT64_C(0x' . bin2hex(strrev(substr($mask, $word * 8, 8))) . ')';
            }
            $maskVar = $this->genTmpVarName();
            $this->addBeforeStmtLine('static constexpr php::fn::TrimMask ' . $maskVar . '(' . implode(', ', $words) . ');');
            $extra = ', ' . $maskVar;
        }
        if ($name === 'strlen') {
            $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::INT);
            return 'php::fn::trimLength(' . $input . ', ' . $mode . $extra . ')';
        }
        $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::STR);
        return 'php::fn::trimCase(' . $input . ', ' . $mode . ', ' . ($name === 'strtoupper' ? 'true' : 'false') . $extra . ')';
    }
}

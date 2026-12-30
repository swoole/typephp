<?php

namespace TypePhp\Optimizer;

use PhpParser\Node;
use PhpParser\Node\Expr;
use TypePhp\Analysis\CharacterMask;
use TypePhp\Generator\StringLiteralGenerator;
use TypePhp\Type;

/** Optimize byte-oriented string operations on row fields. */
trait StringChainOptimizer
{
    private bool $inStringChainFallback = false;

    /** Keep the slow branch ordinary even when an inner chain could be fused independently. */
    private function stringChainFallback(Expr\FuncCall $call, string $type): string
    {
        $this->inStringChainFallback = true;
        try {
            return $this->rowBuiltinFallback($call, $type, $type === Type::STR);
        } finally {
            $this->inStringChainFallback = false;
        }
    }

    /** Only a resolved builtin may borrow the original local for its own assignment. */
    private function stringAssignmentTarget(Expr\FuncCall $call, int $index = 0): ?string
    {
        return $this->stringAssignmentLocal($call, $call->args[$index]->value ?? null);
    }

    private function stringAssignmentLocal(Expr\FuncCall $call, ?Expr $source): ?string
    {
        $name = $call->getAttribute(self::ATTR_STRING_ASSIGN_TARGET);
        if ($name === null || $call->getAttribute('typephpAsync') || $this->isWasiTarget()
            || $this->context->getMaterializedExpression($call) !== null
            || !$source instanceof Expr\Variable
            || $source->name !== $name || $this->context->getMaterializedExpression($source) !== null) {
            return null;
        }
        $target = $this->parseIdentifier($source);
        return $this->isPlainMixedLocal($source, $target) || $this->isPureCompositionValue($source, Type::STR)
            ? $target : null;
    }

    /** @return list<Node\Scalar\String_>|null */
    private function literalReplacementList(Expr\Array_ $array): ?array
    {
        if (!$array->items || $this->context->getMaterializedExpression($array) !== null) {
            return null;
        }
        $values = [];
        foreach ($array->items as $item) {
            if (!$item || $item->key !== null || $item->byRef || $item->unpack
                || !$item->value instanceof Node\Scalar\String_ || !$this->canBorrowStringArgument($item->value)) {
                return null;
            }
            $values[] = $item->value;
        }
        return $values;
    }

    private function appendReplacementSteps(array &$steps, string $name, Expr $from, Expr $to): bool
    {
        $replace = null;
        if ($from instanceof Expr\Array_) {
            $search = $this->literalReplacementList($from);
            if ($search === null) {
                return false;
            }
            if ($to instanceof Expr\Array_) {
                $replace = $this->literalReplacementList($to);
                if ($replace === null || count($replace) !== count($search)) {
                    return false;
                }
            } elseif (!$to instanceof Node\Scalar\String_) {
                return false;
            }
        } else {
            $search = [$from];
        }

        // The caller reverses the entire outside-in plan. Visit the last
        // pair first so PHP's sequential replacements stay in source order.
        $spans = 0;
        for ($i = count($search) - 1; $i >= 0; --$i) {
            $needle = $search[$i];
            $value = $replace[$i] ?? $to;
            $width = $this->stringReplacementWidth($needle, $value);
            if ($width === null) {
                return false;
            }
            if ($width === 1) {
                $steps[] = [$name, $needle->value, $value->value];
            } else {
                // Each multi-byte pair adds a C++ template argument, unlike
                // single-byte pairs which collapse into one lookup table.
                if (++$spans > 32) {
                    return false;
                }
                $steps[] = ['replace', $width, [$needle, $value, $name === 'str_ireplace']];
            }
        }
        return true;
    }

    /** Validate the entire chain before emitting any code or reordering a receiver. */
    private function stringChainSteps(Expr\FuncCall $call): ?array
    {
        $steps = [];
        $hasReplacement = false;
        $hasSlice = false;
        $trims = 0;
        $source = $call;
        while ($source instanceof Expr\FuncCall && $source->name instanceof Node\Name) {
            $name = $this->resolveStaticFunctionCallTarget($source->name)['lower'];
            $index = 0;
            if (in_array($name, ['str_replace', 'str_ireplace', 'strtr'], true)) {
                if (!$this->rowCall($source, $name, 3, 3)) {
                    return null;
                }
                $translate = $name === 'strtr';
                $index = $translate ? 0 : 2;
                $from = $source->args[$translate ? 1 : 0]->value;
                $to = $source->args[$translate ? 2 : 1]->value;
                if ($translate) {
                    if (!$from instanceof Node\Scalar\String_ || !$to instanceof Node\Scalar\String_
                        || !$this->canBorrowStringArgument($from) || !$this->canBorrowStringArgument($to)) {
                        return null;
                    }
                    $steps[] = [$name, $from->value, $to->value];
                } elseif (!$this->appendReplacementSteps($steps, $name, $from, $to)) {
                    return null;
                }
                $hasReplacement = true;
            } elseif ($name === 'strtolower' || $name === 'strtoupper') {
                if (!$this->rowCall($source, $name, 1, 1)) {
                    return null;
                }
                $steps[] = [$name, '', ''];
            } elseif ($name === 'substr' && $this->rowCall($source, $name, 2, 3)) {
                if (($slice = $this->stringSliceOperands($source)) === null) {
                    return null;
                }
                $steps[] = ['substr', $slice[0], $slice[1]];
                $hasSlice = true;
            } elseif (in_array($name, ['trim', 'ltrim', 'rtrim'], true) && $this->rowCall($source, $name, 1, 2)) {
                if (($trim = $this->stringTrimOperands($name, $source)) === null) {
                    return null;
                }
                $steps[] = ['trim', $trim[0], $trim[1]];
                ++$trims;
            } else {
                return null;
            }
            $source = $source->args[$index]->value;
        }
        // Leave simple trim + case calls to the existing trimCase lowering.
        if ((!$hasReplacement && !$hasSlice && $trims < 2) || !$source instanceof Expr\Variable
            || $this->context->getMaterializedExpression($source) !== null) {
            return null;
        }
        return [$source, array_reverse($steps)];
    }

    /** @return array{string, string}|null The local and its guarded byte transformation. */
    private function stringAssignmentChain(string $name, Expr\FuncCall $call): ?array
    {
        $index = $name === 'str_replace' || $name === 'str_ireplace' ? 2 : 0;
        $arrayReplace = $index === 2 && ($call->args[0]->value ?? null) instanceof Expr\Array_;
        if ((!$arrayReplace && !($call->args[$index]->value ?? null) instanceof Expr\FuncCall) || $this->isWasiTarget()
            || ($chain = $this->stringChainSteps($call)) === null
            || ($target = $this->stringAssignmentLocal($call, $chain[0])) === null) {
            return null;
        }

        $args = $this->stringChainArguments($chain[1]);
        return [$target, 'typephp_try_string_chain_in_place(' . $target . ', ' . implode(', ', $args) . ')'];
    }

    /** Read a typed string without consuming it, even when its buffer is exclusive. */
    private function stringValueChain(string $name, Expr\FuncCall $call): ?string
    {
        $index = $name === 'str_replace' || $name === 'str_ireplace' ? 2 : 0;
        $inner = $call->args[$index]->value ?? null;
        if ((!$inner instanceof Expr\FuncCall && !($index === 2 && ($call->args[0]->value ?? null) instanceof Expr\Array_))
            || $this->isWasiTarget() || ($chain = $this->stringChainSteps($call)) === null
            || !$this->isPureCompositionValue($chain[0], Type::STR)) {
            return null;
        }
        [$source, $steps] = $chain;
        // Keep existing two-operation helpers that already read the slice directly.
        if (count($steps) === 2 && $steps[0][0] === 'substr'
            && in_array($name, ['trim', 'ltrim', 'rtrim', 'strtolower', 'strtoupper', 'str_replace'], true)
            && !($call->args[0]->value instanceof Expr\Array_)) {
            return null;
        }
        $args = $this->stringChainArguments($steps);
        $fallback = 'nullptr';
        foreach ($steps as [$op, $width]) {
            if ($op === 'replace' && $width === 0) {
                $fallback = $this->stringChainFallback($call, Type::STR);
                break;
            }
        }
        $call->setAttribute(self::ATTR_LOWERED_TYPE, Type::STR);
        $call->setAttribute(self::ATTR_KNOWN_RESULT_KINDS, ['isString']);
        $call->setAttribute(self::ATTR_OWNED_RESULT, true);
        return 'typephp_string_chain(' . $this->parseIdentifier($source) . ', ' . $fallback . ', '
            . implode(', ', $args) . ')';
    }

    private function stringChainArguments(array $steps): array
    {
        $identity = pack('C*', ...range(0, 255));
        $bytes = $identity;
        $spans = [];
        foreach ($steps as [$operation, $from, $to]) {
            if ($operation === 'replace') {
                // A multi-byte match depends on neighbouring bytes. Apply all
                // pending mappings before searching the current subrange.
                if ($bytes !== $identity) {
                    $spans[] = 'TypePhpMapSpan{' . $this->stringChainMap($bytes) . '}';
                    $bytes = $identity;
                }
                $template = '<' . $from . ($to[2] ? ', true' : '') . '>';
                $spans[] = 'TypePhpReplaceSpan' . $template . '{' . $this->parseExpr($to[0])
                    . ', ' . $this->parseExpr($to[1]) . '}';
                continue;
            }
            // Slices preserve byte positions. A trim sees only the mappings
            // preceding it, even when later mappings undo their effects.
            if ($operation === 'substr') {
                $spans[] = 'TypePhpSubstrSpan{' . $this->stringSliceArguments($from, $to) . '}';
                continue;
            }
            if ($operation === 'trim') {
                $mask = $bytes === $identity ? $to : CharacterMask::beforeMapping($to, $bytes);
                $spans[] = 'TypePhpTrimSpan{' . $from . ($mask === null ? '' : ', &' . $this->compositionMask($mask)) . '}';
                continue;
            }
            $bytes = match ($operation) {
                'strtolower' => strtolower($bytes),
                'strtoupper' => strtoupper($bytes),
                'str_replace' => str_replace($from, $to, $bytes),
                'str_ireplace' => str_ireplace($from, $to, $bytes),
                'strtr' => strtr($bytes, $from, $to),
            };
        }
        $mapping = $bytes === $identity ? 'nullptr' : '&' . $this->stringChainMap($bytes);
        return [$mapping, ...$spans];
    }

    private function stringChainMap(string $bytes): string
    {
        $table = $this->genTmpVarName();
        $this->addBeforeStmtLine('static constexpr TypePhpByteMap ' . $table . '("' . StringLiteralGenerator::escape($bytes) . '");');
        return $table;
    }

    /** @return array{Expr, ?Expr}|null */
    private function stringSliceOperands(Expr\FuncCall $call): ?array
    {
        $offset = $call->args[1]->value;
        $length = $call->args[2]->value ?? null;
        if ($length && $this->isNull($length)) {
            $length = null;
        }
        if (!$this->usesNativeScalarStorage(Type::INT) || !$this->isSimpleIntegerOperand($offset)
            || ($length && !$this->isSimpleIntegerOperand($length))) {
            return null;
        }
        return [$offset, $length];
    }

    private function stringSliceArguments(Expr $offset, ?Expr $length): string
    {
        return $this->parseExpr($offset) . ($length ? ', ' . $this->parseExpr($length) : '');
    }

    /** @return array{int, ?string}|null */
    private function stringTrimOperands(string $name, Expr\FuncCall $call): ?array
    {
        $mode = match ($name) { 'ltrim' => 1, 'rtrim' => 2, default => 3 };
        $characters = $call->args[1]->value ?? null;
        if ($characters === null) {
            return [$mode, null];
        }
        if (!$characters instanceof Node\Scalar\String_ || ($bits = CharacterMask::parse($characters->value)) === null) {
            return null;
        }
        return [$mode, $bits];
    }

    /** A failed probe must not repeat a conversion or evaluate an effect twice. */
    private function canBorrowStringArgument(Expr $value): bool
    {
        return $this->context->getMaterializedExpression($value) === null
            && ($value instanceof Expr\Variable || ($value instanceof Node\Scalar\String_
                && !$this->noLiteralStrings && !$value->hasAttribute('noLiteralString')));
    }

    /** Zero means a runtime width check. Null keeps the ordinary call. */
    private function stringReplacementWidth(Expr $search, Expr $replacement): ?int
    {
        if (!$this->canBorrowStringArgument($search) || !$this->canBorrowStringArgument($replacement)
            || !$this->isPureCompositionValue($search, Type::STR) || !$this->isPureCompositionValue($replacement, Type::STR)) {
            return null;
        }
        if (!$search instanceof Node\Scalar\String_ || !$replacement instanceof Node\Scalar\String_) {
            return 0;
        }
        $width = strlen($search->value);
        return $width > 0 && $width === strlen($replacement->value) ? $width : null;
    }

    private function inPlaceReplaceProbe(
        Expr\FuncCall $call, string $target, string $from, string $to, bool $ignoreCase = false,
    ): ?string
    {
        $width = $this->stringReplacementWidth($call->args[0]->value, $call->args[1]->value);
        if ($width === null) {
            return null;
        }
        $helper = 'typephp_try_replace_in_place';
        if ($width || $ignoreCase) {
            $helper .= '<' . $width . ($ignoreCase ? ', true' : '') . '>';
        }
        return $helper . '(' . $target . ', ' . $from . ', ' . $to . ')';
    }

    /** Keep the existing builtin lowering as the fallback for every rejected write. */
    private function markStringAssignmentProbe(string $name, Expr\FuncCall $call): void
    {
        $arity = match ($name) {
            'str_ireplace' => [3, 3],
            'substr' => [2, 3],
            'ltrim', 'rtrim', 'trim' => [1, 2],
            'urldecode', 'stripslashes', 'strrev' => [1, 1],
            default => null,
        };
        if (!$arity || !$this->isContextBuiltinCall($call, $name, ...$arity)
            || ($target = $this->stringAssignmentTarget($call, $name === 'str_ireplace' ? 2 : 0)) === null) {
            return;
        }
        if ($name === 'str_ireplace') {
            $from = $call->args[0]->value;
            $to = $call->args[1]->value;
            if (!$this->isPureCompositionValue($from, Type::STR) || !$this->isPureCompositionValue($to, Type::STR)
                || !$this->canBorrowStringArgument($from) || !$this->canBorrowStringArgument($to)) {
                return;
            }
            $probe = $this->inPlaceReplaceProbe($call, $target, $this->parseExpr($from), $this->parseExpr($to), true);
            if ($probe === null) {
                return;
            }
        } elseif ($name === 'substr') {
            if (($slice = $this->stringSliceOperands($call)) === null) {
                return;
            }
            $probe = 'typephp_try_substr_in_place(' . $target . ', ' . $this->stringSliceArguments(...$slice) . ')';
        } elseif (in_array($name, ['ltrim', 'rtrim', 'trim'], true)) {
            if (($trim = $this->stringTrimOperands($name, $call)) === null) {
                return;
            }
            [$mode, $bits] = $trim;
            $mask = $bits === null ? '' : ', &' . $this->compositionMask($bits);
            $probe = 'typephp_try_trim_in_place(' . $target . ', ' . $mode . $mask . ')';
        } else {
            $probe = 'typephp_try_' . $name . '_in_place(' . $target . ')';
        }
        $call->setAttribute(self::ATTR_STRING_ASSIGN_PROBE, [$target, $probe]);
    }

    /** All operands must remain stable until the last borrowed byte is consumed. */
    private function borrowedStringOperand(Expr $part, string &$checks, string $fallback): ?string
    {
        if ($this->context->getMaterializedExpression($part) !== null) {
            return null;
        }
        if ($part instanceof Expr\BinaryOp\Coalesce && $part->right instanceof Node\Scalar\String_
            && $part->left instanceof Expr\ArrayDimFetch && $part->left->var instanceof Expr\Variable
            && $this->isPureCompositionValue($part->left->var, Type::ARRAY)
            && !$this->noLiteralStrings && $this->context->getMaterializedExpression($part->right) === null
            && ($args = $this->mixedDimensionReadArguments($part->left, exactStringKey: true, allowArray: true)) !== null) {
            $slot = $this->genTmpVarName();
            $checks .= 'const auto *' . $slot . ' = typephp_probe_integer_dim(' . $args . '); '
                . 'if (!' . $slot . ' || (Z_TYPE_P(' . $slot . ') > IS_NULL && Z_TYPE_P(' . $slot
                . ') != IS_STRING)) return ' . $fallback . '(); ';
            return '(Z_TYPE_P(' . $slot . ') == IS_STRING ? Z_STR_P(' . $slot . ') : '
                . $this->literalStringPointer($this->parseIdentifier($part->right)) . ')';
        }
        if (($part instanceof Node\Scalar\String_ || $part instanceof Expr\Variable)
            && $this->isPureCompositionValue($part, Type::STR)) {
            return '(' . $this->parseExprAsValue($part) . ').str()';
        }
        if (($local = $this->rowLocal($part)) !== null) {
            $slot = $this->genTmpVarName();
            $checks .= "const auto *$slot = $local.unwrap_ptr(); if (Z_TYPE_P($slot) != IS_STRING) return $fallback(); ";
            return "Z_STR_P($slot)";
        }
        if (!$part instanceof Expr\ArrayDimFetch || !$part->var instanceof Expr\Variable
            || !$this->isPureCompositionValue($part->var, Type::ARRAY)
            || ($args = $this->mixedDimensionReadArguments($part, exactStringKey: true, allowArray: true)) === null) {
            return null;
        }
        $slot = $this->genTmpVarName();
        $checks .= 'const auto *' . $slot . ' = typephp_probe_integer_dim(' . $args . '); '
            . 'if (!' . $slot . ' || Z_TYPE_P(' . $slot . ') != IS_STRING) return ' . $fallback . '(); ';
        return 'Z_STR_P(' . $slot . ')';
    }

    private function concatStringConsumer(
        Expr\FuncCall $call, Expr $subject, string $name, Expr $first, ?Expr $second = null,
        ?Expr\BinaryOp $comparison = null,
    ): ?string {
        if (!$this->canOptimizeRowBuiltins() || $this->noLiteralStrings || $this->functionDef?->generator
            || $call->getAttribute('rowBuiltinFallback') || $call->getAttribute('typephpAsync')
            || !$subject instanceof Expr\BinaryOp\Concat || $this->context->getMaterializedExpression($subject) !== null) {
            return null;
        }
        $parts = [];
        $this->flattenConcatExpr($subject, $parts);
        if (count($parts) > 16) {
            return null;
        }
        $fallback = $this->genTmpVarName();
        $checks = '';
        $args = [];
        foreach ($parts as $part) {
            if ($this->isPureNativeIntegerExpression($part)) {
                $args[] = $this->parseExprAsValue($part);
            } elseif (($text = $this->borrowedStringOperand($part, $checks, $fallback)) !== null) {
                $args[] = $text;
            } else {
                return null;
            }
        }
        $needle = $this->borrowedStringOperand($first, $checks, $fallback);
        $replace = $second ? $this->borrowedStringOperand($second, $checks, $fallback) : null;
        if ($needle === null || ($second && $replace === null) || $checks === '') {
            return null;
        }
        $concat = 'php::concatParts({' . implode(', ', $args) . '})';
        if ($name === 'explode') {
            $type = Type::ARRAY;
            $checks .= 'if (!ZSTR_LEN(' . $needle . ')) return ' . $fallback . '(); ';
            $limit = $call->args[2]->value ?? null;
            if ($limit && !$this->isNativeIntegerValue($limit)) {
                return null;
            }
            $result = 'php::fn::explode(php::Str(' . $needle . '), ' . $concat
                . ($limit ? ', ' . $this->parseIdentifier($limit) : '') . ')';
        } elseif ($comparison) {
            $type = Type::BOOL;
            $result = '[](const php::Str &text, zend_string *t) { auto *s = text.str(); return '
                . $this->rowStringPairResult($name) . '; }(' . $concat . ', ' . $needle . ')';
        } elseif ($second) {
            $type = Type::INT;
            $result = 'typephp_replace_length(php::Str(' . $needle . '), php::Str(' . $replace . '), '
                . $concat . ($name === 'str_ireplace' ? ', true' : '') . ')';
        } else {
            $type = Type::BOOL;
            $result = 'php::fn::' . $name . '(' . $concat . ', php::Str(' . $needle . '))';
        }
        return '[&](auto ' . $fallback . ') -> ' . $type . ' { ' . $checks . 'return ' . $result . '; }('
            . $this->rowBuiltinFallback($comparison ?? $call, $type, true) . ')';
    }

    private function borrowedRepeatLength(Expr\FuncCall $call, Expr\FuncCall $repeat): ?string
    {
        if (!$this->canOptimizeRowBuiltins() || $call->getAttribute('rowBuiltinFallback')
            || $this->functionDef?->generator || !$this->rowCall($repeat, 'str_repeat', 2, 2)
            || !$repeat->args[0]->value instanceof Expr\ArrayDimFetch
            || !$this->isPureNativeIntegerExpression($times = $repeat->args[1]->value)) {
            return null;
        }
        $fallback = $this->genTmpVarName();
        $checks = '';
        $unit = $this->borrowedStringOperand($repeat->args[0]->value, $checks, $fallback);
        if ($unit === null) {
            return null;
        }
        return '[&](auto ' . $fallback . ') -> php::Int { ' . $checks . 'return typephp_repeat_length(php::Str('
            . $unit . '), ' . $this->parseExprAsValue($times) . '); }(' . $this->rowBuiltinFallback($call, Type::INT, true) . ')';
    }

    private function rowStringTransform(Expr\FuncCall $call): ?string
    {
        if (!$call->name instanceof Node\Name) {
            return null;
        }
        $name = $this->resolveStaticFunctionCallTarget($call->name)['lower'];
        return in_array($name, ['trim', 'ltrim', 'rtrim', 'strtolower', 'strtoupper'], true)
            && $this->rowCall($call, $name, 1, 1) ? $name : null;
    }

    /**
     * Borrow only replayable fields. Any conversion that can invoke PHP
     * must see the original expression and its normal evaluation order.
     */
    private function tryRowConcat(Expr $expr, ?string $target = null): ?string
    {
        if (!$this->canOptimizeRowBuiltins() || $this->noLiteralStrings || $expr->getAttribute('rowBuiltinFallback')
            || $this->context->getMaterializedExpression($expr) !== null) {
            return null;
        }
        return $this->rowConcat($expr, $target);
    }

    /** Build an expression, an append, or a guarded array_map result writer. */
    private function rowConcat(
        Expr $expr, ?string $target = null, ?array $mapInputs = null, ?array &$captures = null,
    ): ?string {
        if ($expr instanceof Node\Scalar\InterpolatedString) {
            $parts = $expr->parts;
            if (count($parts) < 2 || count($parts) > 8) {
                return null;
            }
        } elseif ($expr instanceof Expr\BinaryOp\Concat) {
            $parts = [];
            for ($node = $expr; $node instanceof Expr\BinaryOp\Concat; $node = $node->left) {
                if (count($parts) >= 7 || $this->context->getMaterializedExpression($node) !== null) {
                    return null;
                }
                $parts[] = $node->right;
            }
            $parts[] = $node;
            $parts = array_reverse($parts);
        } elseif ($target !== null && ($expr instanceof Expr\FuncCall
            || ($expr instanceof Expr\ArrayDimFetch && $expr->var instanceof Expr\ArrayDimFetch))) {
            $parts = [$expr];
        } else {
            return null;
        }
        $reads = '';
        $args = [];
        $partType = $target === null ? 'TypePhpFormatPart' : 'php::detail::LocalConcatPart';
        $fallback = null;
        foreach ($parts as $part) {
            if ($this->context->getMaterializedExpression($part) !== null) {
                return null;
            }
            if ($part instanceof Node\Scalar\String_ || $part instanceof Node\InterpolatedStringPart) {
                if ($part->hasAttribute('noLiteralString') || !StringLiteralGenerator::fitsLiteral($part->value)) {
                    return null;
                }
                $args[] = $target === null
                    ? 'TypePhpFormatPart::literal(' . $this->genCharPtr($part->value, true) . ')'
                    : '&(' . $this->getLiteralString($part->value) . ')';
                continue;
            }
            if ($mapInputs !== null && $part instanceof Expr\Variable && is_string($part->name) && !isset($mapInputs[$part->name])) {
                if (($text = $this->callbackCapture($part, Type::STR, $mapInputs, null, $captures)) !== null) {
                    $reads .= 'if (!' . $text . '.isString()) return false; ';
                    $args[] = 'TypePhpFormatPart(' . $text . '.str())';
                } elseif (($number = $this->callbackCapture($part, Type::INT, $mapInputs, null, $captures)) !== null) {
                    $args[] = 'TypePhpFormatPart(' . $number . ')';
                } else {
                    return null;
                }
                continue;
            }
            $op = null;
            if ($part instanceof Expr\FuncCall) {
                $op = $this->rowStringTransform($part);
                if ($op === null) {
                    return null;
                }
                $part = $part->args[0]->value;
            }
            $field = $part instanceof Expr\BinaryOp\Coalesce ? $part->left : $part;
            if ((!$field instanceof Expr\ArrayDimFetch && $mapInputs === null)
                || ($slot = $this->filterOperand($part, $reads, allowArray: true, callbackInputs: $mapInputs)) === null) {
                return null;
            }
            if ($mapInputs === null) {
                $fallback ??= $this->genTmpVarName();
            }
            $miss = $fallback === null ? 'false' : $fallback . '()';
            $type = 'Z_TYPE_P(' . $slot . ')';
            $other = $op === null ? ' && ' . $type . ' != IS_LONG' : '';
            $reads .= 'if (!' . $slot . ' || (' . $type . ' != IS_STRING' . $other . ')) return ' . $miss . '; ';
            $s = 'Z_STR_P(' . $slot . ')';
            if ($op === null) {
                $args[] = '(' . $type . ' == IS_STRING ? ' . $partType . '(' . $s
                    . ') : ' . $partType . '(Z_LVAL_P(' . $slot . ')))';
            } elseif ($op === 'strtolower' || $op === 'strtoupper') {
                $convert = $op === 'strtolower' ? 'zend_string_tolower' : 'zend_string_toupper';
                $args[] = $partType . '(php::Str(' . $convert . '(' . $s . '), php::Ctor::Move).str())';
            } else {
                $mode = match ($op) { 'ltrim' => 1, 'rtrim' => 2, 'trim' => 3 };
                if ($target !== null) {
                    // Extending the target can invalidate a view into its interior.
                    $args[] = 'php::Str(php_trim(' . $s . ', nullptr, 0, ' . $mode . '), php::Ctor::Move).str()';
                    continue;
                }
                $span = $this->genTmpVarName();
                $reads .= 'auto ' . $span . ' = php::detail::trimSpan({ZSTR_VAL(' . $s . '), ZSTR_LEN('
                    . $s . ')}, ' . $mode . ', php::detail::defaultTrimByte); ';
                $args[] = 'std::string_view(' . $span . '.data, ' . $span . '.length)';
            }
        }
        if ($reads === '') {
            return null;
        }
        if ($mapInputs !== null) {
            // Leave result untouched on a miss. The caller discards earlier
            // rows before invoking the original callback, including conversions.
            return $reads . 'auto *joined = typephp_try_format(' . implode(', ', $args) . '); '
                . 'if (!joined) return false; ZVAL_STR(result, joined); ';
        }
        if ($target !== null) {
            // tryAppendParts checks aliasing and size before changing the target.
            $ordinary = clone $expr;
            $ordinary->setAttribute('rowBuiltinFallback', true);
            [$right, $before, $after] = $this->parseExprWithCapturedStmts($ordinary);
            return '([&]() { auto ' . $fallback . ' = [&]() { ' . $this->formatCapturedStmtLines($before)
                . $target . '.append(' . $right . '); ' . $this->formatCapturedStmtLines($after) . '}; '
                . $reads . 'if (!php::tryAppendParts(' . $target . ', {' . implode(', ', $args) . '})) '
                . $fallback . '(); }(), ' . $target . ')';
        }
        return $this->formatRowParts($expr, $fallback, $reads, $args);
    }

    /** @param list<string> $args */
    private function formatRowParts(Expr $expr, string $fallback, string $reads, array $args): string
    {
        // Keep case conversions in the call expression so their temporary
        // strings live through the final copy. Oversized results use the original expression.
        $result = $this->genTmpVarName();
        return '[&]() -> php::Str { auto ' . $fallback . ' = ' . $this->rowBuiltinFallback($expr, Type::STR, false)
            . '; ' . $reads . 'auto *' . $result . ' = typephp_try_format(' . implode(', ', $args) . '); '
            . 'return ' . $result . ' ? php::Str(' . $result . ', php::Ctor::Move) : ' . $fallback . '(); }()';
    }

    /** @return array{Expr\ArrayDimFetch, string, bool, bool}|null Read, test, missing result and silent read. */
    private function splitTokenCondition(Expr $condition): ?array
    {
        if ($condition instanceof Expr\Isset_ && count($condition->vars) === 1
            && $condition->vars[0] instanceof Expr\ArrayDimFetch) {
            return [$condition->vars[0], 'true', false, true];
        }
        if ($condition instanceof Expr\Empty_ && $condition->expr instanceof Expr\ArrayDimFetch) {
            return [$condition->expr, '(bytes.empty() || bytes == "0")', true, true];
        }
        if (!$condition instanceof Expr\BinaryOp\Identical && !$condition instanceof Expr\BinaryOp\NotIdentical) {
            return null;
        }
        [$value, $literal] = $condition->left instanceof Expr\ArrayDimFetch
            || $condition->left instanceof Expr\BinaryOp\Coalesce
            ? [$condition->left, $condition->right] : [$condition->right, $condition->left];
        $silent = $value instanceof Expr\BinaryOp\Coalesce;
        $read = $silent ? $value->left : $value;
        if (!$read instanceof Expr\ArrayDimFetch || !$read->var instanceof Expr\FuncCall
            || $this->context->getMaterializedExpression($value) !== null
            || $this->context->getMaterializedExpression($literal) !== null
            || (!$literal instanceof Node\Scalar\String_ && !$this->isNull($literal))) {
            return null;
        }
        $default = $silent ? $value->right : null;
        if ($default !== null && ($this->context->getMaterializedExpression($default) !== null
            || (!$default instanceof Node\Scalar\String_ && !$this->isNull($default)))) {
            return null;
        }
        $equal = $condition instanceof Expr\BinaryOp\Identical;
        $missing = (($default->value ?? null) === ($literal->value ?? null)) === $equal;
        $test = $this->escapeBool(!$equal);
        if ($literal instanceof Node\Scalar\String_) {
            if (!StringLiteralGenerator::fitsLiteral($literal->value)) {
                return null;
            }
            $test = 'bytes ' . ($equal ? '==' : '!=') . ' std::string_view{'
                . $this->genCharPtr($literal->value, true) . ', ' . strlen($literal->value) . '}';
        }
        return [$read, $test, $missing, $silent];
    }

    private function splitConditionGuard(Expr $condition): ?string
    {
        $negate = $condition instanceof Expr\BooleanNot;
        $expr = $negate ? $condition->expr : $condition;
        if ($this->context->getMaterializedExpression($expr) !== null
            || ($plan = $this->splitTokenCondition($expr)) === null) {
            return null;
        }
        [$read, $test, $missing, $silent] = $plan;
        $guard = $this->splitTokenGuard($read, $test, $this->escapeBool($missing), $silent, $negate);
        if ($guard !== null) {
            // The condition already probes this read. Don't probe it again on a miss.
            $read->var->setAttribute('rowSplitConsumed', true);
        }
        return $guard;
    }

    /** Materialize only the selected token, keeping missing and empty strings distinct. */
    private function rowSplitValue(Expr\ArrayDimFetch|Expr\BinaryOp\Coalesce $expr): ?string
    {
        $silent = $expr instanceof Expr\BinaryOp\Coalesce;
        $read = $silent ? $expr->left : $expr;
        if (!$read instanceof Expr\ArrayDimFetch || !$read->var instanceof Expr\FuncCall
            || !$this->canOptimizeRowBuiltins() || $this->noLiteralStrings
            || $read->var->getAttribute('rowSplitConsumed') || $expr->getAttribute('rowBuiltinFallback')
            || $this->context->getMaterializedExpression($expr) !== null) {
            return null;
        }
        if (($miss = $this->splitTokenDefault($silent ? $expr->right : null, 'mixed')) === null) {
            return null;
        }
        $guard = $this->splitTokenGuard($read, null, $miss, $silent);
        if ($guard === null) {
            return null;
        }
        $expr->setAttribute(self::ATTR_OWNED_RESULT, true);
        return '[&]() -> php::Var { ' . $guard . ' return '
            . $this->rowBuiltinFallback($expr, Type::VAR, false) . '(); }()';
    }

    /** @return array{Node\Scalar\String_, ?int}|null Literal delimiter and normalized limit. */
    private function literalSplitSpec(Expr $split): ?array
    {
        if (!$this->rowCall($split, 'explode', 2, 3)
            || !($sep = $split->args[0]->value) instanceof Node\Scalar\String_ || $sep->value === ''
            || $this->context->getMaterializedExpression($sep) !== null) {
            return null;
        }
        $limit = null;
        if (isset($split->args[2])) {
            $arg = $split->args[2]->value;
            if (!$this->isSimpleIntegerOperand($arg) || ($limit = $this->constantIntValue($arg)) === null
                || $limit < -2147483647) {
                return null;
            }
            $limit = $limit === 0 ? 1 : $limit;
        }
        return [$sep, $limit];
    }

    /** A positive limit keeps the entire remainder. A negative one discards trailing tokens. */
    private function splitTokenGuard(
        Expr\ArrayDimFetch $read, ?string $test, string $miss, bool $silent, bool $negate = false,
    ): ?string {
        $code = '';
        if (($plan = $this->splitTokenPlan($read, $silent)) === null
            || ($input = $this->rowValueSlot($read->var->args[1]->value, $code)) === null) {
            return null;
        }
        $slot = $this->genTmpVarName();
        return $code . 'if (const auto *' . $slot . ' = ' . $input . '; ' . $slot . ' && Z_TYPE_P(' . $slot
            . ') == IS_STRING) return ' . ($negate ? '!' : '')
            . $this->splitTokenExpression($plan, $slot, $test, $miss) . ';';
    }

    /** @return array{Node\Scalar\String_, ?int, int}|null Separator, limit and requested index. */
    private function splitTokenPlan(Expr\ArrayDimFetch $read, bool $silent): ?array
    {
        $split = $read->var;
        if (!$read->dim instanceof Node\Scalar\Int_ || !$this->isNativeIntegerValue($read->dim)
            || $read->dim->value < 0 || $this->context->getMaterializedExpression($read) !== null
            || ($spec = $this->literalSplitSpec($split)) === null) {
            return null;
        }
        [$sep, $limit] = $spec;
        $index = $read->dim->value;
        if (!$silent && ($index !== 0 || ($limit !== null && $limit < 0))) {
            return null; // A direct read of a missing token must warn.
        }
        return [$sep, $limit, $index];
    }

    /** @param array{Node\Scalar\String_, ?int, int} $plan */
    private function splitTokenExpression(array $plan, string $slot, ?string $test, string $miss): string
    {
        [$sep, $limit, $index] = $plan;
        if ($limit !== null && $limit > 0 && $index >= $limit) {
            return $miss;
        }
        $body = $this->skipSplitTokens('bytes', $index, $miss);
        if ($limit !== null && $limit < 0) {
            $body .= 'auto rest = bytes; ' . $this->skipSplitTokens('rest', -$limit, $miss);
        }
        if (($limit === null || $index !== $limit - 1) && $test !== 'true' && $test !== 'false') {
            $body .= 'bytes = bytes.substr(0, bytes.find(sep.data(), 0, sep.length())); ';
        }
        [$type, $result] = match ($test) {
            null => [Type::VAR, 'php::Str(bytes.data(), bytes.size())'],
            'strlen' => [Type::INT, 'bytes.size()'],
            default => ['bool', $test],
        };
        return '[](std::string_view bytes, const php::Str &sep) -> ' . $type . ' { '
            . $body . 'return ' . $result . '; }(std::string_view{Z_STRVAL_P(' . $slot . '), Z_STRLEN_P(' . $slot
            . ')}, ' . $this->parseIdentifier($sep) . ')';
    }

    /** Check the argument even when a literal limit makes the result constant. */
    private function callbackSplitSource(
        Expr\FuncCall $split, array $inputs, ?string $keyParam, string $fallback, string &$reads,
    ): ?string {
        if (($slot = $this->callbackSubject($split->args[1]->value, $inputs, $keyParam, $reads)) === null) {
            return null;
        }
        $reads .= 'if (UNEXPECTED(!' . $slot . ' || Z_TYPE_P(' . $slot . ') != IS_STRING)) return ' . $fallback . '; ';
        return $slot;
    }

    private function callbackSplitToken(
        Expr\ArrayDimFetch $read, array $inputs, ?string $keyParam, bool $silent, ?string $test,
        string $missing, string $fallback, string &$reads,
    ): ?string {
        if (($plan = $this->splitTokenPlan($read, $silent)) === null
            || ($slot = $this->callbackSplitSource($read->var, $inputs, $keyParam, $fallback, $reads)) === null) {
            return null;
        }
        return $this->splitTokenExpression($plan, $slot, $test, $missing);
    }

    private function callbackSplitLength(
        Expr\FuncCall $call, array $inputs, ?string $keyParam, string $fallback, string &$reads,
    ): ?string {
        $value = $call->args[0]->value;
        $silent = $value instanceof Expr\BinaryOp\Coalesce;
        if ($this->context->getMaterializedExpression($value) !== null
            || ($silent && (!$value->right instanceof Node\Scalar\String_
                || $this->context->getMaterializedExpression($value->right) !== null))) {
            return null;
        }
        $missing = $silent ? strlen($value->right->value) : 0;
        return $this->callbackSplitToken($silent ? $value->left : $value, $inputs, $keyParam, $silent, 'strlen',
            'php::Int(' . $missing . ')', $fallback, $reads);
    }

    private function splitTokenDefault(?Expr $default, string $type): ?string
    {
        if ($default === null) {
            return 'php::Var(nullptr)';
        }
        if ($this->context->getMaterializedExpression($default) !== null) {
            return null;
        }
        if ($default instanceof Node\Scalar\String_ && !$default->hasAttribute('noLiteralString')) {
            return $this->parseIdentifier($default);
        }
        return $type === 'mixed' && $this->isNull($default) ? 'php::Var(nullptr)' : null;
    }

    private function mapSplitToken(Expr\ArrayDimFetch $read, ?Expr $default, array $inputs, string $type): ?string
    {
        if (($type !== 'mixed' && $type !== 'string')
            || ($missing = $this->splitTokenDefault($default, $type)) === null) {
            return null;
        }
        $reads = '';
        $token = $this->callbackSplitToken($read, $inputs, null, $default !== null, null, $missing, 'false', $reads);
        // An out-of-range index can produce a shared literal directly. Own the result before moving it.
        return $token === null ? null : $reads . 'php::Var(' . $token . ').returnValueTo(result); ';
    }

    /**
     * Split only as far as the last requested column. A missing column must
     * use normal destructuring so any warning sees the earlier assignments.
     * @param array{Node\Scalar\String_, ?int} $spec
     */
    private function splitListGuard(Expr\List_ $list, Expr\FuncCall $split, array $spec): ?string
    {
        [$sep, $limit] = $spec;
        $targets = [];
        foreach ($list->items as $index => $item) {
            if (!$item) {
                continue;
            }
            if ($item->key || $item->byRef || $item->unpack || ($local = $this->rowLocal($item->value)) === null) {
                return null;
            }
            $targets[$index] = $local;
        }
        $last = array_key_last($targets);
        $reads = '';
        if ($last === null || ($limit > 0 && $last >= $limit)
            || ($input = $this->rowValueSlot($split->args[1]->value, $reads)) === null) {
            return null;
        }
        $params = $checks = $capture = $commit = '';
        foreach ($targets as $i => $_) {
            $params .= ', php::Var &out' . $i;
            // Keep writes through references and reentrant destruction on the ordinary path.
            $checks .= ' || Z_TYPE_P(out' . $i . '.ptr()) > IS_STRING';
            // The source may also be a destination. Own every requested token
            // before replacing any local, including repeated destinations.
            $capture .= 'php::Var token' . $i . '{php::Str(parts[' . $i . '].data(), parts[' . $i . '].size())}; ';
            $commit .= 'typephp_assign_field(out' . $i . ', std::move(token' . $i . ')); ';
        }
        $body = 'if (!input || Z_TYPE_P(input) != IS_STRING || EG(exception)' . $checks . ') return false; '
            . 'std::string_view bytes(Z_STRVAL_P(input), Z_STRLEN_P(input)), parts[' . ($last + 1) . ']; ';
        if ($last > 0) {
            $body .= 'for (size_t i = 0; i < ' . $last . '; ++i) { '
                . 'auto pos = bytes.find(sep.data(), 0, sep.length()); if (pos == std::string_view::npos) return false; '
                . 'parts[i] = bytes.substr(0, pos); bytes.remove_prefix(pos + sep.length()); } ';
        }
        if ($limit < 0) {
            $body .= 'auto rest = bytes; ' . $this->skipSplitTokens('rest', -$limit, 'false');
        }
        $body .= 'parts[' . $last . '] = ' . ($limit === $last + 1
            ? 'bytes; ' : 'bytes.substr(0, bytes.find(sep.data(), 0, sep.length())); ');
        return '[&]() { ' . $reads . 'return [](const zval *input, const php::Str &sep' . $params . ') { '
            . $body . $capture . $commit . 'return true; }(' . $input . ', ' . $this->parseIdentifier($sep)
            . ', ' . implode(', ', $targets) . '); }()';
    }

    /** A miss runs both original arguments in PHP order before invoking the builtin. */
    private function rowStringPair(Expr\FuncCall|Expr\BinaryOp $operation, Expr\FuncCall $call, string $test): ?string
    {
        if (!$this->canOptimizeRowBuiltins() || $this->noLiteralStrings || $operation->getAttribute('rowBuiltinFallback')
            || $call->getAttribute('typephpAsync') || $this->context->getMaterializedExpression($call) !== null
            || $call->args[1]->value instanceof Node\Scalar\String_) {
            return null;
        }
        $type = $test === 'strcmp' || $test === 'strcasecmp' ? Type::INT : Type::BOOL;
        $checks = '';
        $miss = $this->genTmpVarName();
        $input = $call->args[0]->value;
        if (($input instanceof Expr\PropertyFetch || $input instanceof Expr\BinaryOp\Coalesce)
            && ($source = $this->stringConsumerInput($input, $checks, $miss)) !== null
            && ($needle = $this->borrowedStringOperand($call->args[1]->value, $checks, $miss)) !== null) {
            return '[&](auto ' . $miss . ') -> ' . $type . ' { ' . $checks
                . 'return [](zend_string *s, zend_string *t) { return ' . $this->rowStringPairResult($test)
                . '; }(' . $source . ', ' . $needle . '); }(' . $this->rowBuiltinFallback($operation, $type, true) . ')';
        }
        $reads = '';
        if (($left = $this->rowValueSlot($call->args[0]->value, $reads)) === null
            || ($right = $this->rowValueSlot($call->args[1]->value, $reads)) === null) {
            return null;
        }
        $result = $this->rowStringPairResult($test);
        $fallback = $this->rowBuiltinFallback($operation, $type, true);
        $probe = '[](const zval *a, const zval *b, auto fallback) -> ' . $type . ' { '
            . 'if (UNEXPECTED(!a || !b || Z_TYPE_P(a) != IS_STRING || Z_TYPE_P(b) != IS_STRING)) return fallback(); '
            . 'auto *s = Z_STR_P(a); auto *t = Z_STR_P(b); return ' . $result . '; }('
            . $left . ', ' . $right . ', ' . $fallback . ')';
        return $reads === '' ? $probe : '[&]() { ' . $reads . 'return ' . $probe . '; }()';
    }

    /** Both operands are checked zend_string pointers named s and t. */
    private function rowStringPairResult(string $test): string
    {
        return match ($test) {
            'strcmp', 'strcasecmp' => 'zend_binary_' . $test . '(ZSTR_VAL(s), ZSTR_LEN(s), ZSTR_VAL(t), ZSTR_LEN(t))',
            'str_starts_with' => 'zend_string_starts_with(s, t)',
            'str_ends_with' => 'ZSTR_LEN(s) >= ZSTR_LEN(t) && memcmp(ZSTR_VAL(s) + (ZSTR_LEN(s) - ZSTR_LEN(t)), '
                . 'ZSTR_VAL(t), ZSTR_LEN(t)) == 0',
            'istarts' => 'ZSTR_LEN(s) >= ZSTR_LEN(t) && zend_binary_strcasecmp(ZSTR_VAL(s), ZSTR_LEN(t), '
                . 'ZSTR_VAL(t), ZSTR_LEN(t)) == 0',
            'str_contains', 'absent', 'iabsent' => ($test === 'iabsent' ? 'php_memnistr' : 'php_memnstr')
                . '(ZSTR_VAL(s), ZSTR_VAL(t), ZSTR_LEN(t), ZSTR_VAL(s) + ZSTR_LEN(s)) '
                . ($test === 'str_contains' ? '!=' : '==') . ' nullptr',
        };
    }

    /** An absence test ignores direction. Only a forward search at zero tests a prefix. */
    private function stringSearchTest(Expr\FuncCall $call, bool $zero): ?string
    {
        if (!$call->name instanceof Node\Name || count($call->args) !== 2) {
            return null;
        }
        $name = $this->resolveStaticFunctionCallTarget($call->name)['lower'];
        $test = match ($name) {
            'strpos' => $zero ? 'str_starts_with' : 'absent',
            'stripos' => $zero ? 'istarts' : 'iabsent',
            'strrpos', 'strstr' => $zero ? null : 'absent',
            default => null,
        };
        return $test !== null && $this->rowCall($call, $name, 2, 2) ? $test : null;
    }

    private function stringChainComparison(Expr\BinaryOp $expr, Expr\FuncCall $call, Expr $literal): ?string
    {
        if (!$this->canOptimizeRowBuiltins() || $expr->getAttribute('rowBuiltinFallback')
            || $this->context->getMaterializedExpression($literal) !== null) {
            return null;
        }
        // parseBinaryOpNotIdentical negates the result of this comparison.
        // Its slow path must therefore also evaluate the positive comparison.
        $positive = $expr instanceof Expr\BinaryOp\NotIdentical
            ? new Expr\BinaryOp\Identical($expr->left, $expr->right, $expr->getAttributes()) : $expr;
        if ($literal instanceof Node\Scalar\String_) {
            return $this->consumeStringChain($positive, $call, 'equals', $literal);
        }
        $zero = $literal instanceof Node\Scalar\Int_ && $literal->value === 0;
        if (!$zero && $this->nativeBoolLiteral($literal) !== 'false') {
            return null;
        }
        if (($test = $this->stringSearchTest($call, $zero)) !== null
            && ($pair = $this->rowStringPair($positive, $call, $test)
                ?? $this->concatStringConsumer($call, $call->args[0]->value, $test, $call->args[1]->value, null, $positive)) !== null) {
            return $pair;
        }
        if ($this->rowCall($call, 'strpos', 2, 2)) {
            $test = $zero ? 'str_starts_with' : 'absent';
        } elseif ($zero && $this->rowCall($call, 'strcmp', 2, 2)) {
            $test = 'equals';
        } elseif ($zero && $this->rowCall($call, 'strcasecmp', 2, 2)) {
            $test = 'iequals';
        } else {
            return null;
        }
        return $this->consumeStringChain($positive, $call->args[0]->value, $test, $call->args[1]->value);
    }

    /**
     * PHP's ASCII case changes preserve byte positions and the default trim set.
     * Keep only the outermost full case change and apply the other steps in order.
     * @return array{Expr, string, ?string, ?string}|null Input, span operations, case change and single operation.
     */
    private function stringChainPlan(Expr\FuncCall $source, bool $lengthOnly): ?array
    {
        $case = null;
        $steps = [];
        for ($depth = 0; $depth < 4 && $source instanceof Expr\FuncCall; ++$depth) {
            if (!$source->name instanceof Node\Name) {
                return null;
            }
            $name = $this->resolveStaticFunctionCallTarget($source->name)['lower'];
            if ($name === 'substr') {
                if (!$this->rowCall($source, $name, 2, 3) || ($step = $this->stringChainSlice($source)) === null) {
                    return null;
                }
                $steps[] = $step;
            } elseif (!$this->rowCall($source, $name, 1, 1)) {
                return null;
            } elseif ($name === 'trim' || $name === 'ltrim' || $name === 'rtrim') {
                $mode = match ($name) { 'ltrim' => 1, 'rtrim' => 2, 'trim' => 3 };
                $steps[] = 'span = php::detail::trimSpan(span, ' . $mode . ', php::detail::defaultTrimByte); ';
            } elseif ($name === 'strtolower' || $name === 'strtoupper') {
                $case ??= $name;
            } elseif (!$lengthOnly || ($name !== 'ucfirst' && $name !== 'lcfirst')) {
                return null;
            }
            $source = $source->args[0]->value;
        }
        return [$source, implode('', array_reverse($steps)), $case, $depth === 1 ? $name : null];
    }

    private function consumeStringChain(
        Expr\FuncCall|Expr\BinaryOp $operation, Expr $source, string $test, ?Expr $needle = null,
    ): ?string {
        if (!$source instanceof Expr\FuncCall || $operation->getAttribute('rowBuiltinFallback')
            || !$this->canOptimizeRowBuiltins() || ($needle !== null && (!$needle instanceof Node\Scalar\String_
                || $this->context->getMaterializedExpression($needle) !== null))
            || ($plan = $this->stringChainPlan($source, $test === 'strlen')) === null) {
            return null;
        }
        [$source, $steps, $case, $single] = $plan;
        // transformedStringLength already handles one trim, slice or full
        // case change on a mixed field without replaying the expression.
        if ($single !== null && $test === 'strlen' && $single !== 'ucfirst' && $single !== 'lcfirst') {
            $field = $source instanceof Expr\BinaryOp\Coalesce ? $source->left : $source;
            if (!$field instanceof Expr\ArrayDimFetch || !$this->isPureCompositionValue($field->var, Type::ARRAY)) {
                return null;
            }
        }
        $body = 'php::detail::StringSpan span{ZSTR_VAL(s), ZSTR_LEN(s)}; ' . $steps;
        if ($test === 'strlen') {
            return $this->rowStringResult($operation, $source, $body . 'return span.length;');
        }
        if (!$needle instanceof Node\Scalar\String_) {
            return null;
        }
        if ($test !== 'substr_count' && $test !== 'explode') {
            $predicate = $this->stringSpanPredicate($test, $case, $needle);
            return $predicate === null ? null
                : $this->rowStringResult($operation, $source, $body . $predicate, Type::BOOL);
        }
        // Empty separators and count needles must still throw.
        if ($case !== null || $needle->value === '') {
            return null;
        }
        $body .= 'const auto &needle = ' . $this->parseIdentifier($needle) . '; '
            . 'std::string_view rest(span.data, span.length); php::Int count = ' . ($test === 'explode' ? 1 : 0)
            . '; for (;;) { auto pos = rest.find(needle.data(), 0, needle.length()); '
            . 'if (pos == std::string_view::npos) return count; ++count; rest.remove_prefix(pos + needle.length()); }';
        return $this->rowStringResult($operation, $source, $body);
    }

    /** Return a boolean from a borrowed span, shared by row expressions and callbacks. */
    private function stringSpanPredicate(string $test, ?string $case, Node\Scalar\String_ $needle): ?string
    {
        $insensitive = $test === 'iabsent' || $test === 'istarts';
        if ($insensitive) {
            $test = $test === 'iabsent' ? 'absent' : 'str_starts_with';
        }
        if ($needle->value === '') {
            $result = match ($test) {
                'equals', 'iequals' => 'span.length == 0',
                'absent' => 'false',
                'str_contains', 'str_starts_with', 'str_ends_with' => 'true',
                default => null,
            };
            return $result === null ? null : 'return ' . $result . ';';
        }
        // A case-insensitive test is equivalent only for an already normalized needle.
        if (!$insensitive && $test !== 'iequals' && (($case === 'strtolower' && strtolower($needle->value) !== $needle->value)
            || ($case === 'strtoupper' && strtoupper($needle->value) !== $needle->value))) {
            return null;
        }
        $body = 'const auto &needle = ' . $this->parseIdentifier($needle) . '; ';
        $fold = $insensitive || $case !== null || $test === 'iequals';
        if ($test === 'str_contains' || $test === 'absent') {
            $find = $fold ? 'php_memnistr' : 'php_memnstr';
            $found = $find . '(span.data, needle.data(), needle.length(), '
                . 'span.data + span.length) != nullptr';
            $body .= 'return ' . ($test === 'absent' ? '!' : '') . '(' . $found . ');';
        } else {
            $compare = $fold ? 'zend_binary_strcasecmp' : 'zend_binary_strcmp';
            $op = $test === 'equals' || $test === 'iequals' ? '==' : '>=';
            $start = $test === 'str_ends_with' ? 'span.data + span.length - needle.length()' : 'span.data';
            $body .= 'return span.length ' . $op . ' needle.length() && ' . $compare . '(' . $start
                . ', needle.length(), needle.data(), needle.length()) == 0;';
        }
        return $body;
    }

    /** Clip a previously trimmed span without constructing a zend_string. */
    private function stringChainSlice(Expr\FuncCall $slice): ?string
    {
        $bounds = [];
        foreach (array_slice($slice->args, 1) as $arg) {
            if (!$this->isSimpleIntegerOperand($arg->value) || ($n = $this->constantIntValue($arg->value)) === null
                || $n < -2147483647 || $n > 2147483647) {
                return null;
            }
            $bounds[] = $n;
        }
        $start = $bounds[0];
        $length = $bounds[1] ?? null;
        $skip = '(std::min)(span.length, size_t{' . abs($start) . '})';
        $body = '{ const auto skip = ' . ($start < 0 ? 'span.length - ' : '') . $skip
            . '; span.data += skip; span.length -= skip; ';
        if ($length !== null) {
            $body .= 'span.length ' . ($length < 0 ? '-=' : '=') . ' (std::min)(span.length, size_t{' . abs($length) . '}); ';
        }
        return $body . '} ';
    }
}

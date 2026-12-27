<?php

namespace TypePhp\Optimizer;

use PhpParser\Node;
use PhpParser\Node\Expr;
use TypePhp\Type;

/** Consume a chain of byte-oriented string operations on one row field. */
trait StringChainOptimizer
{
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
     */
    private function consumeStringChain(
        Expr\FuncCall|Expr\BinaryOp $operation, Expr $source, string $test, ?Expr $needle = null,
    ): ?string {
        if (!$source instanceof Expr\FuncCall || $operation->getAttribute('rowBuiltinFallback')
            || !$this->canOptimizeRowBuiltins() || ($needle !== null && (!$needle instanceof Node\Scalar\String_
                || $this->context->getMaterializedExpression($needle) !== null))) {
            return null;
        }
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
            } elseif ($test !== 'strlen' || ($name !== 'ucfirst' && $name !== 'lcfirst')) {
                return null;
            }
            $source = $source->args[0]->value;
        }
        // transformedStringLength already handles one trim, slice or full
        // case change on a mixed field without replaying the expression.
        if ($depth === 1 && $test === 'strlen' && $name !== 'ucfirst' && $name !== 'lcfirst') {
            $field = $source instanceof Expr\BinaryOp\Coalesce ? $source->left : $source;
            if (!$field instanceof Expr\ArrayDimFetch || !$this->isPureCompositionValue($field->var, Type::ARRAY)) {
                return null;
            }
        }
        $body = 'php::detail::StringSpan span{ZSTR_VAL(s), ZSTR_LEN(s)}; ' . implode('', array_reverse($steps));
        if ($test === 'strlen') {
            return $this->rowStringResult($operation, $source, $body . 'return span.length;');
        }
        if (!$needle instanceof Node\Scalar\String_) {
            return null;
        }
        if ($needle->value === '') {
            $result = match ($test) {
                'equals', 'iequals' => 'span.length == 0',
                'absent' => 'false',
                'str_contains', 'str_starts_with', 'str_ends_with' => 'true',
                default => null, // Empty separators and count needles must still throw.
            };
            return $result === null ? null
                : $this->rowStringResult($operation, $source, $body . 'return ' . $result . ';', Type::BOOL);
        }
        $body .= 'const auto &needle = ' . $this->parseIdentifier($needle) . '; ';
        if ($test === 'substr_count' || $test === 'explode') {
            if ($case !== null) {
                return null;
            }
            $body .= 'std::string_view rest(span.data, span.length); php::Int count = ' . ($test === 'explode' ? 1 : 0)
                . '; for (;;) { auto pos = rest.find(needle.data(), 0, needle.length()); '
                . 'if (pos == std::string_view::npos) return count; ++count; rest.remove_prefix(pos + needle.length()); }';
            return $this->rowStringResult($operation, $source, $body);
        }
        // A case-insensitive test is equivalent only for an already normalized needle.
        if ($test !== 'iequals' && (($case === 'strtolower' && strtolower($needle->value) !== $needle->value)
            || ($case === 'strtoupper' && strtoupper($needle->value) !== $needle->value))) {
            return null;
        }
        $fold = $case !== null || $test === 'iequals';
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
        return $this->rowStringResult($operation, $source, $body, Type::BOOL);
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

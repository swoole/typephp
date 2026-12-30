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
use TypePhp\Analysis\PrintfFormat;
use TypePhp\Generator\StringLiteralGenerator;
use TypePhp\Syntax\AsyncLowering;
use TypePhp\Type;

/** Optimize proven builtin compositions while preserving evaluation boundaries. */
trait BuiltinContextOptimizer
{
    use RowBuiltinOptimizer;
    use RowBoundaryOptimizer;
    use ValueSetOptimizer;
    use ValueFilterOptimizer;
    use ArrayMergeCallbackOptimizer;
    use ArrayTransformCallbackOptimizer;
    use SliceCallbackOptimizer;
    use StringChainOptimizer;

    /** Consume a strict predicate without materializing the intermediate result. */
    protected function genBuiltinPredicateComparison(Expr\BinaryOp $expr): string|false
    {
        if ($this->isWasiTarget() || !$this->usesNativeScalarStorage(Type::INT)) {
            return false;
        }
        foreach ([[$expr->left, $expr->right], [$expr->right, $expr->left]] as [$call, $literal]) {
            if ($this->nativeBoolLiteral($literal) === 'false'
                && $this->context->getMaterializedExpression($call) === null
            ) {
                $search = $call;
                if ($this->canOptimizeRowBuiltins() && $this->rowCall($search, 'strpbrk', 2, 2)
                    && ($mask = $search->args[1]->value) instanceof Node\Scalar\String_ && $mask->value !== ''
                    && $this->context->getMaterializedExpression($mask) === null
                    && ($input = $this->stringBuiltinOperand($search->args[0]->value, true)) !== null) {
                    // Only absence matters. An empty mask must still raise ValueError.
                    $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::BOOL);
                    return '[](const php::Var &input, const php::Str &mask) -> bool { '
                        . 'if (!input.isString()) return php::same(php::call(' . $this->getFuncPtr('strpbrk')
                        . ', php::VarList{input, mask}), php::false_); auto *s = Z_STR_P(input.unwrap_ptr()); '
                        . 'return std::string_view(ZSTR_VAL(s), ZSTR_LEN(s)).find_first_of(mask.data(), 0, mask.length()) '
                        . '== std::string_view::npos; }(' . $input . ', ' . $this->parseIdentifier($mask) . ')';
                }
                if ($call instanceof Expr\MethodCall && $call->name instanceof Node\Identifier
                    && $this->canonicalUniversalMethodName($call->name->toString()) === 'search'
                ) {
                    $search = $this->normalizeBuiltinSyntax($call);
                }
                if ($search instanceof Expr\FuncCall && $this->rowCall($search, 'array_search', 3, 3)
                    && ($found = $this->strictRowMembership($search, 'array_search')) !== null) {
                    $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::BOOL);
                    return '!(' . $found . ')';
                }
                if ($search instanceof Expr\FuncCall && $this->isContextBuiltinCall($search, 'array_search', 2, 3)
                    && $this->hasOptimizerSafeReflectedArguments('array_search', $search, [])
                    && $this->isInternalFunction('in_array') && !$this->findNativeFunction('\\in_array')
                ) {
                    // Even 0 and "" are successful keys. The caller negates this test for !==.
                    $contains = new Expr\FuncCall(new Node\Name\FullyQualified('in_array'), $search->args);
                    $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::BOOL);
                    return $this->parseExpr(new Expr\BooleanNot($contains));
                }
            }
            if ($this->context->getMaterializedExpression($call) !== null) {
                continue;
            }
            if ($call instanceof Expr\MethodCall && $call->name instanceof Node\Identifier
                && $this->canonicalUniversalMethodName($call->name->toString()) === 'iIndexOf') {
                $call = $this->normalizeBuiltinSyntax($call);
            }
            if (!$call instanceof Expr\FuncCall) { continue; }
            if (($test = $this->stringChainComparison($expr, $call, $literal)) !== null) {
                return $test;
            }
            if ($literal instanceof Node\Scalar\String_
                && ($test = $this->strictRowBoundaryKey($call, $literal)) !== null) {
                $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::BOOL);
                return $test;
            }
            $zero = $literal instanceof Node\Scalar\Int_ && $literal->value === 0;
            if ($zero && ($test = $this->literalPrefixComparison($call)) !== null) {
                $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::BOOL);
                return $test;
            }
            if ($zero || $this->nativeBoolLiteral($literal) === 'false') {
                $tests = ['strpos' => 'Position', 'stripos' => 'InsensitivePosition'];
                if (!$zero) {
                    // Only absence matters for === false. Do not construct
                    // the matching suffix or search backwards for its index.
                    $tests += ['strstr' => 'Position', 'strrpos' => 'Position'];
                }
                foreach ($tests as $name => $test) {
                    if ($this->isContextBuiltinCall($call, $name, 2, 2)
                        && ($code = $this->mixedStringTest($call, $name, $test . ($zero ? 'Zero' : 'False'))) !== null
                    ) {
                        $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::BOOL);
                        return $code;
                    }
                }
            }
            $target = null;
            $arguments = [];
            if ($zero) {
                foreach (['strpos', 'stripos'] as $function) {
                    if (!$this->isContextBuiltinCall($call, $function, 2, 3)
                        || (isset($call->args[2]) && (!$call->args[2]->value instanceof Node\Scalar\Int_
                            || $call->args[2]->value->value !== 0))
                        || !$this->isPureCompositionValue($call->args[0]->value, Type::STR)
                        || !$this->isPureCompositionValue($call->args[1]->value, Type::STR)) { continue; }
                    if ($function === 'strpos') {
                        $target = 'str_starts_with';
                        $arguments = [new Node\Arg($call->args[0]->value), new Node\Arg($call->args[1]->value)];
                    } else {
                        if (!$this->isInternalFunction('strncasecmp') || $this->findNativeFunction('\\strncasecmp')) { continue; }
                        $length = new Expr\FuncCall(new Node\Name\FullyQualified('strlen'), [new Node\Arg($call->args[1]->value)]);
                        $compare = new Expr\FuncCall(new Node\Name\FullyQualified('strncasecmp'), [
                            new Node\Arg($call->args[0]->value), new Node\Arg($call->args[1]->value), new Node\Arg($length),
                        ]);
                        $code = $this->parseExpr(new Expr\BinaryOp\Identical($compare, new Node\Scalar\Int_(0)));
                        $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::BOOL);
                        return $code;
                    }
                    break;
                }
            } elseif ($literal instanceof Node\Scalar\String_
                && $this->isContextBuiltinCall($call, 'substr', 2, 3)
                && $this->isPureCompositionValue($call->args[0]->value, Type::STR)) {
                $offset = $call->args[1]->value;
                $width = $call->args[2]->value ?? null;
                if ($offset instanceof Node\Scalar\Int_ && $offset->value === 0
                    && $width instanceof Node\Scalar\Int_ && $width->value === strlen($literal->value)) {
                    $target = 'str_starts_with';
                } elseif (count($call->args) === 2 && $literal->value !== ''
                    && $offset instanceof Expr\UnaryMinus && $offset->expr instanceof Node\Scalar\Int_
                    && $offset->expr->value === strlen($literal->value)) {
                    $target = 'str_ends_with';
                }
                $arguments = [new Node\Arg($call->args[0]->value), new Node\Arg($literal)];
            }
            if ($target !== null && $this->isInternalFunction($target) && !$this->findNativeFunction('\\' . $target)) {
                $rewritten = new Expr\FuncCall(new Node\Name\FullyQualified($target), $arguments);
                $code = $this->parseExpr($rewritten);
                $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::BOOL);
                return $code;
            }
        }
        return false;
    }

    private function literalPrefixComparison(Expr\FuncCall $call): ?string
    {
        if ($this->isNanoMode() || !$call->name instanceof Node\Name || count($call->args) !== 3) {
            return null;
        }
        $name = $this->resolveStaticFunctionCallTarget($call->name)['lower'];
        if (!in_array($name, ['strncmp', 'strncasecmp'], true) || !$this->isContextBuiltinCall($call, $name, 3, 3)
            || !($prefix = $call->args[1]->value) instanceof Node\Scalar\String_
            || !($width = $call->args[2]->value) instanceof Node\Scalar\Int_ || $width->value !== strlen($prefix->value)
            || $this->context->getMaterializedExpression($prefix) !== null
            || $this->context->getMaterializedExpression($width) !== null
            || ($value = $this->stringBuiltinOperand($call->args[0]->value, true)) === null) {
            return null;
        }
        $match = $name === 'strncmp' ? 'zend_string_starts_with(s, prefix.str())'
            : 'ZSTR_LEN(s) >= prefix.length() && zend_binary_strcasecmp(ZSTR_VAL(s), prefix.length(), '
                . 'prefix.data(), prefix.length()) == 0';
        return '[](const php::Var &input, const php::Str &prefix) -> bool { '
            . 'if (input.isString()) { auto *s = Z_STR_P(input.unwrap_ptr()); return ' . $match . '; } '
            . 'return php::call(' . $this->getFuncPtr($name) . ', php::VarList{input, prefix, '
            . $this->parseIdentifier($width) . '}).toInt() == 0; }(' . $value . ', ' . $this->parseIdentifier($prefix) . ')';
    }

    /** The caller has ruled out numeric literals for loose comparison. */
    protected function compareStringResult(Expr $call, string $literal): ?string
    {
        if ($this->isWasiTarget() || !StringLiteralGenerator::fitsLiteral($literal)
            || $this->context->getMaterializedExpression($call) !== null) {
            return null;
        }
        if ($call instanceof Expr\MethodCall && $call->name instanceof Node\Identifier
            && in_array($this->canonicalUniversalMethodName($call->name->toString()), ['substr', 'trim', 'lower', 'upper'], true)) {
            $call = $this->normalizeBuiltinSyntax($call);
        }
        if (!$call instanceof Expr\FuncCall || !$call->name instanceof Node\Name) {
            return null;
        }
        $name = $this->resolveStaticFunctionCallTarget($call->name)['lower'];
        $slice = $name === 'substr';
        if (!in_array($name, ['substr', 'trim', 'strtolower', 'strtoupper'], true)
            || !$this->isContextBuiltinCall($call, $name, $slice ? 2 : 1, $slice ? 3 : 1)) {
            return null;
        }
        $source = $call->args[0]->value;
        if ($slice) {
            if (!$this->usesNativeScalarStorage(Type::INT)
                || !$this->isStableStringOffset($call->args[1]->value, $source)
                || (isset($call->args[2]) && !$this->isStableStringOffset($call->args[2]->value, $source))) {
                return null;
            }
        } elseif (($name === 'strtolower' && strtolower($literal) !== $literal)
            || ($name === 'strtoupper' && strtoupper($literal) !== $literal)) {
            // A case-insensitive comparison is equivalent only for a normalized literal.
            return null;
        }
        $input = $this->stringBuiltinOperand($source, true);
        if ($input === null) {
            return null;
        }
        $args = [$this->builtinResolver($name), $input, 'std::string_view{' . $this->genCharPtr($literal, true)
            . ', ' . strlen($literal) . '}'];
        if ($slice) {
            $args[] = $this->parseExpr($call->args[1]->value);
            if (isset($call->args[2])) {
                $args[] = $this->parseExpr($call->args[2]->value);
            }
        }
        $operation = $slice || $name === 'trim' ? $name : 'case';
        return 'typephp_' . $operation . '_equals(' . implode(', ', $args) . ')';
    }

    /**
     * Keep the selected value boxed for the string helper's type check.
     * A single BP_VAR_IS read also owns the result of overloaded offsets.
     */
    private function mixedStringOperand(Expr $value): ?string
    {
        // The ordinary callback still reads a missing key before the
        // builtin checks its argument type. Coalescing stays silent below.
        if ($this->context->inClosure && $value instanceof Expr\ArrayDimFetch
            && ($read = $this->callbackOffsetRead($value)) !== null) {
            return $read;
        }
        if ($value instanceof Expr\ArrayDimFetch && $value->dim instanceof Node\Scalar\Int_
            && $this->canOptimizeRowBuiltins() && $this->isNativeIntegerValue($value->dim)
            && ($args = $this->mixedDimensionReadArguments($value)) !== null) {
            return 'php::copyValue(typephp_read_dim(' . $args . '))';
        }
        if ($value instanceof Expr\ArrayDimFetch && $value->var instanceof Expr\ArrayDimFetch
            && $this->canOptimizeRowBuiltins() && $this->isNestedFieldRead($value)) {
            return $this->copyNestedField($value);
        }
        if ($value instanceof Expr\BinaryOp\Coalesce && $value->right instanceof Node\Scalar\String_
            && $this->canOptimizeRowBuiltins()
            && ($value->left instanceof Expr\ArrayDimFetch || $value->left instanceof Expr\Variable)) {
            // Fetch the whole path in BP_VAR_IS mode. A non-array intermediate
            // may invoke ArrayAccess, so pass the owned result on exactly once.
            $input = null;
            if ($value->left instanceof Expr\ArrayDimFetch && $value->left->var instanceof Expr\ArrayDimFetch
                && $this->context->getMaterializedExpression($value) === null
                && $this->context->getMaterializedExpression($value->right) === null
                && $this->getCoalesceResultType($value) === Type::VAR
                && ($path = $this->rowFieldPath($value->left, $input)) !== null) {
                return '[](const php::Var &row) { php::Var result; if (!typephp_fetch_dim(result, row, '
                    . $path . ')) result = ' . $this->parseIdentifier($value->right) . '; return result; }(' . $input . ')';
            }
            return $this->tryLiteralCoalesce($value);
        }
        return $this->mixedReadValue($value);
    }

    /** A single field read can invoke user code. Sibling operands must all be pure. */
    private function stringBuiltinOperand(Expr $value, bool $single): ?string
    {
        if ($this->context->getMaterializedExpression($value) !== null) {
            return null;
        }
        if ($value instanceof Node\Scalar\String_
            || ($value instanceof Expr\Variable && $this->isPureCompositionValue($value, Type::STR))) {
            return $this->parseExpr($value);
        }
        return $single || $value instanceof Expr\Variable ? $this->mixedStringOperand($value) : null;
    }

    /** Take a value snapshot before PCRE can replace the matches array.
     * A failed probe has no side effects, so an overloaded or missing
     * offset still gets exactly one ordinary read in the original mode. */
    private function rowRegexSubject(Expr $source): ?string
    {
        if (!$this->canOptimizeRowBuiltins() || $this->context->getMaterializedExpression($source) !== null) {
            return null;
        }
        $optional = $source instanceof Expr\BinaryOp\Coalesce;
        if ($optional && (!$source->right instanceof Node\Scalar\String_
            || $this->context->getMaterializedExpression($source->right) !== null)) {
            return null;
        }
        $field = $optional ? $source->left : $source;
        $input = null;
        if (!$field instanceof Expr\ArrayDimFetch
            || ($path = $this->rowFieldPath($field, $input, allowArray: true)) === null
            || ($ordinary = $this->callbackTypeOperand($field, $optional)) === null) {
            return null;
        }
        $default = $optional ? $this->parseIdentifier($source->right) : null;
        return '[](const php::Var &row, auto read) -> php::Var { '
            . 'const auto *slot = php::detail::probeDim(row.unwrap_ptr(), ' . $path . '); '
            . 'if (EXPECTED(slot && Z_TYPE_P(slot) == IS_STRING)) return php::copyValue(*slot); '
            . ($optional ? 'if (slot && Z_TYPE_P(slot) <= IS_NULL) return ' . $default . '; ' : '')
            . 'auto value = read(); '
            . ($optional ? 'if (Z_TYPE_P(value.unwrap_ptr()) <= IS_NULL) return ' . $default . '; ' : '')
            . 'return php::copyValue(value); }(' . $input . ', [&] { return ' . $ordinary . '; })';
    }

    protected function genPregMatch(string $name, Expr\FuncCall $expr, array $config): string|false
    {
        if ($this->isWasiTarget() || !$this->isContextBuiltinCall($expr, $name, 2, 3)
            || !$expr->args[0]->value instanceof Node\Scalar\String_) {
            return false;
        }
        $source = $expr->args[1]->value;
        $concat = $source instanceof Expr\BinaryOp\Concat && $this->context->getMaterializedExpression($source) === null
            && $this->usesNativeScalarStorage(Type::INT)
            && ($this->isStableStringOperand($source->left) || $this->isPureNativeIntegerExpression($source->left))
            && ($this->isStableStringOperand($source->right) || $this->isPureNativeIntegerExpression($source->right));
        $local = null;
        $subject = null;
        if (isset($expr->args[2])) {
            $matches = $expr->args[2]->value;
            if (!$matches instanceof Expr\Variable || !is_string($matches->name)
                || $this->isSuperGlobal($matches->name) || $matches->name === 'this'
                || $this->context->getMaterializedExpression($matches) !== null) {
                return false;
            }
            $local = $this->parseIdentifier($matches);
            if ($this->hasVar($local) && (!$this->hasLocalVar($local)
                || !in_array($this->getRawVarType($local), [Type::REF, Type::ARRAY], true)
                || $this->getTypedArrayDefinition($matches) !== null
                || $this->hasScopeGlobalVar($local) || $this->hasStaticVar($local))) {
                return false;
            }
            if (!$concat && !$this->isPureCompositionValue($source, Type::STR)) {
                // The subject might borrow from the array being overwritten.
                if ($this->hasVar($local) && $this->getRawVarType($local) === Type::ARRAY) {
                    return false;
                }
                $subject = $this->rowRegexSubject($source);
                if ($subject === null) {
                    return false;
                }
            }
        }
        $subject ??= $concat ? $this->parseExprAsValue($source) : $this->stringBuiltinOperand($source, true);
        if ($subject === null) {
            return false;
        }
        $output = $local === null ? '' : ', ' . ($this->hasVar($local) && $this->getRawVarType($local) === Type::ARRAY
            ? $local : $this->parseArgRefVar($expr->args[2], $local));
        $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::VAR);
        $expr->setAttribute(self::ATTR_OWNED_RESULT, true);
        return 'typephp_preg_match(' . $this->getFuncPtr($name) . ', '
            . $this->parseExpr($expr->args[0]->value) . ', ' . $subject . $output . ')';
    }

    protected function genSprintf(string $name, Expr\FuncCall $expr, array $config): string|false
    {
        if ($this->isWasiTarget() || $this->noLiteralStrings
            || !$this->isContextBuiltinCall($expr, $name, 2, PrintfFormat::MAX_PARTS + 1)
            || !$expr->args[0]->value instanceof Node\Scalar\String_) {
            return false;
        }
        $format = $expr->args[0]->value->value;
        $count = count($expr->args) - 1;
        $parts = PrintfFormat::parse($format, $count);
        if ($parts === null || !StringLiteralGenerator::fitsLiteral($format)) {
            return false;
        }
        if ($count > 1 && ($row = $this->tryRowSprintf($expr, $parts)) !== null) {
            $expr->setAttribute(self::ATTR_OWNED_RESULT, true);
            return $row;
        }
        $arguments = $parameters = $values = [];
        for ($i = 0; $i < $count; ++$i) {
            $value = $expr->args[$i + 1]->value;
            $input = $this->stringBuiltinOperand($value, $count === 1);
            if ($input === null && $this->usesNativeScalarStorage(Type::INT)) {
                if ((($value instanceof Expr\Variable || $value instanceof Node\Scalar\Int_)
                    && $this->isSimpleIntegerOperand($value)) || $this->isNativeBitwiseExpression($value)) {
                    $input = $this->parseExpr($value);
                } elseif (($value instanceof Expr\BinaryOp\Plus || $value instanceof Expr\BinaryOp\Minus
                        || $value instanceof Expr\BinaryOp\Mul)
                    && $this->context->getMaterializedExpression($value) === null
                    && $this->isSimpleIntegerOperand($value->left) && $this->isSimpleIntegerOperand($value->right)) {
                    // PHPX promotes overflow to double. The format helper then
                    // falls back to Zend with the already evaluated operand.
                    $input = '(php::Var(' . $this->parseExpr($value->left) . ') ' . $value->getOperatorSigil()
                        . ' (' . $this->parseExpr($value->right) . '))';
                }
            }
            if ($input === null) {
                return false;
            }
            $arguments[] = $input;
            $parameters[] = 'const php::Variant &p' . $i;
            $values[] = 'p' . $i;
        }
        $output = $this->sprintfParts($parts, $values);
        $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::STR);
        $expr->setAttribute(self::ATTR_OWNED_RESULT, true);
        return 'typephp_sprintf(' . $this->builtinResolver($name) . ', ' . $this->getLiteralString($format)
            . ', [](' . implode(', ', $parameters) . ') { return typephp_try_format('
            . implode(', ', $output) . '); }, ' . implode(', ', $arguments) . ')';
    }

    /** Read in argument order, then substitute by position, including repeated fields. */
    private function tryRowSprintf(Expr\FuncCall $expr, array $parts): ?string
    {
        if (!$this->canOptimizeRowBuiltins() || $expr->getAttribute('rowBuiltinFallback')
            || $expr->getAttribute('typephpAsync') || $this->context->getMaterializedExpression($expr) !== null) {
            return null;
        }
        $reads = '';
        $values = [];
        $fallback = null;
        foreach (array_slice($expr->args, 1) as $arg) {
            $value = $arg->value;
            $field = $value instanceof Expr\BinaryOp\Coalesce ? $value->left : $value;
            if ($value instanceof Expr\PropertyFetch
                && ($site = $this->plainLoopPropertySite($value, Type::STR)
                    ?? $this->plainLoopPropertySite($value, Type::INT)) !== null) {
                $slot = $this->genTmpVarName();
                $reads .= 'const auto *' . $slot . ' = php::detail::probeScalarProperty(' . $site . '); ';
            } else {
                if (!$field instanceof Expr\ArrayDimFetch
                    || ($operand = $this->filterOperand($value, $reads, allowArray: true)) === null) {
                    return null;
                }
                $slot = (string) $operand;
            }
            $fallback ??= $this->genTmpVarName();
            $reads .= 'if (!' . $slot . ' || Z_ISUNDEF_P(' . $slot . ')) return ' . $fallback . '(); ';
            $values[] = 'php::Var(' . $slot . ')';
        }
        return $this->formatRowParts($expr, $fallback, $reads, $this->sprintfParts($parts, $values));
    }

    /**
     * @param list<string|array{index:int,code:string,width:int}> $parts
     * @param list<string> $values
     * @return list<string>
     */
    private function sprintfParts(array $parts, array $values): array
    {
        $output = [];
        foreach ($parts as $part) {
            if (is_string($part)) {
                $output[] = 'TypePhpFormatPart::literal(' . $this->genCharPtr($part, true) . ')';
            } elseif ($part['code'] === 's') {
                $output[] = 'TypePhpFormatPart::text(' . $values[$part['index']] . ')';
            } else {
                $output[] = 'TypePhpFormatPart::decimal(' . $values[$part['index']] . ', ' . $part['width'] . ')';
            }
        }
        return $output;
    }

    private function mixedStringTest(Expr\FuncCall $call, string $name, string $test): ?string
    {
        $needle = $call->args[1]->value;
        $source = $call->args[0]->value;
        if (!$call->getAttribute('rowBuiltinFallback')
            && $needle instanceof Expr\ArrayDimFetch && $source instanceof Expr\Variable
            && $this->canOptimizeRowBuiltins() && $this->isPureCompositionValue($source, Type::STR)
            && $this->context->getMaterializedExpression($source) === null
            && ($probe = $this->integerDimensionTerm($needle)) !== null) {
            return 'typephp_test_needle<TypePhpStringTest::' . $test . '>(' . $this->builtinResolver($name)
                . ', ' . $this->parseIdentifier($source) . ', ' . $probe[0] . ', '
                . $this->rowBuiltinFallback($call, Type::VAR, true) . ')';
        }
        if (!$needle instanceof Node\Scalar\String_) {
            return null;
        }
        $value = $name === 'stripos' ? $this->stringBuiltinOperand($source, true) : $this->mixedStringOperand($source);
        if ($value === null) {
            return null;
        }
        return 'typephp_test_string<TypePhpStringTest::' . $test . '>(' . $this->builtinResolver($name)
            . ', ' . $value . ', ' . $this->parseIdentifier($needle) . ')';
    }

    protected function genStringTest(string $name, Expr\FuncCall $expr, array $config): string|false
    {
        $test = match ($name) {
            'str_contains' => 'Contains',
            'str_starts_with' => 'StartsWith',
            'str_ends_with' => 'EndsWith',
        };
        if (!$this->isWasiTarget() && $this->isContextBuiltinCall($expr, $name, 2, 2)) {
            $code = $this->concatStringConsumer($expr, $expr->args[0]->value, $name, $expr->args[1]->value)
                ?? $this->rowStringPair($expr, $expr, $name)
                ?? $this->consumeStringChain($expr, $expr->args[0]->value, $name, $expr->args[1]->value)
                ?? $this->mixedStringTest($expr, $name, $test);
            if ($code === null && $this->canSnapshotField($expr->args[0]->value)
                && $this->canSnapshotField($expr->args[1]->value)) {
                $source = $this->parseOrderedArg($expr->args[0]);
                $needle = $this->parseOrderedArg($expr->args[1]);
                $code = 'typephp_test_string<TypePhpStringTest::' . $test . '>(' . $this->builtinResolver($name)
                    . ', ' . $source . ', ' . $needle . ')';
            }
            if ($code !== null) {
                $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::BOOL);
                return $code;
            }
        }
        return $this->dispatchFuncCall($name, $expr, $config);
    }

    /** Resolve only a compiled lexical class's literal data, preserving visibility checks. */
    private function membershipConstantLiteral(?Expr $value): ?Expr\Array_
    {
        if ($this->context->inClosure || !$value instanceof Expr\ClassConstFetch
            || !$value->class instanceof Node\Name || strtolower($value->class->toString()) !== 'self'
            || !$value->name instanceof Node\Identifier || $this->classDef === null
            || !$this->classDef->hasConstant($value->name->toString())) { return null; }
        $constant = $this->classDef->getConstant($value->name->toString());
        $array = $constant->valueExpr;
        if (!$array instanceof Expr\Array_ || count($array->items) === 0 || count($array->items) > 8) { return null; }
        foreach ($array->items as $item) {
            if ($item === null || $item->byRef || $item->unpack || $item->key !== null
                || !($item->value instanceof Node\Scalar\String_ || $item->value instanceof Node\Scalar\Int_)) { return null; }
        }
        if ($this->findNativeClassConst($value, '\\' . $this->getFullClassName(), $value->name->toString()) === false) { return null; }
        return clone $array;
    }

    private function genByteDeletion(Expr\FuncCall $expr): string|false
    {
        if ($this->isWasiTarget() || !$this->isContextBuiltinCall($expr, 'str_replace', 3, 3)
            || !$expr->args[0]->value instanceof Expr\Array_
            || !$expr->args[1]->value instanceof Node\Scalar\String_ || $expr->args[1]->value->value !== ''
            || !$this->isPureCompositionValue($expr->args[2]->value, Type::STR)) { return false; }
        $bits = array_fill(0, 32, 0);
        $characters = '';
        foreach ($expr->args[0]->value->items as $item) {
            if ($item === null || $item->byRef || $item->unpack || $item->key !== null
                || !$item->value instanceof Node\Scalar\String_ || strlen($item->value->value) !== 1) { return false; }
            $byte = ord($item->value->value);
            if (($bits[$byte >> 3] & (1 << ($byte & 7))) === 0) {
                $bits[$byte >> 3] |= 1 << ($byte & 7);
                $characters .= $item->value->value;
            }
        }
        if ($characters === '') { return false; }
        $mask = $this->compositionMask(pack('C*', ...$bits));
        $source = $this->parseExpr($expr->args[2]->value);
        $set = $this->parseExpr(new Node\Scalar\String_($characters));
        $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::STR);
        return 'php::fn::deleteBytes(' . $source . ', ' . $mask . ', ' . $set . ')';
    }

    /** A field read may invoke a getter. Never move a CV read across it. */
    private function isStableStringOffset(Expr $operand, Expr $source): bool
    {
        return $this->isSimpleIntegerOperand($operand)
            && ($source instanceof Expr\Variable || !$operand instanceof Expr\Variable);
    }

    protected function genStringSearch(string $name, Expr\FuncCall $expr, array $config): string|false
    {
        if ($name === 'strpos' && $this->canOptimizeRowBuiltins() && !$expr->getAttribute('rowBuiltinFallback')
            && $this->rowCall($expr, $name, 2, 2)
            && ($expr->args[0]->value instanceof Expr\PropertyFetch || $expr->args[0]->value instanceof Expr\BinaryOp\Coalesce)
            && ($expr->args[1]->value instanceof Expr\ArrayDimFetch || $expr->args[1]->value instanceof Node\Scalar\String_)) {
            $checks = '';
            $miss = $this->genTmpVarName();
            $source = $this->stringConsumerInput($expr->args[0]->value, $checks, $miss);
            if ($source !== null && ($needle = $this->borrowedStringOperand($expr->args[1]->value, $checks, $miss)) !== null) {
                return '[&](auto ' . $miss . ') -> php::Var { ' . $checks
                    . 'return typephp_strpos_strings(' . $source . ', ' . $needle . '); }('
                    . $this->rowBuiltinFallback($expr, Type::VAR, false) . ')';
            }
        }
        if ($name === 'strpos' && $this->canOptimizeRowBuiltins() && $this->rowCall($expr, $name, 3, 3)
            && ($source = $expr->args[0]->value) instanceof Expr\Variable && $this->isPureCompositionValue($source, Type::STR)
            && ($needle = $expr->args[1]->value) instanceof Node\Scalar\String_ && strlen($needle->value) === 1
            && $this->canBorrowStringArgument($needle) && $this->context->getMaterializedExpression($source) === null
            && $this->isPureNativeIntegerExpression($offset = $expr->args[2]->value)) {
            $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::VAR);
            return 'typephp_strpos_byte(' . $this->parseIdentifier($source) . ', ' . $this->parseIdentifier($needle)
                . ', ' . $this->parseExpr($offset) . ')';
        }
        if ($name === 'substr_count' && $this->rowCall($expr, $name, 2, 2)
            && ($count = $this->consumeStringChain($expr, $expr->args[0]->value, $name, $expr->args[1]->value)) !== null) {
            return $count;
        }
        if (!$this->isWasiTarget() && $this->usesNativeScalarStorage(Type::INT)
            && $this->isContextBuiltinCall($expr, $name, 2, $name === 'substr_count' ? 2 : 3)
            && ($result = $this->guardedStringSearch($name, $expr)) !== null) {
            return $result;
        }
        // substr_count has no general PHPX implementation for ranged searches.
        return $name === 'substr_count' ? false : $this->dispatchFuncCall($name, $expr, $config);
    }

    private function guardedStringSearch(string $name, Expr\FuncCall $expr): ?string
    {
        $source = $expr->args[0]->value;
        $needle = $expr->args[1]->value;
        $option = $expr->args[2]->value ?? null;
        // A property or dimension read may change a later variable.
        if (!$needle instanceof Node\Scalar\String_
            && !($source instanceof Expr\Variable && $needle instanceof Expr\Variable
                && $this->isPureCompositionValue($needle, Type::STR)
                && $this->context->getMaterializedExpression($needle) === null)) {
            return null;
        }
        if ($option !== null && ($name === 'strstr'
            ? $this->nativeBoolLiteral($option) === null
            : !$this->isStableStringOffset($option, $source))) {
            return null;
        }
        $count = $name === 'substr_count';
        $property = $count ? null : $this->propertyProbeArguments($source);
        $input = $property ?? ($count ? $this->stringBuiltinOperand($source, true) : $this->mixedReadValue($source));
        if ($input === null) {
            return null;
        }
        $args = [$this->builtinResolver($name), $input, $this->parseExpr($needle)];
        if ($option !== null) {
            $args[] = $this->parseExpr($option);
        }
        $expr->setAttribute(self::ATTR_LOWERED_TYPE, $count ? Type::INT : Type::VAR);
        $expr->setAttribute(self::ATTR_OWNED_RESULT, true);
        $target = match (true) {
            $count => 'typephp_substr_count',
            $property !== null => 'typephp_search_property<php::fn::' . $name . '>',
            default => 'typephp_mixed_search<php::fn::' . $name . '>',
        };
        return $target . '(' . implode(', ', $args) . ')';
    }

    /**
     * Consume a position as an integer offset, or take the portion before
     * or after a delimiter. Only a stable local may replace both CV reads.
     */
    protected function consumeStringPosition(Expr $bound, ?Expr $source = null, bool $prefix = false): ?string
    {
        if ($this->isWasiTarget() || $this->isNanoMode() || $this->bigintTypes || $this->decimalTypes
            || !$this->usesNativeScalarStorage(Type::INT)
            || $this->context->getMaterializedExpression($bound) !== null) {
            return null;
        }
        $search = $bound;
        if (!$prefix) {
            // false + 1 is 1. A bare false passed to substr is different.
            if (!$bound instanceof Expr\BinaryOp\Plus || !$bound->right instanceof Node\Scalar\Int_
                || $bound->right->value !== 1 || $this->context->getMaterializedExpression($bound->right) !== null) {
                return null;
            }
            $search = $bound->left;
        }
        if (!$search instanceof Expr\FuncCall || !$search->name instanceof Node\Name
            || $this->context->getMaterializedExpression($search) !== null) {
            return null;
        }
        $name = $this->resolveStaticFunctionCallTarget($search->name)['lower'];
        if (!in_array($name, ['strpos', 'strrpos'], true) || !$this->isContextBuiltinCall($search, $name, 2, 2)
            || !($input = $search->args[0]->value) instanceof Expr\Variable || !is_string($input->name)
            || ($source !== null && (!$source instanceof Expr\Variable || $source->name !== $input->name
                || $this->context->getMaterializedExpression($source) !== null))
            || !($needle = $search->args[1]->value) instanceof Node\Scalar\String_ || $needle->value === ''
            || $this->context->getMaterializedExpression($needle) !== null
            || ($value = $this->stringBuiltinOperand($input, false)) === null) {
            return null;
        }

        $find = $name === 'strpos' ? 'find' : 'rfind';
        $code = '[](const php::Var &input, const php::Str &needle) -> ' . ($source ? 'php::Str' : 'php::Int')
            . ' { if (input.isString()) { auto *s = Z_STR_P(input.unwrap_ptr()); '
            . 'const auto pos = std::string_view{ZSTR_VAL(s), ZSTR_LEN(s)}.' . $find
            . '(std::string_view{needle.data(), needle.length()}); ';
        if ($prefix) {
            // On a miss pass false through the original builtin, including
            // the caller's coercion and strict argument checks.
            $code .= 'if (pos != std::string_view::npos) return php::fn::substr(php::Str(s), 0, static_cast<php::Int>(pos)); '
                . 'return typephp_string_fallback(' . $this->builtinResolver('substr') . ', input, 0, php::false_); ';
        } else {
            $offset = '(pos == std::string_view::npos ? 0 : static_cast<php::Int>(pos)) + 1';
            $code .= 'return ' . ($source ? 'php::fn::substr(php::Str(s), ' . $offset . ')' : $offset) . '; ';
        }
        // A coercion in the inner call may rebind the outer argument.
        $code .= '} ' . ($source ? 'auto saved = php::copyValue(input); ' : '')
            . 'auto result = php::call(' . $this->getFuncPtr($name) . ', php::VarList{input, needle}); return ';
        $code .= $source ? 'typephp_string_fallback(' . $this->builtinResolver('substr') . ', saved, '
            . ($prefix ? '0, result' : 'result.toInt() + 1') . ')' : 'result.toInt() + 1';
        return $code . '; }(' . $value . ', ' . $this->parseIdentifier($needle) . ')';
    }

    protected function genSubstr(string $name, Expr\FuncCall $expr, array $config): string|false
    {
        if (!$this->isWasiTarget() && $this->usesNativeScalarStorage(Type::INT)
            && $this->isContextBuiltinCall($expr, $name, 2, 3)) {
            $source = $expr->args[0]->value;
            $offset = $expr->args[1]->value;
            $length = $expr->args[2]->value ?? null;
            if (($length === null || ($offset instanceof Node\Scalar\Int_ && $offset->value === 0))
                && ($slice = $this->consumeStringPosition($length ?? $offset, $source, $length !== null)) !== null) {
                $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::STR);
                return $slice;
            }
            if ($this->isStableStringOffset($offset, $source)
                && ($length === null || $this->isStableStringOffset($length, $source))
                && ($value = $this->mixedReadValue($source)) !== null) {
                $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::STR);
                return 'typephp_mixed_substr(' . $this->builtinResolver($name) . ', ' . $value . ', '
                    . $this->parseExpr($offset) . ($length === null ? '' : ', ' . $this->parseExpr($length)) . ')';
            }
            if (!$expr->getAttribute('rowBuiltinFallback') && $this->canOptimizeRowBuiltins()
                && $this->rowCall($expr, 'substr', 2, 3) && ($clip = $this->stringChainSlice($expr)) !== null) {
                // Own the slice before a destination write can separate the input.
                $body = 'php::detail::StringSpan span{ZSTR_VAL(s), ZSTR_LEN(s)}; ' . $clip
                    . 'return span.length == ZSTR_LEN(s) ? php::Str(s) : php::Str(span.data, span.length);';
                if (($result = $this->rowStringResult($expr, $source, $body, Type::STR)) !== null) {
                    return $result;
                }
            }
        }
        return $this->dispatchFuncCall($name, $expr, $config);
    }

    /** A replayed callback must report missing argument fields before the builtin checks their types. */
    private function mixedCallbackArgument(Expr $source): ?string
    {
        if ($this->context->inClosure && $source instanceof Expr\ArrayDimFetch
            && ($value = $this->callbackTypeOperand($source)) !== null) {
            return $value;
        }
        return $this->mixedReadValue($source);
    }

    private function mixedExplode(Expr\FuncCall $call, ?Expr\ArrayDimFetch $fetch = null): ?string
    {
        if ($this->isWasiTarget() || !$this->usesNativeScalarStorage(Type::INT)
            || !$this->isContextBuiltinCall($call, 'explode', 2, 3)
            || !$call->args[0]->value instanceof Node\Scalar\String_) {
            return null;
        }
        $source = $call->args[1]->value;
        $limit = $call->args[2]->value ?? null;
        $index = $fetch?->dim;
        if (($limit !== null && !$this->isStableStringOffset($limit, $source))
            || ($fetch !== null && ($index === null || !$this->isStableStringOffset($index, $source)))) {
            return null;
        }
        // A silent token read still evaluates explode's input normally on replay.
        $value = $this->mixedCallbackArgument($source);
        if ($value === null) {
            return null;
        }
        $result = $fetch ?? $call;
        $result->setAttribute(self::ATTR_LOWERED_TYPE, $fetch === null ? Type::ARRAY : Type::VAR);
        $result->setAttribute(self::ATTR_OWNED_RESULT, true);
        $helper = $fetch === null ? 'typephp_mixed_explode' : 'typephp_mixed_explode_item';
        return $helper . '(' . $this->builtinResolver('explode') . ', ' . $this->parseExpr($call->args[0]->value)
            . ', ' . $value . ($index === null ? '' : ', ' . $this->parseExpr($index))
            . ($limit === null ? '' : ', ' . $this->parseExpr($limit)) . ')';
    }

    protected function genExplode(string $name, Expr\FuncCall $expr, array $config): string|false
    {
        if ($this->rowCall($expr, 'explode', 2, 3)
            && ($split = $this->concatStringConsumer($expr, $expr->args[1]->value, 'explode', $expr->args[0]->value)) !== null) {
            return $split;
        }
        if ($this->canOptimizeRowBuiltins() && !$expr->getAttribute('rowBuiltinFallback')
            && $this->rowCall($expr, 'explode', 2, 3)
            && (!isset($expr->args[2]) || $this->isPureNativeIntegerExpression($expr->args[2]->value))) {
            $checks = '';
            $miss = $this->genTmpVarName();
            $separator = $this->borrowedStringOperand($expr->args[0]->value, $checks, $miss);
            if ($separator !== null && ($source = $this->stringConsumerInput($expr->args[1]->value, $checks, $miss)) !== null
                && $checks !== '') {
                $limit = isset($expr->args[2]) ? ', ' . $this->parseExpr($expr->args[2]->value) : '';
                return '[&](auto ' . $miss . ') -> php::Array { ' . $checks
                    . 'return typephp_explode_strings(' . $separator . ', '
                    . $source . $limit . '); }('
                    . $this->rowBuiltinFallback($expr, Type::ARRAY, true) . ')';
            }
        }
        return $this->mixedExplode($expr) ?? $this->dispatchFuncCall($name, $expr, $config);
    }

    /** Read any integer-indexed explode token, retaining validation before an effectful index. */
    protected function genExplodeItem(Expr\ArrayDimFetch $expr): string|false
    {
        $split = $expr->var;
        $index = $expr->dim;
        if ($split instanceof Expr\FuncCall && ($token = $this->rowSplitValue($expr)) !== null) {
            return $token;
        }
        if ($split instanceof Expr\FuncCall && ($mixed = $this->mixedExplode($split, $expr)) !== null) {
            return $mixed;
        }
        if ($this->isWasiTarget() || !$this->usesNativeScalarStorage(Type::INT) || !$index instanceof Expr
            || !$this->isContextBuiltinCall($split, 'explode', 2, 3)
            || !$this->isPureCompositionValue($split->args[0]->value, Type::STR)
            || !$this->isPureCompositionValue($split->args[1]->value, Type::STR)
            || (isset($split->args[2]) && !$this->isSimpleIntegerOperand($split->args[2]->value))
            || $this->isNativeObjectClass($this->detectClassOfExpr($index))) { return false; }
        $delimiter = $this->parseExpr($split->args[0]->value);
        $source = $this->parseExpr($split->args[1]->value);
        $limit = isset($split->args[2]) ? $this->parseExpr($split->args[2]->value) : 'ZEND_LONG_MAX';
        $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::VAR);
        if (!$index instanceof Expr\BinaryOp && !$index instanceof Expr\UnaryMinus && !$index instanceof Expr\UnaryPlus
            && $this->isPureSyntaxOperand($index)) {
            $key = $this->parseExpr($index);
            if ($this->detectTypeOfExpr($index) !== Type::INT) { $key = 'php::copyValue(' . $key . ')'; }
            return 'php::fn::explodeItem(' . $delimiter . ', ' . $source . ', ' . $key . ', ' . $limit . ')';
        }
        [$offset, $before, $after] = $this->parseExprWithCapturedStmts($index);
        $tokens = $this->genTmpVarName();
        $captured = $this->genTmpVarName();
        return '([&]() -> php::Var { php::fn::ExplodeTokens ' . $tokens . '(' . $delimiter . ', ' . $source . ', ' . $limit . '); '
            . implode(' ', $before) . ' php::Var ' . $captured . ' = php::copyValue(' . $offset . '); '
            . implode(' ', $after) . ' return ' . $tokens . '.item(' . $captured . '); }())';
    }

    /** Keep overflow-prone limit arithmetic on the ordinary lowering path. */
    private function isSimpleIntegerOperand(Expr $operand): bool
    {
        if ($this->context->getMaterializedExpression($operand) !== null
            || !$this->isPureCompositionValue($operand, Type::INT) || $operand instanceof Expr\BinaryOp) {
            return false;
        }
        if ($operand instanceof Expr\UnaryMinus || $operand instanceof Expr\UnaryPlus) {
            return $operand->expr instanceof Node\Scalar\Int_ && $operand->expr->value >= 0;
        }
        return true;
    }

    /** Only this assignment may change the prefix between two iterations. */
    private function listMergeLoopCall(Node\Stmt $loop): ?Expr\FuncCall
    {
        if ($loop instanceof Node\Stmt\Switch_ || count($loop->stmts) !== 1
            || !($stmt = $loop->stmts[array_key_first($loop->stmts)]) instanceof Node\Stmt\Expression
            || !($assign = $stmt->expr) instanceof Expr\Assign
            || !$assign->var instanceof Expr\Variable || !is_string($name = $assign->var->name)
            || !$this->rowCall($call = $assign->expr, 'array_merge', 2, 2)
            || !($first = $call->args[0]->value) instanceof Expr\Variable || $first->name !== $name
            || !$this->canOptimizeRowBuiltins() || $this->context->inClosure || $this->inGeneratorBody
            || !$this->isPureCompositionValue($first, Type::ARRAY)
            || $this->hasArgument($local = $this->escapeVarName($name))
            || isset($this->context->typedRefAliases[$local])
            || $this->getTypedArrayDefinition($first) !== null
            || $this->context->getMaterializedExpression($first) !== null
            || !$this->context->ssaBuilder || !$this->isLoopSsaVarStable($this->context->ssaBuilder, $name)) {
            return null;
        }
        $chunk = $call->args[1]->value;
        if (!($chunk instanceof Expr\Variable || $chunk instanceof Expr\Array_ || $chunk instanceof Expr\FuncCall
            || $chunk instanceof Expr\MethodCall || $chunk instanceof Expr\StaticCall)
            || $chunk->getAttribute('typephpAsync') || $this->context->getMaterializedExpression($chunk) !== null
            || $this->loopExprUsesAny($chunk, [$name => true])) {
            return null;
        }
        // A loop counter, foreach binding or condition can also write the target.
        foreach ($loop->getSubNodeNames() as $field) {
            if ($field === 'stmts') {
                continue;
            }
            $part = $loop->$field;
            foreach (is_array($part) ? $part : [$part] as $node) {
                if ($this->loopExprUsesAny($node, [$name => true])) {
                    return null;
                }
            }
        }
        return $call;
    }

    protected function withListMergeLoop(Node\Stmt $loop, callable $emit): string
    {
        $call = $this->listMergeLoopCall($loop);
        if ($call === null) {
            return $emit();
        }
        $previous = $call->getAttribute('aotListMergeLoop');
        $call->setAttribute('aotListMergeLoop', true);
        try {
            $code = $emit();
            $flag = $call->getAttribute('aotListMergeLoop');
            // Reset on every entry, including nested loops. Allocate no state
            // if the final operand types required the ordinary call.
            return is_string($flag) ? $flag . ' = false;' . PHP_EOL . $code : $code;
        } finally {
            $call->setAttribute('aotListMergeLoop', $previous);
        }
    }

    protected function markMergeAssignment(Expr\Assign $assignment): void
    {
        $call = $assignment->expr;
        if ($call instanceof Expr\FuncCall) { $call->setAttribute('aotMergeAssignment', false); }
        if (!$assignment->getAttribute(self::ATTR_STATEMENT_EXPRESSION, false) || $this->context->inClosure
            || !$assignment->var instanceof Expr\Variable || !is_string($assignment->var->name)
            || !$this->isContextBuiltinCall($call, 'array_merge', 2, 2)
            || !$call->args[0]->value instanceof Expr\Variable || $call->args[0]->value->name !== $assignment->var->name) { return; }
        $name = $assignment->var->name;
        if (!$this->hasVar($name) || $this->getRawVarType($name) !== Type::ARRAY || $this->hasArgument($name)
            || $this->hasScopeGlobalVar($name) || $this->hasStaticVar($name) || $this->isStdContainer($name)
            || $this->getTypedArrayDefinition($assignment->var) !== null) { return; }
        $other = $call->args[1]->value;
        $pure = $this->isPureCompositionValue($other, Type::ARRAY);
        if ($other instanceof Expr\Array_) {
            $pure = true;
            foreach ($other->items as $item) {
                if ($item === null || $item->byRef || $item->unpack
                    || ($item->key !== null && !$this->isPureMergeKey($item->key))
                    || (!$this->isPureSyntaxOperand($item->value) && !$this->isComputedNativeInteger($item->value))) {
                    $pure = false;
                    break;
                }
            }
        }
        if ($pure) { $call->setAttribute('aotMergeAssignment', true); }
    }

    private function isPureMergeKey(Expr $key): bool
    {
        if ($this->context->getMaterializedExpression($key) !== null) {
            return false;
        }
        if ($key instanceof Expr\BinaryOp\Concat) {
            return $this->isPureMergeKey($key->left) && $this->isPureMergeKey($key->right);
        }
        return $key instanceof Node\Scalar\String_
            || ($key instanceof Expr\Variable && $this->isPureCompositionValue($key, Type::STR))
            || $this->isPureNativeIntegerExpression($key);
    }

    /** Only borrow plain locals. A dimension or property read may call back into PHP. */
    private function arrayBuiltinOperand(Expr $value): ?string
    {
        if ($this->context->getMaterializedExpression($value) !== null
            || $this->getTypedArrayDefinition($value) !== null) {
            return null;
        }
        if ($value instanceof Expr\Variable && $this->isPureCompositionValue($value, Type::ARRAY)) {
            return $this->parseExpr($value);
        }
        if ($value instanceof Expr\Array_) {
            $bindings = [];
            if (!$this->bigintTypes && !$this->decimalTypes && $this->isCacheableArrayLiteral($value, $bindings)) {
                return $this->parseExpr($value);
            }
            return null;
        }
        return $this->mixedCallbackArgument($value);
    }

    private function isStablePushValue(Expr $value): bool
    {
        if ($this->context->getMaterializedExpression($value) !== null) {
            return false;
        }
        if ($value instanceof Node\Scalar\String_ || $value instanceof Node\Scalar\Int_
            || $this->isScalarBool($value) || $this->isNull($value)) {
            return true;
        }
        if (!$value instanceof Expr\Variable || !is_string($value->name) || $this->isSuperGlobal($value->name)
            || $this->getTypedArrayDefinition($value) !== null) {
            return false;
        }
        $name = $this->parseIdentifier($value);
        return !$this->isStdContainer($name) && ($this->isPlainMixedLocal($value, $name)
            || $this->getDirectArrayOperandType($value, $name) !== null);
    }

    /** Pass a writable local directly. A reference proxy would force COW on every mutation. */
    protected function genLocalArrayBuiltin(string $name, Expr\FuncCall $expr, array $config): string|false
    {
        [$min, $max] = match ($name) {
            'array_push' => [1, PHP_INT_MAX],
            'array_unshift' => [2, PHP_INT_MAX],
            'array_splice' => [2, 4],
            default => [1, 1],
        };
        $input = $expr->args[0]->value ?? null;
        if ($input instanceof Expr\PropertyFetch && !$expr->getAttribute('rowBuiltinFallback')
            && $this->canOptimizeRowBuiltins() && in_array($name, ['array_pop', 'array_shift', 'array_push'], true)
            && $this->rowCall($expr, $name, $name === 'array_push' ? 2 : 1, $name === 'array_push' ? 2 : 1)
            && ($site = $this->arrayPropertySite($input)) !== null) {
            if ($name === 'array_push') {
                $value = $expr->args[1]->value;
                if (!$this->isPureNativeIntegerExpression($value)) {
                    return false;
                }
                return 'typephp_push_property(' . $site . ', ' . $this->parseExpr($value) . ', '
                    . $this->rowBuiltinFallback($expr, Type::INT, true) . ')';
            }
            $expr->setAttribute(self::ATTR_OWNED_RESULT, true);
            return 'typephp_take_property<' . $this->escapeBool($name === 'array_shift') . '>(' . $site . ', '
                . $this->rowBuiltinFallback($expr, Type::VAR, true) . ')';
        }
        if ($this->isWasiTarget() || !$this->isContextBuiltinCall($expr, $name, $min, $max)
            || !$input instanceof Expr\Variable || !is_string($input->name) || $this->isSuperGlobal($input->name)
            || $this->getTypedArrayDefinition($input) !== null
            || $this->context->getMaterializedExpression($input) !== null) {
            return false;
        }
        $local = $this->parseIdentifier($input);
        $typed = $this->getDirectArrayOperandType($input, $local) === Type::ARRAY && !$this->isStdContainer($local);
        if (!$typed && !$this->isPlainMixedLocal($input, $local)) {
            return false;
        }
        if ($name === 'shuffle') {
            if (!$typed) {
                return false;
            }
            $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::BOOL);
            return 'php::fn::shuffle(' . $local . ')';
        }
        if ($name === 'array_splice' || $name === 'array_unshift') {
            $splice = $name === 'array_splice';
            if (!$typed || !$this->usesNativeScalarStorage(Type::INT)) {
                return false;
            }
            // Reuse ordinary argument evaluation and its snapshots, including
            // replacement arrays that alias the target. Zend can use the same
            // argument list if the actual table needs reindexing or coercion.
            $callArgs = $this->parseCallArgs($expr->args, $name);
            $expr->setAttribute(self::ATTR_LOWERED_TYPE, $splice ? Type::ARRAY : Type::INT);
            $expr->setAttribute(self::ATTR_OWNED_RESULT, $splice);
            $ordinary = 'php::fn::' . $name . '(' . $this->getFuncPtr($name) . ', ' . $callArgs . ')';
            if ($splice && count($expr->args) <= 3 && $this->canOptimizeRowBuiltins()
                && $expr->args[1]->value instanceof Node\Scalar\Int_ && $this->isNativeIntegerValue($expr->args[1]->value)
                && (!isset($expr->args[2]) || ($expr->args[2]->value instanceof Node\Scalar\Int_
                    && $this->isNativeIntegerValue($expr->args[2]->value)))) {
                return '(typephp_splice_past_end(' . $local . ', ' . $this->parseIdentifier($expr->args[1]->value)
                    . ') ? php::Array::emptyValue() : ' . $ordinary . ')';
            }
            return $ordinary;
        }
        if ($name === 'array_push') {
            if (!$this->usesNativeScalarStorage(Type::INT)) {
                return false;
            }
            $values = array_slice($expr->args, 1);
            $ordered = false;
            foreach ($values as $arg) {
                if ($this->isReferenceWrapperCall($arg->value)) {
                    return false;
                }
                $ordered = $ordered || !$this->isStablePushValue($arg->value);
            }
            // A fixed array slot survives argument evaluation. Capture any
            // effectful values left to right before PHPX separates the table.
            if ($ordered) {
                if (!$typed) {
                    return false;
                }
                $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::INT);
                return 'typephp_array_push_values(' . $local . ', ' . $this->parseCallArgs($values) . ')';
            }
            if ($typed && count($values) === 1 && $this->isPureNativeIntegerExpression($values[0]->value)) {
                $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::INT);
                return 'typephp_array_push_integer(' . $local . ', ' . $this->parseExpr($values[0]->value) . ')';
            }
            $args = $typed ? [$local] : [$this->builtinResolver($name), $local];
            foreach ($values as $arg) {
                $args[] = $this->parseExpr($arg->value);
            }
            $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::INT);
            return ($typed ? 'php::fn::array_push' : 'typephp_array_push') . '(' . implode(', ', $args) . ')';
        }
        $op = match ($name) {
            'array_pop' => 'Pop',
            'array_shift' => 'Shift',
            default => ucfirst($name),
        };
        $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::VAR);
        $expr->setAttribute(self::ATTR_OWNED_RESULT, true);
        return 'typephp_array_op<TypePhpArrayOp::' . $op . '>(' . $this->builtinResolver($name) . ', ' . $local . ')';
    }

    protected function genArrayPad(string $name, Expr\FuncCall $expr, array $config): string|false
    {
        if ($this->canOptimizeRowBuiltins() && $this->rowCall($expr, $name, 3, 3)
            && ($input = $expr->args[0]->value) instanceof Expr\Array_ && $input->items
            && $this->context->getMaterializedExpression($input) === null
            && ($size = $expr->args[1]->value) instanceof Node\Scalar\Int_ && $this->isNativeIntegerValue($size)
            && $size->value > count($input->items) && $size->value <= 32
            && ($pad = $expr->args[2]->value) instanceof Node\Scalar\Int_ && $this->isNativeIntegerValue($pad)) {
            foreach ($input->items as $item) {
                if (!$item || $item->key || $item->unpack || $item->byRef || !$this->isPureNativeIntegerExpression($item->value)) {
                    return false;
                }
            }
            // Let the ordinary packed literal lowering construct the final list once.
            $items = $input->items;
            while (count($items) < $size->value) {
                $items[] = new Node\ArrayItem(clone $pad);
            }
            $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::ARRAY);
            $expr->setAttribute(self::ATTR_OWNED_RESULT, true);
            return $this->parseArray(new Expr\Array_($items));
        }
        if (!$this->isContextBuiltinCall($expr, $name, 3, 3)
            || !$this->canCallBuiltinDirectly($name, $expr->args)
            || !$this->isPureCompositionValue($expr->args[0]->value, Type::ARRAY)) {
            return false;
        }
        $args = $this->parseCallArgs($expr->args, $name);
        $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::ARRAY);
        return 'typephp_array_pad(' . $this->builtinResolver($name) . ', ' . $args . ')';
    }

    protected function genArrayTransform(string $name, Expr\FuncCall $expr, array $config): string|false
    {
        $slice = $name === 'array_slice';
        if ($this->isWasiTarget() || !$this->isContextBuiltinCall($expr, $name, $slice ? 2 : 1, $slice ? 3 : 1)
            || ($slice && !$this->usesNativeScalarStorage(Type::INT))) {
            return false;
        }
        $source = $expr->args[0]->value;
        $bounds = array_slice($expr->args, 1);
        foreach ($bounds as $arg) {
            // A getter can change the offset or length before PHP reads it.
            if ($source instanceof Expr\Variable && $this->isComputedNativeInteger($arg->value)) {
                continue;
            }
            if (!$this->isSimpleIntegerOperand($arg->value)
                || ($arg->value instanceof Expr\Variable && !$source instanceof Expr\Variable)) {
                return false;
            }
        }
        $input = $this->context->inClosure && $source instanceof Expr\ArrayDimFetch
            ? $this->mixedCallbackArgument($source) : $this->arrayBuiltinOperand($source);
        if ($input === null) {
            return false;
        }
        $args = [$this->builtinResolver($name), $input];
        foreach ($bounds as $arg) {
            $args[] = $this->parseExpr($arg->value);
        }
        $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::ARRAY);
        $expr->setAttribute(self::ATTR_OWNED_RESULT, true);
        return 'typephp_' . $name . '(' . implode(', ', $args) . ')';
    }

    /** Resolve only side-effect-free literals, including proven immutable local bindings. */
    private function mergeLiteralEntries(Expr $input): ?array
    {
        if ($input instanceof Expr\Variable && is_string($input->name)) {
            $name = $this->parseIdentifier($input);
            if (!$this->isPureCompositionValue($input, Type::ARRAY)
                || $this->context->getMaterializedExpression($input) !== null
                || $this->getTypedArrayDefinition($input) !== null) {
                return null;
            }
            $input = $this->context->getLiteralArrayInitializer($name);
        }
        $bindings = [];
        if (!$input instanceof Expr\Array_ || !$this->isCacheableArrayLiteral($input, $bindings)) {
            return null;
        }
        return $this->literalArrayEntries($input);
    }

    private function foldArrayMerge(Expr\FuncCall $expr): ?string
    {
        // Keep the runtime's special handling of empty pairs (insertion index).
        if ($this->bigintTypes || $this->decimalTypes
            || !($left = $this->mergeLiteralEntries($expr->args[0]->value))
            || !($right = $this->mergeLiteralEntries($expr->args[1]->value))) {
            return null;
        }
        $items = [];
        // Merge AST values with PHP's native string overwrite and numeric reindexing rules.
        foreach (array_merge($left, $right) as $key => $value) {
            $items[] = new Node\ArrayItem($value, is_string($key) ? new Node\Scalar\String_($key) : null);
        }
        return $this->parseArray(new Expr\Array_($items));
    }

    protected function genArrayMergeContext(string $name, Expr\FuncCall $expr, array $config): string|false
    {
        if ($name === 'array_replace' && $this->canOptimizeRowBuiltins() && $this->rowCall($expr, $name, 2, 2)
            && ($source = $expr->args[0]->value) instanceof Expr\Variable && $this->isPureCompositionValue($source, Type::ARRAY)
            && ($patch = $expr->args[1]->value) instanceof Expr\Array_ && count($patch->items) === 1
            && $this->context->getMaterializedExpression($patch) === null
            && ($item = $patch->items[0]) && !$item->byRef && !$item->unpack && $item->key
            && $this->isPureNativeIntegerExpression($item->key) && $this->isPureNativeIntegerExpression($item->value)) {
            $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::ARRAY);
            $expr->setAttribute(self::ATTR_OWNED_RESULT, true);
            return 'typephp_replace_integer(' . $this->parseIdentifier($source) . ', ' . $this->parseExpr($item->key)
                . ', ' . $this->parseExpr($item->value) . ')';
        }
        $merge = $name === 'array_merge';
        $listLoop = $expr->getAttribute('aotListMergeLoop') === true;
        if ($merge && ($listLoop || (!$this->isWasiTarget() && $this->rowCall($expr, $name, 2, 2)
            && $expr->args[1]->value instanceof Expr\CallLike))
            && $expr->args[0]->value instanceof Expr\Variable
            && $this->isPureCompositionValue($expr->args[0]->value, Type::ARRAY)
            && $this->getTypedArrayDefinition($expr->args[0]->value) === null
            && $this->getTypedArrayDefinition($chunk = $expr->args[1]->value) === null
            && $this->getStdContainerExprInfo($chunk) === null
            && in_array($this->detectTypeOfExpr($chunk), [Type::ARRAY, Type::VAR], true)) {
            $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::ARRAY);
            // Capture the first value before even the chunk's preparatory statements.
            $prefix = $this->binaryArgument($expr->args[0], Type::VAR);
            $source = $this->binaryArgument($expr->args[1], Type::VAR);
            if (!$listLoop) {
                $expr->setAttribute(self::ATTR_OWNED_RESULT, true);
                return 'typephp_array_merge(' . $this->builtinResolver($name) . ', {' . $prefix . ', ' . $source . '})';
            }
            $flag = $this->addTmpVar(Type::BOOL);
            $expr->setAttribute('aotListMergeLoop', $flag);
            $target = $this->parseIdentifier($expr->args[0]->value);
            return 'typephp_merge_list_chunk(' . $this->builtinResolver($name) . ', ' . $target . ', '
                . $flag . ', std::move(' . $prefix . '), ' . $source . ')';
        }
        // Only markMergeAssignment can authorize an in-place write. A missing
        // attribute must stay false even in the statically typed bootstrap.
        if ($merge && !$this->isWasiTarget() && $expr->getAttribute('aotMergeAssignment', false) === true
            && count($expr->args) === 2 && $expr->args[0]->value instanceof Expr\Variable) {
            $other = $this->parseExpr($expr->args[1]->value);
            $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::ARRAY);
            return 'php::fn::arrayMergeAssign(' . $this->parseExpr($expr->args[0]->value) . ', ' . $other . ')';
        }
        if ($merge && !$expr->getAttribute('rowBuiltinFallback') && $this->rowCall($expr, 'array_merge', 2, 2)
            && ($right = $expr->args[1]->value) instanceof Expr\Variable && $this->isPureCompositionValue($right, Type::ARRAY)
            && $this->getTypedArrayDefinition($right) === null && $this->context->getMaterializedExpression($right) === null
        ) {
            $firstOperand = $this->arrayWithEmptyDefault($expr->args[0]->value);
            if ($firstOperand instanceof Expr\StaticPropertyFetch && ($site = $this->staticArrayPropertySite($firstOperand)) !== null) {
                $input = $site . '.unwrap_ptr()';
            } elseif (($site = $this->arrayPropertySite($firstOperand)) !== null) {
                $input = 'php::detail::propertyArray<false>(' . $site . ')';
            } else {
                $input = '';
            }
            if ($input !== '') {
                return '[](const zval *first, const php::Array &second, auto fallback) { '
                    . 'return first && Z_TYPE_P(first) == IS_ARRAY && second.isArray() '
                    . '? php::fn::detail::mergeArrayPair(first, second.const_ptr()) : fallback(); }('
                    . $input . ', ' . $this->parseIdentifier($right)
                    . ', ' . $this->rowBuiltinFallback($expr, Type::ARRAY, true) . ')';
            }
        }
        if (($projection = $this->rowArrayPairResult($expr)) !== null) {
            return $projection;
        }
        if ($name === 'array_diff_key') {
            return false;
        }
        if ($merge && $this->canOptimizeRowBuiltins() && $this->rowCall($expr, 'array_merge', 3, 16)) {
            $locals = [];
            foreach ($expr->args as $arg) {
                if (!$arg->value instanceof Expr\Variable || !$this->isPureCompositionValue($arg->value, Type::ARRAY)
                    || $this->context->getMaterializedExpression($arg->value) !== null) {
                    return $this->dispatchFuncCall($name, $expr, $config);
                }
                $locals[] = $this->parseIdentifier($arg->value);
            }
            $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::ARRAY);
            $expr->setAttribute(self::ATTR_OWNED_RESULT, true);
            return 'php::fn::array_merge(' . implode(', ', $locals) . ')';
        }
        if ($this->isWasiTarget() || !$this->isContextBuiltinCall($expr, $name, 2, 2)) {
            return $merge ? $this->dispatchFuncCall($name, $expr, $config) : false;
        }
        $result = $merge ? $this->foldArrayMerge($expr) : null;
        if ($result === null) {
            $left = $this->arrayBuiltinOperand($expr->args[0]->value);
            $right = $this->arrayBuiltinOperand($expr->args[1]->value);
            if ($left === null || $right === null) {
                return $merge ? $this->dispatchFuncCall($name, $expr, $config) : false;
            }
            // Braced initialization orders both reads. Snapshot an earlier
            // variable before the second read can invoke __get or offsetGet.
            $second = $expr->args[1]->value;
            if ($expr->args[0]->value instanceof Expr\Variable
                && ($second instanceof Expr\PropertyFetch || $second instanceof Expr\ArrayDimFetch)) {
                $left = 'php::copyValue(' . $left . ')';
            }
            $helper = match ($name) {
                'array_merge_recursive' => 'typephp_recursive_arrays<false>',
                'array_replace_recursive' => 'typephp_recursive_arrays<true>',
                default => 'typephp_' . $name,
            };
            $result = $helper . '(' . $this->builtinResolver($name) . ', {' . $left . ', ' . $right . '})';
        }
        $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::ARRAY);
        $expr->setAttribute(self::ATTR_OWNED_RESULT, true);
        return $result;
    }

    /** Lower only registry-proven scalar/array methods and safely bound names. */
    protected function parseNormalizedBuiltinSyntax(Expr $expr): string|false
    {
        if ($this->isWasiTarget()) {
            return false;
        }
        $normalized = $this->normalizeBuiltinSyntax($expr);
        if ($normalized === $expr) {
            return false;
        }
        $code = $this->parseExpr($normalized);
        foreach ([self::ATTR_LOWERED_TYPE, self::ATTR_KNOWN_RESULT_KINDS, self::ATTR_STRING_ASSIGN_PROBE] as $attribute) {
            $expr->setAttribute($attribute, $normalized->getAttribute($attribute));
        }
        return $code;
    }

    private function normalizeBuiltinSyntax(Expr $expr): Expr
    {
        if ($expr instanceof Expr\MethodCall) {
            if (!$expr->name instanceof Node\Identifier || $this->containsNullsafeChain($expr->var)) {
                return $expr;
            }
            $type = $this->detectTypeOfExpr($expr->var);
            $method = $this->canonicalUniversalMethodName($expr->name->toString());
            $definition = self::UNIVERSAL_METHODS[$type][$method] ?? null;
            if (!in_array($type, [Type::STR, Type::ARRAY], true)
                || ($definition['handler'] ?? '') !== 'php_fn'
                || !empty($definition['const_args']) || isset($definition['result_wrapper'])
                || $this->findKeywordExtensionMethod($method)
                || $this->getTypedArrayDefinition($expr->var) !== null
                || ($expr->var instanceof Expr\Variable
                    && !$this->isPureCompositionValue($expr->var, $type))) {
                return $expr;
            }
            $replacementMethod = $type === Type::STR && count($expr->args) === 2
                && in_array($definition['fn'], ['str_replace', 'str_ireplace'], true);
            $checkReceiver = false;
            foreach ($expr->args as $arg) {
                if (!$arg instanceof Node\Arg || $arg->unpack || $arg->byRef) {
                    return $expr;
                }
                if ($replacementMethod && $arg->value instanceof Expr\Array_) {
                    // stringChainSteps must prove every element is a literal
                    // before this method may be normalized.
                    $checkReceiver = true;
                } elseif (!$this->isPureSyntaxOperand($arg->value)) {
                    return $expr;
                }
            }
            $position = max(0, ($definition['receiver_pos'] ?? 0) - 1);
            // A later receiver slot must not move an effectful receiver behind
            // local argument reads. First-slot consumers preserve that order.
            if ($position !== 0 && !$this->isPureSyntaxOperand($expr->var)) {
                foreach ($expr->args as $arg) {
                    if (!$arg->value instanceof Node\Scalar) {
                        if (!$replacementMethod) {
                            return $expr;
                        }
                        $checkReceiver = true;
                    }
                }
            }
            if (!$this->isInternalFunction($definition['fn']) || $this->findNativeFunction($definition['fn'])) {
                return $expr;
            }
            $this->validateUniversalMethodArgs($expr, $method, $definition, $expr->var instanceof Expr\Variable);
            $args = $this->normalizeUniversalNamedArgs($expr, $method, $definition);
            $this->assertUniversalArgumentTypes($method, $definition, $args);
            array_splice($args, $position, 0, [new Node\Arg($this->normalizeBuiltinSyntax($expr->var))]);
            // Let the ordinary function call bind local outputs such as str_replace's
            // count. Never turn a value receiver into a mutating argument.
            $parameters = \TypePhp\Resolver\Reflection::getFunction($definition['fn'])?->getParameters() ?? [];
            foreach ($parameters as $index => $parameter) {
                if ($parameter->isPassedByReference() && isset($args[$index])
                    && ($index === $position || !$args[$index]->value instanceof Expr\Variable)) {
                    return $expr;
                }
            }
            $call = new Expr\FuncCall(new Node\Name\FullyQualified($definition['fn']), $args, $expr->getAttributes());
            $safe = $this->hasOptimizerSafeReflectedArguments($definition['fn'], $call, []);
            if ($safe && !$checkReceiver) {
                return $call;
            }
            // A typed string local and a chain of pure byte operations cannot
            // call user code that changes search or replacement before the read.
            if ($type !== Type::STR || ($chain = $this->stringChainSteps($call)) === null
                || !$this->isPureCompositionValue($chain[0], Type::STR)) {
                return $expr;
            }
            if ($safe) {
                return $call;
            }
            // A string replace method returns string, but the normalized PHP
            // function also accepts arrays. Keep the original receiver type
            // for argument checks only when the whole chain proves it.
            $receiver = $args[$position]->value;
            if (!$expr->var instanceof Expr\MethodCall || !$receiver instanceof Expr\FuncCall
                || !$receiver->name instanceof Node\Name
                || !in_array($receiver->name->toString(), ['str_replace', 'str_ireplace'], true)) {
                return $expr;
            }
            $typed = clone $call;
            $typed->args[$position] = new Node\Arg($expr->var);
            return $this->hasOptimizerSafeReflectedArguments($definition['fn'], $typed, []) ? $call : $expr;
        }
        if (!$expr instanceof Expr\FuncCall || !$expr->name instanceof Node\Name || $expr->isFirstClassCallable()) {
            return $expr;
        }
        $result = $expr;
        foreach ($expr->args as $index => $arg) {
            if (!$arg instanceof Node\Arg || $arg->unpack) {
                return $expr;
            }
            $value = $this->normalizeBuiltinSyntax($arg->value);
            if ($value !== $arg->value) {
                if ($result === $expr) {
                    $result = clone $expr;
                }
                $result->args[$index] = clone $arg;
                $result->args[$index]->value = $value;
            }
        }
        return $this->normalizeBuiltinNamedArguments($result);
    }

    private function isPureSyntaxOperand(Expr $expr): bool
    {
        return $this->isPureCompositionValue($expr, $this->detectTypeOfExpr($expr));
    }

    private function normalizeBuiltinNamedArguments(Expr\FuncCall $expr): Expr\FuncCall
    {
        $hasNames = false;
        foreach ($expr->args as $arg) {
            $hasNames = $hasNames || $arg->name !== null;
            if ($arg->byRef || $arg->unpack
                || (count($expr->args) > 1 && !$this->isPureSyntaxOperand($arg->value))) {
                return $expr;
            }
        }
        $target = $this->resolveStaticFunctionCallTarget($expr->name);
        if (!$hasNames || !$target['definitelyGlobal'] || !$this->isInternalFunction($target['lower'])
            || $this->findNativeFunction($target['nativeLookup'])) {
            return $expr;
        }
        $reflection = \TypePhp\Resolver\Reflection::getFunction($target['lower']);
        if ($reflection === null || $reflection->isVariadic()) {
            return $expr;
        }
        $parameters = $reflection->getParameters();
        $positions = [];
        foreach ($parameters as $index => $parameter) {
            if ($parameter->isPassedByReference()) {
                return $expr;
            }
            $positions[$parameter->getName()] = $index;
        }
        $slots = [];
        $named = false;
        foreach ($expr->args as $index => $arg) {
            if ($arg->name !== null) {
                $named = true;
                $index = $positions[$arg->name->toString()] ?? -1;
            } elseif ($named) {
                return $expr;
            }
            if ($index < 0 || $index >= count($parameters) || isset($slots[$index])) {
                return $expr;
            }
            $slots[$index] = clone $arg;
            $slots[$index]->name = null;
        }
        $args = [];
        $last = max(array_keys($slots));
        for ($index = 0; $index <= $last; $index++) {
            if (isset($slots[$index])) {
                $args[] = $slots[$index];
            } else {
                $parameter = $parameters[$index];
                if (!$parameter->isDefaultValueAvailable()) {
                    return $expr;
                }
                $default = $parameter->getDefaultValue();
                if ($default !== null && !is_scalar($default)) {
                    return $expr;
                }
                $args[] = new Node\Arg(\PhpParser\BuilderHelpers::normalizeValue($default));
            }
        }
        $result = clone $expr;
        $result->args = $args;
        return $result;
    }

    /** Read-only, fixed-storage operands cannot overtake a frameless CV read. */
    private function isPureCompositionValue(Expr $value, string $type): bool
    {
        if ($value instanceof Expr\Variable && is_string($value->name)) {
            // Local storage is indexed by the emitted C++ name, e.g. $class.
            $local = $this->escapeVarName($value->name);
            return $value->name !== 'this' && $this->hasLocalVar($local) && $this->getRawVarType($local) === $type
                && !$this->hasScopeGlobalVar($local) && !$this->hasStaticVar($local) && !$this->isStdContainer($local);
        }
        if ($value instanceof Node\Scalar || $value instanceof Expr\ConstFetch) {
            return !$this->shouldMaterializeOrderedOperand($value) && $this->detectTypeOfExpr($value) === $type;
        }
        if ($type === Type::INT && ($value instanceof Expr\UnaryMinus || $value instanceof Expr\UnaryPlus)) {
            return $this->isPureCompositionValue($value->expr, $type);
        }
        if ($type === Type::INT && ($value instanceof Expr\BinaryOp\Plus || $value instanceof Expr\BinaryOp\Minus)) {
            return $this->isPureCompositionValue($value->left, $type)
                && $this->isPureCompositionValue($value->right, $type);
        }
        return false;
    }

    private function compositionMask(string $bits): string
    {
        $words = [];
        for ($word = 0; $word < 4; $word++) {
            $words[] = 'UINT64_C(0x' . bin2hex(strrev(substr($bits, $word * 8, 8))) . ')';
        }
        $mask = $this->genTmpVarName();
        $this->addBeforeStmtLine('static constexpr php::fn::TrimMask ' . $mask . '(' . implode(', ', $words) . ');');
        return $mask;
    }

    protected function genStringOperation(string $name, Expr\FuncCall $expr, array $config): string|false
    {
        if ($this->isContextBuiltinCall($expr, $name, 1, 4)) {
            if ($name === 'str_repeat' && ($literal = $this->literalStringRepeat($expr)) !== null) {
                $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::STR);
                return $this->getLiteralString($literal);
            }
            $call = $this->stringOperation($name, $expr->args[0]->value, array_slice($expr->args, 1), $config, call: $expr);
            if ($call !== null) {
                $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::STR);
                $expr->setAttribute(self::ATTR_OWNED_RESULT, true);
                return $call;
            }
        }
        return !empty($config['typedFallback']) ? $this->dispatchFuncCall($name, $expr, $config) : false;
    }

    // Bound the result before allocating it, even for an untrusted repeat count.
    private function literalStringRepeat(Expr\FuncCall $expr): ?string
    {
        if ($this->noLiteralStrings || !$this->isContextBuiltinCall($expr, 'str_repeat', 2, 2)
            || $expr->getAttribute('typephpAsync') || $this->context->getMaterializedExpression($expr) !== null
            || !($source = $expr->args[0]->value) instanceof Node\Scalar\String_
            || !($times = $expr->args[1]->value) instanceof Node\Scalar\Int_
            || $times->value < 0 || !$this->usesNativeScalarStorage(Type::INT)
            || $this->detectTypeOfExpr($times) !== Type::INT) {
            return null;
        }
        if ($source->value === '' || $times->value === 0) {
            return '';
        }
        return $times->value <= intdiv(4096, strlen($source->value)) ? str_repeat($source->value, $times->value) : null;
    }

    /** @param list<Node\Arg> $options */
    private function stringOperation(
        string $name, Expr $source, array $options, array $config, ?string $receiver = null, ?Expr\FuncCall $call = null,
    ): ?string
    {
        $types = $config['stringOptions'];
        if ($this->isWasiTarget() || !$this->usesNativeScalarStorage(Type::INT)
            || count($options) < $config['requiredOptions'] || count($options) > count($types)) {
            return null;
        }
        // A field read can invoke a getter. Only pair it with fixed literals,
        // never with a CV whose value could change during that read.
        $local = $source instanceof Expr\Variable || $source instanceof Node\Scalar\String_;
        foreach ($options as $index => $arg) {
            $option = $arg->value;
            if ($arg->unpack || $arg->byRef || $arg->name !== null
                || $this->context->getMaterializedExpression($option) !== null
                || ($option instanceof Expr\Variable && !$local)
                || ($option instanceof Expr\ConstFetch && !$this->isHoistSafeConstFetch($option))) {
                return null;
            }
            $valid = match ($types[$index]) {
                Type::INT => $this->isSimpleIntegerOperand($option)
                    || ($name === 'str_repeat' && $option instanceof Expr\Variable
                        && $this->isPlainMixedLocal($option, $this->parseIdentifier($option))),
                Type::STR => $this->isPureCompositionValue($option, Type::STR),
                Type::BOOL => $this->nativeBoolLiteral($option) !== null,
            };
            if (!$valid) {
                return null;
            }
        }
        $input = $receiver ?? $this->stringBuiltinOperand($source, true);
        if ($input === null) {
            return null;
        }
        $args = [$this->builtinResolver($name), $input];
        foreach ($options as $arg) {
            $args[] = $this->parseExpr($arg->value);
        }
        if ($name === 'strtr' && $call !== null && $this->stringAssignmentTarget($call) === $input
            && $this->canBorrowStringArgument($options[0]->value) && $this->canBorrowStringArgument($options[1]->value)) {
            $call->setAttribute(self::ATTR_STRING_ASSIGN_PROBE, [
                $input, 'typephp_try_strtr_in_place(' . implode(', ', array_slice($args, 1)) . ')',
            ]);
        }
        return 'typephp_mixed_' . $name . '(' . implode(', ', $args) . ')';
    }

    protected function genUnaryStringTransform(string $name, Expr\FuncCall $expr, array $config): string|false
    {
        if (!$this->isWasiTarget() && $this->isContextBuiltinCall($expr, $name, 1, 1)) {
            $source = $expr->args[0]->value;
            $args = $this->propertyProbeArguments($source) ?? $this->dimensionReadArguments($source)
                ?? $this->mixedReadValue($source);
            // A replacement can return an array. Test the actual result
            // before passing it to a string-only PHPX implementation.
            if ($args === null && $this->isContextBuiltinCall($source, 'str_replace', 3, 3)) {
                $args = $this->parseExprAsValue($source);
            }
            if ($args !== null) {
                $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::STR);
                $expr->setAttribute(self::ATTR_OWNED_RESULT, true);
                return 'typephp_apply_string(' . $this->builtinResolver($name)
                    . ', [](const php::Str &s) { return php::fn::' . $name . '(s); }, ' . $args . ')';
            }
        }
        return $this->dispatchFuncCall($name, $expr, $config);
    }

    private function unaryStringOperand(Expr $source): ?string
    {
        if ($this->isNestedFieldRead($source, allowMixedKey: true)) {
            return $this->copyNestedField($source);
        }
        return $this->propertyProbeArguments($source) ?? $this->mixedStringOperand($source);
    }

    protected function genSubstringConsumer(string $name, Expr\FuncCall $expr, array $config): string|false
    {
        if (($name === 'ltrim' || $name === 'rtrim') && !$expr->getAttribute('rowBuiltinFallback')
            && $this->canOptimizeRowBuiltins() && $this->rowCall($expr, $name, 1, 1)) {
            $rowTrimMode = $name === 'ltrim' ? 1 : 2;
            $body = 'return php::Str(php_trim(s, nullptr, 0, ' . $rowTrimMode . '), php::Ctor::Move);';
            if (($result = $this->rowStringResult($expr, $expr->args[0]->value, $body, Type::STR)) !== null) {
                return $result;
            }
        }
        $replace = $name === 'str_replace';
        if ($replace && !$expr->getAttribute('rowBuiltinFallback') && $this->canOptimizeRowBuiltins()
            && $this->rowCall($expr, $name, 3, 3) && $expr->args[0]->value instanceof Expr\ArrayDimFetch
            && $this->isPureCompositionValue($expr->args[1]->value, Type::STR)
            && $this->isPureCompositionValue($expr->args[2]->value, Type::STR)
            && ($probe = $this->integerDimensionTerm($expr->args[0]->value)) !== null) {
            $expr->setAttribute(self::ATTR_OWNED_RESULT, true);
            return 'typephp_replace_needle(' . $this->builtinResolver($name) . ', ' . $probe[0] . ', '
                . $this->parseIdentifier($expr->args[1]->value) . ', ' . $this->parseIdentifier($expr->args[2]->value)
                . ', ' . $this->rowBuiltinFallback($expr, Type::VAR, true) . ')';
        }
        $case = $name === 'strtolower' || $name === 'strtoupper';
        $first = $name === 'ucfirst' || $name === 'lcfirst';
        if ($replace && !$this->isWasiTarget() && $this->isContextBuiltinCall($expr, $name, 3, 3)
            && $this->isPureCompositionValue($expr->args[0]->value, Type::STR)
            && $this->isPureCompositionValue($expr->args[1]->value, Type::STR)
            && ($subject = $this->stringBuiltinOperand($expr->args[2]->value,
                $expr->args[0]->value instanceof Node\Scalar\String_
                && $expr->args[1]->value instanceof Node\Scalar\String_)) !== null) {
            $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::VAR);
            $expr->setAttribute(self::ATTR_OWNED_RESULT, true);
            $resolver = $this->builtinResolver($name);
            $search = $this->parseExpr($expr->args[0]->value);
            $replacement = $this->parseExpr($expr->args[1]->value);
            // Only the resolved three-argument builtin can supply an in-place
            // assignment. Normalized string methods pass through here too.
            if ($this->stringAssignmentTarget($expr, 2) === $subject
                && ($probe = $this->inPlaceReplaceProbe($expr, $subject, $search, $replacement)) !== null) {
                $expr->setAttribute(self::ATTR_STRING_ASSIGN_PROBE, [$subject, $probe]);
            }
            return 'typephp_mixed_replace(' . $resolver . ', ' . $search . ', ' . $replacement . ', ' . $subject . ')';
        }
        if (($case || $first || $name === 'trim') && !$this->isWasiTarget() && $this->isContextBuiltinCall($expr, $name, 1, 1)) {
            $op = match ($name) {
                'trim' => 'Trim',
                'strtolower' => 'Lower',
                'strtoupper' => 'Upper',
                'ucfirst' => 'UpperFirst',
                'lcfirst' => 'LowerFirst',
            };
            if (($case || $first) && ($target = $this->stringAssignmentTarget($expr)) !== null) {
                $expr->setAttribute(self::ATTR_STRING_ASSIGN_PROBE, [
                    $target, 'typephp_try_case_in_place<TypePhpStringTransform::' . $op . '>(' . $target . ')',
                ]);
            }
            if (($value = $this->unaryStringOperand($expr->args[0]->value)) !== null) {
                $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::STR);
                return 'typephp_transform_string<TypePhpStringTransform::' . $op . '>('
                    . $this->builtinResolver($name) . ', ' . $value . ')';
            }
        }
        if ($first) {
            return $this->dispatchFuncCall($name, $expr, $config);
        }
        if ($replace && ($deletion = $this->genByteDeletion($expr)) !== false) { return $deletion; }
        if (!$this->isWasiTarget() && $name === 'trim' && $this->isContextBuiltinCall($expr, 'trim', 1, 1)) {
            $inner = $expr->args[0]->value;
            foreach (['strtolower', 'strtoupper'] as $conversion) {
                if ($this->isContextBuiltinCall($inner, $conversion, 1, 1)
                    && $this->isPureCompositionValue($inner->args[0]->value, Type::STR)) {
                    $trim = new Expr\FuncCall(new Node\Name\FullyQualified('trim'), [new Node\Arg($inner->args[0]->value)]);
                    $rewritten = new Expr\FuncCall(new Node\Name\FullyQualified($conversion), [new Node\Arg($trim)]);
                    $code = $this->parseExpr($rewritten);
                    $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::STR);
                    return $code;
                }
            }
        }
        $slice = $expr->args[$replace ? 2 : 0]->value ?? null;
        if ($this->isWasiTarget() || !$this->usesNativeScalarStorage(Type::INT)
            || !$this->isContextBuiltinCall($expr, $name, $replace ? 3 : 1, $replace ? 3 : ($case ? 1 : 2))
            || !$slice instanceof Expr || !$this->isContextBuiltinCall($slice, 'substr', 2, 3)
            || (($case || $replace) && !$this->isPureCompositionValue($slice->args[0]->value, Type::STR))
            || !$this->isPureCompositionValue($slice->args[1]->value, Type::INT)
            || (isset($slice->args[2]) && !$this->isNull($slice->args[2]->value)
                && !$this->isPureCompositionValue($slice->args[2]->value, Type::INT))) {
            return $case ? $this->genTrimConsumer($name, $expr, $config) : false;
        }
        $mask = null;
        if (!$case && !$replace && isset($expr->args[1])) {
            $characters = $expr->args[1]->value;
            if (!$characters instanceof Node\Scalar\String_ || ($mask = CharacterMask::parse($characters->value)) === null) {
                return false;
            }
        }
        if ($replace && (!$this->isPureCompositionValue($expr->args[0]->value, Type::STR)
                || !$this->isPureCompositionValue($expr->args[1]->value, Type::STR))) {
            return false;
        }
        $source = $slice->args[0]->value;
        $mode = match ($name) {
            'ltrim' => '1', 'rtrim' => '2', default => '3',
        };
        if (!$this->isPureCompositionValue($source, Type::STR)) {
            $offset = $slice->args[1]->value;
            $length = $slice->args[2]->value ?? null;
            if (!$this->isStableStringOffset($offset, $source)
                || ($length !== null && !$this->isStableStringOffset($length, $source))
                || ($input = $this->mixedReadValue($source)) === null) {
                return false;
            }
            $args = [$this->builtinResolver('substr'), $input, $mode,
                $mask === null ? 'nullptr' : '&' . $this->compositionMask($mask), $this->parseExpr($offset)];
            if ($length !== null) {
                $args[] = $this->parseExpr($length);
            }
            $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::STR);
            $expr->setAttribute(self::ATTR_OWNED_RESULT, true);
            return 'typephp_mixed_substr_trim(' . implode(', ', $args) . ')';
        }
        $arguments = [
            $this->parseExpr($slice->args[0]->value),
            $this->parseExpr($slice->args[1]->value),
            isset($slice->args[2]) && !$this->isNull($slice->args[2]->value)
                ? $this->parseExpr($slice->args[2]->value) : 'std::nullopt',
        ];
        $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::STR);
        if ($replace) {
            $expr->setAttribute(self::ATTR_KNOWN_RESULT_KINDS, ['isString']);
            array_unshift($arguments, $this->parseExpr($expr->args[0]->value), $this->parseExpr($expr->args[1]->value));
            return 'php::fn::substrReplace(' . implode(', ', $arguments) . ')';
        }
        if ($case) {
            $arguments[] = $name === 'strtoupper' ? 'true' : 'false';
            return 'php::fn::substrCase(' . implode(', ', $arguments) . ')';
        }
        $arguments[] = $mode;
        if ($mask !== null) {
            $arguments[] = '&' . $this->compositionMask($mask);
        }
        return 'php::fn::substrTrim(' . implode(', ', $arguments) . ')';
    }

    protected function genKeyJoinContext(string $name, Expr\FuncCall $expr, array $config): string|false
    {
        $keys = $expr->args[1]->value ?? null;
        $glue = $expr->args[0]->value ?? null;
        if (!$this->isWasiTarget() && $glue instanceof Node\Scalar\String_
            && $this->isContextBuiltinCall($expr, $name, 2, 2)
            && ($pieces = $this->mixedCallbackArgument($keys)) !== null) {
            $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::STR);
            return 'typephp_mixed_implode(' . $this->builtinResolver($name) . ', '
                . $this->parseExpr($glue) . ', ' . $pieces . ')';
        }
        if ($this->isWasiTarget() || count($expr->args) !== 2 || !$glue instanceof Expr
            || !$keys instanceof Expr || !$this->isContextBuiltinCall($keys, 'array_keys', 1, 1)
            || !$this->hasOptimizerSafeReflectedArguments('array_keys', $keys, [])
            || $this->detectTypeOfExpr($keys->args[0]->value) !== Type::ARRAY
            || ($keys->args[0]->value instanceof Expr\Variable && is_string($keys->args[0]->value->name)
                && $this->isStdContainer($keys->args[0]->value->name))
            || $this->isNativeObjectClass($this->detectClassOfExpr($keys->args[0]->value))
            || !$this->isPureCompositionValue($glue, Type::STR)
            || (!$glue instanceof Node\Scalar\String_
                && !$this->isPureCompositionValue($keys->args[0]->value, Type::ARRAY))) {
            return $this->genExplodeJoinContext($name, $expr, $config);
        }
        $separator = $this->parseExpr($expr->args[0]->value);
        $source = $this->binaryArgument($keys->args[0], Type::VAR);
        $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::STR);
        return 'php::fn::implodeKeys(' . $separator . ', php::Array(std::move(' . $source . ')))';
    }

    protected function genDigestComposition(string $name, Expr\FuncCall $expr, array $config): string|false
    {
        $hash = $name === 'hash';
        $data = $expr->args[$hash ? 1 : 0]->value ?? null;
        $rawIndex = $hash ? 2 : 1;
        if ($this->isWasiTarget() || !$data instanceof Expr\BinaryOp\Concat
            || !$this->isContextBuiltinCall($expr, $name, $hash ? 2 : 1, $hash ? 3 : 2)
            || (isset($expr->args[$rawIndex]) && !$this->isPureCompositionValue($expr->args[$rawIndex]->value, Type::BOOL))) {
            return $this->dispatchFuncCall($name, $expr, $config);
        }
        if ($hash && (!$expr->args[0]->value instanceof Node\Scalar\String_
                || !in_array(strtolower($expr->args[0]->value->value), hash_algos(), true))) {
            return $this->dispatchFuncCall($name, $expr, $config);
        }
        $parts = [];
        $this->flattenConcatExpr($data, $parts);
        foreach ($parts as $part) {
            if ((!$part instanceof Node\Scalar\String_ && !$part instanceof Expr\Variable)
                || !$this->isPureCompositionValue($part, Type::STR)) {
                return $this->dispatchFuncCall($name, $expr, $config);
            }
        }
        $arguments = [];
        if ($hash) {
            $arguments[] = $this->parseExpr($expr->args[0]->value);
        }
        // Extension hash ops may reenter PHP. Aggregate initialization owns
        // each dereferenced input until the call ends, without statement temps.
        $pointers = [];
        foreach ($parts as $part) {
            $value = $this->parseExpr($part);
            $pointers[] = $hash ? 'php::Str(' . $value . '.str())' : '&' . $value;
        }
        $arguments[] = '{' . implode(', ', $pointers) . '}';
        $arguments[] = isset($expr->args[$rawIndex]) ? $this->resolveArg($expr, $rawIndex, self::ARG_TYPE_BOOL) : 'false';
        $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::STR);
        return 'php::fn::' . $name . 'Parts(' . implode(', ', $arguments) . ')';
    }

    private function typeFilterMask(Expr\FuncCall $filter, bool $allowPredicateMetadata = false): ?string
    {
        if (!isset($filter->args[1]) || !$filter->args[1]->value instanceof Node\Scalar\String_) {
            return null;
        }
        $callback = $filter->args[1]->value->value;
        if (str_starts_with($callback, '\\')) {
            $callback = substr($callback, 1);
        }
        $callback = strtolower($callback);
        $metadata = $this->getFuncCallConfig()[$callback] ?? [];
        if (!is_array($metadata)
            || (($metadata['constFold'] ?? null) !== self::FOLD_SSA_TYPE
                && (!$allowPredicateMetadata || !isset($metadata['predicateType'])))
            || !$this->isInternalFunction($callback) || $this->findNativeFunction('\\' . $callback)) {
            return null;
        }
        return $this->predicateMask($metadata);
    }

    private function predicateMask(array $metadata): ?string
    {
        return match ($metadata['predicateType'] ?? $metadata['constFoldExtra'] ?? '') {
            Type::INT => '(1U << IS_LONG)',
            Type::FLOAT => '(1U << IS_DOUBLE)',
            Type::BOOL => '((1U << IS_FALSE) | (1U << IS_TRUE))',
            Type::STR => '(1U << IS_STRING)',
            Type::ARRAY => '(1U << IS_ARRAY)',
            'null' => '(1U << IS_NULL)',
            default => null,
        };
    }

    /** Reuse existing SSA predicate metadata; no callback-name fast-path list. */
    protected function genTypeFilteredValues(string $name, Expr\FuncCall $expr, array $config): string|false
    {
        $filter = $expr->args[0]->value ?? null;
        if ($this->isWasiTarget() || count($expr->args) !== 1 || !$filter instanceof Expr
            || !$this->isContextBuiltinCall($filter, 'array_filter', 2, 2)
            || !$filter->args[1]->value instanceof Node\Scalar\String_
            || !$this->hasOptimizerSafeReflectedArguments('array_filter', $filter, [])
            || $this->detectTypeOfExpr($filter->args[0]->value) !== Type::ARRAY
            || $this->getTypedArrayDefinition($filter->args[0]->value) !== null
            || ($filter->args[0]->value instanceof Expr\Variable
                && !$this->isPureCompositionValue($filter->args[0]->value, Type::ARRAY))) {
            return false;
        }
        $mask = $this->typeFilterMask($filter);
        if ($mask === null) {
            return false;
        }
        $input = $this->binaryArgument($filter->args[0], Type::VAR);
        $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::ARRAY);
        return 'php::fn::filterTypeValues(php::Array(std::move(' . $input . ')), ' . $mask . ', '
            . $this->parseExpr($filter->args[1]->value) . ')';
    }

    protected function genFilteredValues(string $name, Expr\FuncCall $expr, array $config): string|false
    {
        $input = $expr->args[0]->value ?? null;
        if ($input instanceof Expr\PropertyFetch && !$expr->getAttribute('rowBuiltinFallback')
            && $this->rowCall($expr, 'array_values', 1, 1) && $this->canOptimizeRowBuiltins()
            && ($site = $this->arrayPropertySite($input)) !== null) {
            return 'typephp_property_values(' . $site . ', ' . $this->rowBuiltinFallback($expr, Type::ARRAY, true) . ')';
        }
        $typed = $this->genTypeFilteredValues($name, $expr, $config);
        if ($typed !== false) {
            return $typed;
        }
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

    private function isStableStringOperand(Expr $value): bool
    {
        if ($this->context->getMaterializedExpression($value) !== null) {
            return false;
        }
        return $this->isPureCompositionValue($value, Type::STR)
            || ($value instanceof Expr\ClassConstFetch && $value->class instanceof Node\Name
                && !$value->class->isSpecialClassName() && $value->name instanceof Node\Identifier
                && $value->name->name === 'class');
    }

    private function isStableStringSelection(Expr $value): bool
    {
        return $this->context->getMaterializedExpression($value) === null
            && ($this->isStableStringOperand($value)
                || ($value instanceof Expr\Ternary && $value->if !== null
                    && $this->isPureNativeIntegerExpression($value->cond)
                    && $this->isStableStringOperand($value->if)
                    && $this->isStableStringOperand($value->else)));
    }

    protected function genStringToken(string $name, Expr\FuncCall $expr, array $config): string|false
    {
        if ($this->isWasiTarget() || $this->isNanoMode() || !$this->isContextBuiltinCall($expr, $name, 1, 2)
            || !$this->hasOptimizerSafeReflectedArguments($name, $expr, $config)) {
            return false;
        }
        foreach ($expr->args as $arg) {
            if (!$this->isStableStringSelection($arg->value)) {
                return false;
            }
        }
        $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::VAR);
        return 'typephp_strtok(' . $this->builtinResolver($name) . ', ' . $this->parseExprAsValue($expr->args[0]->value)
            . (isset($expr->args[1]) ? ', ' . $this->parseExprAsValue($expr->args[1]->value) : '') . ')';
    }

    // Fold the wire format of fixed scalar fields. Native integer fields
    // need only decimal formatting and can share the normal concat emitter.
    private function serializeScalarArray(Expr\FuncCall $expr): ?string
    {
        if ($this->isWasiTarget() || $this->isNanoMode() || $this->noLiteralStrings
            || !$this->usesNativeScalarStorage(Type::INT) || !$this->isContextBuiltinCall($expr, 'serialize', 1, 1)
            || !($array = $expr->args[0]->value) instanceof Expr\Array_ || count($array->items) > 15
            || $this->context->getMaterializedExpression($array) !== null) {
            return null;
        }
        $parts = [];
        $keys = [];
        $text = 'a:' . count($array->items) . ':{';
        $nextIndex = 0;
        foreach ($array->items as $item) {
            if (!$item || $item->byRef || $item->unpack) {
                return null;
            }
            if ($item->key === null) {
                $text .= serialize($nextIndex++);
            } elseif ($item->key instanceof Node\Scalar\String_ && $this->isExactStringKey($item->key)
                && !isset($keys[$item->key->value])) {
                $keys[$item->key->value] = true;
                $text .= serialize($item->key->value);
            } else {
                return null;
            }
            if ($item->value instanceof Node\Scalar\String_ || $item->value instanceof Node\Scalar\Int_) {
                $text .= serialize($item->value->value);
            } elseif ($this->isPureNativeIntegerExpression($item->value)) {
                $parts[] = new Node\Scalar\String_($text . 'i:');
                $parts[] = $item->value;
                $text = ';';
            } else {
                return null;
            }
        }
        if (!$parts) {
            return null;
        }
        $parts[] = new Node\Scalar\String_($text . '}');
        return $this->tryIntegerConcat($parts);
    }

    protected function genArrayReduction(string $name, Expr\FuncCall $expr, array $config): string|false
    {
        if ($this->isWasiTarget() || $this->isNanoMode() || !$this->usesNativeScalarStorage(Type::INT)
            || !$this->isContextBuiltinCall($expr, $name, 1, 1)) {
            return false;
        }
        $input = $expr->args[0]->value;
        if ($this->context->getMaterializedExpression($input) !== null) {
            return false;
        }
        if ($input instanceof Expr\Variable && $this->isPureCompositionValue($input, Type::ARRAY)
            && $this->getTypedArrayDefinition($input) === null) {
            $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::VAR);
            return 'typephp_array_reduce_int<' . $this->escapeBool($name === 'array_product') . '>('
                . $this->builtinResolver($name) . ', ' . $this->parseExpr($input) . ')';
        }
        if ($name !== 'array_sum' || !$input instanceof Expr\FuncCall || $input->getAttribute('typephpAsync')) {
            return false;
        }
        $operation = match (true) {
            $this->isContextBuiltinCall($input, 'array_slice', 2, 3) => 'slice',
            $this->isContextBuiltinCall($input, 'array_fill_keys', 2, 2) => 'fill_keys',
            $this->isContextBuiltinCall($input, 'array_pad', 3, 3) => 'pad',
            default => null,
        };
        if ($operation === null) {
            return $this->genColumnSum($name, $expr, $config);
        }
        $source = $input->args[0]->value;
        if (!$source instanceof Expr\Variable || !$this->isPureCompositionValue($source, Type::ARRAY)
            || $this->getTypedArrayDefinition($source) !== null
            || $this->context->getMaterializedExpression($source) !== null) {
            return false;
        }
        $bounds = array_slice($input->args, 1);
        foreach ($bounds as $arg) {
            if (!$this->isSimpleIntegerOperand($arg->value) && !$this->isPureNativeIntegerExpression($arg->value)) {
                return false;
            }
        }
        $args = [$this->builtinResolver($name), $this->builtinResolver('array_' . $operation),
            $this->parseExpr($source)];
        foreach ($bounds as $arg) {
            $args[] = $this->parseExpr($arg->value);
        }
        $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::VAR);
        return 'typephp_sum_' . $operation . '(' . implode(', ', $args) . ')';
    }

    protected function genColumnSum(string $name, Expr\FuncCall $expr, array $config): string|false
    {
        $column = $expr->args[0]->value ?? null;
        if ($this->isWasiTarget() || $this->isNanoMode() || !$this->isContextBuiltinCall($expr, $name, 1, 1)
            || !$column instanceof Expr\FuncCall || !$this->isContextBuiltinCall($column, 'array_column', 2, 2)
            || $column->getAttribute('typephpAsync') || $this->context->getMaterializedExpression($column) !== null
            || !$this->hasOptimizerSafeReflectedArguments($name, $expr, $config)
            || !$this->hasOptimizerSafeReflectedArguments('array_column', $column, [])) {
            return false;
        }
        $rows = $column->args[0]->value;
        $key = $column->args[1]->value;
        if (!$this->class && $this->canOptimizeRowBuiltins() && !$expr->getAttribute('rowBuiltinFallback')
            && $key instanceof Node\Scalar\String_ && !$this->noLiteralStrings
            && $this->context->getMaterializedExpression($key) === null
            && ($probe = $this->propertyArrayProbe($rows)) !== null
            && ($cache = $this->localLoopCallCache('php::IntegerPropertyCache')) !== null) {
            $member = $this->loopStringLiteral($this->parseIdentifier($key));
            return '[&](const zval *input, auto fallback) -> php::Var { return input && Z_TYPE_P(input) == IS_ARRAY '
                . '? php::detail::sumColumn(php::Array(input), ' . $member . ', fallback, &' . $cache . ') : fallback(); }('
                . $probe . ', ' . $this->rowBuiltinFallback($expr, Type::VAR, false) . ')';
        }
        if (!$rows instanceof Expr\Variable || !$this->isPureCompositionValue($rows, Type::ARRAY)
            || $this->getTypedArrayDefinition($rows) !== null
            || !($this->isPureCompositionValue($key, Type::STR)
                || ($this->usesNativeScalarStorage(Type::INT) && $this->isNativeIntegerValue($key)))) {
            return false;
        }
        $args = $this->parseExprAsValue($rows) . ', ' . $this->parseExprAsValue($key);
        $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::VAR);
        $cache = !$this->class && $this->isPureCompositionValue($key, Type::STR)
            ? $this->localLoopCallCache('php::IntegerPropertyCache') : null;
        return 'php::detail::sumColumn(' . $args . ', [&] { return php::call(' . $this->getFuncPtr($name)
            . ', php::VarList{php::callArray(' . $this->getFuncPtr('array_column')
            . ', php::BuiltinArgs{{}, php::VarList{' . $args . '}})}); }' . ($cache ? ', &' . $cache : '') . ')';
    }

    /** @param list<string> $params */
    private function isIntegerCallbackExpression(Expr $value, array $params): bool
    {
        if ($value instanceof Expr\Variable) {
            return in_array($value->name, $params, true) || $this->isPureNativeIntegerExpression($value);
        }
        if ($value instanceof Expr\BinaryOp\Mod) {
            return $value->right instanceof Node\Scalar\Int_ && $value->right->value > 0
                && $this->isIntegerCallbackExpression($value->left, $params);
        }
        if ($value instanceof Expr\BinaryOp && in_array($value->getOperatorSigil(),
            ['+', '-', '*', '&', '|', '^', '===', '!==', '==', '!=', '<', '>', '<=', '>='], true)) {
            return $this->isIntegerCallbackExpression($value->left, $params)
                && $this->isIntegerCallbackExpression($value->right, $params);
        }
        return $value instanceof Node\Scalar\Int_;
    }

    /** @return list<string>|null */
    private function untypedCallbackParameters(Expr\ArrowFunction|Expr\Closure $callback, int $arity): ?array
    {
        if ($callback->byRef || $callback->attrGroups || $callback->returnType || count($callback->params) !== $arity) {
            return null;
        }
        $params = [];
        foreach ($callback->params as $param) {
            if ($param->type || $param->byRef || $param->variadic || $param->default || $param->attrGroups
                || !$param->var instanceof Expr\Variable || !is_string($param->var->name)) {
                return null;
            }
            $params[] = $param->var->name;
        }
        return $params;
    }

    private function integerCallbackPlan(Expr\ArrowFunction $arrow, int $arity): ?array
    {
        $params = $this->untypedCallbackParameters($arrow, $arity);
        if ($params === null || !$this->isIntegerCallbackExpression($arrow->expr, $params)) {
            return null;
        }
        return $this->buildNativeLocalClosureCapturePlan($this->collectClosureUses($arrow), $arrow);
    }

    /** Inspect the original return expression without changing the fallback closure's scope. */
    private function rowCallbackExpression(Expr $callback, bool $allowUses = false): ?Expr
    {
        if ((!$callback instanceof Expr\ArrowFunction && !$callback instanceof Expr\Closure)
            || $callback->byRef || $callback->attrGroups || $callback->getAttribute(AsyncLowering::BLOCK)
            || $this->context->getMaterializedExpression($callback) !== null) {
            return null;
        }
        if ($callback instanceof Expr\ArrowFunction) {
            return $callback->expr;
        }
        if (count($callback->stmts) !== 1 || !$callback->stmts[0] instanceof Node\Stmt\Return_
            || (!$allowUses && $callback->uses)) {
            return null;
        }
        return $callback->stmts[0]->expr;
    }

    /**
     * A conventional closure cannot implicitly capture an outer local.
     * Even unused imports may have observable effects at creation time.
     * @param array<string, string> $captures
     */
    private function callbackUsesMatch(Expr\ArrowFunction|Expr\Closure $callback, array $captures): bool
    {
        if ($callback instanceof Expr\ArrowFunction) {
            return true;
        }
        foreach ($callback->uses as $use) {
            if ($use->byRef || !is_string($use->var->name)
                || !isset($captures[$name = $this->escapeVarName($use->var->name)])) {
                return false;
            }
            unset($captures[$name]);
        }
        return !$captures;
    }

    /** Only a capture-free sum or integer comparison can be replayed after a late guard miss. */
    private function propertyCallbackSum(Expr\FuncCall $outer, Expr\FuncCall $call, bool $reduce): ?string
    {
        if (!$this->canOptimizeRowBuiltins() || $outer->getAttribute('rowBuiltinFallback')
            || !$this->rowCall($call, $reduce ? 'array_reduce' : 'array_filter', $reduce ? 3 : 2, $reduce ? 3 : 2)
            || !($body = $this->rowCallbackExpression($callback = $call->args[1]->value)) instanceof Expr\BinaryOp
            || ($names = $this->untypedCallbackParameters($callback, $reduce ? 2 : 1)) === null
            || !$body->left instanceof Expr\Variable) {
            return null;
        }
        if ($body->left->name !== $names[0]) {
            return null;
        }
        if ($reduce) {
            if (!$body instanceof Expr\BinaryOp\Plus || !$body->right instanceof Expr\Variable
                || $body->right->name !== $names[1] || $names[0] === $names[1]
                || !$this->isNativeIntegerValue($call->args[2]->value)) {
                return null;
            }
            $args = $this->parseIdentifier($call->args[2]->value);
        } else {
            if (!$body->right instanceof Node\Scalar\Int_ || !$this->isNativeIntegerValue($body->right)
                || !in_array($body->getOperatorSigil(), ['<', '<=', '>', '>=', '==', '!='], true)) {
                return null;
            }
            $args = '0, [](php::Int value) { return value ' . $body->getOperatorSigil() . ' '
                . $this->parseIdentifier($body->right) . '; }';
        }
        $probe = $this->propertyArrayProbe($call->args[0]->value);
        return $probe === null ? null : '[](TypePhpIntegerTerm sum, auto miss) { return sum.valid ? php::Var(sum.value) : miss(); }('
            . 'typephp_array_sum_term(' . $probe . ', ' . $args . '), ' . $this->rowBuiltinFallback($outer, Type::VAR, false) . ')';
    }

    protected function genIntegerArrayReduce(string $name, Expr\FuncCall $expr, array $config): string|false
    {
        if (!$this->rowCall($expr, $name, 3, 3) || !$this->hasOptimizerSafeReflectedArguments($name, $expr, $config)) {
            return false;
        }
        if (($sum = $this->propertyCallbackSum($expr, $expr, true)) !== null) {
            return $sum;
        }
        if ($this->debug || $this->isWasiTarget() || $this->isNanoMode() || !$this->usesNativeScalarStorage(Type::INT)
            || !($source = $expr->args[0]->value) instanceof Expr\Variable
            || !$this->isPureCompositionValue($source, Type::ARRAY) || $this->getTypedArrayDefinition($source) !== null
            || $this->context->getMaterializedExpression($source) !== null
            || ($body = $this->rowCallbackExpression($callback = $expr->args[1]->value, allowUses: true)) === null
            || !$this->isNativeIntegerValue($expr->args[2]->value)) {
            return false;
        }
        $plan = $callback instanceof Expr\ArrowFunction ? $this->integerCallbackPlan($callback, 2) : null;
        $lookup = $plan === null ? $this->lookupReducer($callback, $body) : null;
        $captures = [];
        if ($plan === null && !$lookup && ($step = $this->rowReducerStep($callback, $body, $captures)) === null) {
            return false;
        }
        $input = $this->parseExprAsValue($source);
        $initial = $this->parseExprAsValue($expr->args[2]->value);
        $reducer = $plan === null ? null : $this->genLocalLambda($callback, $plan);
        $fallback = '[&] { return php::call(' . $this->getFuncPtr($name)
            . ', php::BuiltinArgs{{}, php::VarList{' . $input . ', ' . $this->parseExprAsValue($callback)
            . ', ' . $initial . '}}); }';
        $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::VAR);
        if ($reducer !== null) {
            return 'php::detail::reduceIntegers(' . $input . ', ' . $initial . ', ' . $reducer . ', ' . $fallback . ')';
        }
        if ($lookup) {
            [$keyType, $map, $missing] = $lookup;
            return '[](const php::Array &keys, const php::Array &table, php::Int total, auto fallback) -> php::Var { '
                . 'if (!typephp_try_sum_lookups<' . $keyType . '>(keys, table, ' . $missing . ', total)) return fallback(); '
                . 'return php::Var(total); }(' . $input . ', ' . $map . ', ' . $initial . ', ' . $fallback . ')';
        }
        // The accumulator is private until the last row succeeds. No callback,
        // conversion or diagnostic may run before a replay from the original seed.
        return '[' . $this->callbackBindings($captures) . '](const php::Array &source, php::Int total, auto fallback) -> php::Var { '
            . 'if (EG(exception) || !source.isArray()) return fallback(); '
            . 'auto reduceRow = [' . ($captures ? '&' : '') . '](const zval *row, php::Int &carry) -> int { '
            . 'if (Z_TYPE_P(row) != IS_ARRAY) return -1; ' . $step . 'return 0; }; '
            . 'zval *item; ZEND_HASH_FOREACH_VAL(source.array(), item) { '
            . 'if (UNEXPECTED(reduceRow(item, total) < 0)) return fallback(); '
            . '} ZEND_HASH_FOREACH_END(); return php::Var(total); }(' . $input . ', ' . $initial . ', ' . $fallback . ')';
    }

    /** @return array{string, string, string}|null Expected key type, captured array and missing value. */
    private function lookupReducer(Expr\ArrowFunction|Expr\Closure $callback, Expr $body): ?array
    {
        if ($this->bigintTypes || $this->decimalTypes || count($callback->params) !== 2
            || !$callback->returnType instanceof Node\Identifier || $callback->returnType->toLowerString() !== 'int'
            || !$body instanceof Expr\BinaryOp\Plus || !$body->left instanceof Expr\Variable
            || !$body->right instanceof Expr\BinaryOp\Coalesce
            || !($read = $body->right->left) instanceof Expr\ArrayDimFetch
            || !$read->var instanceof Expr\Variable || !$read->dim instanceof Expr\Variable
            || !$body->right->right instanceof Node\Scalar\Int_ || !$this->isNativeIntegerValue($body->right->right)
            || !$this->isPureCompositionValue($read->var, Type::ARRAY) || $this->getTypedArrayDefinition($read->var)
            || $this->context->getMaterializedExpression($read->var) !== null) {
            return null;
        }
        foreach ($callback->params as $i => $param) {
            if ($param->byRef || $param->variadic || $param->default || $param->attrGroups
                || !$param->var instanceof Expr\Variable || !is_string($param->var->name)
                || !$param->type instanceof Node\Identifier || $param->var->name === $read->var->name
                || $param->var->name !== ($i ? $read->dim->name : $body->left->name)) {
                return null;
            }
        }
        $map = $this->parseIdentifier($read->var);
        $key = $callback->params[1]->type->toLowerString();
        if ($callback->params[0]->type->toLowerString() !== 'int' || !in_array($key, ['int', 'string'], true)
            || !$this->callbackUsesMatch($callback, [$map => true])) {
            return null;
        }
        return [$key === 'int' ? 'IS_LONG' : 'IS_STRING', $map, $this->parseIdentifier($body->right->right)];
    }

    /** @param array<string, string> $captures */
    private function rowReducerStep(Expr\ArrowFunction|Expr\Closure $callback, Expr $body, array &$captures): ?string
    {
        if ($this->noLiteralStrings || $this->bigintTypes || $this->decimalTypes
            || count($callback->params) !== 2
            || ($callback->returnType && (!$callback->returnType instanceof Node\Identifier
                || !in_array($callback->returnType->toLowerString(), ['int', 'mixed'], true)))) {
            return null;
        }
        foreach ($callback->params as $index => $param) {
            if ($param->byRef || $param->variadic || $param->default || $param->attrGroups
                || !$param->var instanceof Expr\Variable || !is_string($param->var->name)
                || ($param->type && (!$param->type instanceof Node\Identifier
                    || !in_array($param->type->toLowerString(), [$index ? 'array' : 'int', 'mixed'], true)))) {
                return null;
            }
        }
        $steps = [];
        $inputs = [$callback->params[1]->var->name => 'row'];
        $carry = $callback->params[0]->var->name;
        $result = $this->callbackIntegerTerm($body, $inputs, $steps, $carry, captures: $captures);
        // A comparison bound or search needle named like the accumulator
        // refers to this invocation's carry, even if an outer local exists.
        if ($result === null || !$steps || isset($captures[$this->escapeVarName($carry)])
            || !$this->callbackUsesMatch($callback, $captures)) {
            return null;
        }
        return implode('', $steps) . 'carry = ' . $result . '; ';
    }

    /** @param list<string> $steps Guarded reads and arithmetic in evaluation order. */
    private function callbackIntegerTerm(
        Expr $expr, array $inputs, array &$steps, ?string $carry = null, int $depth = 0,
        ?array &$captures = null,
    ): ?string {
        if ($depth > 5 || $this->context->getMaterializedExpression($expr) !== null) {
            return null;
        }
        $miss = $carry === null ? 'false' : '-1';
        if ($carry !== null && $expr instanceof Expr\Variable && $expr->name === $carry) {
            return 'carry';
        }
        if ($expr instanceof Expr\Variable && (!is_string($expr->name) || !isset($inputs[$expr->name]))) {
            return $this->callbackCapture($expr, Type::INT, $inputs, null, $captures);
        }
        if ($expr instanceof Node\Scalar\Int_ && $this->isNativeIntegerValue($expr)) {
            return $this->parseIdentifier($expr);
        }
        if ($carry !== null && $expr instanceof Expr\Ternary && $expr->if !== null) {
            $yes = $no = [];
            if (($test = $this->filterRowCondition($expr->cond, $inputs, false, captures: $captures)) === null
                || ($a = $this->callbackIntegerTerm($expr->if, $inputs, $yes, $carry, $depth + 1, $captures)) === null
                || ($b = $this->callbackIntegerTerm($expr->else, $inputs, $no, $carry, $depth + 1, $captures)) === null) {
                return null;
            }
            // Keep all probes and overflow checks inside the selected arm.
            $choice = $this->genTmpVarName();
            $steps[] = 'php::Int ' . $choice . '; { bool match; ' . $test
                . 'if (match) { ' . implode('', $yes) . $choice . ' = ' . $a . '; } '
                . 'else { ' . implode('', $no) . $choice . ' = ' . $b . '; } } ';
            return $choice;
        }
        if ($expr instanceof Expr\BinaryOp && in_array($expr->getOperatorSigil(), ['+', '-', '*'], true)) {
            $op = $expr->getOperatorSigil();
            [$left, $right] = [$expr->left, $expr->right];
        } elseif (($min = $this->rowCall($expr, 'min', 2, 2)) || $this->rowCall($expr, 'max', 2, 2)) {
            $op = $min ? 'min' : 'max';
            [$left, $right] = [$expr->args[0]->value, $expr->args[1]->value];
        } elseif (($name = $this->callbackIntegerBuiltin($expr)) !== null) {
            $reads = '';
            $number = $this->callbackIntegerCall($expr, $name, $inputs, null, $miss, $reads, $captures);
            if ($number !== null) {
                $steps[] = $reads;
            }
            return $number;
        } else {
            $length = $this->rowCall($expr, 'strlen', 1, 1);
            if ($length && $expr->args[0]->value instanceof Expr\FuncCall) {
                $plan = $this->callbackStringChain($expr->args[0]->value, $inputs, null, $miss, 'strlen');
                if ($plan === null) {
                    return null;
                }
                $steps[] = $plan[0];
                return $plan[1];
            }
            $default = null;
            if ($expr instanceof Expr\BinaryOp\Coalesce) {
                $default = $expr->right instanceof Node\Scalar\Int_ && $this->isNativeIntegerValue($expr->right)
                    ? $this->parseIdentifier($expr->right)
                    : $this->callbackCapture($expr->right, Type::INT, $inputs, null, $captures);
                if ($default === null) {
                    return null;
                }
            }
            $field = $length ? $expr->args[0]->value : ($default !== null ? $expr->left : $expr);
            $reads = '';
            if (($probe = $this->callbackReadProbe($field, $inputs, $carry === null, $captures, $reads, $miss)) === null) {
                return null;
            }
            $slot = 'field' . count($steps);
            $type = $length ? 'IS_STRING' : 'IS_LONG';
            $guard = 'Z_TYPE_P(' . $slot . ') != ' . $type;
            if ($default !== null) {
                $guard = '(Z_TYPE_P(' . $slot . ') > IS_NULL && ' . $guard . ')';
            }
            $steps[] = $reads . 'const auto *' . $slot . ' = ' . $probe . '; if (!' . $slot . ' || ' . $guard
                . ') return ' . $miss . '; ';
            if ($length) {
                return 'static_cast<php::Int>(Z_STRLEN_P(' . $slot . '))';
            }
            $number = 'Z_LVAL_P(' . $slot . ')';
            return $default !== null ? '(Z_TYPE_P(' . $slot . ') <= IS_NULL ? ' . $default
                . ' : ' . $number . ')' : $number;
        }
        if (($a = $this->callbackIntegerTerm($left, $inputs, $steps, $carry, $depth + 1, $captures)) === null
            || ($b = $this->callbackIntegerTerm($right, $inputs, $steps, $carry, $depth + 1, $captures)) === null) {
            return null;
        }
        if ($op === 'min' || $op === 'max') {
            $tmp = 'number' . count($steps);
            $steps[] = 'php::Int ' . $tmp . ' = (std::' . $op . '<php::Int>)(' . $a . ', ' . $b . '); ';
            return $tmp;
        }
        return $this->checkedIntegerTerm($op, $a, $b, $steps, $miss);
    }

    /** @param array<string, string>|null $captures Outer CV names mapped to private C++ snapshot names. */
    private function callbackCapture(
        Expr $value, string $type, array $inputs, ?string $keyParam, ?array &$captures,
    ): ?string {
        if ($captures === null || !$value instanceof Expr\Variable || !is_string($value->name)
            || isset($inputs[$value->name]) || $value->name === $keyParam
            || $this->context->getMaterializedExpression($value) !== null
            || !$this->isPureCompositionValue($value, $type)) {
            return null;
        }
        $local = $this->escapeVarName($value->name);
        return $captures[$local] ??= $this->genTmpVarName() . '_capture';
    }

    /** Bind by value before declaring loop locals that may shadow PHP names.
     * @param array<string, string> $captures
     */
    private function callbackBindings(array $captures): string
    {
        $bindings = [];
        foreach ($captures as $local => $snapshot) {
            $bindings[] = $snapshot . ' = ' . $local;
        }
        return implode(', ', $bindings);
    }

    private function callbackSubject(Expr $input, array $inputs, ?string $keyParam, string &$reads): ?string
    {
        if ($keyParam !== null && $input instanceof Expr\Variable && $input->name === $keyParam
            && $this->context->getMaterializedExpression($input) === null) {
            return 'offset';
        }
        return $this->filterOperand($input, $reads, callbackInputs: $inputs);
    }

    /** Ordinary strlen expressions use the existing field and string-chain writers. */
    private function callbackIntegerBuiltin(Expr $expr): ?string
    {
        if (!$expr instanceof Expr\FuncCall || !$expr->name instanceof Node\Name) {
            return null;
        }
        $name = $this->resolveStaticFunctionCallTarget($expr->name)['lower'];
        $arity = match ($name) {
            'count', 'sizeof', 'strlen', 'array_sum', 'array_product', 'min', 'max' => 1,
            'strcmp', 'strcasecmp', 'substr_count' => 2,
            default => null,
        };
        if ($arity === null || !$this->rowCall($expr, $name, $arity, $arity)) {
            return null;
        }
        if ($name !== 'strlen') {
            return $name;
        }
        $value = $expr->args[0]->value;
        if ($this->rowCall($value, 'str_replace', 3, 3) || $this->isCallbackJoin($value)) {
            return $name;
        }
        $read = $value instanceof Expr\BinaryOp\Coalesce ? $value->left : $value;
        return $read instanceof Expr\ArrayDimFetch && $read->var instanceof Expr\FuncCall
            && $this->rowCall($read->var, 'explode', 2, 3) ? $name : null;
    }

    /** @return array{string, bool}|null Borrowed slot and whether null denotes an empty array. */
    private function callbackArrayOperand(Expr $value, array $inputs, string $miss, string &$reads): ?array
    {
        $optional = $value instanceof Expr\BinaryOp\Coalesce;
        if ($optional) {
            if (!$value->right instanceof Expr\Array_ || $value->right->items
                || $this->context->getMaterializedExpression($value) !== null
                || $this->context->getMaterializedExpression($value->right) !== null) {
                return null;
            }
            $value = $value->left;
        }
        $probe = $inputs[spl_object_id($value)] ?? $this->callbackFieldProbe($value, $inputs, true);
        if ($probe === null) {
            return null;
        }
        $slot = $this->genTmpVarName();
        $guard = 'Z_TYPE_P(' . $slot . ') != IS_ARRAY';
        if ($optional) {
            $guard = '(Z_TYPE_P(' . $slot . ') > IS_NULL && ' . $guard . ')';
        }
        $reads .= 'const auto *' . $slot . ' = ' . $probe . '; '
            . 'if (UNEXPECTED(!' . $slot . ' || ' . $guard . ')) return ' . $miss . '; ';
        return [$slot, $optional];
    }

    private function callbackArrayReduction(
        string $name, Expr $arg, array $inputs, string $miss, string &$reads,
    ): ?string {
        [$source, $loop, $emptyResult] = $this->integerReductionPlan($name, $arg, $miss);
        $guard = '';
        if (($operand = $this->callbackArrayOperand($source, $inputs, $miss, $guard)) === null) {
            return null;
        }
        [$slot, $optional] = $operand;
        $result = $this->genTmpVarName();
        // A missing optional list is empty. Let PHP raise ValueError for min/max.
        if ($optional) {
            $empty = $emptyResult === null ? 'return ' . $miss : $result . ' = ' . $emptyResult;
            $guard .= 'if (Z_TYPE_P(' . $slot . ') <= IS_NULL) { ' . $empty . '; } else { ';
        }
        $reads .= 'php::Int ' . $result . '; { ' . $guard . 'auto *table = Z_ARRVAL_P(' . $slot . '); '
            . $loop . $result . ' = total; ' . ($optional ? '} ' : '') . '} ';
        return $result;
    }

    /** @param array<string, string>|null $captures */
    private function callbackIntegerCall(
        Expr\FuncCall $call, string $name, array $inputs, ?string $keyParam, string $miss, string &$reads,
        ?array &$captures,
    ): ?string {
        $input = $call->args[0]->value;
        if (($name === 'count' || $name === 'sizeof') && ($plan = $this->callbackMergePlan($input)) !== null) {
            return $this->callbackMergeCount($plan, $inputs, $keyParam, $miss, $reads, $captures);
        }
        if (($name === 'count' || $name === 'sizeof') && ($plan = $this->callbackArrayTransform($input)) !== null) {
            return $this->callbackTransformCount($input, $plan[1], $inputs, $miss, $reads);
        }
        if (($name === 'count' || $name === 'sizeof') && $input instanceof Expr\FuncCall) {
            if ($this->rowCall($input, 'array_combine', 2, 2)) {
                return $this->callbackCombine($input, $inputs, $keyParam, $miss, $reads, $captures, true);
            }
            if (($plan = $this->callbackSizedArray($input, $inputs, $miss, $reads, true)) !== null) {
                return $this->callbackSizedCount($plan);
            }
        }
        if (in_array($name, ['count', 'sizeof', 'array_sum', 'array_product'], true)
            && $this->rowCall($input, 'array_slice', 2, 4)) {
            return $this->callbackSliceNumber($input, $name, $inputs, $keyParam, $miss, $reads, $captures);
        }
        if (in_array($name, ['array_sum', 'array_product', 'min', 'max'], true)) {
            return $this->callbackArrayReduction($name, $input, $inputs, $miss, $reads);
        }
        if ($name === 'strlen') {
            if ($this->isCallbackJoin($input)) {
                return $this->callbackJoinLength($input, $inputs, $keyParam, $miss, $reads, $captures);
            }
            if ($input instanceof Expr\FuncCall) {
                $args = $this->callbackReplacementArguments($input, $inputs, $keyParam, $miss, $reads, $captures);
                return $args === null ? null : 'typephp_replace_length(' . $args . ')';
            }
            return $this->callbackSplitLength($call, $inputs, $keyParam, $miss, $reads);
        }
        if ($name === 'strcmp' || $name === 'strcasecmp' || $name === 'substr_count') {
            $needle = $call->args[1]->value;
            if (($name === 'substr_count' && $needle instanceof Node\Scalar\String_ && $needle->value === '')
                || ($pair = $this->callbackStringReads($call, $inputs, $keyParam, $miss, $captures)) === null) {
                return null;
            }
            // Scope the two string pointers so both sides of a comparison can use the same names.
            $number = $this->genTmpVarName();
            $reads .= 'php::Int ' . $number . '; { ' . $pair;
            if ($name === 'substr_count') {
                // PHPX requires a nonempty needle. Replay to raise PHP's ValueError.
                $reads .= 'if (UNEXPECTED(ZSTR_LEN(t) == 0)) return ' . $miss . '; ';
                $result = 'php::detail::countSubstring(s, php::Str(t))';
            } else {
                $result = $this->rowStringPairResult($name);
            }
            $reads .= $number . ' = ' . $result . '; } ';
            return $number;
        }
        if ($input instanceof Expr\FuncCall && ($spec = $this->literalSplitSpec($input)) !== null) {
            if (($slot = $this->callbackSplitSource($input, $inputs, $keyParam, $miss, $reads)) === null) {
                return null;
            }
            [$sep, $limit] = $spec;
            return 'php::fn::explodeCount(' . $this->parseIdentifier($sep) . ', php::Str(Z_STR_P(' . $slot . '))'
                . ($limit === null ? '' : ', ' . $limit) . ')';
        }
        // Calling Countable here could make a later replay observable.
        if (($operand = $this->callbackArrayOperand($input, $inputs, $miss, $reads)) === null) {
            return null;
        }
        return $this->callbackArraySize(...$operand);
    }

    private function callbackArraySize(string $slot, bool $optional): string
    {
        $count = 'static_cast<php::Int>(zend_array_count(Z_ARRVAL_P(' . $slot . ')))';
        return $optional ? '(Z_TYPE_P(' . $slot . ') <= IS_NULL ? 0 : ' . $count . ')' : $count;
    }

    /**
     * Check bucket presence, including null values. Zend symtables normalize
     * numeric string keys and preserve strings with leading zeroes.
     * @param array<string, string>|null $captures
     * @return array{string, string}|null
     */
    private function callbackKeyExists(
        Expr\FuncCall $call, array $inputs, ?string $keyParam, string $miss, ?array &$captures,
    ): ?array {
        [$key, $array] = [$call->args[0]->value, $call->args[1]->value];
        if ($this->context->getMaterializedExpression($key) !== null) {
            return null;
        }
        $reads = '';
        $index = $text = $slot = null;
        if ($key instanceof Node\Scalar\Int_ && $this->isNativeIntegerValue($key)) {
            $index = $this->parseIdentifier($key);
        } elseif ($key instanceof Node\Scalar\String_) {
            $text = '(' . $this->getLiteralString($key->value) . ').str()';
        } elseif (($slot = $this->callbackSubject($key, $inputs, $keyParam, $reads)) !== null) {
            // Conversions and their diagnostics belong to the original call.
            $reads .= 'if (UNEXPECTED(!' . $slot . ' || (Z_TYPE_P(' . $slot . ') != IS_LONG && Z_TYPE_P('
                . $slot . ') != IS_STRING))) return ' . $miss . '; ';
            $index = 'Z_LVAL_P(' . $slot . ')';
            $text = 'Z_STR_P(' . $slot . ')';
        } elseif (($index = $this->callbackCapture($key, Type::INT, $inputs, $keyParam, $captures)) === null) {
            if (($str = $this->callbackCapture($key, Type::STR, $inputs, $keyParam, $captures)) === null) {
                return null;
            }
            $reads .= 'if (UNEXPECTED(!' . $str . '.isString())) return ' . $miss . '; ';
            $text = $str . '.str()';
        }

        $guard = '';
        if (($operand = $this->callbackArrayOperand($array, $inputs, $miss, $reads)) !== null) {
            [$base, $optional] = $operand;
            $table = 'Z_ARRVAL_P(' . $base . ')';
            if ($optional) {
                $guard = 'Z_TYPE_P(' . $base . ') == IS_ARRAY && ';
            }
        } elseif ($array instanceof Expr\Variable && $this->getTypedArrayDefinition($array) === null
            && ($captured = $this->callbackCapture($array, Type::ARRAY, $inputs, $keyParam, $captures)) !== null) {
            $reads .= 'if (UNEXPECTED(!' . $captured . '.isArray())) return ' . $miss . '; ';
            $table = $captured . '.array()';
        } else {
            return null;
        }
        $numeric = 'zend_hash_index_exists(' . $table . ', static_cast<zend_ulong>(' . $index . '))';
        $string = 'zend_symtable_exists(' . $table . ', ' . $text . ')';
        $test = $slot === null ? ($index === null ? $string : $numeric)
            : '(Z_TYPE_P(' . $slot . ') == IS_LONG ? ' . $numeric . ' : ' . $string . ')';
        return [$reads, $guard . $test];
    }

    /**
     * Keep the input alive through the last byte comparison. A failed read or
     * a non-string argument needs the ordinary callback, even for an empty needle.
     * @return array{string, string}|null Guarded reads and a scalar result.
     */
    private function callbackStringChain(
        Expr\FuncCall $source, array $inputs, ?string $keyParam, string $miss, string $test, ?Expr $needle = null,
    ): ?array {
        $length = $test === 'strlen';
        if ((!$length && (!$needle instanceof Node\Scalar\String_
            || $this->context->getMaterializedExpression($needle) !== null))
            || ($plan = $this->stringChainPlan($source, $length)) === null) {
            return null;
        }
        [$input, $steps, $case] = $plan;
        $reads = '';
        if (($slot = $this->callbackSubject($input, $inputs, $keyParam, $reads)) === null) {
            return null;
        }
        $result = $length ? 'return static_cast<php::Int>(span.length);' : $this->stringSpanPredicate($test, $case, $needle);
        if ($result === null) {
            return null;
        }
        $reads .= 'if (UNEXPECTED(!' . $slot . ' || Z_TYPE_P(' . $slot . ') != IS_STRING)) return ' . $miss . '; ';
        // Scope the span locally so both sides of a comparison can use it.
        return [$reads, '[&](php::detail::StringSpan span) { ' . $steps . $result
            . ' }({Z_STRVAL_P(' . $slot . '), Z_STRLEN_P(' . $slot . ')})'];
    }

    /** @param array<string, string>|null $captures */
    private function callbackIntegerComparison(
        Expr\BinaryOp $expr, array $inputs, ?string $keyParam, string $miss, ?array &$captures,
    ): ?string {
        $op = match ($expr->getOperatorSigil()) {
            '===', '==' => '==',
            '!==', '!=' => '!=',
            '<', '<=', '>', '>=' => $expr->getOperatorSigil(),
            default => null,
        };
        if ($op === null) {
            return null;
        }
        $reads = '';
        $terms = [];
        foreach ([$expr->left, $expr->right] as $side) {
            if (($name = $this->callbackIntegerBuiltin($side)) !== null) {
                $number = $this->callbackIntegerCall($side, $name, $inputs, $keyParam, $miss, $reads, $captures);
                if ($number === null) {
                    return null;
                }
                $terms[] = $number;
            } elseif ($this->rowCall($side, 'strlen', 1, 1)) {
                if ($side->args[0]->value instanceof Expr\FuncCall) {
                    $plan = $this->callbackStringChain($side->args[0]->value, $inputs, $keyParam, $miss, 'strlen');
                    if ($plan === null) {
                        return null;
                    }
                    $reads .= $plan[0];
                    $terms[] = $plan[1];
                    continue;
                }
                $slot = $this->callbackSubject($side->args[0]->value, $inputs, $keyParam, $reads);
                if ($slot === null) {
                    return null;
                }
                $reads .= 'if (UNEXPECTED(!' . $slot . ' || Z_TYPE_P(' . $slot . ') != IS_STRING)) return ' . $miss . '; ';
                // PHP compares signed integers, even when the bound is negative.
                $terms[] = 'static_cast<php::Int>(Z_STRLEN_P(' . $slot . '))';
            } elseif ($side instanceof Node\Scalar\Int_ && $this->isNativeIntegerValue($side)) {
                $terms[] = $this->parseIdentifier($side);
            } elseif (($bound = $this->callbackCapture($side, Type::INT, $inputs, $keyParam, $captures)) !== null) {
                $terms[] = $bound;
            } else {
                return null;
            }
        }
        return '{ ' . $reads . 'match = ' . $terms[0] . ' ' . $op . ' ' . $terms[1] . '; } ';
    }

    /**
     * @param array<string, string>|null $captures
     * @return array{string, string}|null Guarded reads and a boolean expression.
     */
    private function callbackMembership(
        Expr\FuncCall $call, array $inputs, ?string $keyParam, string $miss, ?array &$captures,
    ): ?array {
        [$needle, $source] = [$call->args[0]->value, $call->args[1]->value];
        // Literal lists have a separate comparison path with no array allocation.
        if ($source instanceof Expr\Array_ || ($scan = $this->packedMembershipPredicate($call)) === null) {
            return null;
        }
        $reads = '';
        $slot = $this->callbackSubject($needle, $inputs, $keyParam, $reads);
        if ($slot === null && ($needle instanceof Node\Scalar\Int_ || $needle instanceof Node\Scalar\String_)) {
            $slot = $this->filterLiteral($needle, $reads);
        }
        if ($slot === null) {
            return null;
        }
        $empty = '';
        if (($operand = $this->callbackArrayOperand($source, $inputs, $miss, $reads)) !== null) {
            [$values, $optional] = $operand;
            if ($optional) {
                // Even an empty list must evaluate the needle and report missing fields.
                $reads .= 'if (UNEXPECTED(!' . $slot . ' || ' . $slot . ' == php::undef())) return ' . $miss . '; ';
                $empty = 'Z_TYPE_P(' . $values . ') <= IS_NULL ? 0 : ';
            }
        } elseif ($source instanceof Expr\Variable && $this->getTypedArrayDefinition($source) === null
            && ($captured = $this->callbackCapture($source, Type::ARRAY, $inputs, $keyParam, $captures)) !== null) {
            $values = $captured . '.const_ptr()';
        } else {
            return null;
        }
        $hit = $this->genTmpVarName();
        $reads .= 'const int ' . $hit . ' = ' . $empty . $scan . '(' . $slot . ', ' . $values . '); '
            . 'if (UNEXPECTED(' . $hit . ' < 0)) return ' . $miss . '; ';
        return [$reads, $hit . ' != 0'];
    }

    /**
     * @param array<string, string>|null $captures
     * @return array{string, string}|null Guarded reads and a boolean expression.
     */
    private function callbackPredicate(
        Expr\FuncCall $call, array $inputs, ?string $keyParam, string $miss, ?array &$captures,
    ): ?array {
        if ($this->rowCall($call, 'array_key_exists', 2, 2) || $this->rowCall($call, 'key_exists', 2, 2)) {
            return $this->callbackKeyExists($call, $inputs, $keyParam, $miss, $captures);
        }
        if ($this->rowCall($call, 'in_array', 2, 3)) {
            return $this->callbackMembership($call, $inputs, $keyParam, $miss, $captures);
        }
        $check = $this->rowTypeCheck($call);
        if ($check === null && (!$call->name instanceof Node\Name
            || !in_array($name = $call->name->toLowerString(), ['str_starts_with', 'str_ends_with', 'str_contains'], true)
            || !$this->rowCall($call, $name, 2, 2))) {
            return null;
        }
        if ($check === null) {
            return $this->callbackStringTest($call, $name, $inputs, $keyParam, $miss, $captures);
        }
        $reads = '';
        if (($slot = $this->callbackSubject($call->args[0]->value, $inputs, $keyParam, $reads)) === null) {
            return null;
        }
        // Only ?? can replace a missing field. Even is_null needs its diagnostic.
        if ($reads !== '') {
            $reads .= 'if (UNEXPECTED(!' . $slot . ' || ' . $slot . ' == php::undef())) return ' . $miss . '; ';
        }
        return [$reads, $this->slotTypeTest($check[1], $slot)];
    }

    /** @return array{string, string}|null Guarded string reads and a boolean expression. */
    private function callbackStringTest(
        Expr\FuncCall $call, string $test, array $inputs, ?string $keyParam, string $miss, ?array &$captures,
    ): ?array {
        $source = $call->args[0]->value;
        $search = $call->args[1]->value;
        if ($source instanceof Expr\FuncCall) {
            return $this->callbackStringChain($source, $inputs, $keyParam, $miss, $test, $search);
        }
        $reads = $this->callbackStringReads($call, $inputs, $keyParam, $miss, $captures);
        return $reads === null ? null : [$reads, $this->rowStringPairResult($test)];
    }

    /** @param array<string, string>|null $captures */
    private function callbackStringArgument(
        Expr $value, array $inputs, ?string $keyParam, string $miss, string &$reads, ?array &$captures,
    ): ?string {
        if ($this->context->getMaterializedExpression($value) !== null) {
            return null;
        }
        if ($value instanceof Node\Scalar\String_) {
            return $this->getLiteralString($value->value);
        }
        if (($capture = $this->callbackCapture($value, Type::STR, $inputs, $keyParam, $captures)) !== null) {
            $reads .= 'if (UNEXPECTED(!' . $capture . '.isString())) return ' . $miss . '; ';
            return $capture;
        }
        if (($slot = $this->callbackSubject($value, $inputs, $keyParam, $reads)) === null) {
            return null;
        }
        $reads .= 'if (UNEXPECTED(!' . $slot . ' || Z_TYPE_P(' . $slot . ') != IS_STRING)) return ' . $miss . '; ';
        return 'php::Str(Z_STR_P(' . $slot . '))';
    }

    private function isCallbackJoin(Expr $value): bool
    {
        return $this->rowCall($value, 'implode', 1, 2) || $this->rowCall($value, 'join', 1, 2);
    }

    /** @return array{string, string, bool}|null Guarded reads, array slot and optional empty array. */
    private function callbackJoinArguments(
        Expr\FuncCall $call, array $inputs, ?string $keyParam, string $miss, ?array &$captures,
    ): ?array {
        $reads = '';
        $args = $call->args;
        $glue = isset($args[1])
            ? $this->callbackStringArgument($args[0]->value, $inputs, $keyParam, $miss, $reads, $captures)
            : 'php::empty_string';
        if ($glue === null
            || ($pieces = $this->callbackArrayOperand(($args[1] ?? $args[0])->value, $inputs, $miss, $reads)) === null) {
            return null;
        }
        return [$reads . 'const auto &glue = ' . $glue . '; ', $pieces[0], $pieces[1]];
    }

    /** Only strings and integers can be measured here without invoking conversion hooks. */
    private function callbackJoinLength(
        Expr\FuncCall $call, array $inputs, ?string $keyParam, string $miss, string &$reads, ?array &$captures,
    ): ?string {
        if (($plan = $this->callbackJoinArguments($call, $inputs, $keyParam, $miss, $captures)) === null) {
            return null;
        }
        [$guard, $slot, $optional] = $plan;
        $number = $this->genTmpVarName();
        $reads .= 'php::Int ' . $number . ' = 0; { ' . $guard
            . ($optional ? 'if (Z_TYPE_P(' . $slot . ') == IS_ARRAY) { ' : '')
            . 'size_t length = 0, separator = 0; zval *piece; ZEND_HASH_FOREACH_VAL(Z_ARRVAL_P(' . $slot . '), piece) { '
            . 'size_t bytes; if (Z_TYPE_P(piece) == IS_STRING) { bytes = Z_STRLEN_P(piece); } '
            . 'else if (Z_TYPE_P(piece) == IS_LONG) { bytes = php::detail::ConcatPart(Z_LVAL_P(piece)).length; } '
            . 'else return ' . $miss . '; '
            . 'if (UNEXPECTED(separator > ZSTR_MAX_LEN - length || bytes > ZSTR_MAX_LEN - length - separator)) '
            . 'return ' . $miss . '; length += separator + bytes; separator = glue.length(); } ZEND_HASH_FOREACH_END(); '
            . $number . ' = static_cast<php::Int>(length); ' . ($optional ? '} ' : '') . '} ';
        return $number;
    }

    /** Validate every element before php_implode so a later guard miss cannot repeat a conversion. */
    private function mapJoin(Expr\FuncCall $call, array $inputs, array &$captures): ?string
    {
        if (($plan = $this->callbackJoinArguments($call, $inputs, null, 'false', $captures)) === null) {
            return null;
        }
        [$guard, $slot, $optional] = $plan;
        return '{ ' . $guard
            . ($optional ? 'if (Z_TYPE_P(' . $slot . ') <= IS_NULL) { ZVAL_EMPTY_STRING(result); } else { ' : '')
            . 'auto *pieces = Z_ARRVAL_P(' . $slot . '); zval *piece; ZEND_HASH_FOREACH_VAL(pieces, piece) { '
            . 'if (UNEXPECTED(Z_TYPE_P(piece) != IS_STRING && Z_TYPE_P(piece) != IS_LONG)) return false; '
            . '} ZEND_HASH_FOREACH_END(); php_implode(glue.str(), pieces, result); ' . ($optional ? '} ' : '') . '} ';
    }

    /**
     * Check the three str_replace arguments in order before using either scalar helper.
     * Array subjects, array replacements and coercions require the ordinary callback.
     * @param array<string, string>|null $captures
     */
    private function callbackReplacementArguments(
        Expr\FuncCall $call, array $inputs, ?string $keyParam, string $miss, string &$reads, ?array &$captures,
    ): ?string {
        $args = [];
        foreach ($call->args as $arg) {
            $value = $this->callbackStringArgument($arg->value, $inputs, $keyParam, $miss, $reads, $captures);
            if ($value === null) {
                return null;
            }
            $args[] = $value;
        }
        return implode(', ', $args);
    }

    /** Borrow checked string arguments as s and t without invoking user code. */
    private function callbackStringReads(
        Expr\FuncCall $call, array $inputs, ?string $keyParam, string $miss, ?array &$captures,
    ): ?string {
        $source = $call->args[0]->value;
        $search = $call->args[1]->value;
        $reads = '';
        if (($slot = $this->callbackSubject($source, $inputs, $keyParam, $reads)) === null) {
            return null;
        }
        if ($search instanceof Node\Scalar\String_ && $this->context->getMaterializedExpression($search) === null) {
            $needle = $this->getLiteralString($search->value) . '.str()';
            $guard = '';
        } elseif (($capture = $this->callbackCapture($search, Type::STR, $inputs, $keyParam, $captures)) !== null) {
            $needle = $capture . '.str()';
            $guard = ' || !' . $capture . '.isString()';
        } elseif (($other = $this->callbackSubject($search, $inputs, $keyParam, $reads)) !== null) {
            $needle = 'Z_STR_P(' . $other . ')';
            $guard = ' || !' . $other . ' || Z_TYPE_P(' . $other . ') != IS_STRING';
        } else {
            return null;
        }
        // Validate both operands even when an empty needle determines the result.
        return $reads . 'if (UNEXPECTED(!' . $slot . ' || Z_TYPE_P(' . $slot . ') != IS_STRING' . $guard
            . ')) return ' . $miss . '; auto *s = Z_STR_P(' . $slot . '); auto *t = ' . $needle . '; ';
    }

    /**
     * Read only the callback arguments and fixed-storage scalar snapshots.
     * Each successful branch sets match. A failed probe returns the caller's
     * miss value before any observable operation.
     * @param array<string, string>|null $captures Null disables outer reads.
     */
    private function filterRowCondition(
        Expr $expr, array $inputs, bool $returnsBool, ?string $keyParam = null, ?array &$captures = null,
        bool $map = false, bool $allowValue = false,
    ): ?string {
        if ($this->context->getMaterializedExpression($expr) !== null) {
            return null;
        }
        if ($expr instanceof Expr\BinaryOp\BooleanAnd || $expr instanceof Expr\BinaryOp\BooleanOr) {
            $left = $this->filterRowCondition($expr->left, $inputs, false, $keyParam, $captures, $map, $allowValue);
            $right = $this->filterRowCondition($expr->right, $inputs, false, $keyParam, $captures, $map, $allowValue);
            $when = $expr instanceof Expr\BinaryOp\BooleanAnd ? 'match' : '!match';
            return $left === null || $right === null ? null : '{ ' . $left . 'if (' . $when . ') ' . $right . '} ';
        }
        if ($expr instanceof Expr\BooleanNot) {
            $inner = $this->filterRowCondition($expr->expr, $inputs, false, $keyParam, $captures, $map, $allowValue);
            return $inner === null ? null : '{ ' . $inner . 'match = !match; } ';
        }
        if (($split = $this->splitTokenCondition($expr)) !== null && $this->rowCall($split[0]->var, 'explode', 2, 3)) {
            [$read, $test, $missing, $silent] = $split;
            $reads = '';
            $match = $this->callbackSplitToken($read, $inputs, $keyParam, $silent, $test,
                $this->escapeBool($missing), $map ? 'false' : '-1', $reads);
            return $match === null ? null : '{ ' . $reads . 'match = ' . $match . '; } ';
        }
        if ($expr instanceof Expr\BinaryOp
            && ($this->rowCall($expr->left, 'strlen', 1, 1) || $this->rowCall($expr->right, 'strlen', 1, 1)
                || $this->callbackIntegerBuiltin($expr->left) !== null
                || $this->callbackIntegerBuiltin($expr->right) !== null)) {
            return $this->callbackIntegerComparison($expr, $inputs, $keyParam, $map ? 'false' : '-1', $captures);
        }
        if ($expr instanceof Expr\FuncCall
            && ($check = $this->callbackPredicate($expr, $inputs, $keyParam, $map ? 'false' : '-1', $captures)) !== null) {
            return '{ ' . $check[0] . 'match = ' . $check[1] . '; } ';
        }

        $field = $expr;
        $guard = ' || subject == php::undef()';
        if ($expr instanceof Expr\BinaryOp\Identical || $expr instanceof Expr\BinaryOp\NotIdentical) {
            [$field, $literal] = $expr->right instanceof Expr\FuncCall && !$expr->left instanceof Expr\FuncCall
                ? [$expr->right, $expr->left] : [$expr->left, $expr->right];
            if ($field instanceof Expr\FuncCall && !$this->isCallbackBoundary($field)) {
                $source = $field;
                $zero = $literal instanceof Node\Scalar\Int_ && $literal->value === 0;
                if (($zero || $this->nativeBoolLiteral($literal) === 'false')
                    && $this->context->getMaterializedExpression($literal) === null
                    && ($test = $this->stringSearchTest($source, $zero)) !== null) {
                    $plan = $this->callbackStringTest($source, $test, $inputs, $keyParam, $map ? 'false' : '-1', $captures);
                    $not = $expr instanceof Expr\BinaryOp\NotIdentical ? '!' : '';
                    return $plan === null ? null : '{ ' . $plan[0] . 'match = ' . $not . '(' . $plan[1] . '); } ';
                }
                $plan = $this->callbackStringChain($source, $inputs, $keyParam, $map ? 'false' : '-1', 'equals', $literal);
                if ($plan === null) {
                    return null;
                }
                $not = $expr instanceof Expr\BinaryOp\NotIdentical ? '!' : '';
                return '{ ' . $plan[0] . 'match = ' . $not . $plan[1] . '; } ';
            }
            if (($int = $this->callbackCapture($literal, Type::INT, $inputs, $keyParam, $captures)) !== null) {
                $test = '(Z_TYPE_P(subject) == IS_LONG && Z_LVAL_P(subject) == ' . $int . ')';
            } elseif (($str = $this->callbackCapture($literal, Type::STR, $inputs, $keyParam, $captures)) !== null) {
                $guard .= ' || !' . $str . '.isString()';
                $test = '(Z_TYPE_P(subject) == IS_STRING && zend_string_equals(Z_STR_P(subject), ' . $str . '.str()))';
            } else {
                // In the bootstrap compiler $test holds a string. Check the nullable
                // probe before assignment so an unsupported operand stays null.
                $identity = $this->literalIdentityTest($literal);
                if ($identity === null) {
                    return null;
                }
                $test = $identity;
            }
            if ($expr instanceof Expr\BinaryOp\NotIdentical) {
                $test = '!(' . $test . ')';
            }
        } elseif ($expr instanceof Expr\BinaryOp && in_array($expr->getOperatorSigil(), ['<', '>', '<=', '>='], true)) {
            if ($expr->right instanceof Node\Scalar\Int_ && $this->isNativeIntegerValue($expr->right)) {
                $bound = $this->parseIdentifier($expr->right);
            } else {
                $capturedBound = $this->callbackCapture($expr->right, Type::INT, $inputs, $keyParam, $captures);
                if ($capturedBound === null) {
                    return null;
                }
                $bound = $capturedBound;
            }
            $field = $expr->left;
            $guard = ' || Z_TYPE_P(subject) != IS_LONG';
            $test = 'Z_LVAL_P(subject) ' . $expr->getOperatorSigil() . ' ' . $bound;
        } elseif ($expr instanceof Expr\FuncCall && ($membership = $this->literalMembershipTest($expr)) !== null) {
            $test = $membership;
            $field = $expr->args[0]->value;
        } elseif ($expr instanceof Expr\Isset_ && count($expr->vars) === 1) {
            $field = $expr->vars[0];
            $guard = '';
            $test = 'Z_TYPE_P(subject) > IS_NULL';
        } elseif ($returnsBool && ($expr instanceof Expr\ArrayDimFetch || $expr instanceof Expr\Variable
            || $this->isCallbackBoundary($expr))) {
            // Raw returns must satisfy the declared bool type without coercion.
            $guard = ' || (Z_TYPE_P(subject) != IS_TRUE && Z_TYPE_P(subject) != IS_FALSE)';
            $test = 'Z_TYPE_P(subject) == IS_TRUE';
        } else {
            if ($expr instanceof Expr\Empty_) {
                $field = $expr->expr;
                $guard = '';
            }
            $guard .= ' || Z_TYPE_P(subject) == IS_OBJECT || (Z_TYPE_P(subject) == IS_DOUBLE && zend_isnan(Z_DVAL_P(subject)))';
            $test = ($expr instanceof Expr\Empty_ ? '!' : '') . 'i_zend_is_true(subject)';
        }
        $reads = '';
        $miss = $map ? 'false' : '-1';
        $probe = $keyParam !== null && $field instanceof Expr\Variable && $field->name === $keyParam
            && $this->context->getMaterializedExpression($field) === null
            ? 'offset' : $this->callbackReadProbe($field, $inputs, $map || $allowValue || $keyParam !== null,
                $captures, $reads, $miss, $keyParam);
        return $probe === null ? null : '{ ' . $reads . 'const auto *subject = ' . $probe
            . '; if (UNEXPECTED(!subject' . $guard . ')) return ' . $miss . '; '
            . 'match = ' . $test . '; } ';
    }

    private function callbackBoundaryKey(Expr $call): ?string
    {
        if (!$call instanceof Expr\FuncCall) {
            return null;
        }
        foreach (['array_key_first', 'array_key_last'] as $name) {
            if ($this->rowCall($call, $name, 1, 1)) {
                return $name;
            }
        }
        return null;
    }

    /** Borrow the key until the final copy, comparison or lookup. No PHP calls intervene. */
    private function callbackBoundaryProbe(Expr $field, array $inputs, string &$reads, string $miss): ?string
    {
        $lookup = $field instanceof Expr\ArrayDimFetch;
        $call = $lookup ? $field->dim : $field;
        if (!$call instanceof Expr\FuncCall || ($name = $this->callbackBoundaryKey($call)) === null
            || $this->context->getMaterializedExpression($field) !== null
            || ($operand = $this->callbackArrayOperand($call->args[0]->value, $inputs, $miss, $reads)) === null) {
            return null;
        }
        [$slot, $optional] = $operand;
        $key = $this->genTmpVarName();
        $loop = $name === 'array_key_first' ? 'ZEND_HASH_FOREACH_KEY' : 'ZEND_HASH_REVERSE_FOREACH_KEY';
        $offset = '(&' . $key . ')';
        // ZVAL_COPY reads the payload even for a null key. Leave it zeroed on empty arrays.
        $reads .= 'zval ' . $key . '{}; ZVAL_NULL(' . $offset . '); '
            . ($optional ? 'if (Z_TYPE_P(' . $slot . ') == IS_ARRAY) ' : '')
            . '{ zend_ulong index; zend_string *text; ' . $loop . '(Z_ARRVAL_P(' . $slot . '), index, text) { '
            . 'if (text) { ZVAL_STR(' . $offset . ', text); } else { ZVAL_LONG(' . $offset
            . ', static_cast<php::Int>(index)); } break; } ZEND_HASH_FOREACH_END(); } ';
        if (!$lookup) {
            return $offset;
        }
        // A null key needs ordinary evaluation, even in isset or ??.
        $base = $this->callbackFieldProbe($field->var, $inputs, true);
        return $base === null ? null : $this->borrowedLookupProbe($base, $offset);
    }

    /**
     * A lookup in a captured array can borrow a key from the callback input.
     * A missing key expression needs replay even inside isset or ??. Only a
     * missing bucket in the table itself is a successful read of undef().
     * @param array<string, string>|null $captures
     */
    private function callbackReadProbe(
        Expr $field, array $inputs, bool $allowValue, ?array &$captures, string &$reads, string $miss,
        ?string $keyParam = null,
    ): ?string {
        if (($probe = $this->callbackFieldProbe($field, $inputs, $allowValue)) !== null) {
            return $probe;
        }
        if ($field instanceof Expr\ArrayDimFetch && $this->rowCall($field->var, 'array_slice', 2, 4)) {
            return $this->callbackSliceItem($field, $inputs, $keyParam, $miss, $reads, $captures);
        }
        if ($field instanceof Expr\ArrayDimFetch && ($plan = $this->callbackMergePlan($field->var)) !== null) {
            return $this->callbackMergeItem($field, $plan, $inputs, $keyParam, $miss, $reads, $captures);
        }
        if ($field instanceof Expr\ArrayDimFetch && ($plan = $this->callbackArrayTransform($field->var)) !== null) {
            return $this->callbackTransformItem($field, $plan, $inputs, $miss, $reads);
        }
        if ($field instanceof Expr\FuncCall && ($name = $this->callbackBoundaryValue($field)) !== null) {
            return $this->callbackEndpointProbe($field, $name === 'array_last', $inputs, $keyParam, $miss,
                $reads, $captures);
        }
        if ($field instanceof Expr\FuncCall
            || ($field instanceof Expr\ArrayDimFetch && $field->dim instanceof Expr\FuncCall)) {
            return $this->callbackBoundaryProbe($field, $inputs, $reads, $miss);
        }
        if (!$field instanceof Expr\ArrayDimFetch || !$field->dim || !$field->var instanceof Expr\Variable
            || $this->context->getMaterializedExpression($field) !== null
            || $this->getTypedArrayDefinition($field->var) !== null
            || ($offset = $this->callbackSubject($field->dim, $inputs, $keyParam, $reads)) === null
            || ($table = $this->callbackCapture($field->var, Type::ARRAY, $inputs, $keyParam, $captures)) === null) {
            return null;
        }
        // The fallback must evaluate the key normally even in a silent lookup.
        $field->setAttribute('callbackTableLookup', true);
        return $this->borrowedLookupProbe($table . '.const_ptr()', $offset);
    }

    /**
     * A guarded caller can read the argument itself. A single field path
     * outside a callback has the implicit C++ base named row.
     * @param string|array<string, string> $inputs PHP names mapped to borrowed zval pointers
     */
    private function callbackFieldProbe(Expr $field, string|array $inputs, bool $allowValue = false): ?string
    {
        if (is_string($inputs)) {
            $inputs = [$inputs => 'row'];
        }
        $keys = [];
        while ($field instanceof Expr\ArrayDimFetch) {
            if (!$this->isRowFieldKey($field->dim) || $this->context->getMaterializedExpression($field) !== null
                || ($key = $this->arrayProbeKey($field->dim)) === null) {
                return null;
            }
            $keys[] = $key;
            $field = $field->var;
        }
        if (!$field instanceof Expr\Variable || !is_string($field->name) || !isset($inputs[$field->name])
            || $this->context->getMaterializedExpression($field) !== null) {
            return null;
        }
        $base = $inputs[$field->name];
        if (!$keys) {
            return $allowValue ? $base : null;
        }
        return 'php::detail::probeDim(' . $base . ', ' . implode(', ', array_reverse($keys)) . ')';
    }

    /** @return array{Expr, string}|null Source and result writer for a checked string field. */
    private function mapStringResult(Expr\FuncCall $call, string $type): ?array
    {
        $length = $this->rowCall($call, 'strlen', 1, 1);
        if ($type !== 'mixed' && $type !== ($length ? 'int' : 'string')) {
            return null;
        }
        $input = $length ? $call->args[0]->value : $call;
        if (!$input instanceof Expr\FuncCall) {
            return [$input, 'ZVAL_LONG(result, Z_STRLEN_P(field)); '];
        }
        if (($plan = $this->stringChainPlan($input, $length)) === null) {
            return null;
        }
        [$input, $steps, $case, $single] = $plan;
        if (!$length && $single !== null && $single !== 'substr') {
            return [$input, match ($single) {
                'strtolower' => 'ZVAL_STR(result, zend_string_tolower(Z_STR_P(field))); ',
                'strtoupper' => 'ZVAL_STR(result, zend_string_toupper(Z_STR_P(field))); ',
                'trim', 'ltrim', 'rtrim' => 'ZVAL_STR(result, php_trim(Z_STR_P(field), nullptr, 0, '
                    . match ($single) { 'ltrim' => 1, 'rtrim' => 2, 'trim' => 3 } . ')); ',
            }];
        }

        // The input owns the bytes throughout the projection. Allocate only
        // for the final slice and never change the shared source in place.
        $code = 'php::detail::StringSpan span{Z_STRVAL_P(field), Z_STRLEN_P(field)}; ' . $steps;
        if ($length) {
            return [$input, $code . 'ZVAL_LONG(result, span.length); '];
        }
        $code .= 'if (!span.length) { ZVAL_EMPTY_STRING(result); } else if (span.length == Z_STRLEN_P(field)) { ';
        if ($case === null) {
            return [$input, $code . 'ZVAL_COPY(result, field); } else { ZVAL_STRINGL(result, span.data, span.length); } '];
        }
        $convert = $case === 'strtolower' ? 'tolower' : 'toupper';
        return [$input, $code . 'ZVAL_STR(result, zend_string_' . $convert . '(Z_STR_P(field))); } else { '
            . 'auto *out = zend_string_alloc(span.length, false); '
            . 'zend_str_' . $convert . '_copy(ZSTR_VAL(out), span.data, span.length); '
            . 'ZSTR_VAL(out)[span.length] = 0; ZVAL_STR(result, out); } '];
    }

    /**
     * Each successful writer transfers one owned value to the record. A
     * subsequent guard miss destroys the partial array before PHP can run.
     */
    private function mapRecord(Expr\Array_ $record, array $inputs, array &$captures): ?string
    {
        if (!$record->items || count($record->items) > 16 || $this->context->getMaterializedExpression($record) !== null) {
            return null;
        }
        $keys = [];
        $body = 'php::Array record(static_cast<size_t>(' . count($record->items) . ')); zval part; zval *result = &part; ';
        foreach ($record->items as $item) {
            if (!$item || $item->byRef || $item->unpack
                || ($write = $this->mapRowValue($item->value, $inputs, 'mixed', $captures)) === null) {
                return null;
            }
            $key = $item->key;
            if ($key === null) {
                $insert = 'zend_hash_next_index_insert_new(record.array(), result); ';
            } elseif ($this->isExactStringKey($key) && !isset($keys[$key->value])
                && ($literal = $this->arrayProbeKey($key)) !== null) {
                $keys[$key->value] = true;
                $insert = 'zend_hash_add_new(record.array(), ' . $literal . ', result); ';
            } else {
                return null;
            }
            $body .= '{ ' . $write . $insert . '} ';
        }
        return $body . 'record.returnValueTo(output); ';
    }

    /** Write a single owned zval only after all guards for this row have passed. */
    private function mapRowValue(
        Expr $value, array $inputs, string $type, array &$captures, int $depth = 0,
    ): ?string {
        if ($depth > 5 || $this->context->getMaterializedExpression($value) !== null) {
            return null;
        }
        if (($type === 'array' || $type === 'mixed') && $this->rowCall($value, 'array_slice', 2, 4)) {
            return $this->mapSlice($value, $inputs, $captures);
        }
        if (($type === 'array' || $type === 'mixed') && ($plan = $this->callbackMergePlan($value)) !== null) {
            return $this->mapMergedArray($plan, $inputs, $captures);
        }
        if (($type === 'array' || $type === 'mixed') && ($plan = $this->callbackArrayTransform($value)) !== null) {
            return $this->mapArrayTransform($value, $plan, $inputs);
        }
        if (($type === 'array' || $type === 'mixed') && $value instanceof Expr\FuncCall) {
            $reads = '';
            if ($this->rowCall($value, 'array_combine', 2, 2)) {
                return $this->callbackCombine($value, $inputs, null, 'false', $reads, $captures, false);
            }
            if (($plan = $this->callbackSizedArray($value, $inputs, 'false', $reads)) !== null) {
                return $reads . $this->mapSizedArray($value, $plan);
            }
        }
        if ($type === 'array') {
            return null;
        }
        if ($value instanceof Expr\Ternary) {
            if ($value->if === null
                || ($test = $this->filterRowCondition($value->cond, $inputs, false, captures: $captures, map: true)) === null
                || ($yes = $this->mapRowValue($value->if, $inputs, $type, $captures, $depth + 1)) === null
                || ($no = $this->mapRowValue($value->else, $inputs, $type, $captures, $depth + 1)) === null) {
                return null;
            }
            // A skipped arm must never read an offset or perform a conversion.
            return 'bool match; ' . $test . 'if (match) { ' . $yes . '} else { ' . $no . '} ';
        }
        if ($value instanceof Expr\BooleanNot || $value instanceof Expr\Isset_ || $value instanceof Expr\Empty_
            || ($value instanceof Expr\BinaryOp && in_array($value->getOperatorSigil(),
                ['===', '!==', '==', '!=', '>', '>=', '<', '<=', '&&', '||'], true))) {
            if (($type !== 'mixed' && $type !== 'bool')
                || ($test = $this->filterRowCondition($value, $inputs, false, captures: $captures, map: true)) === null) {
                return null;
            }
            return 'bool match; ' . $test . 'ZVAL_BOOL(result, match); ';
        }
        if ($value instanceof Expr\Variable && (!is_string($value->name) || !isset($inputs[$value->name]))) {
            if (($type === 'int' || $type === 'mixed')
                && ($int = $this->callbackCapture($value, Type::INT, $inputs, null, $captures)) !== null) {
                return 'ZVAL_LONG(result, ' . $int . '); ';
            }
            if (($type === 'string' || $type === 'mixed')
                && ($str = $this->callbackCapture($value, Type::STR, $inputs, null, $captures)) !== null) {
                return 'if (!' . $str . '.isString()) return false; ZVAL_STR_COPY(result, ' . $str . '.str()); ';
            }
            return null;
        }
        if ($value instanceof Node\Scalar\String_ || $value instanceof Node\Scalar\Int_ || $value instanceof Expr\ConstFetch) {
            $code = '';
            if (($type === 'int' && !$value instanceof Node\Scalar\Int_)
                || ($type === 'string' && !$value instanceof Node\Scalar\String_)
                || ($type === 'bool' && $this->nativeBoolLiteral($value) === null)
                || ($literal = $this->filterLiteral($value, $code)) === null) {
                return null;
            }
            return $code . 'ZVAL_COPY(result, ' . $literal . '); ';
        }
        if ($value instanceof Expr\BinaryOp\Concat || $value instanceof Node\Scalar\InterpolatedString) {
            return $type === 'mixed' || $type === 'string'
                ? $this->rowConcat($value, mapInputs: $inputs, captures: $captures) : null;
        }
        if (($value instanceof Expr\BinaryOp && in_array($value->getOperatorSigil(), ['+', '-', '*'], true))
            || $this->rowCall($value, 'min', 2, 2) || $this->rowCall($value, 'max', 2, 2)
            || $this->callbackIntegerBuiltin($value) !== null) {
            if ($type !== 'mixed' && $type !== 'int') {
                return null;
            }
            $steps = [];
            if (($result = $this->callbackIntegerTerm($value, $inputs, $steps, captures: $captures)) === null) {
                return null;
            }
            return implode('', $steps) . 'ZVAL_LONG(result, ' . $result . '); ';
        }

        $writer = null;
        if ($value instanceof Expr\FuncCall && !$this->isCallbackBoundary($value)) {
            if (($type === 'mixed' || $type === 'string') && $this->isCallbackJoin($value)) {
                return $this->mapJoin($value, $inputs, $captures);
            }
            if (($type === 'mixed' || $type === 'string') && $this->rowCall($value, 'str_replace', 3, 3)) {
                $reads = '';
                $args = $this->callbackReplacementArguments($value, $inputs, null, 'false', $reads, $captures);
                return $args === null ? null : $reads . 'typephp_mixed_replace(' . $this->builtinResolver('str_replace')
                    . ', ' . $args . ').returnValueTo(result); ';
            }
            if (($type === 'mixed' || $type === 'bool')
                && ($check = $this->callbackPredicate($value, $inputs, null, 'false', $captures)) !== null) {
                return $check[0] . 'ZVAL_BOOL(result, ' . $check[1] . '); ';
            }
            if (($mapping = $this->mapStringResult($value, $type)) === null) {
                return null;
            }
            [$value, $writer] = $mapping;
        }
        $coalesce = $value instanceof Expr\BinaryOp\Coalesce;
        $field = $coalesce ? $value->left : $value;
        if ($writer === null && $field instanceof Expr\ArrayDimFetch && $this->rowCall($field->var, 'explode', 2, 3)) {
            return $this->mapSplitToken($field, $coalesce ? $value->right : null, $inputs, $type);
        }
        $code = '';
        if ($this->context->getMaterializedExpression($value) !== null
            || ($probe = $this->callbackReadProbe($field, $inputs, true, $captures, $code, 'false')) === null) {
            return null;
        }
        $code .= 'const zval *field = ' . $probe . '; if (!field) return false; ';
        if ($coalesce) {
            if (($default = $this->filterLiteral($value->right, $code)) === null) {
                return null;
            }
            $code .= 'if (Z_TYPE_P(field) <= IS_NULL) field = ' . $default . '; ';
        } else {
            $code .= 'if (field == php::undef()) return false; ';
        }
        // A declared result must match without scalar coercion. The callback
        // handles weak mode, invalid return values and non-string arguments.
        $code .= match ($writer === null ? $type : 'string') {
            'string' => 'if (Z_TYPE_P(field) != IS_STRING) return false; ',
            'int' => 'if (Z_TYPE_P(field) != IS_LONG) return false; ',
            'bool' => 'if (Z_TYPE_P(field) != IS_TRUE && Z_TYPE_P(field) != IS_FALSE) return false; ',
            'mixed' => '',
        };
        return $code . ($writer ?? 'ZVAL_COPY(result, field); ');
    }

    /**
     * Pair entries by iteration order, ignoring both sets of keys. Leave
     * unequal lengths to PHP so it can supply null and check parameter types.
     * Both sources are plain local arrays. All probes are replayable.
     */
    private function genPairMap(
        Expr\FuncCall $call, Expr\Variable $first, Expr\Variable $second, string $project, array $captures,
    ): string {
        return '[' . $this->callbackBindings($captures)
            . '](const php::Array &source, const php::Array &other, auto fallback) -> php::Array { '
            . 'if (!EG(exception) && source.isArray() && other.isArray() '
            . '&& source.array()->nNumOfElements == other.array()->nNumOfElements) { '
            . 'auto *table = source.array(); auto *right = other.array(); ' . $project
            . 'uint32_t pos = 0; bool valid = true; zval *item; ZEND_HASH_FOREACH_VAL(table, item) { '
            . 'const zval *peer = nullptr; while (pos < right->nNumUsed) { '
            . 'peer = ZEND_HASH_ELEMENT(right, pos); ++pos; if (!Z_ISUNDEF_P(peer)) break; } '
            . 'if (UNEXPECTED(!peer || Z_ISUNDEF_P(peer))) { valid = false; break; } '
            . 'zval result; if (UNEXPECTED(!project(item, peer, &result))) { valid = false; break; } '
            . 'zend_hash_next_index_insert_new(mapped.array(), &result); '
            . '} ZEND_HASH_FOREACH_END(); if (valid) return mapped; } return fallback(); }('
            . $this->parseExprAsValue($first) . ', ' . $this->parseExprAsValue($second) . ', '
            . $this->rowBuiltinFallback($call, Type::ARRAY, false) . ')';
    }

    /**
     * Only handle a complete predicate or projection. Every successful row
     * runs exactly one cached match and cannot enter PHP. On a later miss,
     * replay therefore restores preg_last_error() before any observable read.
     * Do not fold this into arbitrary boolean chains or record projections.
     */
    private function callbackRegex(Expr $expr, array $inputs, string $type, bool $map): ?string
    {
        if ($this->context->getMaterializedExpression($expr) !== null) {
            return null;
        }
        $negate = $expr instanceof Expr\BooleanNot || $expr instanceof Expr\BinaryOp\NotIdentical;
        if ($expr instanceof Expr\BooleanNot || $expr instanceof Expr\Cast\Bool_) {
            $call = $expr->expr;
        } elseif ($expr instanceof Expr\BinaryOp\Identical || $expr instanceof Expr\BinaryOp\NotIdentical) {
            if (!$expr->right instanceof Node\Scalar\Int_ || $expr->right->value !== 1
                || $this->context->getMaterializedExpression($expr->right) !== null) {
                return null;
            }
            $call = $expr->left;
        } else {
            $call = $expr;
        }
        if (($type !== 'mixed' && ($type !== 'bool' || $call === $expr))
            || !$this->rowCall($call, 'preg_match', 2, 2)
            || !($pattern = $call->args[0]->value) instanceof Node\Scalar\String_
            || $this->context->getMaterializedExpression($pattern) !== null) {
            return null;
        }
        $subject = $call->args[1]->value;
        $optional = $subject instanceof Expr\BinaryOp\Coalesce;
        if ($optional && (!$subject->right instanceof Node\Scalar\String_
            || $this->context->getMaterializedExpression($subject) !== null
            || $this->context->getMaterializedExpression($subject->right) !== null)) {
            return null;
        }
        $probe = $this->callbackFieldProbe($optional ? $subject->left : $subject, $inputs, true);
        if ($probe === null) {
            return null;
        }
        $miss = $map ? 'false' : '-1';
        $read = 'const auto *slot = ' . $probe . '; if (!slot) return ' . $miss . '; '
            . 'zend_string *text; if (Z_TYPE_P(slot) == IS_STRING) text = Z_STR_P(slot); '
            . ($optional ? 'else if (Z_TYPE_P(slot) <= IS_NULL) text = '
                . $this->getLiteralString($subject->right->value) . '.str(); ' : '')
            . 'else return ' . $miss . '; ';
        $invoke = $this->getFuncPtr('preg_match') . ', ' . $this->getLiteralString($pattern->value) . ', text, ';
        if ($map && $call === $expr) {
            return $read . 'if (!typephp_try_preg_match(' . $invoke . 'result)) return false; ';
        }
        $test = ($negate ? '!' : '') . '(Z_TYPE(hit) == IS_LONG && Z_LVAL(hit) == 1)';
        return $read . 'zval hit; if (!typephp_try_preg_match(' . $invoke . '&hit)) return ' . $miss . '; '
            . ($map ? 'ZVAL_BOOL(result, ' . $test . '); ' : 'match = ' . $test . '; ');
    }

    private function objectFieldMap(
        Expr\FuncCall $call, Expr\Closure|Expr\ArrowFunction $callback, Expr $result, Expr\Variable $source,
    ): ?string {
        $param = $callback->params[0];
        if (!$this->allowLocalClassEntryHoisting || !$this->canOptimizeRowBuiltins() || $this->class
            || $this->context->inClosure || $this->functionDef?->generator
            || !$param->type instanceof Node\Name || $param->byRef || $param->variadic || $param->default || $param->attrGroups
            || !$param->var instanceof Expr\Variable || !is_string($param->var->name)
            || !($owner = $this->resolveCompileTimeInstanceofClass($param->type)) || !$this->hasClass($owner)
            || $this->isNativeObjectClass($owner)) {
            return null;
        }
        $concat = $result instanceof Expr\BinaryOp\Concat && $result->left instanceof Node\Scalar\String_
            && !$this->noLiteralStrings && $callback->returnType?->toLowerString() === 'string';
        if ($concat) {
            if (!$this->callbackUsesMatch($callback, [])) {
                return null;
            }
            $property = $result->right;
        } else {
            if ($callback->returnType?->toLowerString() !== 'int'
                || !$result instanceof Expr\BinaryOp\Coalesce || !$result->right instanceof Node\Scalar\Int_
                || !$this->isNativeIntegerValue($result->right) || !($read = $result->left) instanceof Expr\ArrayDimFetch
                || !($key = $read->dim) instanceof Expr\Variable || !is_string($key->name) || $key->name === $param->var->name
                || !$this->isStableLocalIndex($key)
                || !$this->callbackUsesMatch($callback, [$this->escapeVarName($key->name) => true])) {
                return null;
            }
            $property = $read->var;
        }
        if (!$property instanceof Expr\PropertyFetch || !$property->name instanceof Node\Identifier
            || !$property->var instanceof Expr\Variable || $property->var->name !== $param->var->name
            || !$this->getClass($owner)->hasProperty($property->name->name)) {
            return null;
        }
        $field = $this->getClass($owner)->getProperty($property->name->name);
        if (!$field->isPublic() || $field->isStatic() || $field->virtual || $field->getter || $field->setter
            || $field->type !== ($concat ? Type::INT : Type::ARRAY) || $field->typedArray || $field->nullable) {
            return null;
        }
        if ($concat) {
            return 'typephp_map_property_prefix(' . $this->parseIdentifier($source) . ', '
                . $this->loopPropertySite($owner, $property) . ', ' . $this->parseIdentifier($result->left) . ', '
                . $this->rowBuiltinFallback($call, Type::ARRAY, true) . ')';
        }
        return 'typephp_map_property_index(' . $this->parseIdentifier($source) . ', '
            . $this->loopPropertySite($owner, $property) . ', ' . $this->parseIdentifier($key) . ', '
            . $this->parseIdentifier($result->right) . ', ' . $this->rowBuiltinFallback($call, Type::ARRAY, true) . ')';
    }

    private function integerPropertyCallback(
        Expr\FuncCall $call, Expr\Closure|Expr\ArrowFunction $callback, Expr $result, Expr\Variable $source, bool $map,
    ): ?string {
        $param = $callback->params[0];
        if ($map && $param->type instanceof Node\Name) {
            return $this->objectFieldMap($call, $callback, $result, $source);
        }
        if (!$param->type instanceof Node\Identifier || $param->type->toLowerString() !== 'int'
            || $param->byRef || $param->variadic || $param->default || $param->attrGroups
            || !$param->var instanceof Expr\Variable || !is_string($param->var->name)
            || $callback->returnType?->toLowerString() !== ($map ? 'int' : 'bool')
            || !$result instanceof Expr\BinaryOp || !$result->left instanceof Expr\Variable
            || $result->left->name !== $param->var->name) {
            return null;
        }
        $op = $map ? match (true) {
            $result instanceof Expr\BinaryOp\Plus => 'intAddOverflow',
            $result instanceof Expr\BinaryOp\Minus => 'intSubOverflow',
            $result instanceof Expr\BinaryOp\Mul => 'intMulOverflow',
            default => null,
        } : match (true) {
            $result instanceof Expr\BinaryOp\Greater => 'std::greater<>{}',
            $result instanceof Expr\BinaryOp\Smaller => 'std::less<>{}',
            $result instanceof Expr\BinaryOp\GreaterOrEqual => 'std::greater_equal<>{}',
            $result instanceof Expr\BinaryOp\SmallerOrEqual => 'std::less_equal<>{}',
            default => null,
        };
        if ($op === null) {
            return null;
        }
        $operation = $map ? 'php::detail::' . $op : $op;
        $bound = $result->right;
        if ($bound instanceof Expr\BinaryOp\Coalesce && $bound->right instanceof Node\Scalar\Int_
            && $this->isNativeIntegerValue($bound->right) && $bound->left instanceof Expr\ArrayDimFetch
            && ($array = $bound->left->var) instanceof Expr\Variable && $this->isPureCompositionValue($array, Type::ARRAY)
            && $this->isStableLocalIndex($key = $bound->left->dim)
            && $array->name !== $param->var->name && $key->name !== $param->var->name
            && $this->callbackUsesMatch($callback, [
                $this->escapeVarName($array->name) => true, $this->escapeVarName($key->name) => true,
            ]) && ($probe = $this->integerDimensionTerm($bound)) !== null) {
            return 'typephp_integer_bound_callback<' . $this->escapeBool($map) . '>('
                . $this->parseIdentifier($source) . ', typephp_integer_dim(' . $probe[0] . $probe[2] . '), '
                . $operation . ', ' . $this->arrayCallbackFallback($call, Type::ARRAY, nested: false) . ')';
        }
        if (!$bound instanceof Expr\PropertyFetch || !$bound->var instanceof Expr\Variable
            || !is_string($bound->var->name) || $bound->var->name === $param->var->name
            || !$this->callbackUsesMatch($callback, [$this->escapeVarName($bound->var->name) => true])
            || ($site = $this->plainLoopPropertySite($bound, Type::INT)) === null) {
            return null;
        }
        return 'typephp_integer_property_callback<' . $this->escapeBool($map) . '>('
            . $this->parseIdentifier($source) . ', ' . $site . ', ' . $operation . ', '
            . $this->rowBuiltinFallback($call, Type::ARRAY, true) . ')';
    }

    private function mapStringKeys(Expr\FuncCall $call, Expr\FuncCall $keys): string|false
    {
        if (!$this->canOptimizeRowBuiltins() || $this->noLiteralStrings || $call->getAttribute('rowBuiltinFallback')
            || !$this->rowCall($call, 'array_map', 2, 2) || !$this->rowCall($keys, 'array_keys', 1, 1)
            || !$this->hasOptimizerSafeReflectedArguments('array_map', $call, [])
            || !($source = $keys->args[0]->value) instanceof Expr\Variable
            || !$this->isPureCompositionValue($source, Type::ARRAY) || $this->getTypedArrayDefinition($source) !== null
            || $this->context->getMaterializedExpression($source) !== null
            || !($body = $this->rowCallbackExpression($callback = $call->args[0]->value)) instanceof Expr\BinaryOp\Concat
            || count($callback->params) !== 1 || !$callback->returnType instanceof Node\Identifier
            || $callback->returnType->toLowerString() !== 'string') {
            return false;
        }
        $param = $callback->params[0];
        $prefix = $body->left instanceof Node\Scalar\String_;
        $literal = $prefix ? $body->left : $body->right;
        $var = $prefix ? $body->right : $body->left;
        if (!$literal instanceof Node\Scalar\String_ || !$var instanceof Expr\Variable
            || !$param->type instanceof Node\Identifier || $param->type->toLowerString() !== 'string'
            || $param->byRef || $param->variadic || $param->default || $param->attrGroups
            || !$param->var instanceof Expr\Variable || !is_string($param->var->name) || $param->var->name !== $var->name) {
            return false;
        }
        return 'typephp_collect_keys<' . $this->escapeBool($prefix) . '>(' . $this->parseIdentifier($source)
            . '.array(), ' . $this->literalStringPointer($this->parseIdentifier($literal)) . ', '
            . $this->rowBuiltinFallback($call, Type::ARRAY, false) . ')';
    }

    private function genArrayCallbackConsumer(string $name, Expr\FuncCall $expr): string|false
    {
        $arity = $name === 'array_column' ? 2 : 1;
        $inner = $expr->args[0]->value;
        if ($name === 'array_sum' && $this->rowCall($expr, $name, 1, 1)
            && ($sum = $this->propertyCallbackSum($expr, $inner, false)) !== null) {
            return $sum;
        }
        $producer = $name === 'array_sum' ? 'array_map' : 'array_filter';
        if ($expr->getAttribute('rowBuiltinFallback') || !$this->rowCall($expr, $name, $arity, $arity)
            || !$this->rowCall($inner, $producer, 2, 2)
            || ($arity === 2 && !$this->isRowFieldKey($expr->args[1]->value))) {
            return false;
        }
        return $this->genRowCallback($producer, $inner, $expr, $name);
    }

    /** Preserve weak scalar coercion by the internal array function on a guard miss. */
    private function arrayCallbackFallback(Expr\FuncCall $consumer, string $type, bool $nested = true): string
    {
        $ordinary = clone $consumer;
        $inner = $ordinary;
        if ($nested) {
            $ordinary->args[0] = clone $ordinary->args[0];
            $inner = $ordinary->args[0]->value = clone $ordinary->args[0]->value;
        }
        $inner->setAttribute('rowBuiltinFallback', true);
        $map = $this->rowCall($inner, 'array_map', 2, 2);
        $index = $map ? 0 : 1;
        $inner->args[$index] = clone $inner->args[$index];
        $callback = $inner->args[$index]->value = clone $inner->args[$index]->value;
        $callback->setAttribute('arrayCallbackFallback', true);
        if ($map) {
            // An overflowing integer expression can return a float.
            $callback->returnType ??= new Node\Identifier('mixed');
        }
        $consumer->setAttribute(self::ATTR_LOWERED_TYPE, $type);
        return $this->rowBuiltinFallback($ordinary, $type, !$nested || $type === Type::INT);
    }

    private function integerLeafMap(Expr\FuncCall $call): ?string
    {
        if (!$this->canOptimizeRowBuiltins() || $call->getAttribute('rowBuiltinFallback')
            || !$this->rowCall($call, 'array_map', 2, 2)
            || !($callback = $call->args[0]->value) instanceof Node\Scalar\String_
            || $this->context->getMaterializedExpression($callback) !== null
            || ($native = $this->literalIntegerLeaf($callback->value)) === null) {
            return null;
        }
        $function = $this->getFunction($native);
        if (count($function->argInfoList) !== 1 || $function->returnType !== Type::INT
            || $function->returnNullable || $function->returnsByRef) {
            return null;
        }
        $input = $call->args[1]->value;
        if ($input instanceof Expr\Variable && $this->isPureCompositionValue($input, Type::ARRAY)
            && $this->getTypedArrayDefinition($input) === null && $this->context->getMaterializedExpression($input) === null) {
            $source = $this->parseIdentifier($input) . '.unwrap_ptr()';
        } elseif (($probe = $this->propertyArrayProbe($input)) !== null) {
            $source = (string) $probe;
        } else {
            return null;
        }
        $this->recordSymbolUse($this->file, $this->getNativeFunctionDependencySymbol($native));
        return 'php::detail::mapIntegerValues(' . $source . ', ' . self::PREFIX . $native . ', '
            . $this->rowBuiltinFallback($call, Type::ARRAY, false) . ')';
    }

    private function genRowCallback(
        string $name, Expr\FuncCall $call, ?Expr\FuncCall $consumer = null, string $consumerName = '',
    ): string|false
    {
        $map = $name === 'array_map';
        if ($consumer === null && $map && ($result = $this->integerLeafMap($call)) !== null) {
            return $result;
        }
        if ($consumer === null && $map && ($call->args[1]->value ?? null) instanceof Expr\FuncCall) {
            return $this->mapStringKeys($call, $call->args[1]->value);
        }
        $pair = $map && count($call->args) === 3;
        $query = !$map && $name !== 'array_filter';
        $keyed = $name === 'array_filter' && count($call->args) === 3;
        $keyOnly = false;
        if ($keyed) {
            $mode = $call->args[2]->value ?? null;
            if (!$mode instanceof Expr\ConstFetch || $this->context->getMaterializedExpression($mode) !== null
                || !in_array($constant = $this->resolveGlobalFoldableConstantName($mode),
                    ['ARRAY_FILTER_USE_KEY', 'ARRAY_FILTER_USE_BOTH'], true)) {
                return false;
            }
            $keyOnly = $constant === 'ARRAY_FILTER_USE_KEY';
        }
        // Only value parameters can be bases of array field probes. The
        // optional key always comes last, including the key-only form.
        $slots = $keyOnly ? [] : ($pair ? ['row', 'peer'] : ['row']);
        $hasKey = $keyed || $query;
        if ($this->debug || $this->isWasiTarget() || $this->isNanoMode() || $this->noLiteralStrings
            || $this->bigintTypes || $this->decimalTypes || !$this->usesNativeScalarStorage(Type::INT)
            || $call->getAttribute('rowBuiltinFallback') || !$this->rowCall($call, $name, 2, $query ? 2 : 3)
            || !$this->hasOptimizerSafeReflectedArguments($name, $call, [])
            || !($source = $call->args[$map ? 1 : 0]->value) instanceof Expr\Variable
            || !$this->isPureCompositionValue($source, Type::ARRAY) || $this->getTypedArrayDefinition($source) !== null
            || $this->context->getMaterializedExpression($source) !== null
            || ($result = $this->rowCallbackExpression($callback = $call->args[$map ? 0 : 1]->value, allowUses: true)) === null
            || count($callback->params) !== count($slots) + (int) $hasKey
            || ($callback->returnType && !$callback->returnType instanceof Node\Identifier)) {
            return false;
        }
        if ($pair && (!($second = $call->args[2]->value) instanceof Expr\Variable
            || !$this->isPureCompositionValue($second, Type::ARRAY) || $this->getTypedArrayDefinition($second) !== null
            || $this->context->getMaterializedExpression($second) !== null)) {
            return false;
        }
        if ($consumer === null && !$pair && !$keyed && !$query
            && ($fast = $this->integerPropertyCallback($call, $callback, $result, $source, $map)) !== null) {
            return $fast;
        }
        $inputs = [];
        $allowed = $map || $keyed || $consumer !== null ? ['array', 'mixed', 'int', 'string'] : ['array', 'mixed', 'string'];
        foreach ($slots as $index => $slot) {
            $param = $callback->params[$index];
            if ($param->byRef || $param->variadic || $param->default || $param->attrGroups
                || !$param->var instanceof Expr\Variable || !is_string($param->var->name) || isset($inputs[$param->var->name])
                || ($param->type && (!$param->type instanceof Node\Identifier
                    || !in_array($param->type->toLowerString(), $allowed, true)))) {
                return false;
            }
            $inputs[$param->var->name] = $slot;
        }
        $type = $callback->returnType?->toLowerString() ?? 'mixed';
        $captures = [];
        if ($map && $consumer !== null) {
            $steps = [];
            if (!in_array($type, ['int', 'mixed'], true)
                || ($term = $this->callbackIntegerTerm($result, $inputs, $steps, captures: $captures)) === null
                || !$this->callbackUsesMatch($callback, $captures)) {
                return false;
            }
            $guard = match ($callback->params[0]->type?->toLowerString()) {
                'array' => '!= IS_ARRAY',
                'string' => '!= IS_STRING',
                'int' => '!= IS_LONG',
                default => '> IS_ARRAY',
            };
            return 'php::detail::sumMappedIntegers(' . $this->parseIdentifier($source) . ', ['
                . $this->callbackBindings($captures) . '](const zval *row, php::Int &mapped) -> bool { '
                . 'if (Z_TYPE_P(row) ' . $guard . ') return false; ' . implode('', $steps)
                . 'mapped = ' . $term . '; return true; }, ' . $this->arrayCallbackFallback($consumer, Type::VAR) . ')';
        }
        $regex = $pair || $keyed ? null : $this->callbackRegex($result, $inputs, $type, $map);
        if ($map) {
            $record = $result instanceof Expr\Array_ && $this->callbackMergePlan($result) === null;
            if ($record) {
                if (!in_array($type, ['mixed', 'array'], true)
                    || ($value = $this->mapRecord($result, $inputs, $captures)) === null) {
                    return false;
                }
            } elseif (!in_array($type, ['mixed', 'int', 'string', 'bool', 'array'], true)
                || ($value = $regex ?? $this->mapRowValue($result, $inputs, $type, $captures)) === null) {
                return false;
            }
            if (!$this->callbackUsesMatch($callback, $captures)) {
                return false;
            }
            // Never bypass parameter coercion or copy a reference into the result.
            $guards = [];
            foreach ($callback->params as $arg) {
                $guards[] = 'Z_TYPE_P(' . $inputs[$arg->var->name] . ') ' . match ($arg->type?->toLowerString()) {
                    'array' => '!= IS_ARRAY',
                    'int' => '!= IS_LONG',
                    'string' => '!= IS_STRING',
                    default => '> IS_ARRAY',
                };
            }
            $body = 'auto project = [' . ($captures ? '&' : '') . '](const zval *row, '
                . ($pair ? 'const zval *peer, ' : '') . 'zval *'
                . ($record ? 'output' : 'result') . ') -> bool { '
                . 'if (' . implode(' || ', $guards) . ') return false; ' . $value . 'return true; }; '
                . 'php::Array mapped(static_cast<size_t>(table->nNumOfElements)); ';
            if ($pair) {
                return $this->genPairMap($call, $source, $second, $body, $captures);
            }
            $step = 'zval result; if (UNEXPECTED(!project(item, &result))) { valid = false; break; } '
                . 'if (key) zend_hash_add_new(mapped.array(), key, &result); '
                . 'else zend_hash_index_add_new(mapped.array(), index, &result); ';
            $output = 'mapped';
        } else {
            $key = $hasKey ? $callback->params[count($slots)] : null;
            if ($key && ($key->byRef || $key->variadic || $key->default || $key->attrGroups
                || !$key->var instanceof Expr\Variable || !is_string($key->var->name) || isset($inputs[$key->var->name])
                || ($key->type && (!$key->type instanceof Node\Identifier
                    || !in_array($key->type->toLowerString(), ['int', 'string', 'mixed'], true))))) {
                return false;
            }
            // Keep regex state and the existing untyped integer counter on their own paths.
            if ($consumer !== null && ($regex !== null || ($consumerName === 'count'
                && $callback instanceof Expr\ArrowFunction && !$callback->params[0]->type && !$callback->returnType
                && $this->isIntegerCallbackExpression($result, array_keys($inputs))))) {
                return false;
            }
            if (($callback->returnType && $type !== 'bool')
                || ($test = $regex ?? $this->filterRowCondition(
                    $result, $inputs, $type === 'bool', $key?->var->name, $captures, allowValue: $consumer !== null,
                )) === null || !$this->callbackUsesMatch($callback, $captures)) {
                return false;
            }
            // Mixed arguments may be scalars. Field probes check their own
            // containers. Leave reference and indirect buckets to PHP.
            $guard = match ($keyOnly ? null : $callback->params[0]->type?->toLowerString()) {
                'array' => '!= IS_ARRAY',
                'string' => '!= IS_STRING',
                'int' => '!= IS_LONG',
                default => '>= IS_REFERENCE',
            };
            $bindings = $consumer !== null ? $this->callbackBindings($captures) : ($captures ? '&' : '');
            $predicate = '[' . $bindings . '](const zval *row'
                . ($key ? ', [[maybe_unused]] const zval *offset' : '') . ') -> int { '
                . 'if (Z_TYPE_P(row) ' . $guard . ') return -1; bool match; ' . $test . 'return match; }';
            if ($consumer !== null) {
                $mode = match ($consumerName) {
                    'array_values' => 'Values', 'array_keys' => 'Keys', 'array_column' => 'Column', 'count' => 'Count',
                };
                $column = $mode === 'Column' ? ', ' . $this->parseIdentifier($consumer->args[1]->value) : '';
                $fallback = $this->arrayCallbackFallback($consumer, $mode === 'Count' ? Type::INT : Type::ARRAY);
                return 'php::detail::filterRows<php::detail::FilterResult::' . $mode . '>('
                    . $this->parseIdentifier($source) . ', ' . $predicate . ', ' . $fallback . $column . ')';
            }
            $accept = 'auto accept = ' . $predicate . '; ';
            if ($query) {
                return $this->genRowQuery($name, $call, $source, $accept, $key->type?->toLowerString(), $this->callbackBindings($captures));
            }
            $body = $accept . 'php::Array filtered; ';
            $step = $key ? $this->callbackKey($key->type?->toLowerString(), '{ valid = false; break; }') : '';
            $step .= 'const int keep = accept(item' . ($key ? ', &offset' : '') . '); '
                . 'if (UNEXPECTED(keep < 0)) { valid = false; break; } '
                . 'if (!keep) continue; Z_TRY_ADDREF_P(item); if (key) zend_hash_add_new(filtered.array(), key, item); '
                . 'else zend_hash_index_add_new(filtered.array(), index, item); ';
            $output = 'filtered';
        }
        // Discard partial output before invoking PHP. A fallback callback may
        // inspect or mutate the original input, including through references.
        return '[' . $this->callbackBindings($captures) . '](const php::Array &source, auto fallback) -> php::Array { '
            . 'if (!EG(exception) && source.isArray()) { auto *table = source.array(); '
            . $body . 'bool valid = true; zend_ulong index; zend_string *key; zval *item; '
            . 'ZEND_HASH_FOREACH_KEY_VAL(table, index, key, item) { ' . $step
            . '} ZEND_HASH_FOREACH_END(); if (valid) return ' . $output . '; } return fallback(); }('
            . $this->parseExprAsValue($source) . ', ' . $this->rowBuiltinFallback($call, Type::ARRAY, false) . ')';
    }

    /** Borrow the current key only for the predicate, preserving its exact PHP type. */
    private function callbackKey(?string $keyType, string $miss): string
    {
        $guard = match ($keyType) {
            'int' => 'if (key) ' . $miss . ' ',
            'string' => 'if (!key) ' . $miss . ' ',
            default => '',
        };
        return $guard . 'zval offset; if (key) { ZVAL_STR(&offset, key); } '
            . 'else { ZVAL_LONG(&offset, static_cast<php::Int>(index)); } ';
    }

    /**
     * Check each visited key and row immediately before the predicate. Later
     * rows may have invalid types or observable offsets and must stay untouched.
     */
    private function genRowQuery(
        string $name, Expr\FuncCall $call, Expr\Variable $source, string $accept, ?string $keyType, string $bindings,
    ): string {
        [$type, $hit, $end] = match ($name) {
            'array_any' => [Type::BOOL, 'true', 'false'],
            'array_all' => [Type::BOOL, 'false', 'true'],
            'array_find' => [Type::VAR, 'php::copyValue(*item)', 'php::Var(nullptr)'],
            'array_find_key' => [Type::VAR, 'key ? php::Var(key) : php::Var(static_cast<php::Int>(index))', 'php::Var(nullptr)'],
        };
        $stop = $name === 'array_all' ? '!accepted' : 'accepted';
        return '[' . $bindings . '](const php::Array &source, auto fallback) -> ' . $type . ' { '
            . 'if (EG(exception) || !source.isArray()) return fallback(); '
            . $accept
            . 'zend_ulong index; zend_string *key; zval *item; '
            . 'ZEND_HASH_FOREACH_KEY_VAL(source.array(), index, key, item) { ' . $this->callbackKey($keyType, 'return fallback();')
            . 'const int accepted = accept(item, &offset); if (UNEXPECTED(accepted < 0)) return fallback(); '
            . 'if (' . $stop . ') return ' . $hit . '; } ZEND_HASH_FOREACH_END(); return ' . $end . '; }('
            . $this->parseExprAsValue($source) . ', ' . $this->rowBuiltinFallback($call, $type, $type === Type::BOOL) . ')';
    }

    private function genIntegerFilterCount(Expr\FuncCall $expr, Expr\FuncCall $filter, Expr\ArrowFunction $arrow): string|false
    {
        $source = $filter->args[0]->value;
        if ($this->debug || $this->isNanoMode() || !$this->usesNativeScalarStorage(Type::INT)
            || !$source instanceof Expr\Variable || !$this->isPureCompositionValue($source, Type::ARRAY)
            || $this->getTypedArrayDefinition($source) !== null || ($plan = $this->integerCallbackPlan($arrow, 1)) === null) {
            return false;
        }
        $input = $this->parseExprAsValue($source);
        $predicate = $this->genLocalLambda($arrow, $plan);
        $fallback = $this->parseExprAsValue($arrow);
        $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::INT);
        return 'php::detail::countFilteredIntegers(' . $input . ', ' . $predicate
            . ', [&] { return php::fn::count(php::callArray(' . $this->getFuncPtr('array_filter')
            . ', php::BuiltinArgs{{}, php::VarList{' . $input . ', ' . $fallback . '}})); })';
    }

    protected function genFilteredCount(Expr\FuncCall $expr): string|false
    {
        $filter = $expr->args[0]->value ?? null;
        if ($this->isWasiTarget() || count($expr->args) !== 1 || !$filter instanceof Expr
            || !$this->hasOptimizerSafeReflectedArguments('count', $expr, [])
            || !$this->isContextBuiltinCall($filter, 'array_filter', 1, 2)
            || !$this->hasOptimizerSafeReflectedArguments('array_filter', $filter, [])
            || $this->detectTypeOfExpr($filter->args[0]->value) !== Type::ARRAY
            || ($filter->args[0]->value instanceof Expr\Variable
                && is_string($filter->args[0]->value->name)
                && $this->isStdContainer($filter->args[0]->value->name))
            || $this->isNativeObjectClass($this->detectClassOfExpr($filter->args[0]->value))) {
            return false;
        }
        $mask = $this->typeFilterMask($filter, true);
        $callback = $filter->args[1]->value ?? null;
        if ($mask === null && $callback instanceof Expr\ArrowFunction && !$filter->getAttribute('typephpAsync')
            && $this->context->getMaterializedExpression($filter) === null) {
            return $this->genIntegerFilterCount($expr, $filter, $callback);
        }
        if ((isset($filter->args[1]) && !$this->isNull($filter->args[1]->value) && $mask === null)
            || ($mask !== null && $this->getTypedArrayDefinition($filter->args[0]->value) !== null)) {
            return false;
        }
        $source = $filter->args[0]->value;
        // Pure predicates can consume key types without building the key array.
        // Keep source ownership/cleanup at array_keys' original argument boundary.
        if ($mask !== null && $this->isContextBuiltinCall($source, 'array_keys', 1, 1)
            && $this->hasOptimizerSafeReflectedArguments('array_keys', $source, [])
            && $this->detectTypeOfExpr($source->args[0]->value) === Type::ARRAY
            && $this->getTypedArrayDefinition($source->args[0]->value) === null
            && !$this->isNativeObjectClass($this->detectClassOfExpr($source->args[0]->value))
            && (!$source->args[0]->value instanceof Expr\Variable
                || $this->isPureCompositionValue($source->args[0]->value, Type::ARRAY))) {
            $value = $source->args[0]->value;
            if ($value instanceof Expr\Variable && is_string($value->name)
                && $this->hasVar($value->name) && $this->getRawVarType($value->name) === Type::ARRAY
                && !$this->hasScopeGlobalVar($value->name) && !$this->hasStaticVar($value->name)) {
                $input = $this->parseExpr($value);
            } else {
                $input = 'php::Array(std::move(' . $this->binaryArgument($source->args[0], Type::VAR) . '))';
            }
            $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::INT);
            return 'php::fn::countKeyTypes(' . $input . ', ' . $mask . ')';
        }
        if ($source instanceof Expr\Variable && is_string($source->name)
            && $this->hasVar($source->name) && $this->getRawVarType($source->name) === Type::ARRAY
            && !$this->hasScopeGlobalVar($source->name) && !$this->hasStaticVar($source->name)) {
            // This lvalue is copied into the helper's Array parameter. It cannot
            // elide a writable-view snapshot as a property/item prvalue could.
            $input = $this->parseExpr($source);
        } else {
            $temporary = $this->binaryArgument($filter->args[0], Type::VAR);
            $input = 'php::Array(std::move(' . $temporary . '))';
        }
        $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::INT);
        if ($mask !== null) {
            return 'php::fn::countTypeFilteredValues(' . $this->getFuncPtr('array_filter') . ', ' . $input . ', '
                . $mask . ', ' . $this->parseExpr($filter->args[1]->value) . ')';
        }
        return 'php::fn::countFilteredValues(' . $this->getFuncPtr('array_filter') . ', ' . $input
            . (isset($filter->args[1]) ? ', true' : '') . ')';
    }

    private function classMetadataCount(Expr\FuncCall $call): ?string
    {
        if ($call->getAttribute('typephpAsync') || $this->context->getMaterializedExpression($call) !== null
            || count($call->args) !== 1 || !$call->args[0] instanceof Node\Arg
            || !($input = $call->args[0]->value) instanceof Expr\Variable || !is_string($input->name)
            || $this->context->getMaterializedExpression($input) !== null
            || $this->isNativeObjectClass($this->detectClassOfExpr($input))) {
            return null;
        }
        $object = $this->isPureCompositionValue($input, Type::OBJECT)
            || $this->isPlainMixedLocal($input, $this->parseIdentifier($input));
        if ($object && $this->isContextBuiltinCall($call, 'get_class_methods', 1, 1)) {
            return 'typephp_method_count(' . $this->builtinResolver('get_class_methods') . ', '
                . $this->parseExpr($input) . ')';
        }
        if ($object && $this->isContextBuiltinCall($call, 'get_object_vars', 1, 1)) {
            return 'typephp_object_vars_count(' . $this->builtinResolver('get_object_vars') . ', '
                . $this->parseExpr($input) . ')';
        }
        if (!$object && !$this->isPureCompositionValue($input, Type::STR)) {
            return null;
        }
        if ($this->isContextBuiltinCall($call, 'class_uses', 1, 1)
            && ($cache = $this->localLoopCallCache('TypePhpTraitCountCache')) !== null) {
            return $cache . '.count(' . $this->builtinResolver('class_uses') . ', ' . $this->parseExpr($input) . ')';
        }
        foreach (['class_parents', 'class_implements'] as $function) {
            if ($this->isContextBuiltinCall($call, $function, 1, 1)
                && ($cache = $this->localLoopCallCache('TypePhpClassNameCache')) !== null) {
                return 'typephp_class_list_count<' . $this->escapeBool($function === 'class_implements') . '>('
                    . $this->builtinResolver($function) . ', ' . $this->parseExpr($input) . ', ' . $cache . ')';
            }
        }
        return null;
    }

    protected function genCountContext(string $name, Expr\FuncCall $expr, array $config): string|false
    {
        $filtered = $this->genFilteredCount($expr);
        if ($filtered !== false) {
            return $filtered;
        }
        $keys = $expr->args[0]->value ?? null;
        if (!$this->isWasiTarget() && !$this->isNanoMode() && $this->usesNativeScalarStorage(Type::INT)
            && $this->isContextBuiltinCall($expr, 'count', 1, 1)
            && $keys instanceof Expr\FuncCall && ($count = $this->classMetadataCount($keys)) !== null) {
            $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::INT);
            return $count;
        }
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

    protected function genNumberFormat(string $name, Expr\FuncCall $expr, array $config): string|false
    {
        if (!$this->isContextBuiltinCall($expr, $name, 1, 4)) {
            return false;
        }
        // Let Zend validate dynamic precision and nullable separators.
        // In particular null selects the default, not an empty separator.
        $precision = $expr->args[1]->value ?? null;
        if ($precision !== null && (!$precision instanceof Node\Scalar\Int_ || $precision->value > 2147483647)) {
            return false;
        }
        foreach (array_slice($expr->args, 2) as $arg) {
            if (!$arg->value instanceof Node\Scalar\String_) {
                return false;
            }
        }
        if ($this->usesNativeScalarStorage(Type::INT) && $this->isPureNativeIntegerExpression($expr->args[0]->value)) {
            $config['args'] = 'i_?i_?s_?s';
            $config['target'] = 'number_format_integer';
        }
        return $this->dispatchFuncCall($name, $expr, $config);
    }

    protected function genSubstrReplace(string $name, Expr\FuncCall $expr, array $config): string|false
    {
        if (!$this->rowCall($expr, $name, 3, 4)
            || !$this->isPureCompositionValue($expr->args[0]->value, Type::STR)) {
            return false;
        }
        $replacement = $expr->args[1]->value;
        if (!$this->isPureCompositionValue($replacement, Type::STR)) {
            if (!$replacement instanceof Expr\ArrayDimFetch || !$this->canOptimizeRowBuiltins()
                || $expr->getAttribute('rowBuiltinFallback') || $this->noLiteralStrings
                || !$this->isPureNativeIntegerExpression($expr->args[2]->value)
                || (isset($expr->args[3]) && !$this->isPureNativeIntegerExpression($expr->args[3]->value))) {
                return false;
            }
            $miss = $this->genTmpVarName();
            $checks = '';
            $text = $this->borrowedStringOperand($replacement, $checks, $miss);
            if ($text === null) {
                return false;
            }
            $length = isset($expr->args[3]) ? ', ' . $this->parseExpr($expr->args[3]->value) : '';
            return '[&](auto ' . $miss . ') -> php::Str { ' . $checks . 'return typephp_substr_replace('
                . $this->parseExprAsValue($expr->args[0]->value) . ', php::Str(' . $text . ', php::Ctor::Copy), '
                . $this->parseExpr($expr->args[2]->value) . $length . '); }('
                . $this->rowBuiltinFallback($expr, Type::STR, true) . ')';
        }
        $target = $this->stringAssignmentTarget($expr);
        $self = $target !== null && !$this->isNanoMode() && !$this->debug && $this->usesNativeScalarStorage(Type::INT)
            && $this->canBorrowStringArgument($expr->args[1]->value)
            && $this->isSimpleIntegerOperand($expr->args[2]->value)
            && (!isset($expr->args[3]) || $this->isSimpleIntegerOperand($expr->args[3]->value));
        if (!$self && !$this->canOptimizeRowBuiltins()) {
            return false;
        }
        foreach ($expr->args as $i => $arg) {
            if ($this->context->getMaterializedExpression($arg->value) !== null
                || ($i >= 2 && !$this->isSimpleIntegerOperand($arg->value)
                    && !$this->isPureNativeIntegerExpression($arg->value))) {
                return false;
            }
        }
        $args = [];
        foreach ($expr->args as $arg) {
            $args[] = $this->parseExprAsValue($arg->value);
        }
        $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::STR);
        $expr->setAttribute(self::ATTR_OWNED_RESULT, true);
        if ($self && $args[0] === $target) {
            $expr->setAttribute(self::ATTR_STRING_ASSIGN_PROBE, [
                $target, 'typephp_try_substr_replace_in_place(' . implode(', ', $args) . ')',
            ]);
        }
        return 'typephp_substr_replace(' . implode(', ', $args) . ')';
    }

    private function substringReplacementLength(Expr\FuncCall $call): ?string
    {
        if (!$this->isContextBuiltinCall($call, 'substr_replace', 3, 4)) {
            return null;
        }
        foreach ($call->args as $arg) {
            if ($this->context->getMaterializedExpression($arg->value) !== null) {
                return null;
            }
        }
        $source = $call->args[0]->value;
        $replacement = $call->args[1]->value;
        if (!$this->isPureCompositionValue($source, Type::STR)
            || (!$this->isSimpleIntegerOperand($call->args[2]->value) && !$this->isComputedNativeInteger($call->args[2]->value))
            || (isset($call->args[3]) && !$this->isSimpleIntegerOperand($call->args[3]->value)
                && !$this->isComputedNativeInteger($call->args[3]->value))) {
            return null;
        }
        // An effectful replacement could rebind the source before it is read.
        if (!$this->isPureCompositionValue($replacement, Type::STR)
            && !($replacement instanceof Expr\Cast\String_ && $this->isPureNativeIntegerExpression($replacement->expr))
            && !($replacement instanceof Expr\BinaryOp\Concat
                && $this->isPureCompositionValue($replacement->left, Type::STR)
                && ($this->isPureCompositionValue($replacement->right, Type::STR)
                    || $this->isPureNativeIntegerExpression($replacement->right)))) {
            return null;
        }
        $args = [];
        foreach ($call->args as $arg) {
            $args[] = $this->parseExprAsValue($arg->value);
        }
        return 'typephp_substr_replace_length(' . implode(', ', $args) . ')';
    }

    private function genMixedStrlen(string $resolver, string $operand): ?string
    {
        // An empty operand means lowering failed; emitting `typephp_mixed_strlen(resolver, )`
        // would produce invalid C++ instead of falling back to the ordinary call.
        return $operand === '' ? null : 'typephp_mixed_strlen(' . $resolver . ', ' . $operand . ')';
    }

    /** Consume byte lengths without allocating the transformed string. */
    private function transformedStringLength(Expr\FuncCall $call): ?string
    {
        if ($this->isNanoMode() || !$call->name instanceof Node\Name) {
            return null;
        }
        $name = $this->resolveStaticFunctionCallTarget($call->name)['lower'];
        $slice = $name === 'substr';
        if (!in_array($name, ['substr', 'strtolower', 'strtoupper', 'trim', 'ltrim', 'rtrim'], true)
            || !$this->isContextBuiltinCall($call, $name, $slice ? 2 : 1, $slice ? 3 : 1)) {
            return null;
        }
        $source = $call->args[0]->value;
        if ($this->context->getMaterializedExpression($source) !== null) {
            return null;
        }
        $bounds = array_slice($call->args, 1);
        foreach ($bounds as $arg) {
            if (!$this->isStableStringOffset($arg->value, $source)) {
                return null;
            }
        }
        $native = $source instanceof Expr\Variable && $this->isPureCompositionValue($source, Type::STR);
        $trim = match ($name) {
            'ltrim' => 1, 'rtrim' => 2, 'trim' => 3, default => 0,
        };
        if ($native && $trim) {
            return null; // genTrimConsumer already handles native strings and masks.
        }
        $input = $native ? $this->parseExpr($source) : $this->mixedStringOperand($source);
        if ($input === null) {
            return null;
        }
        $args = [];
        foreach ($bounds as $arg) {
            $args[] = $this->parseExpr($arg->value);
        }
        // PHP's ASCII case conversions preserve byte length. Reuse the
        // runtime's exact slice and whitespace rules for the other operations.
        $string = $native ? $input . '.str()' : 'Z_STR_P(value.unwrap_ptr())';
        $length = match (true) {
            $slice => 'php::detail::substringSpan(' . $string . ', ' . ($native ? $args[0] : 'offset')
                . ', std::optional<php::Int>{' . ($native ? ($args[1] ?? '') : 'size...') . '}).length',
            $trim !== 0 => 'php::detail::trimSpan({ZSTR_VAL(' . $string . '), ZSTR_LEN(' . $string . ')}, '
                . $trim . ', php::detail::defaultTrimByte).length',
            default => 'ZSTR_LEN(' . $string . ')',
        };
        if ($native) {
            return 'static_cast<php::Int>(' . $length . ')';
        }
        // Bind a field read once. A non-string must still call the inner
        // builtin with its original arity for coercion and diagnostics.
        $parameters = $slice ? ', php::Int offset, auto... size' : '';
        $fallback = 'typephp_string_fallback(' . $this->builtinResolver($name) . ', value'
            . ($slice ? ', offset, size...' : '') . ').length()';
        return '[](const php::Var &value' . $parameters . ') -> php::Int { return EXPECTED(value.isString()) ? '
            . $length . ' : ' . $fallback . '; }(' . implode(', ', [$input, ...$args]) . ')';
    }

    /** Fold a base round trip, optionally with a literal digit prefix. */
    private function prefixedBaseConversion(string $name, Expr\FuncCall $call): ?string
    {
        if ($this->isNanoMode() || $this->isWasiTarget() || $this->noLiteralStrings
            || $this->bigintTypes || $this->decimalTypes || !$this->usesNativeScalarStorage(Type::INT)
            || !$this->rowCall($call, $name, 1, 1)) {
            return null;
        }
        [$encoder, $bits, $digits] = match ($name) {
            'hexdec' => ['dechex', 4, '/^[0-9a-fA-F]+$/D'],
            'octdec' => ['decoct', 3, '/^[0-7]+$/D'],
            'bindec' => ['decbin', 1, '/^[01]+$/D'],
        };
        $concat = $call->args[0]->value;
        if ($this->rowCall($concat, $encoder, 1, 1)
            && $this->isPureNativeIntegerExpression($number = $concat->args[0]->value)) {
            // Negative inputs encode the full unsigned word. The decoder can
            // promote it to double, so keep Zend's conversion on that path.
            return 'php::fn::base_round_trip<' . $bits . '>(' . $this->parseExpr($number) . ')';
        }
        if (!$concat instanceof Expr\BinaryOp\Concat || !$concat->left instanceof Node\Scalar\String_
            || $this->context->getMaterializedExpression($concat) !== null
            || $this->context->getMaterializedExpression($concat->left) !== null) {
            return null;
        }
        $prefix = $concat->left->value;
        $inner = $concat->right;
        if (strlen($prefix) * $bits > 31 || !preg_match($digits, $prefix)
            || !$this->isContextBuiltinCall($inner, $encoder, 1, 1) || $inner->getAttribute('typephpAsync')
            || $this->context->getMaterializedExpression($inner) !== null
            || !$this->isPureNativeIntegerExpression($number = $inner->args[0]->value)) {
            return null;
        }
        return 'php::fn::prefixed_base_decode<' . $bits . '>(' . $this->parseIdentifier($concat->left)
            . ', ' . intval($prefix, 1 << $bits) . 'L, ' . $this->parseExpr($number) . ')';
    }

    private function builtinResultLength(Expr\FuncCall $value): ?string
    {
        // Encoding still runs exactly once, including json_last_error() and exceptions.
        if ($this->canOptimizeRowBuiltins() && $this->rowCall($value, 'json_encode', 1, 3)) {
            return $this->genMixedStrlen($this->builtinResolver('strlen'), $this->parseExprAsValue($value));
        }
        if (!$this->isNanoMode() && $this->isContextBuiltinCall($value, 'hex2bin', 1, 1)
            && $this->isPureCompositionValue($input = $value->args[0]->value, Type::STR)
            && $this->context->getMaterializedExpression($input) === null) {
            return 'typephp_hex2bin_length(' . $this->builtinResolver('hex2bin') . ', '
                . $this->builtinResolver('strlen') . ', ' . $this->parseExpr($input) . ')';
        }
        if (!$this->isNanoMode() && !$this->bigintTypes && !$this->decimalTypes
            && $this->isContextBuiltinCall($value, 'str_repeat', 2, 2)
            && $this->isPureCompositionValue($text = $value->args[0]->value, Type::STR)
            && $this->context->getMaterializedExpression($text) === null
            && $this->isPureNativeIntegerExpression($times = $value->args[1]->value)) {
            return 'typephp_repeat_length(' . $this->parseExpr($text) . ', ' . $this->parseExpr($times) . ')';
        }
        if (($length = $this->transformedStringLength($value)) !== null) {
            return $length;
        }
        if (!$this->isNanoMode() && ($this->isContextBuiltinCall($value, 'implode', 2, 2)
                || $this->isContextBuiltinCall($value, 'join', 2, 2))
            && $this->isStableStringSelection($glue = $value->args[0]->value)
            && ($pieces = $value->args[1]->value) instanceof Expr\Variable
            && $this->context->getMaterializedExpression($pieces) === null
            && $this->isPureCompositionValue($pieces, Type::ARRAY) && $this->getTypedArrayDefinition($pieces) === null) {
            return 'typephp_implode_length(' . $this->parseExprAsValue($glue) . ', ' . $this->parseExpr($pieces) . ')';
        }
        if (!$this->isNanoMode() && $this->isContextBuiltinCall($value, 'strpbrk', 2, 2)
            && ($characters = $value->args[1]->value) instanceof Node\Scalar\String_ && $characters->value !== ''
            && $this->context->getMaterializedExpression($characters) === null
            && $this->context->getMaterializedExpression($subject = $value->args[0]->value) === null
            && ($subject instanceof Expr\BinaryOp\Concat || $this->isPureCompositionValue($subject, Type::STR))) {
            return 'typephp_strpbrk_length(' . $this->builtinResolver('strlen') . ', '
                . $this->parseExprAsValue($subject) . ', ' . $this->parseExpr($characters) . ')';
        }
        if (($length = $this->substringReplacementLength($value)) !== null) {
            return $length;
        }
        if (count($value->args) === 1 && ($arg = $value->args[0]) instanceof Node\Arg
            && $arg->value instanceof Expr\Variable && $this->context->getMaterializedExpression($arg->value) === null) {
            foreach (['reset', 'end', 'current', 'next', 'prev'] as $cursor) {
                if ($this->isContextBuiltinCall($value, $cursor, 1, 1)
                    && ($read = $this->genLocalArrayBuiltin($cursor, $value, [])) !== false
                    && ($call = $this->genMixedStrlen($this->builtinResolver('strlen'), $read)) !== null) {
                    return $call;
                }
            }
            foreach (['array_key_first', 'array_key_last'] as $key) {
                if ($this->isContextBuiltinCall($value, $key, 1, 1)
                    && $this->isPureCompositionValue($arg->value, Type::ARRAY)
                    && $this->getTypedArrayDefinition($arg->value) === null
                    && ($call = $this->genMixedStrlen($this->builtinResolver('strlen'),
                        'php::fn::' . $key . '(' . $this->parseExpr($arg->value) . ')')) !== null) {
                    return $call;
                }
            }
            if ($this->isContextBuiltinCall($value, 'gettype', 1, 1)) {
                foreach ([Type::INT => 'integer', Type::BOOL => 'boolean', Type::FLOAT => 'double'] as $type => $label) {
                    if ($this->usesNativeScalarStorage($type) && $this->isPureCompositionValue($arg->value, $type)) {
                        return $this->genIntegerLiteral(strlen($label));
                    }
                }
            }
        }
        // With scalar literals of equal byte length every replacement preserves
        // strlen, regardless of matches. A fourth (count) argument is observable.
        if (($this->isContextBuiltinCall($value, 'str_replace', 3, 3)
                || $this->isContextBuiltinCall($value, 'str_ireplace', 3, 3))
            && ($search = $value->args[0]->value) instanceof Node\Scalar\String_
            && ($replace = $value->args[1]->value) instanceof Node\Scalar\String_
            && strlen($search->value) === strlen($replace->value)
            && $this->context->getMaterializedExpression($subject = $value->args[2]->value) === null
            && ($subject instanceof Expr\BinaryOp\Concat || $this->isPureCompositionValue($subject, Type::STR))) {
            return 'static_cast<php::Int>((' . $this->parseExprAsValue($subject) . ').length())';
        }
        if (!$this->isNanoMode() && $this->isContextBuiltinCall($value, 'str_replace', 3, 3)
            && $this->isStableStringSelection($search = $value->args[0]->value)
            && $this->isStableStringSelection($subject = $value->args[2]->value)
            && ($this->isStableStringSelection($replace = $value->args[1]->value)
                || ($replace instanceof Expr\Cast\String_ && $this->context->getMaterializedExpression($replace) === null
                    && $this->isPureNativeIntegerExpression($replace->expr)))) {
            return 'typephp_replace_length(' . $this->parseExprAsValue($search) . ', '
                . $this->parseExprAsValue($replace) . ', ' . $this->parseExprAsValue($subject) . ')';
        }
        return null;
    }

    // A nonempty literal pad and a valid mode cannot throw. Keep very
    // large allocations and all conversions with side effects in PHP.
    private function paddedStringLength(Expr\FuncCall $call, Expr\FuncCall $pad): ?string
    {
        $width = $pad->args[1]->value;
        $fill = $pad->args[2]->value ?? null;
        $mode = $pad->args[3]->value ?? null;
        if (!$width instanceof Node\Scalar\Int_ || $width->value < 0 || $width->value > 1048576
            || ($fill !== null && (!$fill instanceof Node\Scalar\String_ || $fill->value === ''))
            || ($mode !== null && (!$mode instanceof Expr\ConstFetch || !in_array(
                $this->resolveGlobalFoldableConstantName($mode), ['STR_PAD_LEFT', 'STR_PAD_RIGHT', 'STR_PAD_BOTH'], true,
            )))) {
            return null;
        }
        $input = $pad->args[0]->value;
        $miss = $this->genTmpVarName();
        $checks = '';
        if (($input instanceof Expr\PropertyFetch || $input instanceof Expr\BinaryOp\Coalesce)
            && ($string = $this->stringConsumerInput($input, $checks, $miss)) !== null) {
            return '[&](auto ' . $miss . ') -> php::Int { ' . $checks
                . 'return std::max<php::Int>(ZSTR_LEN(' . $string . '), ' . $this->genIntegerLiteral($width->value)
                . '); }(' . $this->rowBuiltinFallback($call, Type::INT, true) . ')';
        }
        if ($input instanceof Expr\Variable && $this->isPureCompositionValue($input, Type::STR)
            && $this->context->getMaterializedExpression($input) === null) {
            $length = 'typephp_cast_length(' . $this->parseIdentifier($input) . '.unwrap_ptr())';
        } elseif ($input instanceof Expr\Cast\String_ && $this->context->getMaterializedExpression($input) === null
            && $this->context->getMaterializedExpression($input->expr) === null) {
            $read = $input->expr;
            $suffix = '';
            if ($read instanceof Expr\BinaryOp\Coalesce && ($read->right instanceof Node\Scalar\String_
                || ($read->right instanceof Node\Scalar\Int_ && $this->isNativeIntegerValue($read->right)))) {
                $suffix = ', {' . strlen((string) $read->right->value) . ', true}';
                $read = $read->left;
            }
            if (!$read instanceof Expr\ArrayDimFetch || ($term = $this->integerDimensionTerm($read)) === null) {
                return null;
            }
            $length = 'typephp_cast_length(' . $term[0] . $suffix . ')';
        } else {
            return null;
        }
        return 'typephp_padded_length(' . $length . ', ' . $this->genIntegerLiteral($width->value)
            . ', ' . $this->rowBuiltinFallback($call, Type::INT, true) . ')';
    }

    private function integerStringLength(Expr $value): ?string
    {
        if ($this->context->getMaterializedExpression($value) !== null) {
            return null;
        }
        if ($value instanceof Expr\Cast\String_) {
            $number = $value->expr;
        } elseif ($this->rowCall($value, 'strval', 1, 1)) {
            $number = $value->args[0]->value;
        } else {
            return null;
        }
        return $this->isPureNativeIntegerExpression($number)
            ? 'typephp_integer_length(' . $this->parseExpr($number) . ')' : null;
    }

    private function stringConsumerInput(Expr $expr, string &$checks, string $miss): ?string
    {
        if (($site = $this->plainLoopPropertySite($expr, Type::STR)) !== null && $expr instanceof Expr\PropertyFetch) {
            $slot = $this->genTmpVarName();
            $checks .= "const auto *$slot = php::detail::probeScalarProperty($site); "
                . "if (!$slot || Z_TYPE_P($slot) != IS_STRING) return $miss(); ";
            return "Z_STR_P($slot)";
        }
        $field = $expr instanceof Expr\BinaryOp\Coalesce && $expr->right instanceof Node\Scalar\String_
            ? $expr->left : $expr;
        if ($field instanceof Expr\ArrayDimFetch && $field !== $expr && !$this->noLiteralStrings
            && $this->context->getMaterializedExpression($expr) === null
            && $this->context->getMaterializedExpression($expr->right) === null
            && ($probe = $this->propertyDimensionProbe($field)) !== null) {
            $slot = $this->genTmpVarName();
            $checks .= "const auto *$slot = $probe; if (!$slot || (Z_TYPE_P($slot) > IS_NULL && "
                . "Z_TYPE_P($slot) != IS_STRING)) return $miss(); ";
            return "(Z_TYPE_P($slot) == IS_STRING ? Z_STR_P($slot) : "
                . $this->literalStringPointer($this->parseIdentifier($expr->right)) . ')';
        }
        if ($field instanceof Expr\PropertyFetch && $this->context->getMaterializedExpression($expr) === null
            && ($site = $this->indexedObjectField($field)) !== null) {
            $slot = $this->genTmpVarName();
            $checks .= 'const auto *' . $slot . ' = ' . $site[0] . '.readAt<IS_STRING>(' . $site[1] . '); '
                . 'if (!' . $slot . ') return ' . $miss . '(); ';
            return 'Z_STR_P(' . $slot . ')';
        }
        return $this->borrowedStringOperand($expr, $checks, $miss);
    }

    /** Only inspect borrowed strings while all operands are side-effect free. */
    private function borrowedTransformLength(Expr\FuncCall $outer, Expr\FuncCall $call): ?string
    {
        $checks = '';
        $miss = $this->genTmpVarName();
        if ($this->rowCall($call, 'substr_replace', 4, 4) && $call->args[1]->value instanceof Node\Scalar\String_
            && $this->isPureNativeIntegerExpression($call->args[2]->value)
            && $this->isPureNativeIntegerExpression($call->args[3]->value)
            && ($source = $this->stringConsumerInput($call->args[0]->value, $checks, $miss)) !== null) {
            $startCode = $this->parseExpr($call->args[2]->value);
            $lengthCode = $this->parseExpr($call->args[3]->value);
            // A negative start before the beginning is clamped by substr_replace.
            return '[&](auto ' . $miss . ') -> php::Int { ' . $checks
                . 'if ((' . $startCode . ') < 0 || (' . $lengthCode . ') < 0) return ' . $miss . '(); return ZSTR_LEN('
                . $source . ') - php::detail::substringSpan(' . $source . ', ' . $startCode . ', ' . $lengthCode
                . ').length + ' . strlen($call->args[1]->value->value) . '; }(' . $this->rowBuiltinFallback($outer, Type::INT, true) . ')';
        }
        if ($this->rowCall($call, 'strtolower', 1, 1) || $this->rowCall($call, 'strtoupper', 1, 1)
            || $this->rowCall($call, 'substr', 2, 3)) {
            $input = $call->args[0]->value;
            if ((!$input instanceof Expr\BinaryOp\Coalesce && !$input instanceof Expr\PropertyFetch)
                || ($source = $this->stringConsumerInput($input, $checks, $miss)) === null) {
                return null;
            }
            if (isset($call->args[1])) {
                $offset = $call->args[1]->value;
                $length = $call->args[2]->value ?? null;
                if (!$this->isPureNativeIntegerExpression($offset)
                    || ($length && !$this->isPureNativeIntegerExpression($length))) {
                    return null;
                }
                $result = 'php::detail::substringSpan(' . $source . ', ' . $this->parseExpr($offset) . ', '
                    . ($length ? $this->parseExpr($length) : 'std::nullopt') . ').length';
            } else {
                $result = 'ZSTR_LEN(' . $source . ')';
            }
        } elseif ($this->rowCall($call, 'strtr', 2, 2)) {
            $map = $call->args[1]->value;
            if (!$map instanceof Expr\ArrayDimFetch || !$map->var instanceof Expr\Variable
                || !$this->isPureCompositionValue($map->var, Type::ARRAY)
                || ($args = $this->mixedDimensionReadArguments($map, allowArray: true)) === null
                || ($source = $this->stringConsumerInput($call->args[0]->value, $checks, $miss)) === null) {
                return null;
            }
            $result = 'typephp_translation_length(' . $source . ', typephp_probe_integer_dim(' . $args . '), ' . $miss . ')';
        } elseif ($this->rowCall($call, 'str_replace', 3, 3) || $this->rowCall($call, 'str_ireplace', 3, 3)) {
            $strings = [];
            foreach ($call->args as $arg) {
                if (($str = $this->stringConsumerInput($arg->value, $checks, $miss)) === null) {
                    return null;
                }
                $strings[] = 'php::String(' . $str . ')';
            }
            if ($checks === '') {
                return null;
            }
            $result = 'typephp_replace_length(' . implode(', ', $strings) . ', '
                . $this->escapeBool($this->rowCall($call, 'str_ireplace', 3, 3)) . ')';
        } else {
            $mode = match (true) {
                $this->rowCall($call, 'trim', 2, 2) => 3,
                $this->rowCall($call, 'ltrim', 2, 2) => 1,
                $this->rowCall($call, 'rtrim', 2, 2) => 2,
                default => 0,
            };
            if (!$mode || ($source = $this->stringConsumerInput($call->args[0]->value, $checks, $miss)) === null
                || ($mask = $this->stringConsumerInput($call->args[1]->value, $checks, $miss)) === null || $checks === '') {
                return null;
            }
            $result = 'typephp_trim_length(' . $source . ', ' . $mask . ', ' . $mode . ', ' . $miss . ')';
        }
        return '[&](auto ' . $miss . ') -> php::Int { ' . $checks . 'return ' . $result . '; }('
            . $this->rowBuiltinFallback($outer, Type::INT, true) . ')';
    }

    protected function genStrlen(string $name, Expr\FuncCall $expr, array $config): string|false
    {
        $value = $expr->args[0]->value ?? null;
        if (!$expr->getAttribute('rowBuiltinFallback') && $this->canOptimizeRowBuiltins()
            && $this->rowCall($expr, 'strlen', 1, 1)) {
            $checks = '';
            $miss = $this->genTmpVarName();
            if (($value instanceof Expr\PropertyFetch || ($value instanceof Expr\BinaryOp\Coalesce
                    && ($value->left instanceof Expr\PropertyFetch || $value->left instanceof Expr\ArrayDimFetch)))
                && ($input = $this->stringConsumerInput($value, $checks, $miss)) !== null) {
                return '[&](auto ' . $miss . ') -> php::Int { ' . $checks . 'return ZSTR_LEN(' . $input . '); }('
                    . $this->rowBuiltinFallback($expr, Type::INT, true) . ')';
            }
            if (($length = $this->integerStringLength($value)) !== null) {
                return $length;
            }
            if ($value instanceof Expr\BinaryOp\Concat && $this->context->getMaterializedExpression($value) === null) {
                foreach ([[$value->left, $value->right], [$value->right, $value->left]] as [$part, $literal]) {
                    if ($literal instanceof Node\Scalar\String_
                        && $this->context->getMaterializedExpression($literal) === null
                        && ($length = $this->integerStringLength($part)) !== null) {
                        return '(' . $length . ' + ' . $this->genIntegerLiteral(strlen($literal->value)) . ')';
                    }
                }
            }
            if ($value instanceof Expr\Cast\String_ && $this->context->getMaterializedExpression($value) === null
                && ($local = $this->rowLocal($value->expr)) !== null) {
                return 'typephp_padded_length(typephp_cast_length(' . $local . '.unwrap_ptr()), 0, '
                    . $this->rowBuiltinFallback($expr, Type::INT, true) . ')';
            }
            if ($value instanceof Expr\FuncCall && $this->rowCall($value, 'str_pad', 2, 4)
                && ($length = $this->paddedStringLength($expr, $value)) !== null) {
                return $length;
            }
        }
        if ($value instanceof Expr\PropertyFetch && !$expr->getAttribute('rowBuiltinFallback')
            && $this->rowCall($expr, 'strlen', 1, 1) && $this->canOptimizeRowBuiltins()
            && ($site = $this->plainLoopPropertySite($value, Type::STR)) !== null) {
            return 'typephp_strlen_property(' . $site . ', ' . $this->rowBuiltinFallback($expr, Type::INT, true) . ')';
        }
        if ($value instanceof Expr\FuncCall && $this->rowCall($expr, 'strlen', 1, 1)) {
            if (!$expr->getAttribute('rowBuiltinFallback') && $this->rowCall($value, 'implode', 2, 2)
                && $value->args[0]->value instanceof Node\Scalar\String_
                && ($site = $this->arrayPropertySite($value->args[1]->value)) !== null) {
                return 'typephp_property_join_length(' . $site . ', ' . strlen($value->args[0]->value->value)
                    . ', ' . $this->rowBuiltinFallback($expr, Type::INT, true) . ')';
            }
            if (($length = $this->borrowedRepeatLength($expr, $value)) !== null) {
                return $length;
            }
            foreach (['str_replace', 'str_ireplace'] as $replace) {
                if ($this->rowCall($value, $replace, 3, 3)
                    && ($length = $this->concatStringConsumer($expr, $value->args[2]->value, $replace,
                        $value->args[0]->value, $value->args[1]->value)) !== null) {
                    return $length;
                }
            }
        }
        $key = $value instanceof Expr\Cast\String_ ? $value->expr : null;
        $empty = 0;
        if ($key instanceof Expr\BinaryOp\Coalesce && $key->right instanceof Node\Scalar\String_
            && $this->context->getMaterializedExpression($key) === null) {
            $empty = (int) strlen($key->right->value);
            $key = $key->left;
        }
        if ($key instanceof Expr\FuncCall
            && !$this->isWasiTarget() && !$this->isNanoMode() && $this->usesNativeScalarStorage(Type::INT)
            && !$key->getAttribute('typephpAsync') && $this->context->getMaterializedExpression($value) === null
            && $this->context->getMaterializedExpression($key) === null && $this->isContextBuiltinCall($expr, 'strlen', 1, 1)
            && (($last = $this->isContextBuiltinCall($key, 'array_key_last', 1, 1))
                || $this->isContextBuiltinCall($key, 'array_key_first', 1, 1))) {
            $array = $key->args[0]->value;
            if (!$empty && $array instanceof Expr\Variable && $this->isPureCompositionValue($array, Type::ARRAY)
                && $this->context->getMaterializedExpression($array) === null && $this->getTypedArrayDefinition($array) === null) {
                $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::INT);
                return 'typephp_array_key_length<' . $this->escapeBool($last) . '>(' . $this->parseExpr($array) . ')';
            }
            if (!$expr->getAttribute('rowBuiltinFallback') && $this->canOptimizeRowBuiltins()
                && ($probe = $this->propertyArrayProbe($array)) !== null) {
                return $this->propertyBoundaryKey($expr, $probe, $last, true, $empty);
            }
        }
        if ($value instanceof Expr\FuncCall && !$this->isWasiTarget() && $this->usesNativeScalarStorage(Type::INT)
            && !$value->getAttribute('typephpAsync') && $this->context->getMaterializedExpression($value) === null
            && $this->isContextBuiltinCall($expr, 'strlen', 1, 1)
            && ($length = $this->builtinResultLength($value)) !== null) {
            $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::INT);
            return $length;
        }
        if ($value instanceof Expr\PropertyFetch && $value->var instanceof Expr\StaticCall
            && $value->var->class instanceof Node\Name && $value->name instanceof Node\Identifier
            && $value->name->name === 'value' && $this->usesNativeScalarStorage(Type::INT)
            && $this->isContextBuiltinCall($expr, $name, 1, 1)
            && $this->context->getMaterializedExpression($value) === null
            && $this->context->getMaterializedExpression($value->var) === null
            && !$value->var->getAttribute('typephpAsync')
            && $this->hasClass($class = $this->getNamespacedClassName($this->parseIdentifier($value->var->class)))
            && $this->getClass($class)->enumBackingType === 'string'
            && ($call = $this->directEnumFrom($value->var, $class)) !== null) {
            $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::INT);
            return 'typephp_enum_value_length(' . $call . ')';
        }
        if ($value instanceof Expr\PropertyFetch && $this->usesNativeScalarStorage(Type::INT)
            && $this->isContextBuiltinCall($expr, $name, 1, 1)
            && ($args = $this->propertyProbeArguments($value)) !== null) {
            $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::INT);
            $propertyRead = 'typephp_property_strlen(' . $this->builtinResolver($name) . ', ' . $args . ')';
            if ($value->name->name === 'value') {
                return 'typephp_enum_value_strlen_or(' . $this->parseIdentifier($value->var)
                    . ', [&] { return ' . $propertyRead . '; })';
            }
            return $propertyRead;
        }
        if ($value instanceof Expr\BinaryOp\Coalesce
            && $value->right instanceof Node\Scalar\String_
            && !$this->isWasiTarget() && $this->usesNativeScalarStorage(Type::INT)
            && $this->context->getMaterializedExpression($value) === null
            && $this->isContextBuiltinCall($expr, $name, 1, 1)
            && $this->getCoalesceResultType($value) === Type::VAR
            && ($args = $this->getArrayProbeArguments($value->left)) !== null
        ) {
            $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::INT);
            $length = strlen($value->right->value);
            $fn = $this->getFuncPtr($name);
            return $this->rowByteProbe($value->left, 'return i >= 0 ? 1 : ' . $length . ';',
                'typephp_strlen_dim_or(' . $fn . ', ' . $length . ', base, key, offset)', Type::INT)
                ?? 'typephp_strlen_dim_or(' . $fn . ', ' . $length . ', ' . $args . ')';
        }
        if (!$this->isWasiTarget() && $this->usesNativeScalarStorage(Type::INT)
            && $this->isContextBuiltinCall($expr, $name, 1, 1)) {
            if ($this->nativeEnumDeclarations && $value instanceof Expr\PropertyFetch
                && $this->context->getMaterializedExpression($value) === null
                && $this->isNativeEnum($enum = $this->detectClassOfExpr($value->var))
                && $this->nativeEnumPropertyType($value, $enum) === Type::STR) {
                $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::INT);
                return 'static_cast<php::Int>((' . $this->parseExpr($value) . ').length())';
            }
            if ($value instanceof Expr\PropertyFetch && $value->var instanceof Expr\Variable
                && $value->name instanceof Node\Identifier && $this->context->getMaterializedExpression($value) === null
                && $this->isNativeObjectClass($class = $this->detectClassOfExpr($value->var))
                && ($field = $this->findNativeObjectProperty($class, $value->name->toString())) !== null
                && !$field->nullable && !$field->isStatic() && !$field->getter
                && $this->getNativeObjectPropertyType($field) === Type::STR) {
                $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::INT);
                return 'static_cast<php::Int>((' . $this->parseExpr($value) . ').length())';
            }
            // A replayed callback must report missing offsets before strlen
            // checks the argument type. Coalescing stays silent above.
            if ($this->context->inClosure && $value instanceof Expr\ArrayDimFetch
                && ($read = $this->callbackTypeOperand($value)) !== null
                && ($call = $this->genMixedStrlen($this->builtinResolver($name), $read)) !== null) {
                $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::INT);
                return $call;
            }
            if ($value instanceof Expr\ArrayDimFetch && ($args = $this->mixedDimensionReadArguments(
                $value, allowArray: true, allowReference: $this->canOptimizeRowBuiltins(),
            )) !== null) {
                $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::INT);
                return 'typephp_dim_strlen(' . $this->builtinResolver($name) . ', ' . $args . ')';
            }
            if ($value instanceof Expr\StaticCall && $value->class instanceof Expr\Variable
                && $value->name instanceof Node\Identifier && !$value->args && !$value->getAttribute('typephpAsync')
                && $this->context->getMaterializedExpression($value) === null
                && $this->detectTypeOfExpr($value) === Type::VAR
                && ($call = $this->genMixedStrlen($this->builtinResolver($name), $this->parseExprAsValue($value))) !== null) {
                $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::INT);
                return $call;
            }
            if (($read = $this->mixedReadValue($value)) !== null
                && ($call = $this->genMixedStrlen($this->builtinResolver($name), $read)) !== null) {
                $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::INT);
                return $call;
            }
        }
        return $this->genTrimConsumer($name, $expr, $config);
    }

    private function trimMaskWords(string $mask): string
    {
        $words = [];
        for ($word = 0; $word < 4; $word++) {
            $words[] = 'UINT64_C(0x' . bin2hex(strrev(substr($mask, $word * 8, 8))) . ')';
        }
        return implode(', ', $words);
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
            $maskVar = $this->genTmpVarName();
            $this->addBeforeStmtLine('static constexpr php::fn::TrimMask ' . $maskVar . '(' . $this->trimMaskWords($mask) . ');');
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

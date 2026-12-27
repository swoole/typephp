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
use TypePhp\Type;

/** Optimize proven builtin compositions while preserving evaluation boundaries. */
trait BuiltinContextOptimizer
{
    use RowBuiltinOptimizer;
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
        if (isset($expr->args[2])) {
            $matches = $expr->args[2]->value;
            if (!$matches instanceof Expr\Variable || !is_string($matches->name)
                || $this->isSuperGlobal($matches->name) || $matches->name === 'this'
                || (!$concat && !$this->isPureCompositionValue($source, Type::STR))
                || $this->context->getMaterializedExpression($matches) !== null) {
                return false;
            }
            $local = $this->parseIdentifier($matches);
            if ($this->hasVar($local) && (!$this->hasLocalVar($local) || $this->getRawVarType($local) !== Type::REF
                || $this->hasScopeGlobalVar($local) || $this->hasStaticVar($local))) {
                return false;
            }
        }
        $subject = $concat ? $this->parseExprAsValue($source) : $this->stringBuiltinOperand($source, true);
        if ($subject === null) {
            return false;
        }
        $output = $local === null ? '' : ', ' . $this->parseArgRefVar($expr->args[2], $local);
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
        $arguments = $parameters = [];
        for ($i = 0; $i < $count; ++$i) {
            $value = $expr->args[$i + 1]->value;
            $input = $this->stringBuiltinOperand($value, $count === 1);
            if ($input === null && $this->usesNativeScalarStorage(Type::INT)) {
                if (($value instanceof Expr\Variable || $value instanceof Node\Scalar\Int_)
                    && $this->isSimpleIntegerOperand($value)) {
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
        }
        $output = [];
        foreach ($parts as $part) {
            if (is_string($part)) {
                $output[] = 'TypePhpFormatPart::literal(' . $this->genCharPtr($part, true) . ')';
            } elseif ($part['code'] === 's') {
                $output[] = 'TypePhpFormatPart::text(p' . $part['index'] . ')';
            } else {
                $output[] = 'TypePhpFormatPart::decimal(p' . $part['index'] . ', ' . $part['width'] . ')';
            }
        }
        $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::STR);
        $expr->setAttribute(self::ATTR_OWNED_RESULT, true);
        return 'typephp_sprintf(' . $this->builtinResolver($name) . ', ' . $this->getLiteralString($format)
            . ', [](' . implode(', ', $parameters) . ') { return typephp_try_format('
            . implode(', ', $output) . '); }, ' . implode(', ', $arguments) . ')';
    }

    private function mixedStringTest(Expr\FuncCall $call, string $name, string $test): ?string
    {
        $needle = $call->args[1]->value;
        if (!$needle instanceof Node\Scalar\String_) {
            return null;
        }
        $source = $call->args[0]->value;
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
            $code = $this->consumeStringChain($expr, $expr->args[0]->value, $name, $expr->args[1]->value)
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
        }
        return $this->dispatchFuncCall($name, $expr, $config);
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
            || ($fetch !== null && ($index === null || !$this->isStableStringOffset($index, $source)))
            || ($value = $this->mixedReadValue($source)) === null) {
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
        return $this->mixedExplode($expr) ?? $this->dispatchFuncCall($name, $expr, $config);
    }

    /** Read any integer-indexed explode token, retaining validation before an effectful index. */
    protected function genExplodeItem(Expr\ArrayDimFetch $expr): string|false
    {
        $split = $expr->var;
        $index = $expr->dim;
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

    protected function markMergeAssignment(Expr\Assign $assignment): void
    {
        $call = $assignment->expr;
        if ($call instanceof Expr\FuncCall) { $call->setAttribute('aotMergeTarget', null); }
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
                if ($item === null || $item->byRef || $item->unpack || $item->key !== null
                    || !$this->isPureSyntaxOperand($item->value)) { $pure = false; break; }
            }
        }
        if ($pure) { $call->setAttribute('aotMergeTarget', $name); }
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
        return $this->mixedReadValue($value);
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
            return 'php::fn::' . $name . '(' . $this->getFuncPtr($name) . ', ' . $callArgs . ')';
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
            if (!$this->isSimpleIntegerOperand($arg->value)
                || ($arg->value instanceof Expr\Variable && !$source instanceof Expr\Variable)) {
                return false;
            }
        }
        $input = $this->arrayBuiltinOperand($source);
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
        $merge = $name === 'array_merge';
        $target = $expr->getAttribute('aotMergeTarget');
        if ($merge && !$this->isWasiTarget() && is_string($target)) {
            $other = $this->parseExpr($expr->args[1]->value);
            $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::ARRAY);
            return 'php::fn::arrayMergeAssign(' . $this->parseExpr($expr->args[0]->value) . ', ' . $other . ')';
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
        foreach ([self::ATTR_LOWERED_TYPE, self::ATTR_KNOWN_RESULT_KINDS] as $attribute) {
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
            foreach ($expr->args as $arg) {
                if (!$arg instanceof Node\Arg || $arg->unpack || $arg->byRef
                    || !$this->isPureSyntaxOperand($arg->value)) {
                    return $expr;
                }
            }
            $position = max(0, ($definition['receiver_pos'] ?? 0) - 1);
            // A later receiver slot must not move an effectful receiver behind
            // local argument reads. First-slot consumers preserve that order.
            if ($position !== 0 && !$this->isPureSyntaxOperand($expr->var)) {
                foreach ($expr->args as $arg) {
                    if (!$arg->value instanceof Node\Scalar) {
                        return $expr;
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
            return $this->hasOptimizerSafeReflectedArguments($definition['fn'], $call, []) ? $call : $expr;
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
            $call = $this->stringOperation($name, $expr->args[0]->value, array_slice($expr->args, 1), $config);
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
    private function stringOperation(string $name, Expr $source, array $options, array $config, ?string $receiver = null): ?string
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
        $replace = $name === 'str_replace';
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
            return 'typephp_mixed_replace(' . $this->builtinResolver($name) . ', '
                . $this->parseExpr($expr->args[0]->value) . ', ' . $this->parseExpr($expr->args[1]->value)
                . ', ' . $subject . ')';
        }
        if (($case || $first || $name === 'trim') && !$this->isWasiTarget() && $this->isContextBuiltinCall($expr, $name, 1, 1)
            && ($value = $this->unaryStringOperand($expr->args[0]->value)) !== null) {
            $op = match ($name) {
                'trim' => 'Trim',
                'strtolower' => 'Lower',
                'strtoupper' => 'Upper',
                'ucfirst' => 'UpperFirst',
                'lcfirst' => 'LowerFirst',
            };
            $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::STR);
            return 'typephp_transform_string<TypePhpStringTransform::' . $op . '>('
                . $this->builtinResolver($name) . ', ' . $value . ')';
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
            && ($pieces = $this->mixedReadValue($keys)) !== null) {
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
        if (!$rows instanceof Expr\Variable || !$this->isPureCompositionValue($rows, Type::ARRAY)
            || $this->getTypedArrayDefinition($rows) !== null
            || !($this->isPureCompositionValue($key, Type::STR)
                || ($this->usesNativeScalarStorage(Type::INT) && $this->isNativeIntegerValue($key)))) {
            return false;
        }
        $args = $this->parseExprAsValue($rows) . ', ' . $this->parseExprAsValue($key);
        $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::VAR);
        return 'php::detail::sumColumn(' . $args . ', [&] { return php::call(' . $this->getFuncPtr($name)
            . ', php::VarList{php::callArray(' . $this->getFuncPtr('array_column')
            . ', php::BuiltinArgs{{}, php::VarList{' . $args . '}})}); })';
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

    private function integerCallbackPlan(Expr\ArrowFunction $arrow, int $arity): ?array
    {
        if ($arrow->byRef || $arrow->attrGroups || $arrow->returnType || count($arrow->params) !== $arity) {
            return null;
        }
        $params = [];
        foreach ($arrow->params as $param) {
            if ($param->type || $param->byRef || $param->variadic || $param->default || $param->attrGroups
                || !$param->var instanceof Expr\Variable || !is_string($param->var->name)) {
                return null;
            }
            $params[] = $param->var->name;
        }
        if (!$this->isIntegerCallbackExpression($arrow->expr, $params)) {
            return null;
        }
        return $this->buildNativeLocalClosureCapturePlan($this->collectClosureUses($arrow), $arrow);
    }

    protected function genIntegerArrayReduce(string $name, Expr\FuncCall $expr, array $config): string|false
    {
        if ($this->debug || $this->isWasiTarget() || $this->isNanoMode() || !$this->usesNativeScalarStorage(Type::INT)
            || !$this->isContextBuiltinCall($expr, $name, 3, 3)
            || !$this->hasOptimizerSafeReflectedArguments($name, $expr, $config)
            || !($source = $expr->args[0]->value) instanceof Expr\Variable
            || !$this->isPureCompositionValue($source, Type::ARRAY) || $this->getTypedArrayDefinition($source) !== null
            || $this->context->getMaterializedExpression($source) !== null
            || !($arrow = $expr->args[1]->value) instanceof Expr\ArrowFunction
            || $this->context->getMaterializedExpression($arrow) !== null
            || !$this->isNativeIntegerValue($expr->args[2]->value)
            || ($plan = $this->integerCallbackPlan($arrow, 2)) === null) {
            return false;
        }
        $input = $this->parseExprAsValue($source);
        $initial = $this->parseExprAsValue($expr->args[2]->value);
        $reducer = $this->genLocalLambda($arrow, $plan);
        $fallback = $this->parseExprAsValue($arrow);
        $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::VAR);
        return 'php::detail::reduceIntegers(' . $input . ', ' . $initial . ', ' . $reducer
            . ', [&] { return php::call(' . $this->getFuncPtr($name)
            . ', php::BuiltinArgs{{}, php::VarList{' . $input . ', ' . $fallback . ', ' . $initial . '}}); })';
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
        if ($this->usesNativeScalarStorage(Type::INT) && $this->isNativeIntegerValue($expr->args[0]->value)) {
            $config['args'] = 'i_?i_?s_?s';
            $config['target'] = 'number_format_integer';
        }
        return $this->dispatchFuncCall($name, $expr, $config);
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
            || !$this->isSimpleIntegerOperand($call->args[2]->value)
            || (isset($call->args[3]) && !$this->isSimpleIntegerOperand($call->args[3]->value))) {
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

    private function builtinResultLength(Expr\FuncCall $value): ?string
    {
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

    protected function genStrlen(string $name, Expr\FuncCall $expr, array $config): string|false
    {
        $value = $expr->args[0]->value ?? null;
        if ($value instanceof Expr\Cast\String_ && ($key = $value->expr) instanceof Expr\FuncCall
            && !$this->isWasiTarget() && !$this->isNanoMode() && $this->usesNativeScalarStorage(Type::INT)
            && !$key->getAttribute('typephpAsync') && $this->context->getMaterializedExpression($value) === null
            && $this->context->getMaterializedExpression($key) === null && $this->isContextBuiltinCall($expr, 'strlen', 1, 1)
            && (($last = $this->isContextBuiltinCall($key, 'array_key_last', 1, 1))
                || $this->isContextBuiltinCall($key, 'array_key_first', 1, 1))
            && ($array = $key->args[0]->value) instanceof Expr\Variable && $this->isPureCompositionValue($array, Type::ARRAY)
            && $this->context->getMaterializedExpression($array) === null && $this->getTypedArrayDefinition($array) === null) {
            $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::INT);
            return 'typephp_array_key_length<' . $this->escapeBool($last) . '>(' . $this->parseExpr($array) . ')';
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
            $read = 'typephp_property_strlen(' . $this->builtinResolver($name) . ', ' . $args . ')';
            if ($value->name->name === 'value') {
                return 'typephp_enum_value_strlen_or(' . $this->parseIdentifier($value->var)
                    . ', [&] { return ' . $read . '; })';
            }
            return $read;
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
            if ($value instanceof Expr\ArrayDimFetch && ($args = $this->mixedDimensionReadArguments($value, allowArray: true)) !== null) {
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

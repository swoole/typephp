<?php
/**
 * This file is part of TypePHP.
 *
 * Lowers PHP array literals, dimensions, writable targets, and mixed array initialization.
 */

namespace TypePhp\Parser;

use TypePhp\Type;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\CallLike;
use PhpParser\NodeAbstract;

trait ArrayExpressionTrait
{
    private bool $loweringLiteralArrayTemplate = false;

    /** Fixed C++ storage for side-effect-free operands of direct array APIs. */
    protected function getDirectArrayOperandType(NodeAbstract $expr, string $value): ?string
    {
        if ($expr instanceof Node\Scalar\String_) {
            return Type::STR;
        }
        if ($expr instanceof Node\Scalar\Int_) {
            return $this->usesNativeScalarStorage(Type::INT) && $this->detectTypeOfExpr($expr) === Type::INT
                ? Type::INT : null;
        }
        if (!$this->isVarExpr($expr) || !$this->hasVar($value)
            || $this->hasScopeGlobalVar($value) || $this->hasStaticVar($value)) {
            return null;
        }
        $type = $this->getRawVarType($value);
        return in_array($type, [Type::ARRAY, Type::STR], true)
            || ($type === Type::INT && $this->usesNativeScalarStorage($type)) ? $type : null;
    }

    private function isStableLocalIndex(?Expr $key): bool
    {
        return $key instanceof Expr\Variable && $this->context->getMaterializedExpression($key) === null
            && ($this->isNativeIntegerValue($key) || $this->isPureCompositionValue($key, Type::STR));
    }

    // A computed native integer cannot trigger conversions, diagnostics or callbacks.
    private function isComputedNativeInteger(?Expr $key): bool
    {
        return $key instanceof Expr\BinaryOp && !$this->isWasiTarget() && !$this->bigintTypes && !$this->decimalTypes
            && $this->usesNativeScalarStorage(Type::INT) && $this->isPureNativeIntegerExpression($key);
    }

    /** Read probes can replay a selection only if its condition cannot invoke PHP. */
    private function isSelectedStringKey(Expr $key): bool
    {
        return $key instanceof Expr\Ternary && $key->if !== null && !$this->noLiteralStrings
            && $this->isExactStringKey($key->if) && $this->isExactStringKey($key->else)
            && $this->context->getMaterializedExpression($key) === null
            && $this->context->getMaterializedExpression($key->if) === null
            && $this->context->getMaterializedExpression($key->else) === null
            && !$this->isWasiTarget() && !$this->bigintTypes && !$this->decimalTypes
            && $this->usesNativeScalarStorage(Type::INT) && $this->isPureNativeIntegerExpression($key->cond);
    }

    private function selectedKeyPointer(Expr\Ternary $key): string
    {
        return '((' . $this->parseExpr($key->cond) . ') ? '
            . $this->literalStringPointer($this->parseIdentifier($key->if)) . ' : '
            . $this->literalStringPointer($this->parseIdentifier($key->else)) . ')';
    }

    /** @return array{string, string, bool}|null */
    protected function getDirectArrayDimOperands(
        NodeAbstract $expr, bool $allowMixed = false, bool $allowSelection = false,
    ): ?array {
        if (!$expr instanceof Expr\ArrayDimFetch || $expr->dim === null
            || !$this->isVarExpr($expr->var)
            || $this->context->getMaterializedExpression($expr->dim) !== null
            || $this->context->getMaterializedExpression($expr->var) !== null
            || $this->getTypedArrayAccessDefinition($expr) !== null) {
            return null;
        }
        $array = $this->parseIdentifier($expr->var);
        if ($this->getDirectArrayOperandType($expr->var, $array) !== Type::ARRAY
            && !($allowMixed && $this->isPlainMixedLocal($expr->var, $array))
        ) {
            return null;
        }
        if ($allowSelection && $this->isSelectedStringKey($expr->dim)) {
            return [$array, $this->parseExpr($expr->dim), true];
        }
        if ($this->isComputedNativeInteger($expr->dim)) {
            return [$array, $this->parseExpr($expr->dim), false];
        }
        if (!$this->isVarExpr($expr->dim) && !$expr->dim instanceof Node\Scalar\Int_
            && !$expr->dim instanceof Node\Scalar\String_) {
            return null;
        }
        $key = $this->parseIdentifier($expr->dim);
        if (!($allowMixed && $this->isPlainMixedLocal($expr->dim, $key))
            && !in_array($this->getDirectArrayOperandType($expr->dim, $key), [Type::INT, Type::STR], true)
        ) {
            return null;
        }
        // Integer-looking strings stay on Zend's normalization path, including
        // values whose integer range depends on the target platform.
        return [$array, $key, $this->isExactStringKey($expr->dim)];
    }

    /** Only fold canonical indices representable even on a 32-bit target. */
    private function literalIntegerIndex(Expr $key): ?string
    {
        if (!$key instanceof Node\Scalar\String_ || strlen($key->value) > 9
            || $this->isExactStringKey($key) || $this->context->getMaterializedExpression($key) !== null) {
            return null;
        }
        return $key->value . 'L';
    }

    private function selectedIntegerIndex(Expr\Ternary $key): ?string
    {
        if (!$key->if || !$this->isPureNativeIntegerExpression($key->cond)
            || $this->context->getMaterializedExpression($key) !== null) {
            return null;
        }
        $indices = [];
        foreach ([$key->if, $key->else] as $arm) {
            $index = $arm instanceof Node\Scalar\Int_ && $this->isNativeIntegerValue($arm)
                ? $this->parseIdentifier($arm) : $this->literalIntegerIndex($arm);
            if ($index === null) {
                return null;
            }
            $indices[] = $index;
        }
        return '((' . $this->parseExpr($key->cond) . ') ? ' . $indices[0] . ' : ' . $indices[1] . ')';
    }

    private function isExactStringKey(Expr $key): bool
    {
        return $key instanceof Node\Scalar\String_
            && preg_match('/^(?:0|-?[1-9][0-9]*)$/D', $key->value) !== 1;
    }

    private function copyDimensionValue(Expr $expr): ?string
    {
        $args = $this->dimensionReadArguments($expr);
        return $args === null ? null : 'typephp_copy_dim(' . $args . ')';
    }

    /** Existing string-only consumers take a literal key. */
    private function dimensionReadArguments(Expr $expr): ?string
    {
        if (!$expr instanceof Expr\ArrayDimFetch || !$expr->dim instanceof Node\Scalar\String_) {
            return null;
        }
        return $this->mixedDimensionReadArguments($expr);
    }

    /** Snapshot a static's current value. Never cache its array across calls. */
    private function staticOffsetRead(Expr\ArrayDimFetch $read): ?string
    {
        if ($this->isWasiTarget() || !$read->var instanceof Expr\Variable || !is_string($read->var->name)
            || !$read->dim || $this->context->getMaterializedExpression($read) !== null
            || $this->context->getMaterializedExpression($read->var) !== null
            || $this->getTypedArrayAccessDefinition($read) !== null
            || !$this->isNativeIntegerValue($read->dim)) {
            return null;
        }
        $name = $this->parseIdentifier($read->var);
        return ($this->context->staticVars[$name] ?? null) === Type::ARRAY
            ? $name . ', ' . $this->parseIdentifier($read->dim) : null;
    }

    /** Only pass stable keys, including pure integer expressions on native arrays. */
    private function mixedDimensionReadArguments(
        Expr\ArrayDimFetch $expr,
        bool $exactStringKey = false,
        bool $allowMixedKey = false,
        bool $allowArray = false,
        bool $allowReference = false,
    ): ?string {
        $dim = $expr->dim;
        if ($dim instanceof Expr\Variable) {
            if (!is_string($dim->name) || $this->isSuperGlobal($dim->name)
                || $this->context->getMaterializedExpression($dim) !== null) {
                return null;
            }
        } elseif (!$dim instanceof Node\Scalar\String_ && !$dim instanceof Node\Scalar\Int_
            && !($allowArray && $dim instanceof Expr\BinaryOp)) {
            return null;
        }
        if (!$expr->var instanceof Expr\Variable || !is_string($expr->var->name)
            || $this->isWasiTarget() || $this->isSuperGlobal($expr->var->name)
            || $this->context->getMaterializedExpression($expr) !== null
            || $this->getTypedArrayAccessDefinition($expr) !== null
            || $this->getLiteralArrayElement($expr) !== null
            || $this->detectDeclaredClassOfExpr($expr->var) !== '') {
            return null;
        }
        $base = $this->parseIdentifier($expr->var);
        if ($this->context->getConstantLiteral($base) !== null
            || $this->context->getMaterializedExpression($expr->var) !== null) {
            return null;
        }
        if ($dim instanceof Expr\BinaryOp) {
            return $this->getDirectArrayOperandType($expr->var, $base) === Type::ARRAY && $this->isComputedNativeInteger($dim)
                ? $base . ', ' . $this->parseExpr($dim) : null;
        }
        $key = $this->parseIdentifier($dim);
        // Only consumers with an item() fallback can accept the original mixed offset.
        $mixedKey = $allowMixedKey && $this->isPlainMixedLocal($dim, $key);
        $mixedBase = $this->isPlainMixedLocal($expr->var, $base) && $this->detectTypeOfExpr($expr->var) === Type::VAR;
        // A read-only consumer may unwrap a local reference (e.g. preg_match
        // output) if it snapshots the value before any PHP conversion.
        $reference = $allowReference && $this->isRowFieldKey($dim) && $this->hasLocalVar($base)
            && $this->getRawVarType($base) === Type::REF && !$this->hasScopeGlobalVar($base) && !$this->hasStaticVar($base);
        if (!$mixedBase && !$reference
            && !(($mixedKey || $allowArray) && $this->getDirectArrayOperandType($expr->var, $base) === Type::ARRAY)) {
            return null;
        }
        if (!$mixedKey && !in_array($this->getDirectArrayOperandType($dim, $key), [Type::INT, Type::STR], true)) {
            return null;
        }
        if ($exactStringKey && $this->isExactStringKey($dim)) {
            $key = $this->literalStringPointer($key);
        }
        return $base . ', ' . $key;
    }

    private function isPlainArrayProperty(NodeAbstract $expr): bool
    {
        return $expr instanceof Expr\PropertyFetch && $expr->name instanceof Node\Identifier
            && $expr->var instanceof Expr\Variable && $expr->var->name === 'this'
            && $this->classDef && !$this->classDef->trait && !$this->classDef->nativeObject
            && $this->isFinalClass($this->getFullClassName()) && $this->classDef->extends === ''
            && $this->context->getMaterializedExpression($expr) === null
            && ($property = $this->findReadablePropertyDefinition($expr)) !== null
            && $property->type === Type::ARRAY && $property->getter === null
            && !$this->objectTypeDeclaresMethod($this->getFullClassName(), '__get')
            && !$this->objectTypeDeclaresMethod($this->getFullClassName(), '__isset')
            && $property->typedArray === null && !$property->nullable
            && $property->setter === null && !$property->isReadonly();
    }

    private function arrayProbeKey(?Expr $dim): ?string
    {
        if (!($dim instanceof Node\Scalar\String_ || $dim instanceof Node\Scalar\Int_
            || ($dim instanceof Expr\Variable && is_string($dim->name) && !$this->isSuperGlobal($dim->name)))
            || $this->context->getMaterializedExpression($dim) !== null) {
            return null;
        }
        $key = $this->parseIdentifier($dim);
        if (!in_array($this->getDirectArrayOperandType($dim, $key), [Type::INT, Type::STR], true)
            && !$this->isPlainMixedLocal($dim, $key)) {
            return null;
        }
        return $this->isExactStringKey($dim) ? '(' . $key . ').str()' : $key;
    }

    /**
     * Borrow the key only for a read from a plain array. A missing row field
     * needs ordinary evaluation. A missing bucket in the outer table is a
     * successful probe returning undef().
     * Consume the result in the same full expression as the table.
     */
    private function rowLookupProbe(Expr $base, Expr $key, bool $allowLiteral = false): ?string
    {
        if ((!$key instanceof Expr\ArrayDimFetch && !$key instanceof Expr\Variable && !$key instanceof Expr\BinaryOp\Coalesce)
            || !$this->canOptimizeRowBuiltins() || $this->context->getMaterializedExpression($base) !== null
            || $this->context->getMaterializedExpression($key) !== null) {
            return null;
        }
        $input = null;
        if (($path = $this->rowFieldPath($key, $input)) !== null) {
            $offset = 'php::detail::probeDim(' . $input . '.unwrap_ptr(), ' . $path . ')';
        } elseif ($key instanceof Expr\ArrayDimFetch && ($args = $this->getDirectArrayDimOperands($key)) !== null) {
            $offset = 'php::detail::probeDim(' . $args[0] . '.const_ptr(), ' . $args[1] . ')';
        } elseif ($key instanceof Expr\BinaryOp\Coalesce && $key->right instanceof Node\Scalar\String_
            && $this->context->getMaterializedExpression($key->right) === null
            && ($path = $this->rowFieldPath($key->left, $input)) !== null) {
            // Only a missing or null field selects the literal. A null pointer
            // requests ordinary evaluation, including overloaded offsets.
            $offset = '[](const zval *key, const zval *otherwise) { return key && Z_TYPE_P(key) <= IS_NULL '
                . '? otherwise : key; }(php::detail::probeDim(' . $input . '.unwrap_ptr(), ' . $path . '), ('
                . $this->parseIdentifier($key->right) . ').const_ptr())';
        } elseif (($local = $this->rowLocal($key)) !== null) {
            $offset = $local . '.unwrap_ptr()';
        } else {
            return null;
        }
        if ($base instanceof Expr\Variable && is_string($base->name) && !$this->isSuperGlobal($base->name)
            && $this->getTypedArrayDefinition($base) === null
            && $this->getDirectArrayOperandType($base, $localTable = $this->parseIdentifier($base)) === Type::ARRAY) {
            return $this->borrowedLookupProbe($localTable . '.const_ptr()', $offset);
        }
        if (!$allowLiteral || !$base instanceof Expr\Array_) {
            return null;
        }
        $table = $this->parseCachedArray($base, borrow: true);
        return $table === null ? null : $this->borrowedLookupProbe($table, $offset);
    }

    /** Both zval pointers must remain valid until the caller consumes the bucket. */
    private function borrowedLookupProbe(string $table, string $offset): string
    {
        // A dynamic string can be a canonical integer key. The raw
        // zend_string* overload of findDim is for known non-numeric keys.
        return '[](const zval *base, const zval *key) -> const zval * { '
            . 'if (UNEXPECTED(!key || !base || Z_TYPE_P(base) != IS_ARRAY)) return nullptr; '
            . 'auto *table = Z_ARRVAL_P(base); const zval *bucket; zend_ulong index; '
            . 'if (Z_TYPE_P(key) == IS_LONG) bucket = php::detail::findDim(table, Z_LVAL_P(key)); '
            . 'else if (Z_TYPE_P(key) == IS_STRING) bucket = ZEND_HANDLE_NUMERIC(Z_STR_P(key), index) '
            . '? php::detail::findDim(table, static_cast<php::Int>(index)) : php::detail::findDim(table, Z_STR_P(key)); '
            . 'else return nullptr; if (!bucket) return php::undef(); '
            . 'if (Z_TYPE_P(bucket) == IS_INDIRECT) return nullptr; ZVAL_DEREF(bucket); return bucket; '
            . '}(' . $table . ', ' . $offset . ')';
    }

    private function rowLookupRead(NodeAbstract $read, bool $allowLiteral = false): ?string
    {
        if (!$read instanceof Expr\ArrayDimFetch || !$read->dim
            || $this->context->getMaterializedExpression($read) !== null
            || $this->getTypedArrayAccessDefinition($read) !== null) {
            return null;
        }
        return $this->rowLookupProbe($read->var, $read->dim, $allowLiteral);
    }

    private function rowLookupPresence(NodeAbstract $read, bool $empty, string $fallback): string
    {
        if (($lookup = $this->rowLookupRead($read)) === null) {
            return $fallback;
        }
        $miss = $empty ? '!slot || Z_TYPE_P(slot) == IS_OBJECT' : '!slot';
        $test = $empty ? '!zend_is_true(slot)' : 'Z_TYPE_P(slot) > IS_NULL';
        return '[](const zval *slot, auto fallback) { if (UNEXPECTED(' . $miss . ')) return fallback(); '
            . 'return ' . $test . '; }(' . $lookup . ', [&]() { return ' . $fallback . '; })';
    }

    /** Probe a grouped field only in an isset context. Missing groups are
     * silent, but a non-array group may implement ArrayAccess. */
    private function coalescedRowLookup(NodeAbstract $read, bool $allowLiteral = false): ?string
    {
        if (!$read instanceof Expr\ArrayDimFetch || !$read->var instanceof Expr\ArrayDimFetch) {
            return $this->rowLookupRead($read, $allowLiteral);
        }
        if (!$this->canOptimizeRowBuiltins() || !$this->isRowFieldKey($read->dim)
            || $this->context->getMaterializedExpression($read) !== null
            || $this->getTypedArrayAccessDefinition($read) !== null
            || ($group = $this->rowLookupRead($read->var)) === null
            || ($field = $this->arrayProbeKey($read->dim)) === null) {
            return null;
        }
        return '[](const zval *group, auto field) -> const zval * { '
            . 'if (!group || Z_TYPE_P(group) <= IS_NULL) return group; '
            . 'return php::detail::probeDim(group, field); }(' . $group . ', ' . $field . ')';
    }

    /** Consume the bucket before evaluating another operand or committing the sum. */
    private function integerLookupTerm(Expr $term): ?string
    {
        $coalesce = $term instanceof Expr\BinaryOp\Coalesce;
        if ($this->context->getMaterializedExpression($term) !== null
            || ($lookup = $coalesce ? $this->coalescedRowLookup($term->left, true) : $this->rowLookupRead($term, true)) === null) {
            return null;
        }
        if (!$coalesce) {
            return 'typephp_integer_dim(' . $lookup . ')';
        }
        if ($term->right instanceof Node\Scalar\Int_ && $this->isNativeIntegerValue($term->right)) {
            return 'typephp_integer_dim(' . $lookup . ', {' . $this->parseIdentifier($term->right) . ', true})';
        }
        if ($term->right instanceof Expr\UnaryMinus && $term->right->expr instanceof Node\Scalar\Int_
            && $term->right->expr->value >= 0 && $this->isNativeIntegerValue($term->right->expr)
            && $this->context->getMaterializedExpression($term->right) === null) {
            return 'typephp_integer_dim(' . $lookup . ', {-' . $this->parseIdentifier($term->right->expr) . ', true})';
        }
        if ($term->right instanceof Expr\ArrayDimFetch
            && ($fallback = $this->integerDimensionTerm($term->right, true)) !== null) {
            return '[](const zval *slot, auto otherwise) { return slot && Z_TYPE_P(slot) <= IS_NULL '
                . '? otherwise() : typephp_integer_dim(slot); }(' . $lookup
                . ', [&]() { return typephp_integer_dim(' . $fallback[0] . '); })';
        }
        return null;
    }

    /**
     * A non-array at any depth must be able to replay the entire operation
     * chain without evaluating a key twice.
     */
    protected function getArrayProbeArguments(NodeAbstract $expr, bool $allowColumn = false): ?string
    {
        if ($this->isWasiTarget() || !$expr instanceof Expr\ArrayDimFetch) {
            return null;
        }
        if ($expr->dim instanceof Expr\BinaryOp) {
            return $this->mixedDimensionReadArguments($expr, allowArray: true);
        }
        if ($expr->dim instanceof Expr\Ternary && $expr->var instanceof Expr\ArrayDimFetch
            && $expr->var->var instanceof Expr\Variable && $this->isPureCompositionValue($expr->var->var, Type::ARRAY)
            && $this->isRowFieldKey($expr->var->dim) && $this->isSelectedStringKey($expr->dim)
            && $this->context->getMaterializedExpression($expr) === null
            && $this->getTypedArrayAccessDefinition($expr) === null
            && ($parent = $this->getArrayProbeArguments($expr->var)) !== null) {
            return $parent . ', ' . $this->selectedKeyPointer($expr->dim);
        }
        if ($expr->dim instanceof Expr\Ternary
            && $this->context->getMaterializedExpression($expr) === null
            && $this->context->getMaterializedExpression($expr->var) === null
            && ($operands = $this->getDirectArrayDimOperands($expr, allowSelection: true)) !== null) {
            return $operands[0] . ', (' . $operands[1] . ').str()';
        }
        // With a single direct array receiver only the key can invoke user
        // code. Snapshot the field once, even on a probe miss.
        if (($expr->dim instanceof Expr\PropertyFetch
                || ($expr->dim instanceof Expr\ArrayDimFetch && $this->canOptimizeRowBuiltins()))
            && $expr->var instanceof Expr\Variable
            && is_string($expr->var->name) && !$this->isSuperGlobal($expr->var->name)
            && $this->context->getMaterializedExpression($expr) === null
            && $this->context->getMaterializedExpression($expr->var) === null
            && $this->getTypedArrayAccessDefinition($expr) === null) {
            $root = $this->parseIdentifier($expr->var);
            if ($this->getDirectArrayOperandType($expr->var, $root) === Type::ARRAY) {
                if (($key = $this->propertyProbeArguments($expr->dim)) !== null) {
                    return $root . ', typephp_copy_property(' . $key . ')';
                }
                if (($key = $this->copyDimensionValue($expr->dim)) !== null) {
                    return $root . ', ' . $key;
                }
            }
        }
        $keys = [];
        while ($expr instanceof Expr\ArrayDimFetch) {
            // Bound recursive template instantiations for unusually deep paths.
            if (count($keys) >= 16 || $this->context->getMaterializedExpression($expr) !== null) {
                return null;
            }
            if ($this->getTypedArrayAccessDefinition($expr) !== null
                || ($key = $this->arrayProbeKey($expr->dim)) === null) {
                return null;
            }
            // A fallback getter in array_column can mutate a variable offset.
            // Only literals are independent of the call's evaluation order.
            $allowColumn = $allowColumn && !$this->isArrayDimFetchUpdate($expr) && $this->isRowFieldKey($expr->dim);
            $keys[] = $key;
            $expr = $expr->var;
        }
        if ($allowColumn && $expr instanceof Expr\FuncCall && ($column = $this->rowColumnResult($expr)) !== null) {
            return $column . ', ' . implode(', ', array_reverse($keys));
        }
        if ($this->isPlainArrayProperty($expr)) {
            return $this->parsePropertyPresenceValue($expr) . ', ' . implode(', ', array_reverse($keys));
        }
        if (!$expr instanceof Expr\Variable || !is_string($expr->name) || $this->isSuperGlobal($expr->name)) {
            return null;
        }
        $root = $this->parseIdentifier($expr);
        if (!$this->hasVar($root) || $this->hasScopeGlobalVar($root) || $this->hasStaticVar($root)
            || $this->isStdContainer($root) || $this->isNativeObjectVar($root)
            || !in_array($this->getRawVarType($root), [Type::ARRAY, Type::VAR], true)
        ) {
            return null;
        }
        return $root . ', ' . implode(', ', array_reverse($keys));
    }

    /**
     * Probe $row['field'][$i] or $row[0][$i] without invoking ArrayAccess. Only a real string
     * can skip the original nested read, including its missing-key semantics.
     */
    private function rowByteProbe(NodeAbstract $read, string $body, string $fallback, string $type = Type::BOOL): ?string
    {
        $input = null;
        if (!$read instanceof Expr\ArrayDimFetch || !$read->var instanceof Expr\ArrayDimFetch
            || !$read->dim || !$this->canOptimizeRowBuiltins() || !$this->isSimpleIntegerOperand($read->dim)
            || $this->context->getMaterializedExpression($read) !== null
            || $this->getTypedArrayAccessDefinition($read) !== null
            || ($key = $this->rowFieldKey($read->var, $input, allowArray: true)) === null) {
            return null;
        }
        $parameter = $read->var->dim instanceof Node\Scalar\Int_ ? 'const auto &key' : 'zend_string *key';
        return '[&](php::Var &base, ' . $parameter . ', php::Int offset) -> ' . $type . ' { '
            . 'const auto *field = php::detail::probeDim(base.unwrap_ptr(), key); '
            . 'if (field && Z_TYPE_P(field) == IS_STRING) { '
            . 'const auto i = php::String::normalizeOffset(offset, Z_STRLEN_P(field)); ' . $body . ' } '
            . 'return ' . $fallback . '; }(' . $input . ', ' . $key . ', ' . $this->parseExpr($read->dim) . ')';
    }

    /** Restore the original PHP key type for an ordinary byte read on a probe miss. */
    private function rowByteRead(Expr\ArrayDimFetch $field): string
    {
        $key = $field->dim instanceof Node\Scalar\Int_ ? 'key' : 'php::Str(key)';
        return 'typephp_copy_nested_dim(offset, base, ' . $key . ')';
    }

    /** @return array{string, string}|null A stable local and a pure integer offset. */
    protected function mixedStringOffsetOperands(Expr\ArrayDimFetch $read): ?array
    {
        if ($this->isWasiTarget() || $this->isNanoMode() || !$this->usesNativeScalarStorage(Type::INT)
            || !$read->var instanceof Expr\Variable || !$read->dim || !$this->isSimpleIntegerOperand($read->dim)
            || $this->context->getMaterializedExpression($read) !== null
            || $this->getTypedArrayAccessDefinition($read) !== null || $this->getLiteralArrayElement($read) !== null
            || $this->detectDeclaredClassOfExpr($read->var) !== ''
            || ($input = $this->mixedReadValue($read->var)) === null) {
            return null;
        }
        return [$input, $this->parseExpr($read->dim)];
    }

    protected function mixedStringOffsetTest(
        Expr\ArrayDimFetch $read, ?Node\Scalar\String_ $literal = null, bool $empty = false,
    ): ?string {
        if ($read->var instanceof Expr\ArrayDimFetch) {
            if ($empty) {
                return $this->rowByteProbe($read, "return i < 0 || Z_STRVAL_P(field)[i] == '0';",
                    'typephp_empty_dim(base, key, offset)');
            }
            if ($literal === null) {
                return $this->rowByteProbe($read, 'return i >= 0;', 'typephp_isset_dim(base, key, offset)');
            }
            if (strlen($literal->value) !== 1 || $this->context->getMaterializedExpression($literal) !== null) {
                return null;
            }
            return $this->rowByteProbe($read,
                'if (i >= 0) return static_cast<unsigned char>(Z_STRVAL_P(field)[i]) == ' . ord($literal->value) . ';',
                'php::sameString(' . $this->rowByteRead($read->var) . ', '
                . $this->parseIdentifier($literal) . ')');
        }
        if (($literal !== null && strlen($literal->value) !== 1)
            || ($operands = $this->mixedStringOffsetOperands($read)) === null) {
            return null;
        }
        [$input, $offset] = $operands;
        $body = '[](php::Var &input, php::Int offset) -> bool { if (input.isString()) { '
            . 'const auto *s = Z_STR_P(input.unwrap_ptr()); const auto i = php::String::normalizeOffset(offset, ZSTR_LEN(s)); ';
        if ($empty) {
            $body .= "return i < 0 || ZSTR_VAL(s)[i] == '0'; } return typephp_empty_dim(input, offset);";
        } elseif ($literal === null) {
            $body .= 'return i >= 0; } return typephp_isset_dim(input, offset);';
        } else {
            // Out-of-range reads must retain the ordinary diagnostics. A zero
            // byte is a real character and must not match a missing offset.
            $body .= 'if (i >= 0) return static_cast<unsigned char>(ZSTR_VAL(s)[i]) == '
                . ord($literal->value) . '; zend_error(E_WARNING, "Uninitialized string offset " ZEND_LONG_FMT, offset); '
                . 'php::throwErrorIfOccurred(); return false; } return php::sameString(typephp_read_dim(input, offset), '
                . $this->parseIdentifier($literal) . ');';
        }
        return $body . ' }(' . $input . ', ' . $offset . ')';
    }

    /** Evaluate the key first and let Zend handle null offsets, including the PHP 8.5 diagnostic. */
    private function boundaryLookupRead(string $key, string $table, string $mode, bool $issetOnly): string
    {
        $object = $issetOnly
            ? 'if (table.isObject()) return php::exists(table, {{php::ArrayDimFetch, key}}) '
                . '? php::Var(true) : php::Var(nullptr); ' : '';
        return '[](php::Var key, auto receiver) { php::Var table = receiver(); ' . $object . 'php::Var result; '
            . 'zend_fetch_dimension_const(result.ptr(), table.unwrap_ptr(), key.unwrap_ptr(), ' . $mode . '); '
            . 'php::throwErrorIfOccurred(); return result; }(' . $key . ', [&]() { return ' . $table . '; })';
    }

    /**
     * In $table[$row['id']], only the outer lookup can be silent. Keep the
     * key and result owned across offsetGet, warnings and exception handlers.
     */
    private function callbackLookupRead(NodeAbstract $expr, bool $silent, bool $issetOnly = false): ?string
    {
        if (!$this->context->inClosure || !$expr instanceof Expr\ArrayDimFetch || !$expr->dim
            || $this->isArrayDimFetchUpdate($expr) || $this->context->getMaterializedExpression($expr) !== null
            || $this->context->getMaterializedExpression($expr->var) !== null) {
            return null;
        }
        $mode = $silent ? 'BP_VAR_IS' : 'BP_VAR_R';
        if ($this->callbackBoundaryKey($expr->dim) !== null && !$this->isWasiTarget() && !$this->isNanoMode()) {
            if ($expr->var instanceof Expr\ArrayDimFetch) {
                $table = $this->callbackTypeOperand($expr->var, $silent);
            } elseif ($expr->var instanceof Expr\Variable && is_string($expr->var->name)
                && !$this->isSuperGlobal($expr->var->name) && $this->getTypedArrayDefinition($expr->var) === null
                && $this->isPureCompositionValue($expr->var, Type::ARRAY)) {
                $table = $this->parseIdentifier($expr->var);
            } else {
                return null;
            }
            if ($table === null) {
                return null;
            }
            return $this->boundaryLookupRead($this->parseExprAsValue($expr->dim), $table, $mode, $issetOnly);
        }
        if (!$silent && !$this->isWasiTarget() && !$this->isNanoMode() && $this->isRowFieldKey($expr->dim)
            && ($this->callbackMergePlan($expr->var) !== null
                || ($expr->dim instanceof Node\Scalar\Int_ && ($this->rowCall($expr->var, 'array_slice', 2, 4)
                    || $this->callbackArrayTransform($expr->var) !== null)))) {
            // Own the array through the read, including a possible missing-key handler.
            $table = $this->parseExprAsValue($expr->var);
            $key = $this->parseIdentifier($expr->dim);
        } elseif ($expr->getAttribute('callbackTableLookup') && $this->getTypedArrayDefinition($expr->var) === null
            && $this->isPureCompositionValue($expr->var, Type::ARRAY)) {
            $table = $this->parseIdentifier($expr->var);
            $key = $expr->dim instanceof Expr\ArrayDimFetch
                ? $this->callbackTypeOperand($expr->dim) : $this->parseExprAsValue($expr->dim);
        } else {
            return null;
        }
        if ($key === null) {
            return null;
        }
        return '[](php::Array table, php::Var key) { php::Var result; '
            . 'zend_fetch_dimension_const(result.ptr(), table.unwrap_ptr(), key.unwrap_ptr(), ' . $mode . '); '
            . 'php::throwErrorIfOccurred(); return result; }(' . $table . ', ' . $key . ')';
    }

    protected function parseDirectArrayPresence(NodeAbstract $expr, bool $getValue, ?string $result = null): ?string
    {
        if ($expr instanceof Expr\ArrayDimFetch && $expr->dim instanceof Expr\FuncCall
            && ($presence = $this->rowBoundaryPresence($expr, $getValue, $result)) !== null) {
            return $presence;
        }
        if ($expr instanceof Expr\ArrayDimFetch && $expr->var instanceof Expr\FuncCall
            && ($presence = $this->rowArrayPresence($expr, $getValue, $result)) !== null) {
            return $presence;
        }
        if (($read = $this->callbackLookupRead($expr, true, !$getValue)) !== null) {
            if ($getValue) {
                $result ??= $this->addTmpVar(Type::VAR);
                $expr->setAttribute('chainOpResult', $result);
                $read = '(' . $result . ' = ' . $read . ')';
            }
            return '(Z_TYPE_P(' . $read . '.unwrap_ptr()) > IS_NULL)';
        }
        $operands = $this->getDirectArrayDimOperands($expr, allowSelection: true);
        if ($operands === null) {
            if (!$getValue && $expr instanceof Expr\ArrayDimFetch
                && ($test = $this->mixedStringOffsetTest($expr)) !== null) {
                return $test;
            }
            $args = $this->getArrayProbeArguments($expr, allowColumn: true);
            if ($args === null) {
                return null;
            }
            if (!$getValue) {
                return $this->rowLookupPresence($expr, false, 'typephp_isset_dim(' . $args . ')');
            }
            $result ??= $this->addTmpVar(Type::VAR);
            $expr->setAttribute('chainOpResult', $result);
            if (($byte = $this->rowByteProbe($expr,
                'if (i < 0) { ' . $result . ' = nullptr; return false; } '
                . $result . ' = php::Str(ZSTR_CHAR(static_cast<unsigned char>(Z_STRVAL_P(field)[i]))); return true;',
                'typephp_fetch_dim(' . $result . ', base, key, offset)')) !== null) {
                return $byte;
            }
            return 'typephp_fetch_dim(' . $result . ', ' . $args . ')';
        }
        [$array, $key, $exactStringKey] = $operands;
        if (!$getValue && $this->canOptimizeRowBuiltins() && $expr instanceof Expr\ArrayDimFetch
            && $expr->dim && ($this->isNativeIntegerValue($expr->dim) || $this->isStableLocalIndex($expr->dim))) {
            return 'typephp_isset_dim(' . $array . ', ' . $key . ')';
        }
        $method = $exactStringKey ? 'issetStringKey' : 'issetValue';
        if ($exactStringKey) {
            $key = $this->literalStringPointer($key);
            if (!$getValue && $this->context->inContinuableLoop && !$this->isWasiTarget()) {
                return 'typephp_isset_dim(' . $array . ', ' . $key . ')';
            }
        }
        if ($getValue) {
            $result ??= $this->addTmpVar(Type::VAR);
            $expr->setAttribute('chainOpResult', $result);
        }
        return $array . '.' . $method . '(' . $key . ($getValue ? ', ' . $result : '') . ')';
    }

    protected function prepareLiteralArrayShapes(NodeAbstract|array|null $body): void
    {
        $analyzer = new \TypePhp\Analysis\LiteralArrayAnalyzer();
        $statements = is_array($body) ? $body : [];
        $candidates = $analyzer->analyze(
            $statements,
            fn(Expr\FuncCall $call): bool => $this->isContextBuiltinCall($call, 'array_merge', 2, 2),
        );
        foreach ($candidates as $name => $_) {
            if ($this->hasVar($this->escapeVarName($name))) {
                unset($candidates[$name]);
            }
        }
        $this->context->setLiteralArrayCandidates($candidates);
        $nameReaders = ['compact', 'get_defined_vars'];
        foreach ($this->useFunctions as $alias => $target) {
            if (in_array(strtolower(ltrim($target, '\\')), $nameReaders, true)) {
                $nameReaders[] = strtolower($alias);
            }
        }
        $this->context->setConstantLiteralCandidates(
            $this->functionDef === null || $this->functionDef->returnsByRef
                || $this->functionDef->generator || $this->inGeneratorBody
                || $this->isWasiTarget()
                ? [] : $analyzer->constantBindings($statements, $candidates, $nameReaders),
        );
    }

    protected function getLiteralArrayShape(NodeAbstract $expr): ?array
    {
        if ($this->isVarExpr($expr)) {
            return $this->context->getLiteralArrayShape($this->parseIdentifier($expr));
        }
        if ($expr instanceof Expr\ArrayDimFetch) {
            return $this->getLiteralArrayElement($expr)['items'] ?? null;
        }
        if (!$expr instanceof Expr\Array_) {
            return null;
        }
        $shape = [];
        foreach ($expr->items as $item) {
            if ($item === null || $item->unpack || $item->byRef
                || ($item->key !== null && !$item->key instanceof Node\Scalar\Int_
                    && !$item->key instanceof Node\Scalar\String_)) {
                return null;
            }
            $type = $this->detectTypeOfExpr($item->value);
            if ($this->varIntTypes && $type === Type::INT && $this->exprCanOverflowInt($item->value)) {
                $type = Type::VAR;
            }
            if (!in_array($type, [Type::INT, Type::FLOAT, Type::BOOL, Type::STR, Type::ARRAY, Type::OBJECT], true)) {
                $type = Type::VAR;
            }
            $class = $type === Type::OBJECT ? $this->detectClassOfExpr($item->value) : '';
            // A stored object may have a runtime subclass. Keep dispatch exact
            // only where the declaration itself excludes overrides.
            if ($class !== '' && !$this->isFinalClass($class)) {
                $class = '';
            }
            $entry = ['type' => $type, 'class' => $class,
                'items' => $item->value instanceof Expr\Array_ ? $this->getLiteralArrayShape($item->value) : null];
            if ($item->key !== null) {
                $shape[$item->key->value] = $entry;
            } else {
                if (array_key_exists(PHP_INT_MAX, $shape)) {
                    return null;
                }
                $shape[] = $entry;
            }
        }
        return $shape;
    }

    protected function getLiteralArrayElement(Expr\ArrayDimFetch $expr): ?array
    {
        if (!$expr->dim instanceof Node\Scalar\Int_ && !$expr->dim instanceof Node\Scalar\String_) {
            return null;
        }
        $shape = $this->getLiteralArrayShape($expr->var);
        return $shape[$expr->dim->value] ?? null;
    }

    protected function parseArray(Expr\Array_ $node): string
    {
        return $this->parseCachedArray($node, borrow: false) ?? $this->parseUncachedArray($node);
    }

    private function parseCachedArray(Expr\Array_ $node, bool $borrow): ?string
    {
        $node->setAttribute('aotLiteralArrayCache', false);
        $bindings = [];
        if (!$this->loweringLiteralArrayTemplate && !$this->bigintTypes && !$this->decimalTypes
            && $node->items !== [] && $this->isCacheableArrayLiteral($node, $bindings)) {
            // The same source (e.g. [self::MODE]) can bind differently in
            // each trait consumer. Keep existing IDs for plain literals.
            $key = $this->printer->prettyPrintExpr($node);
            if ($bindings !== []) {
                $key .= "\0" . serialize($bindings);
            }
            $id = $this->getStableIdRegistry()->allocate('literal-array', $key);
            $this->loweringLiteralArrayTemplate = true;
            try {
                $initializer = $this->withFunctionContext(new \TypePhp\Context\FunctionContext(), function () use ($node): string {
                    $value = $this->parseUncachedArray($node);
                    return $this->genScopeVarDecl() . $this->parseBeforeStmtLines()
                        . 'php::Array literal_value = ' . $value . ';' . PHP_EOL
                        . $this->parseAfterStmtLines() . 'return literal_value;';
                });
            } finally {
                $this->loweringLiteralArrayTemplate = false;
            }
            $node->setAttribute(self::ATTR_LOWERED_TYPE, Type::ARRAY);
            $node->setAttribute('aotLiteralArrayCache', true);
            if ($borrow) {
                // Only a callback-free probe can borrow the request template.
                // Before RINIT, let ordinary evaluation create its own array.
                return '([]() -> const zval * { auto *slot = get_literal_array(' . $id . '); '
                    . 'if (UNEXPECTED(!slot)) return nullptr; if (UNEXPECTED(!slot->isArray())) { '
                    . '*slot = []() -> php::Array {' . PHP_EOL . $initializer . PHP_EOL . '}(); } '
                    . 'return slot->unwrap_ptr(); }())';
            }
            // The request cache owns the template. Each use receives an Array
            // value, so mutations detach through Zend's ordinary COW rules.
            // MINIT/default helpers can run before RINIT and use a fresh value.
            return '([]() -> php::Array { auto make = []() -> php::Array {' . PHP_EOL
                . $initializer . PHP_EOL . '}; auto *slot = get_literal_array(' . $id . ');'
                . ' if (UNEXPECTED(slot == nullptr)) { return make(); }'
                . ' if (UNEXPECTED(!slot->isArray())) { *slot = make(); }'
                . ' return php::Array(*slot); }())';
        }
        return null;
    }

    /** @param list<string> $bindings Resolved constants in evaluation order. */
    private function isCacheableArrayLiteral(Expr\Array_ $array, array &$bindings): bool
    {
        foreach ($array->items as $item) {
            if ($item === null || $item->unpack || $item->byRef
                || ($item->key !== null && !$this->isCacheableArrayOperand($item->key, true, $bindings))
                || !$this->isCacheableArrayOperand($item->value, false, $bindings)) {
                return false;
            }
        }
        return true;
    }

    /** @param list<string> $bindings */
    private function isCacheableArrayOperand(NodeAbstract $node, bool $key, array &$bindings): bool
    {
        if ($node instanceof Expr\Array_) {
            return !$key && $this->isCacheableArrayLiteral($node, $bindings);
        }
        if ($node instanceof Expr\ClassConstFetch) {
            if (!$node->name instanceof Node\Identifier || !$this->isHoistSafeClassConstFetch($node)) {
                return false;
            }
            if ($node->name->toString() === 'class') {
                $bindings[] = $this->parseClassConstFetch($node);
                return true;
            }
            // Only accept a resolved scalar declaration. A hoistable symbol
            // may also denote an array initialized later during the request.
            $constant = $node->getAttribute('nativeConst');
            if ($constant === null) {
                return false;
            }
            $bindings[] = $constant->value;
            $node = $constant->valueExpr;
        }
        if ($key) {
            return $node instanceof Node\Scalar\Int_ || $node instanceof Node\Scalar\String_;
        }
        if ($node instanceof Node\Scalar\Int_ || $node instanceof Node\Scalar\Float_
            || $node instanceof Node\Scalar\String_) {
            return in_array($this->detectTypeOfExpr($node), [Type::INT, Type::FLOAT, Type::STR], true);
        }
        if ($node instanceof Expr\ConstFetch) {
            return in_array(strtolower($node->name->toString()), ['null', 'true', 'false'], true);
        }
        if ($node instanceof Expr\UnaryMinus || $node instanceof Expr\UnaryPlus) {
            return ($node->expr instanceof Node\Scalar\Int_ || $node->expr instanceof Node\Scalar\Float_)
                && in_array($this->detectTypeOfExpr($node->expr), [Type::INT, Type::FLOAT], true);
        }
        return false;
    }

    private function predictedArrayCapacity(Expr\Array_ $node): ?string
    {
        $hint = $node->getAttribute('aotArrayCapacityHint');
        if (!is_array($hint)) {
            return null;
        }
        $target = $this->escapeVarName($hint['target']);
        if (($this->hasVar($target) && $this->getRawVarType($target) !== Type::ARRAY)
            || $this->context->getTypedArrayContract($target) !== null) {
            return null;
        }
        $capacity = $this->loopCapacity($hint);
        return $capacity === null ? null : 'php::Array::withCapacityHint(' . $capacity . ')';
    }

    private function loopCapacity(array $hint): ?string
    {
        $target = $this->escapeVarName($hint['target']);
        if ($this->bigintTypes || $this->decimalTypes || $this->inGeneratorBody
            || $this->hasScopeGlobalVar($target) || $this->hasStaticVar($target)) {
            return null;
        }
        if ($hint['kind'] === 'foreach') {
            $source = $this->escapeVarName($hint['source']);
            if (!$this->hasVar($source) || $this->hasScopeGlobalVar($source) || $this->hasStaticVar($source)) {
                return null;
            }
            if ($this->isStdContainer($source)) {
                return $this->stdContainerRef($source) . '.size()';
            }
            return $this->getRawVarType($source) === Type::ARRAY ? $source . '.count()' : null;
        }
        $counter = $this->escapeVarName($hint['counter']);
        if ($this->hasArgument($counter) || $this->hasScopeGlobalVar($counter) || $this->hasStaticVar($counter)
            || ($this->hasVar($counter) && $this->getRawVarType($counter) !== Type::INT)) {
            return null;
        }
        if (is_int($hint['bound'])) {
            return $hint['bound'] > 8 && $hint['bound'] <= 1048576
                ? $hint['bound'] . 'L' : null;
        }
        $bound = $this->escapeVarName($hint['bound']);
        if (!$this->usesNativeScalarStorage(Type::INT) || !$this->hasVar($bound)
            || $this->getRawVarType($bound) !== Type::INT
            || $this->hasScopeGlobalVar($bound) || $this->hasStaticVar($bound)) {
            return null;
        }
        return $bound;
    }

    private function parseUncachedArray(Expr\Array_ $node): string
    {
        $items = $node->items;
        // Share Zend's immutable empty value; the first write separates it.
        if (count($items) === 0) {
            return $this->predictedArrayCapacity($node) ?? Type::ARRAY . '::emptyValue()';
        }

        $hasKey = false;
        $hasIntKey = false;
        $hasStrKey = false;
        $hasUnpack = false;
        $hasVarKey = false;
        $hasNextInsert = false;
        $hasReference = false;
        $packedIntegers = !$this->loweringLiteralArrayTemplate && !$this->isWasiTarget()
            && count($items) <= 32 && $this->usesNativeScalarStorage(Type::INT);
        $lastEffect = 0;
        foreach ($items as $index => $item) {
            $packedIntegers = $packedIntegers && !$item->key && !$item->unpack && !$item->byRef
                && $this->isPureNativeIntegerExpression($item->value);
            // A later operand can force an ordered snapshot. Preserve the
            // same owning Box that an inline array element would receive.
            if (!$item->unpack && !$item->byRef) {
                $this->retainStdBoxValue($item->value);
            }
            if ($this->shouldMaterializeOrderedOperand($item->value)) {
                $lastEffect = $index;
            }
            $valueClass = $this->detectClassOfExpr($item->value);
            if ($this->isNativeObjectClass($valueClass)) {
                $this->fatalError($item->value, 'Native objects cannot be stored in PHP arrays');
            }
            if ($item->unpack) {
                $hasUnpack = true;
            }
            if ($item->byRef) {
                $hasReference = true;
            }
            if ($item->key) {
                if ($item->key instanceof Node\Scalar\LNumber) {
                    $hasIntKey = true;
                } elseif ($item->key instanceof Node\Scalar\String_) {
                    $hasStrKey = true;
                } else {
                    $hasVarKey = true;
                }
                $hasKey = true;
            } else {
                $hasNextInsert = true;
            }
        }

        // Mixed keys are present, so split the insertion into multiple statements
        if ($hasReference or $hasUnpack or $hasVarKey or ($hasNextInsert && $hasKey) or ($hasIntKey and $hasStrKey)) {
            return $this->parseArrayMixed($node);
        }

        // Dynamic packed integers need neither a Variant per item nor a
        // second copy from an initializer list. Bound temporary stack storage.
        if ($packedIntegers) {
            $values = [];
            foreach ($items as $item) {
                $this->assertExprCanBeUsedAsValue($item->value, 'array value');
                $values[] = $this->parseExprAsValue($item->value);
            }
            $node->setAttribute(self::ATTR_LOWERED_TYPE, Type::ARRAY);
            $node->setAttribute(self::ATTR_OWNED_RESULT, true);
            return 'php::detail::arrayFromIntegers({' . implode(', ', $values) . '})';
        }

        $captureStringValues = $hasStrKey && !$hasIntKey && !$this->loweringLiteralArrayTemplate;
        $exactKeys = true;
        $keys = [];
        foreach ($items as $item) {
            if (!$item->key instanceof Node\Scalar\String_ || isset($keys[$item->key->value])) {
                $captureStringValues = false;
                break;
            }
            $keys[$item->key->value] = true;
            $exactKeys = $exactKeys && $this->isExactStringKey($item->key);
        }
        // A packed initializer also evaluates left to right. The field
        // helpers already own each read before the next one can run PHP.
        $packedFields = !$hasKey && $lastEffect > 0 && !$this->loweringLiteralArrayTemplate
            && !$this->isWasiTarget() && count($items) <= 16;
        $reads = $captureStringValues || $packedFields ? $this->arrayLiteralFieldReads($items) : [];
        $keyBindings = [];
        $list = $this->withIndentedBlock(function () use ($items, $captureStringValues, $reads, $lastEffect, &$keyBindings): array {
            $list = [];
            foreach ($items as $index => $item) {
                $this->assertExprCanBeUsedAsValue($item->value, 'array value');
                // A call may bridge a fixed typed value through php::Ref. Finish
                // the call and its RefWrap::commit() before evaluating the next
                // array item, because PHP makes the writeback observable there:
                // `[mutate($value), $value]`. C++ initializer ordering alone is
                // insufficient when the commit is otherwise queued for the end
                // of the containing PHP statement.
                // A later item may emit a pre-statement that changes an earlier
                // read (including an async receiver, method name or argument).
                $snapshot = $index < $lastEffect && !$this->isHoistSafeDeclarationInitializer($item->value);
                $value = $reads[$index] ?? $this->materializeRefReturnAsValue(
                    $item->value,
                    $this->parseOrderedOperand($item->value, false, $snapshot,
                        inlineValue: !$item->key && count($items) === 1 && $item->value instanceof Expr\BinaryOp\Concat),
                );
                if ($item->key) {
                    $this->assertExprCanBeUsedAsValue($item->key, 'array key');
                    $key = $this->parseArrayKey($item->key, $captureStringValues);
                    if ($captureStringValues) {
                        $keyReference = $this->newArrayLiteralStorageName();
                        $keyBindings[] = 'const php::Str &' . $keyReference . ' = ' . $key . ';';
                        $key = $keyReference . '.str()';
                    }
                    $captured = Type::VAR . '(' . $value . ')';
                    $list[] = $this->getIndent() . '{ ' . $key . ', '
                        . ($captureStringValues ? $value : $captured) . ' }';
                } else {
                    $list[] = $this->getIndent() . Type::VAR . '(' . $value . ')';
                }
            }
            return $list;
        });

        if ($captureStringValues) {
            $node->setAttribute(self::ATTR_LOWERED_TYPE, Type::ARRAY);
            $node->setAttribute(self::ATTR_OWNED_RESULT, true);
            return $this->formatCapturedStringArray($keyBindings, $list, $exactKeys);
        }
        if ($packedFields && $reads) {
            $node->setAttribute(self::ATTR_LOWERED_TYPE, Type::ARRAY);
            $node->setAttribute(self::ATTR_OWNED_RESULT, true);
            if (count($reads) === count($items) && $this->canOptimizeRowBuiltins()) {
                return $this->formatPackedFieldArray($list);
            }
        }
        return Type::ARRAY . '{' . PHP_EOL .
            implode(', ' . PHP_EOL, $list) . PHP_EOL .
            $this->getIndent() .
            '}';
    }

    /**
     * A braced initializer snapshots each field before the next getter or
     * offsetGet runs. A sibling with pre-statements would break that order.
     *
     * @param list<Node\ArrayItem> $items
     * @return array<int, string>
     */
    private function arrayLiteralFieldReads(array $items): array
    {
        $reads = [];
        $properties = [];
        $transforms = [];
        $inLoop = $this->canOptimizeRowBuiltins();
        foreach ($items as $index => $item) {
            $value = $item->value;
            if ($value instanceof Node\Scalar\String_ || $value instanceof Node\Scalar\Int_
                || $value instanceof Node\Scalar\Float_ || $this->isScalarBool($value) || $this->isNull($value)) {
                continue;
            }
            if ($this->propertyProbeReceiver($value) !== null) {
                $properties[$index] = $value;
            } elseif ($this->context->inClosure && $value instanceof Expr\ArrayDimFetch
                && ($read = $this->callbackOffsetRead($value)) !== null) {
                $reads[$index] = $read;
            } elseif (($copy = $this->copyDimensionValue($value)) !== null) {
                $reads[$index] = $copy;
            } elseif ($inLoop && $value instanceof Expr\ArrayDimFetch && $value->dim instanceof Node\Scalar\Int_
                && ($args = $this->mixedDimensionReadArguments($value)) !== null) {
                // Preserve integer offsets for packed arrays, strings and ArrayAccess.
                $reads[$index] = 'typephp_detail::consumeValue([](const zval *field) { '
                    . 'return php::copyValue(*field); }, ' . $args . ')';
            } elseif ($inLoop && $value instanceof Expr\ArrayDimFetch
                && $value->var instanceof Expr\ArrayDimFetch && $this->isNestedFieldRead($value)) {
                $reads[$index] = $this->copyNestedField($value);
            } elseif ($inLoop && $value instanceof Expr\BinaryOp\Coalesce
                && $value->left instanceof Expr\ArrayDimFetch
                && ($read = $this->tryLiteralCoalesce($value)) !== null) {
                // BP_VAR_IS returns an owned value without hoisting the next field's read.
                $reads[$index] = $read;
            } elseif ($inLoop && $value instanceof Expr\FuncCall && $this->rowStringTransform($value) !== null) {
                $source = $value->args[0]->value;
                if ($source instanceof Expr\BinaryOp\Coalesce && $source->right instanceof Node\Scalar\String_) {
                    if ($this->context->getMaterializedExpression($source) !== null
                        || $this->context->getMaterializedExpression($source->right) !== null) {
                        return [];
                    }
                    $source = $source->left;
                }
                $input = null;
                if ($this->rowFieldPath($source, $input) === null) {
                    return [];
                }
                $transforms[$index] = $value;
            } else {
                return [];
            }
        }
        // Allocate cache slots only after all siblings have qualified.
        foreach ($properties as $index => $property) {
            $reads[$index] = 'typephp_copy_property(' . $this->propertyProbeArguments($property) . ')';
        }
        // Finish the call and release its argument before the next initializer can run PHP.
        foreach ($transforms as $index => $call) {
            $reads[$index] = $this->rowBuiltinFallback($call, Type::STR, false) . '()';
        }
        return $reads;
    }

    /**
     * Every field helper returns an owned, dereferenced snapshot. Capture
     * them in PHP order before allocating the table so a throwing getter
     * unwinds the completed entries. The packed fill then only moves zvals.
     *
     * @param list<string> $entries
     */
    private function formatPackedFieldArray(array $entries): string
    {
        $name = $this->newArrayLiteralStorageName();
        $table = $this->newArrayLiteralStorageName();
        $values = implode(', ' . PHP_EOL, array_map(fn(string $entry): string =>
            $this->getIndent() . $this->indentStr . '{' . ltrim($entry) . '}', $entries));
        return '([&]() -> php::Array { php::detail::ValueCapture ' . $name . '[] = {' . PHP_EOL
            . $values . PHP_EOL . $this->getIndent() . '}; '
            . 'auto *' . $table . ' = zend_new_array(' . count($entries) . '); zend_hash_real_init(' . $table . ', true); '
            . 'ZEND_HASH_FILL_PACKED(' . $table . ') { for (auto &entry : ' . $name . ') { '
            . 'auto *value = entry.value.ptr(); ZEND_HASH_FILL_ADD(value); ZVAL_UNDEF(value); '
            . '} } ZEND_HASH_FILL_END(); return php::Array::adoptArray(' . $table . '); }())';
    }

    /**
     * @param list<string> $keys
     * @param list<string> $entries
     */
    private function formatCapturedStringArray(array $keys, array $entries, bool $exactKeys): string
    {
        $name = $this->newArrayLiteralStorageName();
        return '([&]() -> php::Array {' . PHP_EOL
            . $this->withIndentedBlock(function () use ($keys, $entries, $name, $exactKeys): string {
                $code = '';
                // Reference binding extends inline/Nano String-key temporaries
                // while pool literals stay borrowed without refcount churn.
                foreach ($keys as $key) {
                    $code .= $this->getIndent() . $key . PHP_EOL;
                }
                // Named storage also ensures partial-initializer cleanup on
                // GCC versions affected by anonymous initializer_list EH bugs.
                $code .= $this->getIndent() . 'php::detail::StringKeyValueCapture ' . $name . '[] = {' . PHP_EOL;
                $code .= $this->withIndentedBlock(fn(): string => implode(', ' . PHP_EOL,
                    array_map(fn(string $entry): string => $this->getIndent() . ltrim($entry), $entries)) . PHP_EOL);
                $code .= $this->getIndent() . '};' . PHP_EOL;
                $builder = $exactKeys ? 'arrayFromUniqueStringEntries(' . $name . ')'
                    : 'arrayFromStringEntries(' . $name . ', ' . count($entries) . ')';
                return $code . $this->getIndent() . 'return php::detail::' . $builder . ';' . PHP_EOL;
            }) . $this->getIndent() . '}())';
    }

    private function newArrayLiteralStorageName(): string
    {
        do {
            $name = $this->genTmpVarName();
        } while ($this->hasVar($name));
        return $name;
    }

    /**
     * Resolve a `$GLOBALS[...]` array-dim fetch to its static slot when the key
     * is a known global name, or to a php::global() lookup otherwise.
     */

    protected function parseGlobalsArrayDimFetch(Expr\ArrayDimFetch $node): string
    {
        if ($node->dim === null) {
            $this->fatalError($node, 'Cannot use [] for GLOBALS');
        }
        $staticSlot = $this->getStaticGlobalsSlot($node);
        if ($staticSlot !== null) {
            $name = $staticSlot;
            if (!$this->hasGlobalVar($name)) {
                $this->addGlobalVar($name, Type::VAR);
            }
            if (!$this->hasScopeGlobalVar($name)) {
                $this->addScopeGlobalVar($name, $this->globalVars[$name]);
            }
            if (isset($this->nativeGlobalObjects[$name])) {
                $this->addNativeObject($name, $this->nativeGlobalObjects[$name]);
            }
            return $name;
        }
        return 'php::global(' . $this->parseIdentifier($node->dim) . ')';
    }

    protected function parseWritableIdentifier(NodeAbstract $expr): string
    {
        if ($expr instanceof Expr\ArrayDimFetch) {
            $dimension = $this->findNativeArrayAccessDimension($expr);
            if ($dimension !== null) {
                $this->getNativeArrayAccessClass($dimension->var, $dimension);
                $this->fatalError(
                    $expr,
                    'Indirect modification of Native ArrayAccess elements is not supported',
                );
            }
            return $this->parseArrayDimFetchUpdate($expr);
        }

        if ($expr instanceof Expr\PropertyFetch) {
            // Keep the write-policy check at the common writable-expression
            // boundary as well as at assignment lowering sites. This covers
            // destructuring, foreach targets, and future write forms that use
            // parseWritableIdentifier() directly.
            $this->preparePropertyWriteTarget($expr);
            return $this->parsePropertyFetchUpdate($expr);
        }

        if ($expr instanceof Expr\StaticPropertyFetch) {
            return $this->parseStaticPropertyFetch($expr);
        }
        if ($expr instanceof Expr\NullsafePropertyFetch) {
            return $this->parseNullsafePropertyFetchUpdate($expr);
        }

        return $this->parseIdentifier($expr);
    }

    /**
     * An array write declares its undefined plain root as a fixed PHP array.
     * Walk dimensions only: a property receiver or a key is still a read and
     * must already exist. GLOBALS uses the separate global-slot resolver.
     */
    protected function declareArrayWriteRoot(Expr\ArrayDimFetch $target): void
    {
        $root = $target->var;
        while ($root instanceof Expr\ArrayDimFetch) {
            $root = $root->var;
        }
        if (!$root instanceof Expr\Variable || !is_string($root->name) || $root->name === 'GLOBALS') {
            return;
        }

        $name = $this->parseIdentifier($root);
        if (!$this->hasVar($name)) {
            $this->addLocalVar($name, Type::ARRAY);
        }
    }

    protected function parseNodeWithUpdateAttribute(NodeAbstract $node, string $attribute, bool $update, callable $parser): string
    {
        $hadAttribute = $node->hasAttribute($attribute);
        $previousValue = $node->getAttribute($attribute);
        $node->setAttribute($attribute, $update);
        try {
            return $parser();
        } finally {
            if ($hadAttribute) {
                $node->setAttribute($attribute, $previousValue);
            } else {
                $attributes = $node->getAttributes();
                unset($attributes[$attribute]);
                $node->setAttributes($attributes);
            }
        }
    }

    protected function parseArrayDimFetchRead(Expr\ArrayDimFetch $node): string
    {
        return $this->parseArrayDimFetchWithUpdate($node, false);
    }

    protected function isNativeStringByteOffset(NodeAbstract $expr, string $value): bool
    {
        if (!$this->usesNativeScalarStorage(Type::INT)) {
            return false;
        }
        if ($this->getNativeScalarOperandType($expr, $value) === Type::INT
            || $this->getLoweredExpressionType($expr) === Type::INT) {
            return true;
        }
        return ($expr instanceof Expr\PostInc || $expr instanceof Expr\PostDec
                || $expr instanceof Expr\PreInc || $expr instanceof Expr\PreDec)
            && $this->isVarExpr($expr->var)
            && $this->getDirectArrayOperandType($expr->var, $this->parseIdentifier($expr->var)) === Type::INT;
    }

    protected function parseArrayDimFetchUpdate(Expr\ArrayDimFetch $node): string
    {
        return $this->parseArrayDimFetchWithUpdate($node, true);
    }

    protected function parseArrayDimFetchWithUpdate(Expr\ArrayDimFetch $node, bool $update): string
    {
        return $this->parseNodeWithUpdateAttribute(
            $node,
            self::ATTR_ARRAY_DIM_FETCH_UPDATE,
            $update,
            fn() => $this->parseArrayDimFetch($node)
        );
    }

    protected function isArrayDimFetchUpdate(Expr\ArrayDimFetch $node): bool
    {
        return $node->getAttribute(self::ATTR_ARRAY_DIM_FETCH_UPDATE, false) === true;
    }

    protected function parseArrayDimFetch(Expr\ArrayDimFetch $node): string
    {
        if (!$this->isArrayDimFetchUpdate($node) && ($token = $this->genExplodeItem($node)) !== false) {
            return $token;
        }
        $node->setAttribute('aotConstantArrayReceiver', false);
        if (!$this->isArrayDimFetchUpdate($node) && ($literal = $this->constantLiteralExpression($node)) !== null) {
            $value = $this->parseIdentifier($literal);
            $node->setAttribute(self::ATTR_LOWERED_TYPE, $this->getLoweredExpressionType($literal));
            $node->setAttribute('aotConstantArrayReceiver', $literal instanceof Expr\Array_);
            return $value;
        }
        $value = $this->parseArrayDimFetchValue($node);
        $element = $this->isArrayDimFetchUpdate($node) ? null : $this->getLiteralArrayElement($node);
        if ($element === null || $element['type'] === Type::VAR) {
            return $value;
        }
        $node->setAttribute(self::ATTR_LOWERED_TYPE, $element['type']);
        return $element['type'] === Type::OBJECT ? 'php::Object(' . $value . ')'
            : $this->convertExprFromType($element['type'], $value);
    }

    private function constantLiteralExpression(NodeAbstract $expr): ?Expr
    {
        if ($expr instanceof Expr\Variable && is_string($expr->name)) {
            return $this->context->getConstantLiteral($this->parseIdentifier($expr));
        }
        if (!$expr instanceof Expr\ArrayDimFetch
            || !($expr->dim instanceof Node\Scalar\Int_ || $expr->dim instanceof Node\Scalar\String_)) {
            return null;
        }
        $array = $this->constantLiteralExpression($expr->var);
        if (!$array instanceof Expr\Array_) {
            return null;
        }
        return $this->literalArrayEntries($array)[$expr->dim->value] ?? null;
    }

    /** Normalize keys only for literals which can be built without runtime errors. */
    private function literalArrayEntries(Expr\Array_ $array): ?array
    {
        $entries = [];
        foreach ($array->items as $item) {
            if ($item->value instanceof Expr\Array_ && $this->literalArrayEntries($item->value) === null) {
                return null;
            }
            if ($item->key !== null) {
                if (!$item->key instanceof Node\Scalar\Int_ && !$item->key instanceof Node\Scalar\String_) {
                    return null;
                }
                $entries[$item->key->value] = $item->value;
            } elseif (array_key_exists(PHP_INT_MAX, $entries)) {
                return null;
            } else {
                $entries[] = $item->value;
            }
        }
        return $entries;
    }

    private function parseArrayDimFetchValue(Expr\ArrayDimFetch $node): string
    {
        if (($read = $this->callbackLookupRead($node, false)) !== null) {
            return $read;
        }
        if (($access = $this->temporaryContainerAccess($node)) !== null) {
            if ($this->isArrayDimFetchUpdate($node) || count($access[2]) !== count($access[1]['dimensions'] ?? [1])) {
                $this->fatalError($node, 'Bind the returned container to a local before modifying it or taking a row');
            }
            if (($value = $this->tryFuseStdOffsetGet($node)) !== null) {
                return $value;
            }
            return $this->withTemporaryContainer($access, fn(string $ref) => $this->temporaryElement($ref, $access[2]));
        }
        if ($this->getTypedArrayAccessDefinition($node) !== null) {
            if ($this->isArrayDimFetchUpdate($node)) {
                $this->fatalError($node, 'Typed array writes must use checked element assignment');
            }
            return $this->parseTypedArrayRead($node);
        }
        if (!$this->isArrayDimFetchUpdate($node)
            && ($propertyArray = $this->getTypedArrayPropertyReadDefinition($node)) !== null) {
            return $this->parseTypedArrayPropertyRead($node, $propertyArray);
        }
        if ($this->isNativeObjectClass($this->detectClassOfExpr($node->var))) {
            if ($node->dim === null) {
                $this->fatalError($node, 'Cannot use [] for reading');
            }
            return $this->parseNativeArrayAccessCall(
                $node,
                'offsetGet',
                [new Node\Arg($node->dim)],
            );
        }
        if ($node->dim !== null) {
            $this->assertNotNativeObjectArrayKey($node->dim);
        }
        $write = $this->isArrayDimFetchUpdate($node);
        if ($this->isStdContainerExpr($node)) {
            if ($write && $node->dim === null) {
                return $this->parseIdentifier($node->var);
            }
            return $this->parseStdContainerDimFetch($node);
        }

        if ($write) {
            $this->assertStringOffsetWritable($node);
            $this->declareArrayWriteRoot($node);
        }
        $isGlobals = $this->isVarExpr($node->var) && $node->var->name === 'GLOBALS';
        $var = $write ? $this->parseWritableIdentifier($node->var) : $this->parseIdentifier($node->var);
        if ($this->isVarExpr($node->var)) {
            if ($isGlobals) {
                return $this->parseGlobalsArrayDimFetch($node);
            }
            if (!$this->hasVar($var)) {
                $this->errorUndefinedVariable($node->var);
            }
            $this->assertArrayDimVariableTypeIsSupported($node, $var);
        }

        $constantReceiver = !$write && $this->isVarExpr($node->var)
            ? $this->context->getConstantLiteral($this->parseIdentifier($node->var)) : null;
        if ($constantReceiver !== null) {
            $var = $this->parseArray($constantReceiver);
        }

        if ($node->dim === null) {
            if (!$write) {
                $this->fatalError($node, 'Cannot use [] for reading');
            } else {
                return $var . '.newItem()';
            }
        } else {
            $dim = $this->parseIdentifier($node->dim);
            if ($write && $node->getAttribute('aotReferenceSlot') && $this->isVarExpr($node->var)
                && in_array($this->getVarType($var), [Type::ARRAY, Type::VAR, Type::REF], true)) {
                return 'typephp_array_reference_slot(' . $var . ', ' . $dim . ')';
            }
            // Only fixed local variables and parameters are emitted as
            // php::Array or php::Str. Globals/statics, properties, and call
            // expressions may carry the same PHP type while their C++ storage
            // remains php::Variant.
            $fixedReceiver = $constantReceiver !== null
                || $node->var->getAttribute('aotConstantArrayReceiver', false)
                || ($this->isVarExpr($node->var)
                    && !$this->hasScopeGlobalVar($var)
                    && !$this->hasStaticVar($var));
            if (!$write && $fixedReceiver) {
                $receiverType = $this->detectTypeOfExpr($node->var);
                $dimType = $this->detectTypeOfExpr($node->dim);
                if ($receiverType === Type::OBJECT && $dimType === Type::OBJECT
                    && !$this->isWasiTarget() && !$this->isNanoMode()
                    && $this->isPureCompositionValue($node->var, Type::OBJECT)
                    && $this->isPureCompositionValue($node->dim, Type::OBJECT)
                    && strcasecmp($this->detectClassOfExpr($node->var), 'WeakMap') === 0) {
                    return $var . '.offsetGet(' . $dim . ')';
                }
                if ($receiverType === Type::STR) {
                    $offset = $dimType === Type::INT ? $dim : 'php::toInt(' . $dim . ')';
                    if ($node->getAttribute('aotOrdStringOffset', false)
                        && $this->getDirectArrayOperandType($node->var, $var) === Type::STR
                        && $this->isNativeStringByteOffset($node->dim, $dim)) {
                        $node->setAttribute(self::ATTR_LOWERED_TYPE, Type::INT);
                        return $var . '.byteAt(php::toInt(' . $dim . '))';
                    }
                    return $var . '.offsetGet(' . $offset . ')';
                }
                if ($receiverType === Type::ARRAY) {
                    if ($dimType === Type::INT) {
                        return $var . '.get(' . $dim . ')';
                    }
                    if ($dimType === Type::FLOAT) {
                        return $var . '.get(php::toInt(' . $dim . '))';
                    }
                    if ($dimType === Type::STR) {
                        if (!$this->isWasiTarget() && $this->isExactStringKey($node->dim)
                            && $this->getDirectArrayOperandType($node->var, $var) === Type::ARRAY
                        ) {
                            return 'typephp_read_array_string(' . $var . ', (' . $dim . ').str())';
                        }
                        return $var . '.get(' . $dim . ')';
                    }
                }
                if ($receiverType === Type::VAR && $this->isVarExpr($node->var) && $this->getRawVarType($var) === Type::VAR
                    && !$this->isWasiTarget()
                    && in_array($this->getDirectArrayOperandType($node->dim, $dim), [Type::INT, Type::STR], true)
                ) {
                    return 'typephp_read_dim(' . $var . ', ' . $dim . ')';
                }
            }
            return $var . '.item(' . $dim . ', ' . $this->escapeBool($write) . ')';
        }
    }

    /**
     * Fixed native scalar variables cannot defer an offset operation to
     * PHPX. Diagnose them here so invalid TypePHP does not become invalid C++.
     * A php::Var remains runtime-checked because its value may have changed.
     */
    protected function assertArrayDimVariableTypeIsSupported(Expr\ArrayDimFetch $node, string $var): void
    {
        $type = $this->getVarType($var);
        if ($type === Type::BOOL || $type === Type::INT || $type === Type::FLOAT) {
            $this->fatalError($node, 'Cannot use [] for numbers');
        }
        if ($type === Type::STR && $node->dim === null) {
            $this->fatalError($node, 'Cannot use [] for strings');
        }
    }

    /** Replay a failed callback array guard without casting an invalid operand to an array. */
    private function unpackCallbackOperand(string $array, string $operand): string
    {
        return '[](php::Array &out, const php::Var &input) { '
            . 'if (input.isArray()) { out.merge(php::Array(input.unwrap_ptr())); return; } '
            . 'const auto *source = input.unwrap_ptr(); '
            . 'if (!input.isObject() || !Z_OBJCE_P(source)->get_iterator) { '
            . 'php::throwExceptionEx(input.isObject() ? zend_ce_type_error : zend_ce_error, 0, '
            . '"Only arrays and Traversables can be unpacked, %s given", zend_zval_value_name(source)); return; } '
            . 'php::ForeachIterator it(input); while (it.next()) { auto key = it.key(); zend_ulong index; '
            . 'if (key.isString() && !ZEND_HANDLE_NUMERIC(Z_STR_P(key.unwrap_ptr()), index)) '
            . 'out.setValue(key, it.value()); '
            . 'else if (key.isInt() || key.isString()) out.appendValue(it.value()); '
            . 'else php::throwError("Keys must be of type int|string during array unpacking"); '
            . '} }(' . $array . ', ' . $operand . ');';
    }

    private function parseArrayMixed(Expr\Array_ $node): string
    {
        $tmpVar = $this->genTmpVarName();
        $this->addLocalVar($tmpVar, Type::ARRAY);
        // A previous iteration may have exited before finishing the literal.
        $this->addBeforeStmtLine($this->getIndent() . $tmpVar . '.clean();');

        $items = $node->items;
        $spreadPair = $this->context->inClosure && !$this->isWasiTarget() && !$this->isNanoMode()
            && $this->callbackMergePlan($node) !== null;
        foreach ($items as $item) {
            // PHP evaluates a key before its value. A side-effecting key must
            // be materialized first: the value may hoist a nested call into
            // a pre-statement temporary, which would otherwise run before an
            // inline key expression.
            $orderedKey = null;
            if ($item->key && !$item->unpack && $this->shouldMaterializeOrderedOperand($item->key)) {
                $this->assertExprCanBeUsedAsValue($item->key, 'array key');
                $this->assertNotNativeObjectArrayKey($item->key);
                $preserveReference = $item->key instanceof CallLike
                    && $this->resolveRefReturningCall($item->key) !== false;
                $orderedKey = $this->parseOrderedOperand($item->key, false, true, $preserveReference);
            }
            $this->assertExprCanBeUsedAsValue($item->value, $item->unpack ? 'array unpack value' : 'array value');
            if ($item->byRef) {
                if ($item->unpack) {
                    $this->fatalError($item, 'Cannot unpack references in array literals');
                }
                $value = $this->convertToRef($item->value);
            } else {
                $value = $this->materializeRefReturnAsValue(
                    $item->value,
                    $this->parseOrderedOperand($item->value, false),
                );
            }
            if ($item->unpack) {
                $unpack = $spreadPair ? $this->unpackCallbackOperand($tmpVar, $value) : $tmpVar . '.merge(' . $value . ');';
                $this->addBeforeStmtLine($this->getIndent() . $unpack);
            } elseif ($item->key) {
                if ($orderedKey === null) {
                    $this->assertExprCanBeUsedAsValue($item->key, 'array key');
                    $orderedKey = $this->parseArrayKey($item->key);
                }
                $method = $item->byRef ? 'set' : 'setValue';
                $this->addBeforeStmtLine($this->getIndent() . $tmpVar . '.' . $method . '(' . $orderedKey . ', ' . $value . ');');
            } else {
                $method = $item->byRef ? 'append' : 'appendValue';
                $this->addBeforeStmtLine($this->getIndent() . $tmpVar . '.' . $method . '(' . $value . ');');
            }
        }

        // The consumer owns its snapshot. Keeping the builder alive would
        // retain objects and force a copy on the consumer's first write.
        $this->scheduleTemporaryCleanup($tmpVar);
        return $tmpVar;
    }
}

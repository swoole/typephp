<?php
/**
 * This file is part of TypePHP.
 *
 * @link     https://www.swoole.com/
 * @contact  service@swoole.com
 */

namespace TypePhp\Parser;

use TypePhp\Type;

use TypePhp\Generator\StringLiteralGenerator;
use TypePhp\Generator\Symbol;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\NodeAbstract;
use PhpParser\Modifiers;

trait BinaryOpTrait
{
    protected function parseBinaryOp(NodeAbstract $left, NodeAbstract $right, string $op): string
    {
        $this->assertStdContainerArithmeticOperands($left, $right, $op);
        $this->assertExprCanBeUsedAsValue($left, 'binary operand');
        $this->assertExprCanBeUsedAsValue($right, 'binary operand');

        $this->demoteAutoDecimalLiteralAgainstFloat($left, $right);

        if (in_array($op, ['<', '<=', '>', '>='], true)
            && !($this->context->inClosure && $left instanceof Expr\ArrayDimFetch)
            && ($right instanceof Node\Scalar\Int_ || ($right instanceof Expr\Variable && is_string($right->name)))
            && $this->context->getMaterializedExpression($right) === null
            && $this->canSnapshotField($left, allowArray: true)) {
            $other = $this->parseIdentifier($right);
            if ($this->getDirectArrayOperandType($right, $other) === Type::INT
                || $this->isPlainMixedLocal($right, $other)) {
                $args = $left instanceof Expr\ArrayDimFetch
                    ? $this->mixedDimensionReadArguments($left, exactStringKey: true, allowArray: true) : null;
                return 'typephp_order_field(' . $this->fieldOperation($op) . ', ' . $other . ', '
                    . ($args ?? $this->fieldReadArguments($left)) . ')';
            }
        }

        if ($op === '%' && $right instanceof Node\Scalar\Int_ && $right->value > 0
            && $left instanceof Expr\Variable && is_string($left->name)
            && $this->isPlainMixedLocal($left, $name = $this->parseIdentifier($left))
            && $this->isPureNativeIntegerExpression($right) && !$this->isWasiTarget()
            && $this->usesNativeScalarStorage(Type::INT) && !$this->bigintTypes && !$this->decimalTypes) {
            $this->assertPhpArrayArithmeticOperands($left, $right, $op);
            return 'typephp_mod_positive(' . $name . ', ' . $this->parseIdentifier($right) . ')';
        }

        // Preserve string operands; their conversion belongs to Zend at runtime.
        $total = $op === '+' || $op === '-';
        $leftExpr = ($total && $right instanceof BinaryOp\Coalesce ? $this->snapshotTotalField($left) : null)
            ?? $this->parseOrderedBinaryOperand($left, $right);
        $rightExpr = ($total && $left instanceof BinaryOp\Coalesce ? $this->snapshotTotalField($right) : null)
            ?? $this->parseOrderedBinaryOperand($right);

        $this->checkVarMustExist($left, $leftExpr);
        $this->checkVarMustExist($right, $rightExpr);

        $leftType  = $this->detectTypeOfExpr($left);
        $rightType = $this->detectTypeOfExpr($right);
        $this->assertPhpArrayArithmeticOperands($left, $right, $op, $leftType, $rightType);
        if ($op === '+' && $this->canOptimizeRowBuiltins() && $left instanceof Expr\Variable
            && $right instanceof Expr\Variable && $this->isPureCompositionValue($left, Type::ARRAY)
            && $this->isPureCompositionValue($right, Type::ARRAY) && !$this->getTypedArrayDefinition($left)
            && !$this->getTypedArrayDefinition($right)) {
            return 'typephp_array_union(' . $leftExpr . ', ' . $rightExpr . ')';
        }

        if ($leftType === Type::BIGFLOAT || $rightType === Type::BIGFLOAT) {
            // BigFloat cannot implicitly mix with BigInt or Decimal — risk of precision loss
            if ($leftType === Type::BIGINT || $rightType === Type::BIGINT) {
                $this->fatalError($left, 'Cannot mix BigFloat and BigInt implicitly. Use std::bigFloat() to convert explicitly.');
            }
            if ($leftType === Type::DECIMAL || $rightType === Type::DECIMAL) {
                $this->fatalError($left, 'Cannot mix BigFloat and Decimal implicitly. Use std::bigFloat() to convert explicitly.');
            }
            if ($leftType !== Type::BIGFLOAT) {
                $leftExpr = $this->convertBigFloatExpr($leftExpr, $leftType);
            }
            if ($rightType !== Type::BIGFLOAT) {
                $rightExpr = $this->convertBigFloatExpr($rightExpr, $rightType);
            }
            $arithOpMap = ['+' => 'add', '-' => 'sub', '*' => 'mul', '/' => 'div'];
            $method = $arithOpMap[$op] ?? null;
            if ($method) {
                return 'php::BigFloat::' . $method . '(' . $leftExpr . ', ' . $rightExpr . ')';
            }
            $cmpOpMap = ['<' => '< 0', '>' => '> 0', '<=' => '<= 0', '>=' => '>= 0'];
            if (isset($cmpOpMap[$op])) {
                return 'php::toBool(php::BigFloat::cmp(' . $leftExpr . ', ' . $rightExpr . ') ' . $cmpOpMap[$op] . ')';
            }
        }

        if ($leftType === Type::DECIMAL || $rightType === Type::DECIMAL) {
            // BigInt and Decimal cannot implicitly mix — risk of precision loss
            if ($leftType === Type::BIGINT || $rightType === Type::BIGINT) {
                $this->fatalError($left, 'Cannot mix BigInt and Decimal implicitly. Use std::decimal() or std::bigInt() to convert explicitly.');
            }
            if ($leftType !== Type::DECIMAL) {
                $leftExpr = $this->convertDecimalExpr($leftExpr, $leftType, $left);
            }
            if ($rightType !== Type::DECIMAL) {
                $rightExpr = $this->convertDecimalExpr($rightExpr, $rightType, $right);
            }
            $arithOpMap = ['+' => 'add', '-' => 'sub', '*' => 'mul', '/' => 'div', '%' => 'mod'];
            $method = $arithOpMap[$op] ?? null;
            if ($method) {
                return 'php::Decimal::' . $method . '(' . $leftExpr . ', ' . $rightExpr . ')';
            }
            $cmpOpMap = ['<' => '< 0', '>' => '> 0', '<=' => '<= 0', '>=' => '>= 0'];
            if (isset($cmpOpMap[$op])) {
                return 'php::toBool(php::Decimal::cmp(' . $leftExpr . ', ' . $rightExpr . ') ' . $cmpOpMap[$op] . ')';
            }
        }

        if ($leftType === Type::BIGINT || $rightType === Type::BIGINT) {
            // Bitwise shifts: right operand is shift amount, must stay as Int
            if ($op === '<<' || $op === '>>') {
                if ($leftType !== Type::BIGINT) {
                    $leftExpr = $this->convertBigIntExpr($leftExpr, $leftType);
                }
                if ($rightType === Type::BIGINT) {
                    $rightExpr = 'php::BigInt::toInt(' . $rightExpr . ')';
                } elseif ($rightType !== Type::INT) {
                    $rightExpr = $this->convertExprType($rightExpr, $rightType, Type::INT);
                }
                $method = ($op === '<<') ? 'bitShiftLeft' : 'bitShiftRight';
                return 'php::BigInt::' . $method . '(' . $leftExpr . ', ' . $rightExpr . ')';
            }
            if ($leftType !== Type::BIGINT) {
                $leftExpr = $this->convertBigIntExpr($leftExpr, $leftType);
            }
            if ($rightType !== Type::BIGINT) {
                $rightExpr = $this->convertBigIntExpr($rightExpr, $rightType);
            }
            $arithOpMap = ['+' => 'add', '-' => 'sub', '*' => 'mul', '/' => 'div', '%' => 'mod', '&' => 'bitAnd', '|' => 'bitOr', '^' => 'bitXor'];
            $method = $arithOpMap[$op] ?? null;
            if ($method) {
                return 'php::BigInt::' . $method . '(' . $leftExpr . ', ' . $rightExpr . ')';
            }
            $cmpOpMap = ['<' => '< 0', '>' => '> 0', '<=' => '<= 0', '>=' => '>= 0'];
            if (isset($cmpOpMap[$op])) {
                return 'php::toBool(php::BigInt::cmp(' . $leftExpr . ', ' . $rightExpr . ') ' . $cmpOpMap[$op] . ')';
            }
        }

        // Any Big*-typed operand reaching here means no Big* block handled the operator
        $bigTypes = [Type::BIGFLOAT, Type::DECIMAL, Type::BIGINT];
        if (in_array($leftType, $bigTypes, true) || in_array($rightType, $bigTypes, true)) {
            $this->fatalError($left, "Operator '{$op}' is not supported for Big* numeric types");
        }

        if (in_array($op, ['==', '!=', '<', '<=', '>', '>='], true)) {
            if (!$this->hasOnlyNativeScalarOperands($leftType, $rightType)) {
                return $this->emitDynamicNumericBinaryOp($leftExpr, $rightExpr, $op, $left, $right);
            }
            // PHP compares a bool with another scalar as two booleans. This
            // differs from arithmetic, where C++ promotes bool to an integer.
            if (Type::getReferencedType($leftType) === Type::BOOL
                || Type::getReferencedType($rightType) === Type::BOOL
            ) {
                $leftExpr = $this->convertBoolExpr($leftExpr, $leftType);
                $rightExpr = $this->convertBoolExpr($rightExpr, $rightType);
                return '((' . $leftExpr . ') ' . $op . ' (' . $rightExpr . '))';
            }
        }

        $this->guardLiteralDivisionByZero($left, $right, $op);

        if ($this->hasDynamicScalarOperand($leftType, $rightType)) {
            if ($op === '+' && $this->getNativeScalarOperandType($left, $leftExpr) === Type::INT) {
                return $this->emitIntegerLeftAdd($leftExpr, $rightExpr);
            }
            return $this->emitDynamicNumericBinaryOp($leftExpr, $rightExpr, $op, $left, $right);
        }

        // C++ integer-only operators require integral operands even when a
        // native float participates. Conversion happens before the operation.
        if ($this->hasOnlyNativeScalarOperands($leftType, $rightType)
            && in_array($op, ['%', '&', '|', '^', '<<', '>>'], true)
            && ($leftType !== Type::INT || $rightType !== Type::INT)
        ) {
            $leftValue = $this->constantNumericValue($left, true);
            $rightValue = $this->constantNumericValue($right, true);
            if ($leftValue !== null && $rightValue !== null) {
                $integerLeft = new Node\Scalar\Int_((int) $leftValue, $left->getAttributes());
                $integerRight = new Node\Scalar\Int_((int) $rightValue, $right->getAttributes());
                $folded = in_array($op, ['<<', '>>'], true)
                    ? $this->tryFoldConstantShift($integerLeft, $integerRight, $op, $leftExpr, $rightExpr)
                    : $this->tryFoldConstantIntArithmetic($integerLeft, $integerRight, $op);
                if ($folded !== null) {
                    return $folded;
                }
            }
            return $this->emitNativeIntegerBinaryOp($leftExpr, $rightExpr, $op);
        }

        // Only promote between native types (Int ↔ Float).  When one side is
        // php::Var, let the Variant operator handle type coercion so that
        // run-time PHP type-juggling rules are followed correctly.
        if ($leftType === Type::FLOAT && $rightType === Type::INT) {
            $rightExpr = $this->convertExprType($rightExpr, Type::FLOAT, $rightType);
        } elseif ($rightType === Type::FLOAT && $leftType === Type::INT) {
            $leftExpr = $this->convertExprType($leftExpr, $leftType, Type::FLOAT);
        }

        $constantDivisionByZero = $this->handleNestedConstantDivisionByZero(
            $left,
            $right,
            $op,
            $leftExpr,
            $rightExpr
        );
        if ($constantDivisionByZero !== null) {
            return $constantDivisionByZero;
        }

        if ($op === '%') {
            $requiresRuntimeModulo = $leftType !== Type::INT || $rightType !== Type::INT;
            // varint_types retains PHP's catchable modulo errors and
            // PHP_INT_MIN % -1 behavior. Native integers use raw C++ rules.
            if (!$requiresRuntimeModulo
                && $this->varIntTypes
                && !$this->isExplicitNativeArithmeticExpr($left)
                && !$this->isExplicitNativeArithmeticExpr($right)
                && $this->evaluateConstantIntArithmetic($left, $right, '%') === null
            ) {
                $requiresRuntimeModulo = true;
            }
            if ($requiresRuntimeModulo) {
                return $this->convertIntExpr(
                    'php::fn::mod(' . $leftExpr . ', ' . $rightExpr . ')',
                );
            }
        }

        if ($op === '<<' || $op === '>>') {
            $foldedShift = $this->tryFoldConstantShift($left, $right, $op, $leftExpr, $rightExpr);
            if ($foldedShift !== null) {
                return $foldedShift;
            }

            // PHP shifts by >= the word size yield 0 (or -1 for a negative
            // right-shifted value) and negative shift counts raise a catchable
            // ArithmeticError, while the raw C++ shift is undefined behavior
            // for both; a raw left shift into the sign bit is also undefined.
            // In varint mode, route dynamic shifts through Variant. Constant
            // shifts that C++ defines identically to PHP stay raw.
            if ($this->varIntTypes
                && !$this->isExplicitNativeArithmeticExpr($left)
                && !$this->isExplicitNativeArithmeticExpr($right)
                && $leftType === Type::INT
                && $rightType === Type::INT
            ) {
                $leftValue = $this->constantIntValue($left);
                $shiftValue = $this->constantIntValue($right);
                $safeConstantShift = $leftValue !== null
                    && $shiftValue !== null
                    && $leftValue >= 0
                    && $shiftValue >= 0
                    && $shiftValue < PHP_INT_SIZE * 8
                    && ($op === '>>' || !$this->leftShiftTouchesSignBit($leftValue, $shiftValue));
                if (!$safeConstantShift) {
                    return '((php::Var(' . $leftExpr . ')) ' . $op . ' (php::Var(' . $rightExpr . ')))';
                }
            }
        }

        $folded = $this->tryFoldConstantIntArithmetic($left, $right, $op);
        if ($folded !== null) {
            return $folded;
        }

        // Declared int parameters use the native Int ABI even in ordinary PHP
        // mode. Direct C++ +/−/* can overflow, while C++ integer division
        // truncates and cannot raise PHP's DivisionByZeroError. Route dynamic
        // integer arithmetic through the encapsulated Variant operators only
        // when varint_types explicitly requests PHP widening semantics.
        if ($this->varIntTypes
            && $leftType === Type::INT
            && $rightType === Type::INT
            && in_array($op, ['+', '-', '*', '/'], true)
            && !$this->isExplicitNativeArithmeticExpr($left)
            && !$this->isExplicitNativeArithmeticExpr($right)
            && $this->evaluateConstantIntArithmetic($left, $right, $op) === null
        ) {
            // Keep the potentially widening result boxed, but pass the native
            // RHS directly so PHPX can use its inline checked arithmetic
            // overload without constructing and destroying another zval.
            return '((php::Var(' . $leftExpr . ')) ' . $op . ' (' . $rightExpr . '))';
        }

        // PHP division on native scalar operands cannot be emitted as a raw
        // C++ '/': zend_long division truncates (7 / 2 is 3.5 in PHP, 3 in
        // C++), division by zero must raise the catchable DivisionByZeroError
        // (raw integer division is UB, raw double division yields INF/NAN),
        // and PHP_INT_MIN / -1 promotes to float. varint_types explicitly
        // selects this Variant path; native scalar division is the default.
        if ($this->varIntTypes
            && $op === '/'
            && !$this->isExplicitNativeArithmeticExpr($left)
            && !$this->isExplicitNativeArithmeticExpr($right)
            && in_array($leftType, [Type::INT, Type::FLOAT], true)
            && in_array($rightType, [Type::INT, Type::FLOAT], true)
            && ($this->constantNumericValue($left, false) === null
                || $this->constantNumericValue($right, false) === null)
        ) {
            return '((php::Var(' . $leftExpr . ')) / (php::Var(' . $rightExpr . ')))';
        }

        return '((' . $leftExpr . ') ' . $op . ' (' . $rightExpr . '))';
    }

    protected function assertPhpArrayArithmeticOperands(
        NodeAbstract $left,
        NodeAbstract $right,
        string $operator,
        ?string $leftType = null,
        ?string $rightType = null,
    ): void
    {
        $op = rtrim($operator, '=');
        if (!in_array($op, ['+', '-', '*', '/', '%', '**', '&', '|', '^', '<<', '>>'], true)) {
            return;
        }

        $leftType = Type::getReferencedType($this->detectOperatorOperandType($left, $leftType));
        $rightType = Type::getReferencedType($this->detectOperatorOperandType($right, $rightType));
        if ($leftType !== Type::ARRAY && $rightType !== Type::ARRAY) {
            return;
        }
        if ($op === '+') {
            if ($leftType === Type::ARRAY && $rightType === Type::ARRAY) {
                return;
            }
            $other = $leftType === Type::ARRAY ? $right : $left;
            $otherType = $leftType === Type::ARRAY ? $rightType : $leftType;
            // A dynamic value may be another array, so union needs a runtime
            // check. Every other arithmetic/bitwise operator rejects arrays
            // regardless of the other operand's runtime type.
            if (in_array($otherType, [Type::VAR, Type::REF], true) && !$this->isNullExpr($other)) {
                return;
            }
        }

        $this->fatalError($left, 'Unsupported operand types: '
            . $this->staticTypeNameOfExpr($left, $leftType) . ' ' . $operator . ' '
            . $this->staticTypeNameOfExpr($right, $rightType));
    }

    protected function hasDynamicScalarOperand(string $leftType, string $rightType): bool
    {
        return in_array(Type::getReferencedType($leftType), [Type::STR, Type::VAR, Type::REF], true)
            || in_array(Type::getReferencedType($rightType), [Type::STR, Type::VAR, Type::REF], true);
    }

    protected function hasOnlyNativeScalarOperands(string $leftType, string $rightType): bool
    {
        $nativeTypes = [Type::BOOL, Type::INT, Type::FLOAT];
        return in_array(Type::getReferencedType($leftType), $nativeTypes, true)
            && in_array(Type::getReferencedType($rightType), $nativeTypes, true);
    }

    protected function emitDynamicBinaryOp(string $left, string $right, string $op): string
    {
        $left = $this->captureDynamicOperand($left);
        $right = $this->captureDynamicOperand($right);
        return $op === '**'
            ? '(' . $left . ').pow(' . $right . ')'
            : '((' . $left . ') ' . $op . ' (' . $right . '))';
    }

    private function fieldOperation(string $op): ?string
    {
        return match ($op) {
            '+' => 'std::plus<>{}', '-' => 'std::minus<>{}', '*' => 'std::multiplies<>{}',
            '<' => 'std::less<>{}', '>' => 'std::greater<>{}',
            '<=' => 'std::less_equal<>{}', '>=' => 'std::greater_equal<>{}',
            default => null,
        };
    }

    /** @return array{string, string}|null Mixed local and expression valid when it holds an integer. */
    private function localBitExpression(NodeAbstract $left, NodeAbstract $right, string $op): ?array
    {
        if (!$right instanceof Node\Scalar\Int_ || !$left instanceof Expr\Variable
            || !in_array($op, ['&', '|', '^', '<<', '>>'], true) || !$this->canOptimizeRowBuiltins()
            || !$this->isNativeIntegerValue($right) || ($local = $this->rowLocal($left)) === null) {
            return null;
        }
        // Stay within the word size of every target, and shift unsigned bits
        // to the left so negative inputs cannot cause signed overflow.
        if (($op === '<<' || $op === '>>') && ($right->value < 0 || $right->value >= 32)) {
            return null;
        }
        $number = 'Z_LVAL_P(' . $local . '.unwrap_ptr())';
        if ($op === '<<') {
            $number = 'static_cast<zend_ulong>(' . $number . ')';
        }
        return [$local, 'static_cast<php::Int>(' . $number . ' ' . $op . ' ' . $this->parseIdentifier($right) . ')'];
    }

    private function emitDynamicNumericBinaryOp(
        string $left,
        string $right,
        string $op,
        NodeAbstract $leftNode,
        NodeAbstract $rightNode,
    ): string {
        $storage = $this->getNativeScalarOperandType($rightNode, $right);
        $comparison = in_array($op, ['<', '<=', '>', '>='], true);
        // Ordered field temporaries already own a dereferenced value through
        // the operator. Other dynamic operands may still be aliases.
        $leftField = $this->canSnapshotField($leftNode);
        $lhs = $leftField ? $left : $this->captureDynamicOperand($left);
        if ($comparison && $storage === Type::INT && $rightNode instanceof Node\Scalar\Int_
            && $leftNode instanceof Expr\Variable && $this->canOptimizeRowBuiltins()
            && $this->isPlainMixedLocal($leftNode, $left)) {
            return 'typephp_order_field(' . $this->fieldOperation($op) . ', ' . $right . ', ' . $left . ')';
        }
        if (($bit = $this->localBitExpression($leftNode, $rightNode, $op)) !== null) {
            return '(' . $bit[0] . '.isInt() ? php::Var(' . $bit[1] . ') : '
                . $this->emitDynamicBinaryOp($left, $right, $op) . ')';
        }
        if (($comparison && in_array($storage, [Type::INT, Type::FLOAT], true))
            || ($storage === Type::INT && in_array($op, ['+', '-', '*'], true))) {
            $captured = '((' . $lhs . ') ' . $op . ' (' . $right . '))';
            if ($comparison && $storage === Type::FLOAT && $rightNode instanceof Node\Scalar\Float_
                && $leftNode instanceof Expr\Variable && $this->canOptimizeRowBuiltins()
                && $this->isPlainMixedLocal($leftNode, $left)) {
                return '(' . $left . '.isFloat() ? Z_DVAL_P(' . $left . '.unwrap_ptr()) ' . $op
                    . ' (' . $right . ') : ' . $captured . ')';
            }
            // Numeric locals cannot invoke a conversion handler. Keep the full
            // snapshot lifetime for strings, objects and other dynamic values.
            if (!$comparison && $leftNode instanceof Expr\Variable && $this->isPlainMixedLocal($leftNode, $left)
                && ($rightNode instanceof Expr\Variable || $rightNode instanceof Node\Scalar\Int_)
            ) {
                return '(php::detail::ValueCapture::canBorrowNumber(' . $left . ') ? ((' . $left . ') ' . $op
                    . ' (' . $right . ')) : ' . $captured . ')';
            }
            return $captured;
        }
        $rightField = $this->canSnapshotField($rightNode);
        $rhs = $rightField ? $right : $this->captureDynamicOperand($right);
        // Both captures own their values. An integer RHS can use PHPX's
        // checked native overload even when the PHP argument type is mixed.
        $localPair = !$this->isWasiTarget() && !$comparison
            && $this->isPlainMixedLocal($leftNode, $left) && $this->isPlainMixedLocal($rightNode, $right);
        if (($localPair || ($leftField && ($rightField || $this->isPlainMixedLocal($rightNode, $right))))
            && ($operation = $this->fieldOperation($op)) !== null) {
            $dynamic = 'typephp_numeric_field(' . $lhs . ', ' . $rhs . ', ' . $operation . ')';
            if ($localPair && $this->canOptimizeRowBuiltins()) {
                // PHPX's integer overload checks overflow before promoting to double.
                return '(' . $left . '.isInt() && ' . $right . '.isInt() ? (' . $left . ' ' . $op
                    . ' Z_LVAL_P(' . $right . '.unwrap_ptr())) : ' . $dynamic . ')';
            }
            return $dynamic;
        }
        return '((' . $lhs . ') ' . $op . ' (' . $rhs . '))';
    }

    protected function emitIntegerLeftAdd(string $left, string $right): string
    {
        // Only the native operand can be passed directly. Keep the original
        // RHS snapshot and operand order for coercion and object handlers.
        return '((' . $left . ') + (' . $this->captureDynamicOperand($right) . '))';
    }

    private function captureDynamicOperand(string $expression): string
    {
        // Keep the existing Variant construction and full-expression lifetime.
        // The SDK capture only skips destructor calls for non-owning values.
        return 'php::detail::ValueCapture{{php::Var(' . $expression . ')}}.get()';
    }

    protected function emitNativeIntegerBinaryOp(string $left, string $right, string $op): string
    {
        return '((' . $this->convertIntExpr($left) . ') ' . $op . ' (' . $this->convertIntExpr($right) . '))';
    }

    /**
     * std::int/float/bool explicitly retain native C++ arithmetic inside a
     * file that selected `use varint_types`.
     */
    protected function isExplicitNativeArithmeticExpr(NodeAbstract $expr): bool
    {
        if ($this->isVarExpr($expr) && is_string($expr->name)) {
            return isset($this->context->explicitNativeTypeVars[$this->parseIdentifier($expr)]);
        }

        return $expr->getAttribute('nativeType') !== null;
    }

    /**
     * Fold constant integer shifts to PHP semantics in non-native mode.
     *
     * PHP shifts by >= word size to 0 (left) or -1/0 (right, arithmetic), and
     * throws a catchable ArithmeticError for negative shift counts. Native C++
     * shifts are undefined for those counts, so the constant case is folded
     * (>= word size) or routed through php::Var (negative, so the Zend shift
     * function raises the catchable error at runtime).
     */
    protected function tryFoldConstantShift(
        NodeAbstract $left,
        NodeAbstract $right,
        string $op,
        string $leftExpr,
        string $rightExpr
    ): ?string {
        $leftValue = $this->constantIntValue($left);
        $shiftValue = $this->constantIntValue($right);
        if ($leftValue === null || $shiftValue === null) {
            return null;
        }

        $wordSize = PHP_INT_SIZE * 8;

        if (!$this->varIntTypes) {
            if ($shiftValue >= $wordSize) {
                $this->fatalError(
                    $right,
                    'Bit shift count ' . $shiftValue . ' is >= ' . $wordSize
                        . ' and is not supported in native mode'
                );
            }
            if ($shiftValue < 0) {
                $this->fatalError(
                    $right,
                    'Bit shift by a negative number is not supported in native mode'
                );
            }
            if ($op === '>>' && $leftValue < 0) {
                $this->fatalError(
                    $left,
                    'Right shift of a negative value is implementation-defined in C++'
                        . ' and is not supported in native mode'
                );
            }
            if ($op === '<<' && $leftValue < 0) {
                $this->fatalError(
                    $left,
                    'Left shift of a negative value is undefined behavior in C++'
                        . ' and is not supported in native mode'
                );
            }
            if ($op === '<<' && $this->leftShiftTouchesSignBit($leftValue, $shiftValue)) {
                $this->fatalError(
                    $left,
                    'Left shift that changes the sign bit is undefined behavior in C++'
                        . ' and is not supported in native mode'
                );
            }
            return null;
        }

        if ($shiftValue >= $wordSize) {
            $result = $op === '<<' ? '0LL' : ($leftValue < 0 ? '-1LL' : '0LL');
            $this->warning(
                $right,
                'Bit shift count ' . $shiftValue . ' is >= ' . $wordSize
                    . '; folding with PHP semantics (left shift to 0, right shift to -1 for negative operands, 0 otherwise)'
            );
            return $result;
        }

        if ($shiftValue < 0) {
            $this->warning(
                $right,
                'Bit shift by a negative number throws ArithmeticError at runtime'
            );
            // Route through php::Var so the Zend shift function raises the catchable error.
            return '((php::Var(' . $leftExpr . ')) ' . $op . ' (php::Var(' . $rightExpr . ')))';
        }

        return null;
    }

    /**
     * Whether a constant left shift of a non-negative value would set the sign
     * bit (overflow the signed range), which is undefined behavior in C++.
     */
    protected function leftShiftTouchesSignBit(int $value, int $shift): bool
    {
        if ($value < 0 || $shift <= 0) {
            return false;
        }
        if ($shift >= PHP_INT_SIZE * 8) {
            return true;
        }
        // Avoid performing the overflowing shift while checking it. Testing
        // the wrapped PHP result misses cases such as 2 << 63, which becomes
        // zero in PHP but is undefined/implementation-defined in C++17.
        return $value > (PHP_INT_MAX >> $shift);
    }

    /**
     * Fold constant int arithmetic that cannot be emitted as a plain C++
     * signed-integer expression.
     *
     * PHP promotes overflowing arithmetic to float. It also defines
     * PHP_INT_MIN % -1 as zero, while the equivalent C++ remainder expression
     * has undefined behavior. Native mode rejects every statically detectable
     * undefined operation instead of relying on compiler-specific behavior.
     */
    protected function tryFoldConstantIntArithmetic(NodeAbstract $left, NodeAbstract $right, string $op): ?string
    {
        $evaluation = $this->evaluateConstantIntArithmetic($left, $right, $op);
        if ($evaluation === null) {
            return null;
        }

        if (!$this->varIntTypes) {
            if ($evaluation['cppUndefined']) {
                $this->fatalError(
                    $left,
                    'Constant integer operation ' . $evaluation['left'] . ' ' . $op . ' '
                        . $evaluation['right'] . ' has undefined behavior in C++ native mode'
                );
            }
            return null;
        }

        if ($op === '%' && $evaluation['cppUndefined']) {
            return $this->genIntegerLiteral($evaluation['result']);
        }

        if (is_int($evaluation['result'])) {
            return null;
        }

        if ($evaluation['cppUndefined']) {
            $this->warning(
                $left,
                'Constant integer arithmetic overflows int64; folding to PHP float result ('
                    . $evaluation['left'] . ' ' . $op . ' ' . $evaluation['right'] . ')'
            );
        }
        return $this->genFloatLiteral($evaluation['result']);
    }

    /**
     * @return array{left: int, right: int, result: int|float, cppUndefined: bool}|null
     */
    protected function evaluateConstantIntArithmetic(
        NodeAbstract $left,
        NodeAbstract $right,
        string $op
    ): ?array {
        if (!in_array($op, ['+', '-', '*', '/', '%'], true)) {
            return null;
        }

        $leftValue = $this->constantIntValue($left);
        $rightValue = $this->constantIntValue($right);
        if ($leftValue === null || $rightValue === null) {
            return null;
        }
        if (($op === '/' || $op === '%') && $rightValue === 0) {
            // Division by zero is rejected by guardLiteralDivisionByZero.
            return null;
        }

        $result = match ($op) {
            '+' => $leftValue + $rightValue,
            '-' => $leftValue - $rightValue,
            '*' => $leftValue * $rightValue,
            '/' => $leftValue / $rightValue,
            '%' => $leftValue % $rightValue,
        };
        $cppUndefined = match ($op) {
            '+', '-', '*' => is_float($result),
            '/', '%' => $leftValue === PHP_INT_MIN && $rightValue === -1,
        };

        return [
            'left' => $leftValue,
            'right' => $rightValue,
            'result' => $result,
            'cppUndefined' => $cppUndefined,
        ];
    }

    /**
     * Resolve a compile-time integer constant value, or null when the
     * expression is not a statically known int constant.
     */
    protected function constantIntValue(NodeAbstract $expr): ?int
    {
        $value = $this->constantNumericValue($expr, !$this->varIntTypes);
        return is_int($value) ? $value : null;
    }

    /**
     * Evaluate a numeric literal tree without touching dynamic expressions.
     * Native mode uses C++17 integer-division semantics so an enclosing
     * operation can still be checked for undefined behavior.
     */
    protected function constantNumericValue(NodeAbstract $expr, bool $nativeSemantics): int|float|null
    {
        if ($expr instanceof Node\Scalar\Int_) {
            return $expr->value;
        }
        if ($expr instanceof Node\Scalar\Float_) {
            return $expr->value;
        }
        if (($bool = $this->nativeBoolLiteral($expr)) !== null) {
            return $bool === 'true' ? 1 : 0;
        }
        if ($expr instanceof Node\Expr\UnaryPlus) {
            return $this->constantNumericValue($expr->expr, $nativeSemantics);
        }
        if ($expr instanceof Node\Expr\UnaryMinus) {
            $value = $this->constantNumericValue($expr->expr, $nativeSemantics);
            return $value === null ? null : -$value;
        }
        if ($expr instanceof Node\Expr\ConstFetch) {
            // PHP constants are case-sensitive and unqualified names resolve
            // through the namespace first, so only a fetch that provably
            // names the global constant may fold to its value.
            $name = $this->resolveGlobalFoldableConstantName($expr);
            return match ($name) {
                'PHP_INT_MAX' => PHP_INT_MAX,
                'PHP_INT_MIN' => PHP_INT_MIN,
                default => null,
            };
        }
        if (!$expr instanceof Node\Expr\BinaryOp) {
            return null;
        }

        $left = $this->constantNumericValue($expr->left, $nativeSemantics);
        $right = $this->constantNumericValue($expr->right, $nativeSemantics);
        return $this->constantBinaryValue($expr, $left, $right, $nativeSemantics);
    }

    private function constantBinaryValue(
        BinaryOp $expr,
        int|float|null $left,
        int|float|null $right,
        bool $nativeSemantics
    ): int|float|null {
        if ($left === null || $right === null) {
            return null;
        }

        return match (true) {
            $expr instanceof Node\Expr\BinaryOp\Plus => $left + $right,
            $expr instanceof Node\Expr\BinaryOp\Minus => $left - $right,
            $expr instanceof Node\Expr\BinaryOp\Mul => $left * $right,
            $expr instanceof Node\Expr\BinaryOp\Div => $this->constantDivisionValue(
                $left,
                $right,
                $nativeSemantics
            ),
            $expr instanceof Node\Expr\BinaryOp\Mod => is_int($left) && is_int($right) && $right !== 0
                ? $left % $right
                : null,
            $expr instanceof Node\Expr\BinaryOp\BitwiseAnd => is_int($left) && is_int($right)
                ? $left & $right
                : null,
            $expr instanceof Node\Expr\BinaryOp\BitwiseOr => is_int($left) && is_int($right)
                ? $left | $right
                : null,
            $expr instanceof Node\Expr\BinaryOp\BitwiseXor => is_int($left) && is_int($right)
                ? $left ^ $right
                : null,
            $expr instanceof Node\Expr\BinaryOp\ShiftLeft => is_int($left) && is_int($right)
                ? $this->constantShiftValue($left, $right, true)
                : null,
            $expr instanceof Node\Expr\BinaryOp\ShiftRight => is_int($left) && is_int($right)
                ? $this->constantShiftValue($left, $right, false)
                : null,
            default => null,
        };
    }

    /**
     * Resolve a constant fetch to the global constant name it provably
     * denotes, or null when the fetch may refer to something else.
     *
     * A `use const` alias resolves to its target. A fully qualified name is
     * already global. An unqualified name inside a namespace participates in
     * PHP's runtime fallback (Namespace\NAME can be defined before the fetch
     * executes), so it never provably names the global constant. A qualified
     * relative name resolves inside a namespace/import and is never global.
     */
    protected function resolveGlobalFoldableConstantName(Node\Expr\ConstFetch $expr): ?string
    {
        $name = ltrim($expr->name->toString(), '\\');
        if (isset($this->useConstants[$name])) {
            return ltrim($this->useConstants[$name], '\\');
        }
        if ($expr->name instanceof Node\Name\FullyQualified) {
            return $name;
        }
        if (!$expr->name->isUnqualified()) {
            return null;
        }
        if ($this->namespace) {
            return null;
        }
        return $name;
    }

    protected function constantDivisionValue(int|float $left, int|float $right, bool $nativeSemantics): int|float|null
    {
        if ($right == 0) {
            return null;
        }
        if ($nativeSemantics && is_int($left) && is_int($right)) {
            if ($left === PHP_INT_MIN && $right === -1) {
                return null;
            }
            return intdiv($left, $right);
        }
        return $left / $right;
    }

    protected function constantShiftValue(int $value, int $shift, bool $left): ?int
    {
        if ($shift < 0) {
            return null;
        }
        if ($shift >= PHP_INT_SIZE * 8) {
            return $left ? 0 : ($value < 0 ? -1 : 0);
        }
        return $left ? $value << $shift : $value >> $shift;
    }

    protected function handleNestedConstantDivisionByZero(
        NodeAbstract $left,
        NodeAbstract $right,
        string $op,
        string $leftExpr,
        string $rightExpr
    ): ?string {
        if ($op !== '/' && $op !== '%') {
            return null;
        }

        if (!$this->isZeroLiteral($right)) {
            $rightValue = $this->constantNumericValue($right, !$this->varIntTypes);
            if ($rightValue === null || $rightValue != 0) {
                return null;
            }
        }

        if (!$this->usesPhpArithmeticForZeroDivisor($left, $right)) {
            $this->fatalError($right, 'Constant division or modulo by zero has undefined behavior in C++ native mode');
        }

        // Preserve PHP's catchable DivisionByZeroError for a constant zero
        // divisor, whether spelled as a literal or a folded expression. Even
        // statically detectable, the operation only throws when the statement
        // actually executes, so it must not reject compilation.
        return '((php::Var(' . $leftExpr . ')) ' . $op . ' (php::Var(' . $rightExpr . ')))';
    }


    protected function shouldMaterializeOrderedOperand(NodeAbstract $expr): bool
    {
        // eval/include still execute code, produce output and throw. Preserve
        // their evaluation order without promising access to AOT caller state.
        // A closure or arrow function body does not run when the closure is
        // created, so nothing inside it can execute at this operand position.
        if ($expr instanceof Expr\Closure || $expr instanceof Expr\ArrowFunction) {
            return false;
        }

        // Runtime constant lookups can throw or autoload a class. Preserve
        // their position even when their names contain no side effects.
        if ($expr instanceof Expr\ConstFetch) {
            return !$this->isHoistSafeConstFetch($expr);
        }

        // Even a local ?? literal now produces an inline value. Snapshot
        // it before a sibling operand can overwrite that local.
        if ($expr instanceof BinaryOp\Coalesce
            || $expr instanceof Expr\FuncCall
            || $expr instanceof Expr\MethodCall
            || $expr instanceof Expr\StaticCall
            || $expr instanceof Expr\New_
            || $expr instanceof Expr\Assign
            || $expr instanceof Expr\AssignRef
            || $expr instanceof Expr\AssignOp
            || $expr instanceof Expr\PostInc
            || $expr instanceof Expr\PostDec
            || $expr instanceof Expr\PreInc
            || $expr instanceof Expr\PreDec
            || $expr instanceof Expr\Print_
            || $expr instanceof Expr\Array_
            || $expr instanceof Expr\ArrayDimFetch
            || $expr instanceof Expr\PropertyFetch
            || $expr instanceof Expr\StaticPropertyFetch
            || $expr instanceof Expr\ClassConstFetch
            || $expr instanceof Expr\Ternary
            || $expr instanceof Expr\Match_
            || $expr instanceof Expr\NullsafeMethodCall
            || $expr instanceof Expr\NullsafePropertyFetch
            || $expr instanceof Expr\Clone_
            || $expr instanceof Expr\Include_
            || $expr instanceof Expr\Eval_
            || $expr instanceof Expr\Throw_
            || $expr instanceof Expr\Yield_
            || $expr instanceof Expr\YieldFrom
            || $expr instanceof Expr\ShellExec
        ) {
            return true;
        }

        // Recurse structurally through every remaining expression wrapper
        // (binary ops, casts, unary plus/minus, boolean/bitwise not, error
        // suppression, instanceof, isset/empty, interpolation, ...). A nested
        // side effect stays a side effect no matter what wraps it, and it is
        // not always hoisted: `(int) ($i = 5)` lowers to the inline C++
        // expression `php::toInt(i = 5LL)`, which mutates `i` at an
        // unsequenced point unless the operand is materialized in order.
        foreach ($expr->getSubNodeNames() as $name) {
            $subNode = $expr->{$name};
            foreach (is_array($subNode) ? $subNode : [$subNode] as $child) {
                if ($child instanceof Expr && $this->shouldMaterializeOrderedOperand($child)) {
                    return true;
                }
            }
        }
        return false;
    }

    /** These operators produce independent values, never writable item/property views. */
    protected function isArithmeticValue(NodeAbstract $expr): bool
    {
        return $expr instanceof BinaryOp\Plus || $expr instanceof BinaryOp\Minus
            || $expr instanceof BinaryOp\Mul || $expr instanceof BinaryOp\Div;
    }

    protected function parseOrderedBinaryOperand(NodeAbstract $expr, ?NodeAbstract $next = null): string
    {
        if (($bool = $this->nativeBoolLiteral($expr)) !== null) {
            return $bool;
        }
        // A trailing integer literal cannot observe or change the left result.
        $inline = $next instanceof Node\Scalar\Int_ && $this->usesNativeScalarStorage(Type::INT)
            && $this->isArithmeticValue($expr);
        return $this->parseOrderedOperand($expr, true, inlineValue: $inline);
    }

    /** Only the coalesced operand suppresses a missing-key warning. */
    private function snapshotTotalField(NodeAbstract $field): ?string
    {
        if (!$field instanceof Expr\ArrayDimFetch || !$this->canOptimizeRowBuiltins()
            || $this->context->getMaterializedExpression($field) !== null || !$this->canSnapshotField($field)
            || ($args = $this->mixedDimensionReadArguments($field)) === null
            || ($read = $this->selectionOffsetRead($field, $args, false)) === null) {
            return null;
        }
        return $this->snapshotOffsetValue($read);
    }

    private function snapshotOffsetValue(string $read): string
    {
        $tmp = $this->addTmpVar(Type::VAR);
        $this->addBeforeStmtLine($tmp . ' = ' . $read . ';');
        $this->addAfterStmtLine('typephp_release_field(' . $tmp . ');');
        return $tmp;
    }

    private function canSnapshotField(NodeAbstract $expr, bool $allowArray = false): bool
    {
        if ($expr instanceof Expr\ArrayDimFetch) {
            if ($this->isArrayDimFetchUpdate($expr)) {
                return false;
            }
        } elseif (!$expr instanceof Expr\PropertyFetch || $this->isPropertyFetchUpdate($expr)) {
            return false;
        }
        return $this->detectTypeOfExpr($expr) === Type::VAR
            && (($allowArray && $expr instanceof Expr\ArrayDimFetch
                    && $this->mixedDimensionReadArguments($expr, allowArray: true) !== null)
                || $this->isMixedFieldRead($expr, allowMixedKey: true)
                || $this->isNestedFieldRead($expr, allowMixedKey: true));
    }

    protected function parseOrderedOperand(
        NodeAbstract $expr,
        bool $numeric,
        bool $forceMaterialize = false,
        bool $preserveReference = false,
        bool $inlineValue = false,
    ): string
    {
        $this->assertExprCanBeUsedAsValue($expr, 'operand');
        // Callback arguments and arithmetic operands both perform ordinary
        // reads. A missing key must warn before any later operand is read.
        if (!$preserveReference && $this->context->inClosure && $expr instanceof Expr\ArrayDimFetch
            && ($read = $this->callbackOffsetRead($expr)) !== null) {
            return $this->snapshotOffsetValue($read);
        }
        if (!$forceMaterialize && !$this->shouldMaterializeOrderedOperand($expr)) {
            // A container value may need to publish its Box or reject an unbound slot.
            if ($expr instanceof Expr\Variable && $expr->getAttribute('owningStdBox')) {
                return $this->parseExprAsValue($expr);
            }
            $value = $numeric ? $this->parseNumericIdentifier($expr) : $this->parseIdentifier($expr);
            return $this->normalizeNativeObjectValueExpr($expr, $value);
        }

        // A later operand can change the field or replace its receiver. Read
        // directly into the existing ordered temporary at the same sequence point.
        if (!$preserveReference && $this->canSnapshotField($expr)) {
            $tmpVar = $this->addTmpVar(Type::VAR);
            $this->addBeforeStmtLine('typephp_snapshot_field(' . $tmpVar . ', ' . $this->fieldReadArguments($expr) . ');');
            $this->addAfterStmtLine('typephp_release_field(' . $tmpVar . ');');
            return $tmpVar;
        }

        if ($expr instanceof Expr\PropertyFetch) {
            $previous = $expr->getAttribute('aotIntegerPropertyOperand', false);
            $expr->setAttribute('aotIntegerPropertyOperand', $numeric);
            try {
                [$value, $beforeStmts, $afterStmts] = $this->parseExprWithCapturedStmts($expr);
            } finally {
                $expr->setAttribute('aotIntegerPropertyOperand', $previous);
            }
        } else {
            [$value, $beforeStmts, $afterStmts] = $this->parseExprWithCapturedStmts($expr);
        }
        $this->appendCapturedStmtLinesToContext($beforeStmts);

        $nativeClass = $this->detectClassOfExpr($expr);
        if ($this->isNativeObjectClass($nativeClass)) {
            $type = $this->getNativeStorageType($nativeClass);
            $tmpVar = $this->addObjectTmpVar($nativeClass);
        } else {
            $type = $preserveReference ? Type::VAR : $this->getOrderedOperandTmpType($expr, (string) $value);
            // Keep the inner reads ordered and never delay a pending cleanup.
            if ($inlineValue && $type === Type::VAR && $afterStmts === []) {
                return $value;
            }
            // The selection already captured an owned value before the next
            // operand. Preserve its lifetime without a second Variant copy.
            if (!$preserveReference && $expr instanceof Expr\BinaryOp\Coalesce && $type === Type::VAR
                && $afterStmts === [] && $this->context->getMaterializedExpression($expr) === $value
                && $this->getRawVarType($value) === Type::VAR) {
                $this->scheduleTemporaryCleanup($value);
                return $value;
            }
            $tmpVar = $type === Type::ARRAY ? $this->addArrayValueTmpVar() : $this->addTmpVar($type);
        }
        if ($this->usesNativeScalarStorage($type)) {
            // A native temporary has a fixed C++ scalar ABI. The expression
            // can still contain a dynamic operand (for example, an array
            // element), so normalize it at the materialization boundary.
            $value = $this->convertExprFromType($type, (string) $value);
        }
        $this->materializeStatementTemporary($tmpVar, $value, $afterStmts, $preserveReference);
        return $tmpVar;
    }

    protected function getOrderedOperandTmpType(NodeAbstract $expr, string $value): string
    {
        if (
            ($expr instanceof Expr\PostInc
                || $expr instanceof Expr\PostDec
                || $expr instanceof Expr\PreInc
                || $expr instanceof Expr\PreDec)
            && $this->isVarExpr($expr->var)
        ) {
            $type = $this->getVarType($this->parseIdentifier($expr->var));
            if ($this->usesNativeScalarStorage($type)) {
                return $type;
            }
            return Type::VAR;
        }

        if (
            $expr instanceof Expr\BinaryOp
            || $expr instanceof Expr\FuncCall
            || $expr instanceof Expr\MethodCall
            || $expr instanceof Expr\StaticCall
        ) {
            $lowered = $this->getLoweredExpressionType($expr);
            if (($expr instanceof Expr\FuncCall || $expr instanceof Expr\MethodCall || $expr instanceof Expr\StaticCall)
                && (in_array($lowered, [Type::STR, Type::ARRAY], true)
                    || ($lowered === Type::INT && $this->usesNativeScalarStorage($lowered)))) {
                return $lowered;
            }
            $type = $this->detectTypeOfExpr($expr);
            if (
                in_array($type, [Type::BIGINT, Type::DECIMAL, Type::BIGFLOAT], true)
                || $this->usesNativeScalarStorage($type)
            ) {
                // Calls and nested binary operands are materialized to preserve
                // PHP's left-to-right evaluation order. A statically native
                // scalar result has a fixed C++ representation, so
                // boxing it in a Variant would add dynamic arithmetic and zval
                // lifetime work to otherwise native expressions.
                return $type;
            }
            return Type::VAR;
        }

        if ($expr instanceof Expr\PropertyFetch) {
            // A checked property read can already return a converted scalar
            // even though its source is a dynamic Zend property. Snapshot the
            // emitted value in native storage so its lowered type stays valid.
            $lowered = $this->getLoweredExpressionType($expr);
            if ($lowered !== null && $this->usesNativeScalarStorage($lowered)) {
                return $lowered;
            }
            $nativePropertyVar = $this->getNativePropertyVar($expr);
            if ($nativePropertyVar !== null && $nativePropertyVar === $value) {
                $info = $this->getObjectPropInfoByVar($nativePropertyVar);
                if ($info !== null) {
                    return $info['type'];
                }
                $def = $this->getNativePropertyDef($expr);
                if ($def && $this->isNativePropertyTypedValue($expr)) {
                    return $def->type;
                }
            }
            $def = $this->getNativePropertyDef($expr);
            if ($def !== null
                && in_array($def->type, [Type::INT, Type::FLOAT, Type::BOOL], true)
                && $this->isNativePropertyTypedValue($expr)
            ) {
                return $def->type;
            }
            return Type::VAR;
        }

        if ($expr instanceof Expr\StaticPropertyFetch) {
            $def = $this->getNativePropertyDef($expr);
            if ($def && $this->isNativePropertyTypedValue($expr)) {
                return $def->type;
            }
            return Type::VAR;
        }

        if ($expr instanceof Expr\ArrayDimFetch) {
            $lowered = $this->getLoweredExpressionType($expr);
            if ($lowered !== null && $this->usesNativeScalarStorage($lowered)) {
                return $lowered;
            }
            return Type::VAR;
        }

        $type = $this->detectTypeOfExpr($expr);
        if ($expr instanceof Expr\Variable
            || in_array($type, [Type::BIGINT, Type::DECIMAL, Type::BIGFLOAT], true)
            || $this->usesNativeScalarStorage($type)
        ) {
            return $type;
        }
        // A wrapper expression (unary minus, a cast, error suppression, ...)
        // around a side effect is materialized for evaluation order, but its
        // lowered C++ form can still be dynamic — `-strlen($s)` on an
        // unqualified namespaced call lowers to `-(php::call(...))`, a
        // Variant. When its type is not statically fixed the temporary must
        // stay dynamic, matching the call and binary-op policy above.
        return Type::VAR;
    }

    protected function appendCapturedStmtLinesToContext(array $stmts): void
    {
        foreach ($stmts as $stmt) {
            $this->addBeforeStmtLine($stmt);
        }
    }

    private function isDimArithmetic(Expr $expr): bool
    {
        return ($expr instanceof Expr\BinaryOp\Plus || $expr instanceof Expr\BinaryOp\Minus)
            && $expr->left instanceof Expr\BinaryOp\Coalesce
            && $expr->left->left instanceof Expr\ArrayDimFetch
            && $expr->left->right instanceof Node\Scalar\Int_ && $expr->right instanceof Node\Scalar\Int_;
    }

    private function parseDimArithmetic(Expr\BinaryOp $expr): ?string
    {
        $left = $expr->left;
        if (!$this->isDimArithmetic($expr) || !$this->usesNativeScalarStorage(Type::INT)
            || $this->context->getMaterializedExpression($left) !== null
            || $this->detectTypeOfExpr($left->right) !== Type::INT
            || $this->detectTypeOfExpr($expr->right) !== Type::INT
            || $this->getCoalesceResultType($left) !== Type::VAR
            || ($args = $this->getArrayProbeArguments($left->left)) === null) {
            return null;
        }
        $subtract = $expr instanceof Expr\BinaryOp\Minus ? 'true' : 'false';
        return 'typephp_dim_arithmetic<' . $subtract . '>(' . $this->parseIdentifier($left->right)
            . ', ' . $this->parseIdentifier($expr->right) . ', ' . $args . ')';
    }

    protected function parseBinaryOpPlus(Expr\BinaryOp\Plus $expr): string
    {
        $python = $this->parsePythonBinaryOperator($expr);
        if ($python !== null) {
            return $python;
        }

        if ($expr->left instanceof Expr\FuncCall && ($position = $this->consumeStringPosition($expr)) !== null) {
            $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::INT);
            return $position;
        }
        return $this->parseDimArithmetic($expr)
            ?? $this->tryParseFinalIntPropertyAddChain($expr)
            ?? $this->parseBinaryOp($expr->left, $expr->right, '+');
    }

    /**
     * Lower a left-associated chain of stable declared-int property reads into
     * one detached Variant accumulator.
     *
     * This keeps PHP overflow promotion and evaluation order in Variant's
     * encapsulated operator+= while avoiding one owning temporary per binary
     * AST node. The class/property must be final so a subclass cannot replace
     * the declared property with a hook. Nullable, virtual and hooked
     * properties stay on the general path.
     */
    protected function tryParseFinalIntPropertyAddChain(Expr\BinaryOp\Plus $expr): ?string
    {
        if (!$this->varIntTypes) {
            return null;
        }

        $operands = [];
        $cursor = $expr;
        while ($cursor instanceof Expr\BinaryOp\Plus) {
            array_unshift($operands, $cursor->right);
            $cursor = $cursor->left;
        }
        array_unshift($operands, $cursor);

        if (count($operands) < 3) {
            return null;
        }

        foreach ($operands as $operand) {
            if (!$this->isStableFinalIntPropertyRead($operand)) {
                return null;
            }
        }

        $accumulator = $this->addTmpVar(Type::VAR);
        foreach ($operands as $index => $operand) {
            /** @var Expr\PropertyFetch $operand */
            $value = $this->parsePropertyFetch($operand);
            if ($index === 0) {
                // Assignment into an already-declared Variant materializes an
                // independent value. Do not use copy-initialization here:
                // mandatory C++ copy elision could retain an Indirect alias.
                $this->addBeforeStmtLine($accumulator . ' = ' . $value . ';');
            } else {
                $this->addBeforeStmtLine($accumulator . ' += ' . $value . ';');
            }
        }

        return $accumulator;
    }

    protected function isStableFinalIntPropertyRead(NodeAbstract $operand): bool
    {
        if (!$operand instanceof Expr\PropertyFetch
            || !$operand->var instanceof Expr\Variable
            || !$this->isIdExpr($operand->name)
        ) {
            return false;
        }

        $class = $this->resolveObjectClassDef($operand->var);
        $propertyName = $this->parseIdentifier($operand->name);
        if ($class === null || !$class->hasProperty($propertyName)) {
            return false;
        }

        $property = $class->getProperty($propertyName);
        $stableDeclaration = ($class->flags & Modifiers::FINAL) !== 0
            || ($property->flags & Modifiers::FINAL) !== 0;

        return $stableDeclaration
            && ($property->flags & Modifiers::STATIC) === 0
            && $property->type === Type::INT
            && !$property->nullable
            && !$property->virtual
            && $property->getter === null;
    }

    protected function parseBinaryOpMul(Expr\BinaryOp\Mul $expr): string
    {
        return $this->parsePythonBinaryOperator($expr)
            ?? $this->parseBinaryOp($expr->left, $expr->right, '*');
    }

    protected function parseBinaryOpConcat(Expr\BinaryOp\Concat $expr): string
    {
        // Keep ordinary binding/type validation before applying the proof.
        // A constant result must not bypass TypePHP's static diagnostics.
        $constant = $this->context->localStrings?->constant($expr);
        if ($constant === null && ($join = $this->tryRowConcat($expr)) !== null) {
            return $join;
        }
        $foldParts = $constant === null && $this->context->localStrings !== null
            && !$this->shouldMaterializeOrderedOperand($expr);
        $code = $this->parseFlattenedConcat($expr, [], $foldParts);
        return $constant === null ? $code : $this->getLiteralString($constant);
    }

    /**
     * @param list<Node|string>|null $appendParts Pass an empty list to collect
     *     RHS operands for a mixed .=, including the names of ordered temporaries.
     */
    /** Distribute literal affixes into a single conditional. Never hoist an unchosen arm. */
    private function conditionalConcat(array $parts): ?string
    {
        if (!$this->canOptimizeRowBuiltins() || $this->noLiteralStrings || count($parts) > 16) {
            return null;
        }
        $prefix = '';
        $suffix = '';
        $choice = null;
        foreach ($parts as $part) {
            if ($this->context->getMaterializedExpression($part) !== null) {
                return null;
            }
            if ($part instanceof Node\Scalar\String_ && !$part->hasAttribute('noLiteralString')) {
                if ($choice) {
                    $suffix .= $part->value;
                } else {
                    $prefix .= $part->value;
                }
            } elseif (!$choice && $part instanceof Expr\Ternary && $part->if && $this->isPureNativeIntegerExpression($part->cond)) {
                $choice = $part;
            } else {
                return null;
            }
        }
        if (!$choice) {
            return null;
        }
        $arms = [];
        foreach ([$choice->if, $choice->else] as $arm) {
            if (!$arm instanceof Expr\BinaryOp\Concat && !$arm instanceof Node\Scalar\String_) {
                return null;
            }
            $items = [];
            $this->flattenConcatExpr($arm, $items);
            $text = $prefix;
            $args = [];
            foreach ($items as $item) {
                if ($item instanceof Node\Scalar\String_ && !$item->hasAttribute('noLiteralString')) {
                    $text .= $item->value;
                } elseif ($this->isPureNativeIntegerExpression($item)) {
                    if ($text !== '') {
                        $args[] = new Node\Scalar\String_($text);
                        $text = '';
                    }
                    $args[] = $item;
                } else {
                    return null;
                }
            }
            $text .= $suffix;
            if (!$args) {
                $arms[] = $this->getLiteralString($text);
                continue;
            }
            if ($text !== '') {
                $args[] = new Node\Scalar\String_($text);
            }
            $value = $this->tryIntegerConcat($args);
            if ($value === null) {
                return null;
            }
            $arms[] = $value;
        }
        return '(php::toBool(' . $this->parseExprAsValue($choice->cond) . ') ? ' . $arms[0] . ' : ' . $arms[1] . ')';
    }

    protected function parseFlattenedConcat(
        NodeAbstract $expr,
        array $prefixExpressions = [],
        bool $foldParts = false,
        bool $forAppend = false,
        ?array &$appendParts = null,
    ): string {
        $items = [];
        $this->flattenConcatExpr($expr, $items, $foldParts);
        if ($appendParts !== null) {
            $appendParts = $items;
        }
        if ($prefixExpressions === [] && !$forAppend && ($conditional = $this->conditionalConcat($items)) !== null) {
            return $conditional;
        }
        if ($prefixExpressions === [] && ($packed = $this->tryPackConcat($items)) !== null) {
            return $packed;
        }
        if ($prefixExpressions === [] && ($byte = $this->tryByteConcat($items)) !== null) {
            return $byte;
        }

        if ($prefixExpressions === [] && ($typed = $this->tryIntegerConcat($items)) !== null) {
            return $typed;
        }
        if ($prefixExpressions === [] && ($fields = $this->tryFieldConcat($expr, $items)) !== null) {
            return $fields;
        }

        // C++ does not order regular function arguments. The two-argument
        // overload is therefore only safe for scalar operands whose parsing
        // and conversion cannot execute user code or mutate state. All other
        // concatenations use the braced-list overload, whose elements are
        // sequenced left-to-right by C++17.
        $useTwoOperandOverload = $prefixExpressions === []
            && $this->canUseTwoOperandConcatOverload($items);

        // Zend lowers the left-associated chain i0.i1.i2... into one CONCAT
        // opcode per node and reads a CV operand when its opcode executes:
        // i0 and i1 are both read at the first op (after the side effects of
        // both), and every later item ik at the k-th op (after the side
        // effects of i0..ik, before those of later items). The flattened
        // braced list hoists all captured side effects ahead of the whole
        // expression, so a plain-variable item that Zend reads before a later
        // item's side effects (`$m . ',' . ($m = 9)` must yield "1,9") is
        // snapshotted into a temporary at its Zend read position.
        $lastHoistingIndex = -1;
        foreach ($items as $index => $item) {
            if ($this->shouldMaterializeOrderedOperand($item)
                || $this->isNativeObjectClass($this->detectClassOfExpr($item))
            ) {
                $lastHoistingIndex = $index;
            }
        }

        // The first item is read together with the second at the first op,
        // i.e. after the second item's side effects. Its snapshot is deferred
        // until the second item has been lowered.
        $deferFirstItemSnapshot = $lastHoistingIndex >= 2
            && isset($items[1])
            && $this->isSnapshotableVariableRead($items[0])
            && !($this->isScalarString($items[1]) && $items[1]->value === '');

        $argList = $prefixExpressions;
        $allStringValues = $prefixExpressions === [];
        foreach ($items as $index => $item) {
            if ($deferFirstItemSnapshot && $index === 0) {
                continue;
            }

            // Keep one operand so concat still performs PHP string coercion.
            // Prefix expressions are operands too (for example, the left-hand
            // value of `.=`), so an empty RHS literal can be omitted there.
            if ($argList !== [] && $this->isScalarString($item) && $item->value === '') {
                continue;
            }

            $entryPosition = count($argList);
            $itemClass = $this->detectClassOfExpr($item);
            if ($this->isNativeObjectClass($itemClass)) {
                $allStringValues = false;
                $toString = new Expr\MethodCall($item, new Node\Identifier('toString'));
                $argList[] = $this->parseOrderedOperand($toString, false);
            } else {
                $type = $this->detectTypeOfExpr($item);
                // C++17 evaluates the braced-list elements in order. The
                // temporary is still required because lowering a later operand
                // may append captured prelude statements ahead of the entire
                // concat expression; without it, those statements could
                // overtake an earlier Call.
                // A computed value (including an explicit string cast) is
                // evaluated before the next operand. Only a bare CV can
                // defer its first read until the second operand has run.
                $snapshotEarlierRead = $index < $lastHoistingIndex
                    && ($item instanceof Expr\Variable
                        ? $index >= 1 && $this->isSnapshotableVariableRead($item)
                        : !($item instanceof Node\Scalar\String_ || $item instanceof Node\Scalar\Int_
                            || $item instanceof Node\Scalar\Float_));
                $parsed = $this->parseOrderedOperand($item, false, $snapshotEarlierRead);
                // Both paths of a mixed .= must read the same snapshot. Never
                // replay a call or a field access after a failed append guard.
                if ($appendParts !== null && $this->hasLocalVar($parsed)
                    && ($snapshotEarlierRead || $this->shouldMaterializeOrderedOperand($item))) {
                    $appendParts[$index] = $parsed;
                }
                $stringStorage = $this->isConcatStringStorage($item, $parsed);
                $allStringValues = $allStringValues && $stringStorage;
                // Lowering a call can reveal String storage after the initial
                // type query. Borrow that lvalue without creating a conversion
                // prvalue whose address cannot be taken by concatStrings().
                $argList[] = $stringStorage ? $parsed : $this->prepareConcatOperand($parsed, $type);
            }

            if ($deferFirstItemSnapshot && $index === 1) {
                // Snapshot the first item now, after the second item's side
                // effects, and keep its leading position in the operand list.
                $firstType = $this->detectTypeOfExpr($items[0]);
                $firstParsed = $this->parseOrderedOperand($items[0], false, true);
                if ($appendParts !== null) {
                    $appendParts[0] = $firstParsed;
                }
                $firstStringStorage = $this->isConcatStringStorage($items[0], $firstParsed);
                $allStringValues = $allStringValues && $firstStringStorage;
                array_splice($argList, $entryPosition, 0, [
                    $firstStringStorage ? $firstParsed : $this->prepareConcatOperand($firstParsed, $firstType),
                ]);
            }
        }

        // A pure interpolation can append its individual parts. A getter or
        // call inside it has already produced one complete string temporary.
        if ($appendParts !== null && $expr instanceof Node\Scalar\InterpolatedString && $appendParts[0] === $expr) {
            $appendParts = $expr->parts;
        }

        if ($allStringValues && count($argList) >= 3) {
            // The existing snapshots retain each value at its PHP evaluation
            // point. Borrow only actual String storage during the pure copy.
            return 'php::concatStrings({' . implode(', ', array_map(
                static fn(string $value): string => '&(' . $value . ')',
                $argList,
            )) . '})';
        }

        // The operands are now string literals or String storage. Any calls
        // have already run in order and their results live in temporaries.
        if ($allStringValues && count($argList) === 2 && $expr instanceof Expr\BinaryOp\Concat) {
            $expr->setAttribute(self::ATTR_CONCAT_STRING_PAIR, $argList);
        }
        if (($useTwoOperandOverload || $allStringValues) && count($argList) === 2) {
            return Symbol::concat() . '(' . $argList[0] . ', ' . $argList[1] . ')';
        }

        $fallback = Symbol::concat() . '({' . implode(', ', $argList) . '})';
        return !$forAppend && $prefixExpressions === [] ? $this->concatLocalValues($items, $fallback) : $fallback;
    }

    /** @param list<Node|string> $parts Pure reads or the names of already evaluated temporaries. */
    private function borrowedConcatParts(array $parts, ?string $target): ?string
    {
        if ($this->isWasiTarget() || $this->noLiteralStrings || count($parts) > 32) {
            return null;
        }
        $mixed = false;
        $args = [];
        foreach ($parts as $part) {
            if (is_string($part)) {
                $name = $part;
            } elseif ($this->context->getMaterializedExpression($part) !== null) {
                return null;
            } elseif ($part instanceof Node\InterpolatedStringPart
                || ($part instanceof Node\Scalar\String_ && !$part->hasAttribute('noLiteralString'))) {
                $args[] = '&(' . $this->getLiteralString($part->value) . ')';
                continue;
            } elseif ($part instanceof Expr\Variable && is_string($part->name) && !$this->isSuperGlobal($part->name)) {
                $name = $this->parseIdentifier($part);
            } else {
                return null;
            }
            if ($name === $target || !$this->hasLocalVar($name) || $this->hasScopeGlobalVar($name)
                || $this->hasStaticVar($name) || $this->isNativeObjectVar($name) || $this->isStdContainer($name)) {
                return null;
            }
            $type = $this->getRawVarType($name);
            if ($type === Type::INT && $this->usesNativeScalarStorage(Type::INT)) {
                $args[] = $name;
            } elseif ($type === Type::STR || $type === Type::VAR) {
                $mixed = $mixed || $type === Type::VAR;
                $args[] = '&' . $name;
            } else {
                return null;
            }
        }
        // Purely typed expressions already have dedicated concat overloads.
        return $target !== null || $mixed ? implode(', ', $args) : null;
    }

    private function concatLocalValues(array $parts, string $fallback): string
    {
        if (count($parts) < 2 || ($args = $this->borrowedConcatParts($parts, null)) === null) {
            return $fallback;
        }
        $variables = array_filter($parts, static fn(Node $part): bool => $part instanceof Expr\Variable);
        if (count($variables) === 1) {
            $index = array_key_first($variables);
            // All other parts are literals. Their storage remains valid
            // even if the single conversion invokes __toString().
            $prefix = implode('', array_column(array_slice($parts, 0, $index), 'value'));
            $suffix = implode('', array_column(array_slice($parts, $index + 1), 'value'));
            if (StringLiteralGenerator::fitsLiteral($prefix) && StringLiteralGenerator::fitsLiteral($suffix)) {
                return 'php::concatAffixes(' . $this->genCharPtr($prefix, true) . ', '
                    . $this->parseIdentifier($parts[$index]) . ', ' . $this->genCharPtr($suffix, true) . ')';
            }
        }
        // Keep the original conversion order on a miss. Interpolation and
        // the dot operator can have different observable conversion points.
        return 'php::concatLocalParts({' . $args . '}, [&]() { return ' . $fallback . '; })';
    }

    /**
     * Each field is read and converted exactly once, before the following
     * read can run a hook. In a binary CONCAT the first two operands are
     * both fetched before conversion, so require a literal among them.
     */
    private function tryFieldConcat(NodeAbstract $expr, array $parts, ?string $target = null): ?string
    {
        if ($this->isWasiTarget() || $this->noLiteralStrings || count($parts) < 2 || count($parts) > 32
            || $this->context->getMaterializedExpression($expr) !== null) {
            return null;
        }
        $fields = [];
        $integers = [];
        foreach ($parts as $i => $part) {
            if ($this->context->getMaterializedExpression($part) !== null) {
                return null;
            }
            if ($part instanceof Node\InterpolatedStringPart
                || ($part instanceof Node\Scalar\String_ && !$part->hasAttribute('noLiteralString'))) {
                continue;
            }
            if ($this->propertyProbeReceiver($part) !== null) {
                $fields[$i] = $part;
            } elseif ($part instanceof Expr\ArrayDimFetch && $part->dim instanceof Node\Scalar\Int_
                && ($args = $this->getDirectArrayDimOperands($part)) !== null
                && $this->context->getMaterializedExpression($part->var) === null
                && $this->context->getConstantLiteral($args[0]) === null) {
                $fields[$i] = 'typephp_dim_string(' . $args[0] . ', ' . $args[1] . ')';
            } elseif ($this->isNativeIntegerValue($part)) {
                $integers[$i] = $part;
            } elseif (($args = $this->dimensionReadArguments($part)) !== null) {
                $fields[$i] = 'typephp_dim_string(' . $args . ')';
            } else {
                return null;
            }
        }
        if (!$fields || isset($fields[0], $fields[1])
            || ($integers && ($target !== null || count($fields) !== 1 || !isset($fields[0])))) {
            return null;
        }
        for ($node = $expr; $node instanceof Expr\BinaryOp\Concat; $node = $node->left) {
            if ($node->right instanceof Expr\BinaryOp\Concat) {
                return null;
            }
        }
        if ($target === null && !$integers && count($fields) === 1) {
            $index = array_key_first($fields);
            $field = $parts[$index];
            if ($field instanceof Expr\ArrayDimFetch && $field->dim instanceof Node\Scalar\Int_) {
                $prefix = implode('', array_column(array_slice($parts, 0, $index), 'value'));
                $suffix = implode('', array_column(array_slice($parts, $index + 1), 'value'));
                if (StringLiteralGenerator::fitsLiteral($prefix) && StringLiteralGenerator::fitsLiteral($suffix)) {
                    return 'php::concatAffixes(' . $this->genCharPtr($prefix, true) . ', '
                        . $this->parseIdentifier($field) . ', ' . $this->genCharPtr($suffix, true) . ')';
                }
            }
        }
        $code = '';
        $args = [];
        foreach ($parts as $i => $part) {
            if (isset($integers[$i])) {
                $args[] = $this->parseIdentifier($part);
                continue;
            }
            if (!isset($fields[$i])) {
                $args[] = '&(' . $this->getLiteralString($part->value) . ')';
                continue;
            }
            $value = is_string($fields[$i]) ? $fields[$i]
                : 'typephp_property_string(' . $this->propertyProbeArguments($part) . ')';
            $temp = $this->genTmpVarName();
            $code .= 'const auto ' . $temp . ' = ' . $value . '; ';
            $args[] = $temp . '.get()';
        }
        $list = '{' . implode(', ', $args) . '}';
        $concat = 'php::concatParts(' . $list . ')';
        if ($target === null) {
            return '([&]() { ' . $code . 'return ' . $concat . '; }())';
        }
        return '([&]() { ' . $code . 'if (!php::tryAppendParts(' . $target . ', ' . $list . ')) { '
            . $target . '.append(' . $concat . '); } }(), ' . $target . ')';
    }

    protected function isNativeIntegerValue(Expr $expr): bool
    {
        return ($expr instanceof Expr\Variable || $expr instanceof Node\Scalar\Int_)
            && $this->isPureNativeIntegerExpression($expr);
    }

    private function isNativeBitwiseExpression(Expr $expr): bool
    {
        return ($expr instanceof BinaryOp\BitwiseAnd || $expr instanceof BinaryOp\BitwiseOr
            || $expr instanceof BinaryOp\BitwiseXor) && $this->isNativeIntegerValue($expr->left)
            && $this->isNativeIntegerValue($expr->right) && $this->isPureNativeIntegerExpression($expr);
    }

    protected function isPureNativeIntegerExpression(Expr $expr): bool
    {
        if ($this->context->getMaterializedExpression($expr) !== null) {
            return false;
        }
        if ($expr instanceof Expr\Variable && is_string($expr->name)) {
            return $this->getNativeScalarOperandType($expr, $this->escapeVarName($expr->name)) === Type::INT;
        }
        // Inference on the outer expression alone cannot rule out a mixed
        // operand, a conversion warning or a user-defined operation.
        if ($expr instanceof BinaryOp\Mod && $expr->right instanceof Node\Scalar\Int_
            && $expr->right->value > 0 && $this->isPureNativeIntegerExpression($expr->left)) {
            return $this->detectTypeOfExpr($expr) === Type::INT;
        }
        if ($expr instanceof BinaryOp\Plus || $expr instanceof BinaryOp\Minus || $expr instanceof BinaryOp\Mul
            || $expr instanceof BinaryOp\BitwiseAnd || $expr instanceof BinaryOp\BitwiseOr
            || $expr instanceof BinaryOp\BitwiseXor
        ) {
            return $this->isPureNativeIntegerExpression($expr->left)
                && $this->isPureNativeIntegerExpression($expr->right)
                && $this->detectTypeOfExpr($expr) === Type::INT;
        }
        return $expr instanceof Node\Scalar\Int_ && $this->detectTypeOfExpr($expr) === Type::INT;
    }

    /** @param list<Expr> $parts */
    private function tryByteConcat(array $parts): ?string
    {
        if ($this->isWasiTarget() || $this->noLiteralStrings || count($parts) < 2 || count($parts) > 3) {
            return null;
        }
        $index = $parts[0] instanceof Node\Scalar\String_ ? 1 : 0;
        $call = $parts[$index];
        if (!$call instanceof Expr\FuncCall || !$this->isContextBuiltinCall($call, 'chr', 1, 1)
            || $call->getAttribute('typephpAsync') || $this->context->getMaterializedExpression($call) !== null
            || !$this->isPureNativeIntegerExpression($call->args[0]->value)
            || count($parts) > $index + 2
            || (isset($parts[$index + 1]) && !$parts[$index + 1] instanceof Node\Scalar\String_)) {
            return null;
        }
        $prefix = $index ? $parts[0]->value : '';
        $suffix = $parts[$index + 1]->value ?? '';
        if (!StringLiteralGenerator::fitsLiteral($prefix) || !StringLiteralGenerator::fitsLiteral($suffix)) {
            return null;
        }
        // Keep chr() itself, including PHP 8.5's out-of-range diagnostic.
        return 'php::concatAffixes(' . $this->genCharPtr($prefix, true) . ', '
            . $this->parseExprAsValue($call) . ', ' . $this->genCharPtr($suffix, true) . ')';
    }

    /**
     * Borrowing an earlier string requires every later read to be pure.
     * Bound the stack space for PHPX's per-part decimal buffers.
     * @param list<Expr|Node\InterpolatedStringPart> $parts
     */
    protected function tryIntegerConcat(array $parts): ?string
    {
        if ($this->isWasiTarget() || $this->getNativeType(Type::INT) !== Type::INT
            || $this->noLiteralStrings || count($parts) < 2 || count($parts) > 32
        ) {
            return null;
        }
        $slices = [];
        $integers = [];
        foreach ($parts as $index => $part) {
            if ($this->context->getMaterializedExpression($part) !== null) {
                return null;
            }
            if ($part instanceof Node\InterpolatedStringPart
                || ($part instanceof Node\Scalar\String_ && !$part->hasAttribute('noLiteralString'))) {
                continue;
            }
            if ($part instanceof Expr\Variable && is_string($part->name)
                && $this->isConcatStringStorage($part, $this->escapeVarName($part->name))) {
                continue;
            }
            if ($this->isContextBuiltinCall($part, 'substr', 2, 3) && !$part->getAttribute('typephpAsync')
                && ($source = $part->args[0]->value) instanceof Expr\Variable
                && $this->isPureCompositionValue($source, Type::STR)
                && $this->context->getMaterializedExpression($source) === null
                && $this->isSimpleIntegerOperand($part->args[1]->value)
                && (!isset($part->args[2]) || $this->isSimpleIntegerOperand($part->args[2]->value))) {
                $slices[$index] = $part;
                continue;
            }
            $number = $part instanceof Expr\Cast\String_ ? $part->expr : $part;
            // Only the first part may require a property read. Materialize
            // it before borrowing any strings from later, pure operands.
            if ($index === 0 && $number instanceof Expr\PropertyFetch
                && $number->var instanceof Expr\Variable
                && ($property = $this->findReadablePropertyDefinition($number)) !== null
                && $property->type === Type::INT && !$property->nullable && !$property->getter && !$property->virtual
                && $this->detectTypeOfExpr($number) === Type::INT) {
                $integers[$index] = $number;
                continue;
            }
            if (!$this->isPureNativeIntegerExpression($number)) {
                return null;
            }
            $integers[$index] = $number;
        }
        if (!$integers && !$slices) {
            return null;
        }
        // Fixed literal edges let the compiler copy both spans with known
        // lengths, including embedded NULs, without two literal pool lookups.
        if (count($parts) === 3 && isset($integers[1])
            && $parts[0] instanceof Node\Scalar\String_ && $parts[2] instanceof Node\Scalar\String_
            && StringLiteralGenerator::fitsLiteral($parts[0]->value)
            && StringLiteralGenerator::fitsLiteral($parts[2]->value)) {
            return 'php::concatAffixes(' . $this->genCharPtr($parts[0]->value, true) . ', '
                . $this->parseOrderedOperand($integers[1], false) . ', ' . $this->genCharPtr($parts[2]->value, true) . ')';
        }
        $args = [];
        foreach ($parts as $index => $part) {
            if (isset($slices[$index])) {
                $operands = [];
                foreach ($slices[$index]->args as $arg) {
                    $operands[] = $this->parseExprAsValue($arg->value);
                }
                $args[] = 'typephp_substr_part(' . implode(', ', $operands) . ')';
            } elseif (isset($integers[$index])) {
                $args[] = $this->parseOrderedOperand($integers[$index], false);
            } else {
                $args[] = '&(' . $this->parseExpr($part) . ')';
            }
        }
        return 'php::concatParts({' . implode(', ', $args) . '})';
    }

    private function isConcatStringStorage(NodeAbstract $expr, string $value): bool
    {
        return ($this->isScalarString($expr)
                && ($value === 'php::empty_string'
                    || (!$this->noLiteralStrings && !$expr->hasAttribute('noLiteralString'))))
            || ($this->hasVar($value) && $this->getRawVarType($value) === Type::STR
                && !$this->hasScopeGlobalVar($value) && !$this->hasStaticVar($value));
    }

    /**
     * Whether an operand is a plain local variable read whose value can be
     * snapshotted into a temporary to preserve left-to-right evaluation when
     * a later operand hoists side-effecting statements. `$this` cannot be
     * reassigned and $GLOBALS has dedicated lowering; both are left alone.
     */
    protected function isSnapshotableVariableRead(NodeAbstract $expr): bool
    {
        if (!$this->isVarExpr($expr) || !is_string($expr->name)) {
            return false;
        }
        if ($expr->name === 'this' || $expr->name === 'GLOBALS') {
            return false;
        }
        $var = (string) $this->parseIdentifier($expr);
        return $this->hasVar($var) && !$this->isStdContainer($var);
    }

    protected function canUseTwoOperandConcatOverload(array $items): bool
    {
        if (count($items) !== 2) {
            return false;
        }
        foreach ($items as $item) {
            // Even a scalar-typed binary expression may emit a warning or
            // throw (division by zero, failed conversion, overloaded object
            // operation). Restrict the unordered overload to values that are
            // already materialized and cannot execute during argument setup.
            if (!($item instanceof Node\Scalar || $this->isVarExpr($item))
                || $this->shouldMaterializeOrderedOperand($item)
                || !in_array(
                    $this->detectTypeOfExpr($item),
                    [Type::STR, Type::INT, Type::FLOAT, Type::BOOL],
                    true,
                )
            ) {
                return false;
            }
        }
        return true;
    }

    protected function prepareConcatOperand(string $expr, string $type): string
    {
        if (in_array($type, [Type::STR, Type::INT, Type::FLOAT, Type::BOOL], true)) {
            return $expr;
        }

        // Keep conversions of objects/arrays/any values at their original
        // operand position. Moving them into concat() would evaluate all later
        // operands before __toString() or a conversion error is triggered.
        return $this->convertExprToStringByType($expr, $type);
    }

    protected function flattenConcatExpr(NodeAbstract $expr, array &$items, bool $foldParts = false): void
    {
        if ($expr instanceof Expr\BinaryOp\Concat) {
            // Preserve maximal constant subtrees before flattening a mixed
            // expression. Validate their reads without changing the source AST.
            if ($foldParts && ($constant = $this->context->localStrings?->constant($expr)) !== null) {
                $this->parseFlattenedConcat($expr);
                $items[] = new Node\Scalar\String_($constant, $expr->getAttributes());
                return;
            }
            $this->flattenConcatExpr($expr->left, $items, $foldParts);
            $this->flattenConcatExpr($expr->right, $items, $foldParts);
        } elseif ($expr instanceof Expr\FuncCall && ($literal = $this->literalStringRepeat($expr)) !== null) {
            $items[] = new Node\Scalar\String_($literal);
        } else {
            $items[] = $expr;
        }
    }

    protected function parseBinaryOpSmaller(Expr\BinaryOp\Smaller $expr): string
    {
        return $this->parsePythonBinaryOperator($expr)
            ?? $this->convertBoolExpr($this->parseBinaryOp($expr->left, $expr->right, '<'));
    }

    private function parseIntegerBinaryOp(Expr\BinaryOp $expr): string
    {
        if (($python = $this->parsePythonBinaryOperator($expr)) !== null) {
            return $python;
        }
        if (!$expr->getAttribute('rowBuiltinFallback') && $this->canOptimizeRowBuiltins()
            && ($expr->left instanceof Expr\ArrayDimFetch || $expr->left instanceof Expr\BinaryOp
                || $expr->right instanceof Expr\ArrayDimFetch)
            && ($result = $this->integerFieldResult($expr, $expr, 'return n;')) !== null) {
            return $result;
        }
        return $this->parseBinaryOp($expr->left, $expr->right, $expr->getOperatorSigil());
    }

    protected function parseBinaryOpShiftLeft(Expr\BinaryOp\ShiftLeft $expr): string
    {
        return $this->parseIntegerBinaryOp($expr);
    }

    protected function parseBinaryOpShiftRight(Expr\BinaryOp\ShiftRight $expr): string
    {
        return $this->parseIntegerBinaryOp($expr);
    }

    protected function parseBinaryOpMod(Expr\BinaryOp\Mod $expr): string
    {
        return $this->parseIntegerBinaryOp($expr);
    }

    protected function parseBinaryOpGreater(Expr\BinaryOp\Greater $expr): string
    {
        return $this->parsePythonBinaryOperator($expr)
            ?? $this->convertBoolExpr($this->parseBinaryOp($expr->left, $expr->right, '>'));
    }

    protected function parseBinaryOpPow(Expr\BinaryOp\Pow $expr): string
    {
        $pythonOperator = $this->parsePythonBinaryOperator($expr);
        if ($pythonOperator !== null) {
            return $pythonOperator;
        }
        $this->assertStdContainerArithmeticOperands($expr->left, $expr->right, '**');
        $this->assertExprCanBeUsedAsValue($expr->left, 'binary operand');
        $this->assertExprCanBeUsedAsValue($expr->right, 'binary operand');
        $leftType = $this->detectTypeOfExpr($expr->left);
        $rightType = $this->detectTypeOfExpr($expr->right);
        $this->assertPhpArrayArithmeticOperands($expr->left, $expr->right, '**', $leftType, $rightType);
        if ($leftType === Type::DECIMAL || $rightType === Type::DECIMAL
            || $leftType === Type::BIGFLOAT || $rightType === Type::BIGFLOAT) {
            $this->fatalError($expr, "Operator '**' is not supported for Decimal or BigFloat; use pow() where supported");
        }
        if ($leftType === Type::BIGINT || $rightType === Type::BIGINT) {
            $leftExpr = $this->parseOrderedOperand($expr->left, false);
            $rightExpr = $this->parseOrderedOperand($expr->right, false);
            if ($leftType !== Type::BIGINT) {
                $leftExpr = $this->convertBigIntExpr($leftExpr, $leftType);
            }
            if ($rightType !== Type::BIGINT) {
                $rightExpr = $this->convertBigIntExpr($rightExpr, $rightType);
            }
            return 'php::BigInt::pow(' . $leftExpr . ', ' . $rightExpr . ')';
        }
        $left  = $this->parseOrderedOperand($expr->left, false);
        $right = $this->parseOrderedOperand($expr->right, false);
        if ($this->hasDynamicScalarOperand($leftType, $rightType)) {
            return $this->emitDynamicBinaryOp($left, $right, '**');
        }
        if ($this->hasOnlyNativeScalarOperands($leftType, $rightType)
            && (!$this->varIntTypes
                || $this->isExplicitNativeArithmeticExpr($expr->left)
                || $this->isExplicitNativeArithmeticExpr($expr->right)
                || $leftType === Type::FLOAT || $rightType === Type::FLOAT)
        ) {
            $left = $this->convertExprFromType($leftType, $left);
            $right = $this->convertExprFromType($rightType, $right);
            $pow = 'std::pow(' . $left . ', ' . $right . ')';
            return $this->detectTypeOfExpr($expr) === Type::FLOAT ? $pow : $this->convertIntExpr($pow);
        }
        return 'php::fn::pow(' . $left . ', ' . $right . ')';
    }

    protected function parseBinaryOpBitwiseAnd(Expr\BinaryOp\BitwiseAnd $expr): string
    {
        return $this->parseIntegerBinaryOp($expr);
    }

    protected function parseBinaryOpBitwiseOr(Expr\BinaryOp\BitwiseOr $expr): string
    {
        return $this->parseIntegerBinaryOp($expr);
    }

    protected function parseBinaryOpBitwiseXor(Expr\BinaryOp\BitwiseXor $expr): string
    {
        return $this->parseIntegerBinaryOp($expr);
    }

    protected function parseCompareExpr(NodeAbstract $expr): string
    {
        $this->assertExprCanBeUsedAsValue($expr, 'comparison operand');
        // Comparing PHPX values with bool causes an overload error, so convert them to bool first
        if ($this->isScalarBool($expr)) {
            return $this->getBoolValue($expr);
        }
        return $this->parseOrderedOperand($expr, false);
    }

    /** Keep both snapshots alive in source order when either read can execute PHP. */
    private function compareSimpleValue(Expr\BinaryOp $expr, bool $strict): ?string
    {
        if ($this->isWasiTarget()) {
            return null;
        }
        $value = $expr->left;
        $other = $expr->right;
        if (!$strict && $this->getNativeType(Type::INT) === Type::INT) {
            [$integer, $text] = $this->isNativeIntegerValue($value) ? [$value, $other] : [$other, $value];
            if (($text instanceof Node\Scalar\String_ || $text instanceof Expr\Variable)
                && $this->context->getMaterializedExpression($text) === null && $this->isNativeIntegerValue($integer)) {
                $bytes = $text instanceof Node\Scalar\String_ ? $text->value : $this->context->localStrings?->constant($text);
                // Only fold whole decimal integers which fit on every target.
                if ($bytes !== null && preg_match('/^[+-]?[0-9]{1,9}$/D', $bytes)) {
                    $this->assertExprCanBeUsedAsValue($text, 'comparison operand');
                    return '(' . $this->parseCompareExpr($integer) . ' == ' . (int) $bytes . 'L)';
                }
            }
        }
        if ($this->canSnapshotField($value) && $this->canSnapshotField($other)) {
            $left = $this->parseCompareExpr($value);
            $right = $this->parseCompareExpr($other);
            return 'typephp_compare_value<' . $this->escapeBool($strict) . ', true>(' . $left . ', ' . $right . ')';
        }
        $reverse = $value instanceof Node\Scalar || $value instanceof Expr\ConstFetch
            || ($value instanceof Expr\Variable && ($other instanceof Expr\PropertyFetch || $other instanceof Expr\ArrayDimFetch));
        if ($reverse) {
            [$value, $other] = [$other, $value];
        }
        if ($this->context->getMaterializedExpression($other) !== null) {
            return null;
        }
        if ($other instanceof Node\Scalar\String_ && ($strict || !is_numeric($other->value))) {
            if ($value instanceof Expr\FuncCall || $value instanceof Expr\MethodCall) {
                return $this->compareStringResult($value, $other->value);
            }
            if (!$reverse && ($args = $this->propertyProbeArguments($value)) !== null) {
                return 'typephp_compare_property<' . $this->escapeBool($strict) . '>('
                    . $this->parseCompareExpr($other) . ', ' . $args . ')';
            }
            if (!$strict && !$reverse && $this->isNestedFieldRead($value, allowMixedKey: true)) {
                return 'typephp_equals_literal(' . $this->copyNestedField($value) . ', '
                    . $this->parseCompareExpr($other) . ')';
            }
            if ($strict && $value instanceof Expr\ArrayDimFetch
                && ($test = $this->mixedStringOffsetTest($value, $other)) !== null) {
                return $test;
            }
            if (!$reverse && $strict && $value instanceof Expr\ArrayDimFetch && $value->var instanceof Expr\Variable
                && !$this->canOptimizeRowBuiltins()) {
                return null; // Keep sameString outside loops. Loops can compare the borrowed slot directly.
            }
        }
        $boolean = $this->nativeBoolLiteral($other);
        $null = $this->isNull($other);
        // Neither the case name nor its backing scalar can be null.
        if ($strict && $null && $value instanceof Expr\NullsafePropertyFetch
            && ($lookup = $this->nullableEnumLookup($value)) !== null) {
            return $lookup . '.isNull()';
        }
        // A literal null cannot rebind the receiver. Consume the owned result
        // before branching, including its destructor on either outcome.
        if ($strict && $null && $value instanceof Expr\MethodCall && !$value->args
            && $value->var instanceof Expr\Variable && is_string($value->var->name)
            && $this->isPlainMixedLocal($value->var, $this->parseIdentifier($value->var))
            && $value->name instanceof Node\Identifier && $this->detectTypeOfExpr($value) === Type::VAR
            && $this->context->getMaterializedExpression($value) === null
            && !$this->isNativeObjectClass($this->detectClassOfExpr($value))) {
            $this->assertExprCanBeUsedAsValue($value, 'comparison operand');
            return '[&]() { return php::Var(' . $this->parseExprAsValue($value) . ').isNull(); }()';
        }
        if ($other instanceof Expr\Variable && is_string($other->name)) {
            $name = $this->parseIdentifier($other);
            if (!$this->isPlainMixedLocal($other, $name)
                && !in_array($this->getDirectArrayOperandType($other, $name), [Type::STR, Type::INT], true)) {
                return null;
            }
        } elseif ($other instanceof Node\Scalar\Int_) {
            if (!$this->usesNativeScalarStorage(Type::INT) || $this->detectTypeOfExpr($other) !== Type::INT) {
                return null;
            }
        } elseif (!$other instanceof Node\Scalar\String_ && $boolean === null && !$null) {
            return null;
        }

        if ($value instanceof Expr\Variable && is_string($value->name)) {
            if ($strict && $boolean === null && !$null) {
                return null;
            }
            $args = $this->parseIdentifier($value);
            if (!$this->isPlainMixedLocal($value, $args)) {
                return null;
            }
            $this->assertExprCanBeUsedAsValue($value, 'comparison operand');
        } elseif ($this->context->inClosure && $value instanceof Expr\ArrayDimFetch
            && ($read = $this->callbackOffsetRead($value)) !== null) {
            $args = $this->snapshotOffsetValue($read);
        } else {
            $args = $this->fieldReadArguments($value);
            if ($args === null) {
                return null;
            }
        }
        if ($strict && ($boolean !== null || $null)) {
            if ($null && $value instanceof Expr\ArrayDimFetch
                && ($read = $this->selectionOffsetRead($value, $args, true)) !== null) {
                return $read;
            }
            $tag = $null ? 'IS_NULL' : ($boolean === 'true' ? 'IS_TRUE' : 'IS_FALSE');
            return 'typephp_field_is<(1U << ' . $tag . ')>(' . $args . ')';
        }
        return 'typephp_compare_value<' . $this->escapeBool($strict) . ', ' . $this->escapeBool($reverse)
            . '>(' . $this->parseCompareExpr($other) . ', ' . $args . ')';
    }

    protected function parseBinaryOpEqual(Expr\BinaryOp\Equal $expr): string
    {
        $pythonOperator = $this->parsePythonBinaryOperator($expr);
        if ($pythonOperator !== null) {
            return $pythonOperator;
        }
        if ($this->hasOnlyNativeScalarOperands($this->detectTypeOfExpr($expr->left), $this->detectTypeOfExpr($expr->right))) {
            return $this->parseBinaryOp($expr->left, $expr->right, '==');
        }
        return $this->compareSimpleValue($expr, false)
            ?? $this->genBigNumericCmp($expr, ' == 0')
            ?? 'php::equals(' . $this->parseCompareExpr($expr->left) . ', ' . $this->parseCompareExpr($expr->right) . ')';
    }

    protected function parseBinaryOpNotEqual(Expr\BinaryOp\NotEqual $expr): string
    {
        $pythonOperator = $this->parsePythonBinaryOperator($expr);
        if ($pythonOperator !== null) {
            return $pythonOperator;
        }
        if ($this->hasOnlyNativeScalarOperands($this->detectTypeOfExpr($expr->left), $this->detectTypeOfExpr($expr->right))) {
            return $this->parseBinaryOp($expr->left, $expr->right, '!=');
        }
        if (($comparison = $this->compareSimpleValue($expr, false)) !== null) {
            return '!' . $comparison;
        }
        return $this->genBigNumericCmp($expr, ' != 0')
            ?? '!php::equals(' . $this->parseCompareExpr($expr->left) . ', ' . $this->parseCompareExpr($expr->right) . ')';
    }

    protected function parseBinaryOpIdentical(Expr\BinaryOp $expr): string
    {
        if ($this->isVarExpr($expr->left) && $this->isVarExpr($expr->right)
            && ($left = $this->stdContainerOperand($expr->left)) !== null
            && ($right = $this->stdContainerOperand($expr->right)) !== null) {
            // Compare the actual storage, including borrowed Native parameters.
            return '(static_cast<const void *>(&' . $this->stdContainerRef($left)
                . ') == static_cast<const void *>(&' . $this->stdContainerRef($right) . '))';
        }
        $read = $expr->left;
        $literal = $expr->right;
        if ($literal instanceof Expr\ArrayDimFetch) {
            [$read, $literal] = [$literal, $read];
        }
        if (!$this->isWasiTarget() && !$this->debug && $this->usesNativeScalarStorage(Type::INT)
            && $literal instanceof Node\Scalar\String_ && strlen($literal->value) === 1
            && $read instanceof Expr\ArrayDimFetch && $read->var instanceof Expr\Variable
            && $this->isPureCompositionValue($read->var, Type::STR) && $read->dim
            && $this->isSimpleIntegerOperand($read->dim) && $this->context->getMaterializedExpression($read) === null
            && $this->context->getMaterializedExpression($read->var) === null) {
            return 'typephp_byte_equals(' . $this->parseIdentifier($read->var) . ', '
                . $this->parseExprAsValue($read->dim) . ', ' . ord($literal->value) . ')';
        }
        $predicate = $this->genBuiltinPredicateComparison($expr);
        if ($predicate !== false) {
            return $predicate;
        }
        $pythonOperator = $this->parsePythonBinaryOperator($expr);
        if ($pythonOperator !== null) {
            return $pythonOperator;
        }
        $this->demoteAutoDecimalLiteralAgainstFloat($expr->left, $expr->right);
        if (($comparison = $this->compareSimpleValue($expr, true)) !== null) {
            return $comparison;
        }
        // No mutation can intervene between a single offset read and a
        // literal comparison. Consume the read within this full expression.
        if ($expr->left instanceof Expr\ArrayDimFetch && $expr->right instanceof Node\Scalar\String_
            && $this->isVarExpr($expr->left->var)
            && $this->detectTypeOfExpr($expr->left) === Type::VAR
            && $this->getArrayProbeArguments($expr->left) !== null
        ) {
            $read = $this->parseArrayDimFetchRead($expr->left);
            return 'php::sameString(' . $this->captureDynamicOperand($read) . ', ' . $this->parseCompareExpr($expr->right) . ')';
        }
        $left  = $this->parseCompareExpr($expr->left);
        $right = $this->parseCompareExpr($expr->right);
        $leftIsNative = $this->isNativeObjectClass($leftClass = $this->detectClassOfExpr($expr->left));
        $rightIsNative = $this->isNativeObjectClass($rightClass = $this->detectClassOfExpr($expr->right));
        if ($this->isNativeEnum($leftClass) || $this->isNativeEnum($rightClass)) {
            if ($this->isNull($expr->left)) {
                return '(' . $right . ') == ' . $this->nativeNull($rightClass);
            }
            if ($this->isNull($expr->right)) {
                return '(' . $left . ') == ' . $this->nativeNull($leftClass);
            }
            if (strcasecmp($leftClass, $rightClass) === 0) {
                return '(' . $left . ') == (' . $right . ')';
            }
            return '(static_cast<void>(' . $left . '), static_cast<void>(' . $right . '), false)';
        }
        if ($leftIsNative && $this->isNull($expr->right)) {
            return '(' . $left . ') == nullptr';
        }
        if ($rightIsNative && $this->isNull($expr->left)) {
            return '(' . $right . ') == nullptr';
        }
        if ($leftIsNative && $rightIsNative) {
            return 'static_cast<const void *>(' . $left . ') == static_cast<const void *>(' . $right . ')';
        }
        if ($leftIsNative || $rightIsNative) {
            // A Native pointer has no zval representation and can never be
            // strictly identical to a Zend value. Explicit void casts retain
            // both PHP side effects in left-to-right order without allowing
            // C++ to coerce the pointer to bool.
            return '(static_cast<void>(' . $left . '), static_cast<void>(' . $right . '), false)';
        }
        if ($right === 'nullptr') {
            // The left operand may itself be an assignment or another compound
            // expression. Parenthesize it before invoking Variant::isNull(), or
            // C++ binds the member access to the assignment's RHS instead.
            return '(' . $left . ').isNull()';
        }
        if ($optimized = $this->optimizeIdenticalOp($expr->left, $expr->right, $left, $right)) {
            return $optimized;
        }
        if ($expr->right instanceof Node\Scalar\String_) {
            return 'php::sameString(' . $left . ', ' . $right . ')';
        }
        if ($expr->left instanceof Node\Scalar\String_) {
            return 'php::sameString(' . $right . ', ' . $left . ')';
        }
        if ($this->usesNativeScalarStorage(Type::INT)) {
            if ($this->isNativeIntegerValue($expr->right)
                && ($expr->right instanceof Node\Scalar\Int_ || $this->isPlainMixedLocal($expr->left, $left))) {
                return 'php::sameInteger(' . $left . ', ' . $right . ')';
            }
            if ($this->isNativeIntegerValue($expr->left)
                && ($expr->left instanceof Node\Scalar\Int_ || $this->isPlainMixedLocal($expr->right, $right))) {
                return 'php::sameInteger(' . $right . ', ' . $left . ')';
            }
        }
        return 'php::same(' . $left . ', ' . $right . ')';
    }

    /**
     * Use compile-time type info to optimize === and !== .
     * When both sides are the same narrowed primitive type, emit direct C++ == .
     * When both are narrowed but different types, === is always false.
     */
    private function optimizeIdenticalOp(NodeAbstract $astLeft, NodeAbstract $astRight, string $cppLeft, string $cppRight): ?string
    {
        $primitiveTypes = [Type::INT, Type::FLOAT, Type::BOOL];
        $leftType  = $this->detectTypeOfExpr($astLeft);
        $rightType = $this->detectTypeOfExpr($astRight);

        if (!in_array($leftType, $primitiveTypes, true) || !in_array($rightType, $primitiveTypes, true)) {
            return null;
        }
        if ($leftType === $rightType) {
            if ($leftType === Type::BOOL) {
                $cppLeft = $this->nativeBoolLiteral($astLeft) ?? $cppLeft;
                $cppRight = $this->nativeBoolLiteral($astRight) ?? $cppRight;
            }
            // These are complete AST operands, not necessarily atoms. Preserve
            // their boundaries when PHP's === is lowered to C++ ==, including
            // right-nested equality, assignments and conditional expressions.
            return '(' . $cppLeft . ') == (' . $cppRight . ')';
        }
        return 'false';
    }

    /**
     * Strict comparisons between native booleans must use C++ bool literals.
     * parseCompareExpr() normally emits php::true_/php::false_ Variants because
     * dynamic comparisons need zvals, but those wrappers are incorrect once
     * optimizeIdenticalOp() selects a direct primitive comparison.
     */
    private function nativeBoolLiteral(NodeAbstract $expr): ?string
    {
        if (!$this->isScalarBool($expr)) {
            return null;
        }
        return strcasecmp($expr->name->toString(), 'true') === 0 ? 'true' : 'false';
    }

    /** Literal strings live in the request table. Other constants need only a stack zval. */
    private function filterLiteral(Expr $value, string &$code): ?string
    {
        if ($this->context->getMaterializedExpression($value) !== null) {
            return null;
        }
        if ($value instanceof Node\Scalar\String_) {
            return '(' . $this->getLiteralString($value->value) . ').unwrap_ptr()';
        }
        if ($value instanceof Node\Scalar\Int_ && $this->isNativeIntegerValue($value)) {
            $init = 'ZVAL_LONG(&%s, ' . $this->parseIdentifier($value) . ')';
        } elseif (($bool = $this->nativeBoolLiteral($value)) !== null) {
            $init = 'ZVAL_BOOL(&%s, ' . $bool . ')';
        } elseif ($this->isNull($value)) {
            $init = 'ZVAL_NULL(&%s)';
        } else {
            return null;
        }
        $slot = $this->genTmpVarName();
        // ZVAL_COPY reads the payload even when ZVAL_NULL or ZVAL_BOOL
        // only wrote the tag. Initialize that storage before exposing it.
        $code .= 'zval ' . $slot . ($value instanceof Node\Scalar\Int_ ? '; ' : '{}; ') . sprintf($init, $slot) . '; ';
        return '(&' . $slot . ')';
    }

    /** Probe only replayable reads. nullptr requires ordinary evaluation even under ??. */
    private function filterOperand(Expr $value, string &$code, bool $allowArray = false, ?array $callbackInputs = null): ?string
    {
        if ($this->context->getMaterializedExpression($value) !== null) {
            return null;
        }
        $coalesce = $value instanceof BinaryOp\Coalesce;
        $read = $coalesce ? $value->left : $value;
        $input = null;
        if ($callbackInputs !== null) {
            if (($probe = $this->callbackFieldProbe($read, $callbackInputs, true)) === null) {
                return null;
            }
        } elseif (($path = $this->rowFieldPath($read, $input, $allowArray)) !== null) {
            $probe = 'php::detail::probeDim(' . $input . '.unwrap_ptr(), ' . $path . ')';
        } elseif ($coalesce && ($local = $this->rowLocal($read)) !== null) {
            $probe = $local . '.unwrap_ptr()';
        } elseif (!$coalesce) {
            if ($value instanceof Expr\Variable && is_string($value->name) && !$this->isSuperGlobal($value->name)
                && $this->getDirectArrayOperandType($value, $local = $this->parseIdentifier($value)) === Type::STR) {
                return $local . '.unwrap_ptr()';
            }
            return $this->filterLiteral($value, $code);
        } else {
            return null;
        }
        $slot = $this->genTmpVarName();
        $code .= 'const zval *' . $slot . ' = ' . $probe . '; ';
        if ($coalesce) {
            if (($default = $this->filterLiteral($value->right, $code)) === null) {
                return null;
            }
            $code .= 'if (' . $slot . ' && Z_TYPE_P(' . $slot . ') <= IS_NULL) ' . $slot . ' = ' . $default . '; ';
        }
        return $slot;
    }

    /** Strict membership in a short scalar list needs no PHP array. */
    private function literalMembershipTest(Expr\FuncCall $call): ?string
    {
        if (!$this->rowCall($call, 'in_array', 3, 3) || $this->nativeBoolLiteral($call->args[2]->value) !== 'true'
            || !($list = $call->args[1]->value) instanceof Expr\Array_ || !$list->items || count($list->items) > 8
            || $this->context->getMaterializedExpression($list) !== null) {
            return null;
        }
        $tests = [];
        foreach ($list->items as $item) {
            if (!$item || $item->unpack || $item->byRef || $item->key !== null
                || ($test = $this->literalIdentityTest($item->value)) === null) {
                return null;
            }
            $tests[] = $test;
        }
        return implode(' || ', $tests);
    }

    private function filterMembership(Expr\FuncCall $call, bool $negated): ?string
    {
        $code = '';
        if (!($needle = $call->args[0]->value ?? null) instanceof BinaryOp\Coalesce
            || ($test = $this->literalMembershipTest($call)) === null
            || ($slot = $this->filterOperand($needle, $code)) === null) {
            return null;
        }
        return $code . 'if (' . $slot . ') return ' . ($negated ? '!' : '') . '[](const zval *subject) { return '
            . $test . '; }(' . $slot . ');';
    }

    /** A string offset under ?? is one byte or the literal default, with no warning on a miss. */
    private function coalescedByteGuard(BinaryOp $cond): ?string
    {
        if (!$cond instanceof BinaryOp\Identical && !$cond instanceof BinaryOp\NotIdentical) {
            return null;
        }
        [$choice, $literal] = $cond->left instanceof BinaryOp\Coalesce
            ? [$cond->left, $cond->right] : [$cond->right, $cond->left];
        if (!$choice instanceof BinaryOp\Coalesce || !$literal instanceof Node\Scalar\String_
            || !($default = $choice->right) instanceof Node\Scalar\String_
            || !($read = $choice->left) instanceof Expr\ArrayDimFetch || !$read->dim
            || !$this->isSimpleIntegerOperand($read->dim) || $this->getTypedArrayAccessDefinition($read) !== null
            || $this->getLiteralArrayElement($read) !== null) {
            return null;
        }
        foreach ([$choice, $literal, $default, $read] as $operand) {
            if ($this->context->getMaterializedExpression($operand) !== null) {
                return null;
            }
        }
        $input = null;
        if (($path = $this->rowFieldPath($read->var, $input, allowArray: true)) !== null) {
            $source = 'php::detail::probeDim(' . $input . '.unwrap_ptr(), ' . $path . ')';
        } elseif (($local = $this->rowLocal($read->var)) !== null) {
            $source = $local . '.unwrap_ptr()';
        } else {
            return null;
        }
        $slot = $this->genTmpVarName();
        $index = $this->genTmpVarName();
        $equal = $cond instanceof BinaryOp\Identical;
        $miss = $this->escapeBool(($default->value === $literal->value) === $equal);
        $match = strlen($literal->value) === 1
            ? 'static_cast<unsigned char>(Z_STRVAL_P(' . $slot . ')[' . $index . ']) '
                . ($equal ? '==' : '!=') . ' ' . ord($literal->value)
            : $this->escapeBool(!$equal);
        return 'if (const auto *' . $slot . ' = ' . $source . ') { '
            . 'if (Z_TYPE_P(' . $slot . ') <= IS_NULL) return ' . $miss . '; '
            . 'if (Z_TYPE_P(' . $slot . ') == IS_STRING) { const auto ' . $index
            . ' = php::String::normalizeOffset(' . $this->parseExpr($read->dim) . ', Z_STRLEN_P(' . $slot . ')); '
            . 'return ' . $index . ' < 0 ? ' . $miss . ' : ' . $match . '; } } ';
    }

    /** Leave callbacks, missing direct fields and non-scalar comparisons to the ordered condition. */
    private function rowFilterGuard(BinaryOp $cond): ?string
    {
        if (!$cond->left instanceof BinaryOp\Coalesce && !$cond->right instanceof BinaryOp\Coalesce
            && !($cond->left instanceof Expr\ArrayDimFetch && $cond->right instanceof Expr\ArrayDimFetch)) {
            return null;
        }
        $op = $cond->getOperatorSigil();
        if (!in_array($op, ['===', '!==', '==', '!='], true)) {
            return null;
        }
        $code = '';
        if (($left = $this->filterOperand($cond->left, $code)) === null
            || ($right = $this->filterOperand($cond->right, $code)) === null) {
            return null;
        }
        $checks = [];
        foreach ([[$cond->left, $left], [$cond->right, $right]] as [$operand, $slot]) {
            if ($operand instanceof BinaryOp\Coalesce || $operand instanceof Expr\ArrayDimFetch) {
                $checks[] = $slot . ' && Z_TYPE_P(' . $slot . ') > IS_UNDEF && Z_TYPE_P(' . $slot . ') < IS_ARRAY';
            }
        }
        // Parse only the dynamic side of a loose comparison with a known
        // integer. Floats, exponent notation and overflow still go to Zend.
        if ($op === '==' || $op === '!=') {
            [$literal, $slot] = $cond->left instanceof Node\Scalar
                ? [$cond->left, $right] : [$cond->right, $left];
            if (($literal instanceof Node\Scalar\String_ && preg_match('/^[+-]?[0-9]{1,9}$/D', $literal->value))
                || ($literal instanceof Node\Scalar\Int_ && $this->isNativeIntegerValue($literal))) {
                $number = $this->genTmpVarName();
                $code .= 'zend_long ' . $number . '; if (' . $slot . ' && Z_TYPE_P(' . $slot . ') == IS_STRING '
                    . '&& is_numeric_string(Z_STRVAL_P(' . $slot . '), Z_STRLEN_P(' . $slot . '), &'
                    . $number . ', nullptr, false) == IS_LONG) return ' . $number . ' ' . $op . ' '
                    . $this->genIntegerLiteral((int)$literal->value) . '; ';
            }
        }
        $strict = $this->escapeBool($op === '===' || $op === '!==');
        $negate = $op[0] === '!' ? '!' : '';
        return $code . 'if (' . implode(' && ', $checks) . ') '
            . 'return ' . $negate . 'typephp_detail::compareValues<' . $strict . '>(' . $left . ', ' . $right . ');';
    }

    /** isset($slot) && ($slot ?? literal) OP integer reads the same plain bucket once. */
    private function presentIntegerComparison(BinaryOp $cond): ?string
    {
        if (!$cond instanceof BinaryOp\BooleanAnd || !$cond->left instanceof Expr\Isset_
            || count($cond->left->vars) !== 1 || !($field = $cond->left->vars[0]) instanceof Expr\ArrayDimFetch
            || !($test = $cond->right) instanceof BinaryOp || !in_array($test->getOperatorSigil(), ['<', '>', '<=', '>='], true)
            || $this->context->getMaterializedExpression($cond->left) !== null
            || $this->context->getMaterializedExpression($test) !== null) {
            return null;
        }
        $reverse = $this->isNativeIntegerValue($test->left);
        $operand = $reverse ? $test->right : $test->left;
        $other = $reverse ? $test->left : $test->right;
        if (!$this->isNativeIntegerValue($other) || $this->context->getMaterializedExpression($operand) !== null) {
            return null;
        }
        $read = $operand instanceof BinaryOp\Coalesce && $operand->right instanceof Node\Scalar\Int_
            ? $operand->left : $operand;
        if (!$read instanceof Expr\ArrayDimFetch || ($probe = $this->propertyDimensionProbe($field)) === null
            || $probe !== $this->propertyDimensionProbe($read)) {
            return null;
        }
        $op = $test->getOperatorSigil();
        return '[](const zval *slot, php::Int bound) -> TypePhpIntegerTerm { '
            . 'if (!slot) return {0, false}; if (Z_TYPE_P(slot) <= IS_NULL) return {0, true}; '
            . 'if (Z_TYPE_P(slot) != IS_LONG) return {0, false}; const auto n = Z_LVAL_P(slot); return {'
            . ($reverse ? 'bound ' . $op . ' n' : 'n ' . $op . ' bound') . ', true}; }('
            . $probe . ', ' . $this->parseIdentifier($other) . ')';
    }

    /** Consume checked integer expressions without boxing comparison operands. */
    private function integerFieldCondition(BinaryOp $cond): ?string
    {
        if (($present = $this->presentIntegerComparison($cond)) !== null) {
            $result = $this->genTmpVarName();
            return 'if (const auto ' . $result . ' = ' . $present . '; ' . $result . '.valid) return ' . $result . '.value != 0; ';
        }
        if (in_array($cond->getOperatorSigil(), ['<', '<=', '>', '>=', '==', '!='], true)
            && ($cond->left instanceof Expr\FuncCall || $cond->right instanceof Expr\FuncCall
                || $this->isArithmeticValue($cond->left) || $this->isArithmeticValue($cond->right)
                || $cond->left instanceof BinaryOp\Coalesce || $cond->right instanceof BinaryOp\Coalesce)) {
            $lookup = false;
            $lhs = $this->checkedIntegerTree($cond->left, 0, $lookup);
            $rhs = $this->checkedIntegerTree($cond->right, 0, $lookup);
            if ($lookup && $lhs !== null && $rhs !== null) {
                $left = $this->genTmpVarName();
                $right = $this->genTmpVarName();
                return "const auto $left = $lhs; const auto $right = $rhs; "
                    . "if ($left.valid && $right.valid) return $left.value " . $cond->getOperatorSigil() . " $right.value;";
            }
        }
        // Simple field comparisons already have dedicated helpers.
        if (!$cond->left instanceof BinaryOp && !$cond->right instanceof BinaryOp
            && !$cond->left instanceof Expr\Ternary && !$cond->right instanceof Expr\Ternary
            && !in_array($cond->getOperatorSigil(), ['&', '|', '^', '<<', '>>', '%'], true)) {
            return null;
        }
        $input = null;
        $steps = [];
        $test = $this->integerFieldPredicate($cond, $input, $steps, 'std::nullopt');
        if ($test === null || $input === null) {
            return null;
        }
        // A false result is a successful probe. Only a miss falls through to
        // the original condition, including its ordered temporary statements.
        $result = $this->genTmpVarName();
        return 'if (auto ' . $result . ' = [](const php::Var &row) -> std::optional<bool> { '
            . implode('', $steps) . 'return ' . $test . '; }(' . $input . ')) return *' . $result . ';';
    }

    /** Stop at the first decisive test. A failed probe replays the pure prefix in PHP order. */
    private function integerConditionChain(BinaryOp $condition): ?string
    {
        $and = $condition instanceof BinaryOp\BooleanAnd;
        $parts = [];
        $node = $condition;
        while ($and ? $node instanceof BinaryOp\BooleanAnd : $node instanceof BinaryOp\BooleanOr) {
            if (count($parts) >= 5 || $this->context->getMaterializedExpression($node) !== null) {
                return null;
            }
            $parts[] = $node->right;
            $node = $node->left;
        }
        $parts[] = $node;
        $code = '';
        foreach (array_reverse($parts) as $part) {
            if ($this->context->getMaterializedExpression($part) !== null) {
                return null;
            }
            if ($part instanceof Expr\Isset_ && count($part->vars) === 1
                && $part->vars[0] instanceof Expr\PropertyFetch
                && ($probe = $this->integerPropertyProbe($part->vars[0])) !== null) {
                $slot = $this->genTmpVarName();
                $code .= 'const auto *' . $slot . ' = ' . $probe . '; if (!' . $slot
                    . ' || Z_TYPE_P(' . $slot . ') >= IS_REFERENCE) break; if (Z_TYPE_P(' . $slot . ') '
                    . ($and ? '<=' : '>') . ' IS_NULL) return ' . $this->escapeBool(!$and) . '; ';
                continue;
            }
            if (!$part instanceof BinaryOp) {
                return null;
            }
            $operand = $part->left;
            // The integer tag check below proves that ?? cannot take its fallback.
            if ($operand instanceof BinaryOp\Coalesce && $operand->right instanceof Node\Scalar\Int_
                && $this->context->getMaterializedExpression($operand) === null
                && in_array($part->getOperatorSigil(), ['<', '>', '<=', '>='], true)) {
                $operand = $operand->left;
            }
            if (!($operand instanceof Expr\PropertyFetch || $operand instanceof Expr\ArrayDimFetch)
                || ($term = $this->integerDimensionTerm($operand)) === null) {
                return null;
            }
            $slot = $this->genTmpVarName();
            $code .= 'const auto *' . $slot . ' = ' . $term[0] . '; ';
            $op = $part->getOperatorSigil();
            if (($op === '===' || $op === '!==') && $this->isNullExpr($part->right)) {
                $test = 'Z_TYPE_P(' . $slot . ') ' . ($op === '===' ? '==' : '!=') . ' IS_NULL';
                $check = 'Z_TYPE_P(' . $slot . ') == IS_UNDEF || Z_TYPE_P(' . $slot . ') >= IS_REFERENCE';
            } elseif (in_array($op, ['<', '>', '<=', '>=', '&', '|', '^'], true)
                && $this->isNativeIntegerValue($part->right)) {
                $test = 'Z_LVAL_P(' . $slot . ') ' . $op . ' ' . $this->parseIdentifier($part->right);
                $check = 'Z_TYPE_P(' . $slot . ') != IS_LONG';
            } else {
                return null;
            }
            $code .= 'if (!' . $slot . ' || ' . $check . ') break; if ('
                . ($and ? '!' : '') . '(' . $test . ')) return ' . $this->escapeBool(!$and) . '; ';
        }
        return 'do { ' . $code . 'return ' . $this->escapeBool($and) . '; } while (false);';
    }

    /** Probe literal paths without invoking PHP. Leave callbacks and coercion to the ordered comparison. */
    private function dimensionConditionGuard(NodeAbstract $cond): ?string
    {
        if (!$cond instanceof Expr || !$this->canOptimizeRowBuiltins()
            || $this->context->getMaterializedExpression($cond) !== null) {
            return null;
        }
        if (!$this->noLiteralStrings && ($split = $this->splitConditionGuard($cond)) !== null) {
            return $split;
        }
        if (!$cond instanceof BinaryOp) {
            $negated = $cond instanceof Expr\BooleanNot;
            $call = $negated ? $cond->expr : $cond;
            return !$this->noLiteralStrings && $call instanceof Expr\FuncCall
                ? $this->filterMembership($call, $negated) : null;
        }
        if (($cond instanceof BinaryOp\Identical || $cond instanceof BinaryOp\NotIdentical)
            && $cond->left instanceof Expr\ArrayDimFetch && $this->isNativeIntegerValue($cond->right)
            && ($probe = $this->integerDimensionTerm($cond->left)) !== null) {
            $slot = $this->genTmpVarName();
            $negate = $cond instanceof BinaryOp\NotIdentical ? '!' : '';
            return 'if (const auto *' . $slot . ' = ' . $probe[0] . '; ' . $slot . ' && !Z_ISUNDEF_P(' . $slot
                . ')) return ' . $negate . '(Z_TYPE_P(' . $slot . ') == IS_LONG && Z_LVAL_P(' . $slot
                . ') == ' . $this->parseIdentifier($cond->right) . ');';
        }
        if (($guard = $this->integerFieldCondition($cond)) !== null) {
            return $guard;
        }
        if (($cond instanceof BinaryOp\BooleanAnd || $cond instanceof BinaryOp\BooleanOr)
            && ($guard = $this->integerConditionChain($cond)) !== null) {
            return $guard;
        }
        if (!$this->noLiteralStrings) {
            $byte = $this->coalescedByteGuard($cond);
            $guard = $this->rowFilterGuard($cond);
            if ($byte !== null || $guard !== null) {
                return $byte . $guard;
            }
        }
        if ($cond instanceof BinaryOp\Coalesce && $this->nativeBoolLiteral($cond->right) === 'false'
            && ($lookup = $this->rowLookupRead($cond->left)) !== null) {
            $slot = $this->genTmpVarName();
            return 'if (const auto *' . $slot . ' = ' . $lookup . '; ' . $slot . ' && Z_TYPE_P(' . $slot
                . ') != IS_OBJECT) return Z_TYPE_P(' . $slot . ') > IS_NULL && zend_is_true(' . $slot . ');';
        }
        $op = match ($cond->getOperatorSigil()) {
            '===' => '==', '!==' => '!=', default => $cond->getOperatorSigil(),
        };
        if (!in_array($op, ['<', '<=', '>', '>=', '==', '!='], true)
            || !($cond->left instanceof BinaryOp\Coalesce || $cond->right instanceof BinaryOp\Coalesce
                || ($cond->left instanceof Expr\ArrayDimFetch && $cond->right instanceof Expr\ArrayDimFetch))) {
            return null;
        }
        $terms = [];
        $checks = [];
        $probes = '';
        foreach ([$cond->left, $cond->right] as $operand) {
            if ($operand instanceof Node\Scalar\Int_ && $this->isNativeIntegerValue($operand)) {
                $terms[] = $this->parseIdentifier($operand);
                continue;
            }
            $read = $operand;
            $value = null;
            if ($operand instanceof BinaryOp\Coalesce && $operand->right instanceof Node\Scalar\Int_
                && $this->isNativeIntegerValue($operand->right)
                && $this->context->getMaterializedExpression($operand) === null) {
                $read = $operand->left;
                if (($local = $this->rowLocal($read)) !== null) {
                    $value = 'typephp_integer_dim(' . $local . '.unwrap_ptr(), {'
                        . $this->parseIdentifier($operand->right) . ', true})';
                }
            }
            if ($value === null && !$read instanceof Expr\ArrayDimFetch) {
                return null;
            }
            $value ??= $this->integerLookupTerm($operand);
            if ($value === null) {
                if (($probe = $this->integerDimensionTerm($operand, true)) === null) {
                    return null;
                }
                [$lookup, $helper, $suffix] = $probe;
                $value = $helper . '(' . $lookup . $suffix . ')';
            }
            $slot = $this->genTmpVarName();
            $probes .= 'const auto ' . $slot . ' = ' . $value . '; ';
            $checks[] = $slot . '.valid';
            $terms[] = $slot . '.value';
        }
        return $probes . 'if (' . implode(' && ', $checks) . ') return '
            . $terms[0] . ' ' . $op . ' ' . $terms[1] . ';';
    }

    protected function parseBinaryOpLogicalAnd(Expr\BinaryOp\LogicalAnd|Expr\BinaryOp\BooleanAnd $expr): string
    {
        $test = $expr->left;
        $compare = $expr->right;
        if ($test instanceof Expr\Isset_ && count($test->vars) === 1 && $this->canOptimizeRowBuiltins()
            && ($read = $test->vars[0]) instanceof Expr\ArrayDimFetch && $read->var instanceof Expr\Variable
            && $this->isStableLocalIndex($read->dim) && $compare instanceof BinaryOp
            && in_array($op = $compare->getOperatorSigil(), ['<', '>', '<=', '>='], true)
            && $this->isNativeIntegerValue($compare->right) && $compare->left instanceof Expr\ArrayDimFetch
            && $this->context->getMaterializedExpression($test) === null
            && $this->context->getMaterializedExpression($compare) === null
            && ($args = $this->getDirectArrayDimOperands($read)) !== null
            && $args === $this->getDirectArrayDimOperands($compare->left)
            && $this->context->getMaterializedExpression($compare->left) === null) {
            [$slow, $pre, $post] = $this->captureStmtLines(
                fn() => $this->parseShortCircuitLogicalOp($test, $compare, '&&'),
            );
            $value = $this->genTmpVarName();
            return '[](const zval *slot, php::Int bound, auto fallback) { '
                . 'if (slot && Z_TYPE_P(slot) <= IS_NULL) return false; '
                . 'return slot && Z_TYPE_P(slot) == IS_LONG ? Z_LVAL_P(slot) ' . $op . ' bound : fallback(); '
                . '}(php::detail::probeDim(' . $args[0] . '.const_ptr(), ' . $args[1] . '), '
                . $this->parseIdentifier($compare->right) . ', [&]() -> bool { ' . $this->formatCapturedStmtLines($pre)
                . 'bool ' . $value . ' = ' . $slow . '; ' . $this->formatCapturedStmtLines($post) . 'return ' . $value . '; })';
        }
        return $this->parseShortCircuitLogicalOp($expr->left, $expr->right, '&&');
    }

    protected function parseBinaryOpLogicalOr(Expr\BinaryOp\LogicalOr|Expr\BinaryOp\BooleanOr $expr): string
    {
        return $this->parseShortCircuitLogicalOp($expr->left, $expr->right, '||');
    }

    protected function parseShortCircuitLogicalOp(NodeAbstract $left, NodeAbstract $right, string $op): string
    {
        $this->assertExprCanBeUsedAsCondition($left, 'logical operand');
        $this->assertExprCanBeUsedAsCondition($right, 'logical operand');

        // Finish the left operand, including reference bridge commits and
        // postfix updates, before deciding whether to evaluate the right.
        $leftExpr = $this->tryFieldCast($left, Type::BOOL) ?? $this->parseOrderedBinaryOperand($left);
        $this->checkVarMustExist($left, $leftExpr);

        [$rightExpr, $rightBeforeStmts, $rightAfterStmts] = $this->context->withStdBindings(
            $this->stdGuardBindings($left, $op === '&&'),
            fn() => $this->captureStmtLines(
                fn() => $this->tryFieldCast($right, Type::BOOL) ?? $this->parseNumericIdentifier($right),
            ),
        );
        $this->checkVarMustExist($right, $rightExpr);

        $leftBool = $this->convertPythonObjectToBool($left, (string) $leftExpr)
            ?? $this->convertBoolExpr((string) $leftExpr, $this->detectTypeOfExpr($left));
        $rightBool = $this->convertPythonObjectToBool($right, (string) $rightExpr)
            ?? $this->convertBoolExpr((string) $rightExpr, $this->detectTypeOfExpr($right));
        if (!$rightBeforeStmts && !$rightAfterStmts) {
            return '(' . $leftBool . ' ' . $op . ' ' . $rightBool . ')';
        }

        $shortCircuitValue = $op === '&&' ? 'false' : 'true';
        $rightCondition = $op === '&&' ? $leftBool : '!(' . $leftBool . ')';

        $code = '[&]() -> bool {' . PHP_EOL;
        $this->indentLevel++;
        $code .= $this->getIndent() . 'if (' . $rightCondition . ') {' . PHP_EOL;
        $this->indentLevel++;
        $code .= $this->formatCapturedStmtLines($rightBeforeStmts);
        if ($rightAfterStmts) {
            $type = $this->detectTypeOfExpr($right) === Type::BOOL ? Type::BOOL : Type::VAR;
            $rightTmpVar = $this->addTmpVar($type);
            if ($type === Type::BOOL) {
                $rightExpr = $this->convertBoolExpr($rightExpr);
            }
            $code .= $this->getIndent() . $rightTmpVar . ' = ' . $rightExpr . ';' . PHP_EOL;
            $code .= $this->formatCapturedStmtLines($rightAfterStmts);
            $rightExpr = $rightTmpVar;
            $rightBool = $this->convertPythonObjectToBool($right, $rightExpr)
                ?? $this->convertBoolExpr($rightExpr, $this->detectTypeOfExpr($right));
        }
        $code .= $this->getIndent() . 'return ' . $rightBool . ';' . PHP_EOL;
        $this->indentLevel--;
        $code .= $this->getIndent() . '}' . PHP_EOL;
        $code .= $this->getIndent() . 'return ' . $shortCircuitValue . ';' . PHP_EOL;
        $this->indentLevel--;
        $code .= $this->getIndent() . '}()';

        return $code;
    }

    protected function parseBinaryOpLogicalXor(Expr\BinaryOp\LogicalXor $expr): string
    {
        $this->assertExprCanBeUsedAsCondition($expr->left, 'logical operand');
        $this->assertExprCanBeUsedAsCondition($expr->right, 'logical operand');
        $left = $this->parseOrderedBinaryOperand($expr->left);
        $right = $this->parseOrderedBinaryOperand($expr->right);
        $leftBool = $this->convertPythonObjectToBool($expr->left, $left)
            ?? $this->convertBoolExpr($left, $this->detectTypeOfExpr($expr->left));
        $rightBool = $this->convertPythonObjectToBool($expr->right, $right)
            ?? $this->convertBoolExpr($right, $this->detectTypeOfExpr($expr->right));
        return '(' . $leftBool . ' != ' . $rightBool . ')';
    }

    protected function parseBinaryOpSmallerOrEqual(Expr\BinaryOp\SmallerOrEqual $expr): string
    {
        return $this->parsePythonBinaryOperator($expr)
            ?? $this->convertBoolExpr($this->parseBinaryOp($expr->left, $expr->right, '<='));
    }

    protected function parseBinaryOpGreaterOrEqual(Expr\BinaryOp\GreaterOrEqual $expr): string
    {
        return $this->parsePythonBinaryOperator($expr)
            ?? $this->convertBoolExpr($this->parseBinaryOp($expr->left, $expr->right, '>='));
    }

    protected function parseBinaryOpSpaceship(Expr\BinaryOp\Spaceship $expr): string
    {
        if ($this->canOptimizeRowBuiltins() && $expr->right instanceof Node\Scalar\Int_
            && $this->isNativeIntegerValue($expr->right) && ($local = $this->rowLocal($expr->left)) !== null) {
            $right = $this->parseIdentifier($expr->right);
            $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::INT);
            return '(' . $local . '.isInt() ? typephp_compare_integers(Z_LVAL_P(' . $local . '.unwrap_ptr()), '
                . $right . ') : php::compare(' . $local . ', ' . $right . '))';
        }
        if (!$this->isWasiTarget() && $this->usesNativeScalarStorage(Type::INT)
            && $this->isNativeIntegerValue($expr->left)
            && $this->isNativeIntegerValue($expr->right)) {
            $expr->setAttribute(self::ATTR_LOWERED_TYPE, Type::INT);
            return 'typephp_compare_integers(' . $this->parseOrderedOperand($expr->left, false) . ', '
                . $this->parseOrderedOperand($expr->right, false) . ')';
        }
        return $this->genBigNumericCmp($expr)
            ?? 'php::compare(' . $this->parseOrderedOperand($expr->left, false) . ', ' . $this->parseOrderedOperand($expr->right, false) . ')';
    }

    /**
     * When an auto-Decimal-classified float literal meets a float-typed
     * expression in a binary operation, demote the literal to its exact
     * double. PHP evaluates every float literal as a double, so rejecting
     * the mix ("Cannot convert float expression to Decimal") refuses valid
     * PHP — e.g. `0.1 + 0.2 == 0.30000000000000004` from a var_export round
     * trip — and keeping the Decimal would change comparison semantics.
     */
    protected function demoteAutoDecimalLiteralAgainstFloat(NodeAbstract $left, NodeAbstract $right): void
    {
        if ($this->decimalTypes) {
            return;
        }
        $leftType = $this->detectTypeOfExpr($left);
        $rightType = $this->detectTypeOfExpr($right);
        foreach ([[$left, $leftType, $rightType], [$right, $rightType, $leftType]] as [$node, $type, $otherType]) {
            if ($type === Type::DECIMAL
                && $otherType === Type::FLOAT
                && $node instanceof Node\Scalar\Float_
                && $this->isDecimalLiteral($node)
            ) {
                $node->setAttribute(self::ATTR_FORCE_FLOAT_LITERAL, true);
            }
        }
    }

    protected function genBigNumericCmp(Expr\BinaryOp $expr, string $suffix = ''): ?string
    {
        $this->demoteAutoDecimalLiteralAgainstFloat($expr->left, $expr->right);

        $leftType = $this->detectTypeOfExpr($expr->left);
        $rightType = $this->detectTypeOfExpr($expr->right);

        $bigTypes = [Type::BIGINT, Type::DECIMAL, Type::BIGFLOAT];
        if (in_array($leftType, $bigTypes, true) && in_array($rightType, $bigTypes, true)
            && $leftType !== $rightType) {
            $this->fatalError(
                $expr,
                'Cannot compare different Big* types implicitly; convert both operands to the same type explicitly'
            );
        }

        if ($leftType === Type::BIGFLOAT || $rightType === Type::BIGFLOAT) {
            $leftExpr = $this->parseOrderedOperand($expr->left, false);
            $rightExpr = $this->parseOrderedOperand($expr->right, false);
            if ($leftType !== Type::BIGFLOAT) {
                $leftExpr = $this->convertBigFloatExpr($leftExpr, $leftType);
            }
            if ($rightType !== Type::BIGFLOAT) {
                $rightExpr = $this->convertBigFloatExpr($rightExpr, $rightType);
            }
            return 'php::BigFloat::cmp(' . $leftExpr . ', ' . $rightExpr . ')' . $suffix;
        }
        if ($leftType === Type::BIGINT || $rightType === Type::BIGINT) {
            $leftExpr = $this->parseOrderedOperand($expr->left, false);
            $rightExpr = $this->parseOrderedOperand($expr->right, false);
            if ($leftType !== Type::BIGINT) {
                $leftExpr = $this->convertBigIntExpr($leftExpr, $leftType);
            }
            if ($rightType !== Type::BIGINT) {
                $rightExpr = $this->convertBigIntExpr($rightExpr, $rightType);
            }
            return 'php::BigInt::cmp(' . $leftExpr . ', ' . $rightExpr . ')' . $suffix;
        }
        if ($leftType === Type::DECIMAL || $rightType === Type::DECIMAL) {
            $leftExpr = $this->parseOrderedOperand($expr->left, false);
            $rightExpr = $this->parseOrderedOperand($expr->right, false);
            if ($leftType !== Type::DECIMAL) {
                $leftExpr = $this->convertDecimalExpr($leftExpr, $leftType, $expr->left);
            }
            if ($rightType !== Type::DECIMAL) {
                $rightExpr = $this->convertDecimalExpr($rightExpr, $rightType, $expr->right);
            }
            return 'php::Decimal::cmp(' . $leftExpr . ', ' . $rightExpr . ')' . $suffix;
        }

        return null;
    }

    protected function parseBinaryOpCoalesce(Expr\BinaryOp\Coalesce $expr): string
    {
        return $this->parseValueSelection($expr, $expr->left, $expr->right, self::OP_ISSET);
    }

    protected function parseBinaryOpNotIdentical(Expr\BinaryOp $expr): string
    {
        return $this->parsePythonBinaryOperator($expr)
            ?? '!(' . $this->parseBinaryOpIdentical($expr) . ')';
    }

    protected function parseBinaryOpDiv(Expr\BinaryOp\Div $expr): string
    {
        return $this->parsePythonBinaryOperator($expr)
            ?? $this->parseBinaryOp($expr->left, $expr->right, '/');
    }

    protected function guardLiteralDivisionByZero(
        NodeAbstract $left,
        NodeAbstract $right,
        string $op
    ): void
    {
        if (!in_array($op, ['/', '%', '/=', '%='], true)) {
            return;
        }
        $zeroDivisor = $this->isZeroLiteral($right) || $this->nativeBoolLiteral($right) === 'false';
        if (in_array($op, ['%', '%='], true)
            && $this->hasOnlyNativeScalarOperands($this->detectTypeOfExpr($left), $this->detectTypeOfExpr($right))
        ) {
            $value = $this->constantNumericValue($right, true);
            $zeroDivisor = $zeroDivisor || ($value !== null && (int) $value === 0);
        }
        if ($zeroDivisor) {
            if (!$this->usesPhpArithmeticForZeroDivisor($left, $right)) {
                $this->fatalError($right, 'Cannot divide or modulo by zero');
            }
            // PHP raises a catchable DivisionByZeroError at runtime, and only
            // when the statement actually executes; dead or guarded code with
            // a literal zero divisor is valid PHP. Warn instead of rejecting.
            $this->warning($right, 'Division or modulo by zero throws DivisionByZeroError at runtime');
        }
    }

    /**
     * A boxed operand already carries Zend arithmetic semantics regardless of
     * the file mode. varint_types additionally opts integer arithmetic into
     * that path; native scalar expressions reject statically known zero
     * divisors before raw C++ arithmetic can produce UB or infinity.
     */
    protected function usesPhpArithmeticForZeroDivisor(NodeAbstract $left, NodeAbstract $right): bool
    {
        $leftType = $this->detectTypeOfExpr($left);
        $rightType = $this->detectTypeOfExpr($right);
        return $this->hasDynamicScalarOperand($leftType, $rightType)
            || ($this->varIntTypes
                && in_array($leftType, [Type::INT, Type::FLOAT], true)
                && in_array($rightType, [Type::INT, Type::FLOAT], true));
    }

    protected function parseBinaryOpMinus(Expr\BinaryOp\Minus $expr): string
    {
        return $this->parsePythonBinaryOperator($expr)
            ?? $this->parseDimArithmetic($expr)
            ?? $this->parseBinaryOp($expr->left, $expr->right, '-');
    }

}

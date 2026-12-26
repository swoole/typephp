<?php

namespace TypePhp\Analysis;

use PhpParser\Node\Expr;
use PhpParser\Node\Identifier;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt;
use TypePhp\Entity\ClassDef;
use TypePhp\Type;

/**
 * Certify the entire construction, including implicit field initialization.
 * PHPX may omit both the failure guard and the temporary GC root only when
 * construction cannot throw, reenter PHP, collect, or publish the receiver.
 */
final class NativeScalarConstructor
{
    private const TYPES = [Type::INT, Type::FLOAT, Type::BOOL];

    public static function supports(ClassDef $class): bool
    {
        if (!$class->nativeObject || $class->nativeStub !== null || $class->extends !== '' || $class->usedTraits
            || $class->isAbstract() || $class->hasMethod('__destruct')
        ) {
            return false;
        }
        $fields = [];
        foreach ($class->properties as $property) {
            if ($property->isStatic()) {
                continue;
            }
            if (!in_array($property->type, self::TYPES, true) || $property->nullable
                || $property->stdContainer !== null || $property->callbackSignature !== null
                || $property->getter !== null || $property->setter !== null || $property->virtual
                || $property->requiresRuntimeDefaultInit
                || ($property->defaultExpr !== null && self::literalType($property->defaultExpr) === null)
            ) {
                return false;
            }
            $fields[$property->name] = $property->type;
        }

        $ctor = $class->methods['__construct'] ?? null;
        if ($ctor === null) {
            return true;
        }
        $function = $ctor->functionDef;
        if (!$function || $function->stub || $function->returnsByRef || $function->generator
            || $ctor->node?->stmts === null || $ctor->node->attrGroups
        ) {
            return false;
        }
        $params = [];
        foreach ($function->argInfoList as $param) {
            if (!in_array($param->type, self::TYPES, true) || $param->nullable || $param->typeCheck
                || $param->byRef || $param->variadic || $param->phpName === ''
                || ($param->property && ($fields[$param->phpName] ?? null) !== $param->type)
            ) {
                return false;
            }
            $params[$param->phpName] = $param->type;
        }
        foreach ($ctor->node->stmts as $stmt) {
            if ($stmt instanceof Stmt\Nop) {
                continue;
            }
            if (!$stmt instanceof Stmt\Expression || !$stmt->expr instanceof Expr\Assign) {
                return false;
            }
            $target = $stmt->expr->var;
            if (!$target instanceof Expr\PropertyFetch || !$target->var instanceof Expr\Variable
                || $target->var->name !== 'this' || !$target->name instanceof Identifier
            ) {
                return false;
            }
            $value = $stmt->expr->expr;
            $source = $value instanceof Expr\Variable && is_string($value->name)
                ? ($params[$value->name] ?? null)
                : self::literalType($value);
            $type = $fields[$target->name->toString()] ?? null;
            if ($source === null || ($type !== $source && !($type === Type::FLOAT && $source === Type::INT))) {
                return false;
            }
        }
        return true;
    }

    private static function literalType(Expr $expr): ?string
    {
        return match (true) {
            $expr instanceof Scalar\Int_ => Type::INT,
            $expr instanceof Scalar\Float_ => Type::FLOAT,
            $expr instanceof Expr\ConstFetch && !$expr->name->isRelative()
                && in_array(strtolower($expr->name->toString()), ['true', 'false'], true) => Type::BOOL,
            default => null,
        };
    }
}

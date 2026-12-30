<?php
/**
 * This file is part of TypePHP.
 *
 * @link     https://www.swoole.com/
 * @contact  service@swoole.com
 */

namespace TypePhp\Transform;

use PhpParser\Node;
use PhpParser\Node\Stmt;
use PhpParser\NodeAbstract;
use TypePhp\Exception\SyntaxError;
use TypePhp\Syntax\FixedWidthType;

/**
 * Preserve PHP scalar semantics while recording explicit C++ storage for
 * Native properties and direct algorithm callbacks.
 */
final class NativePropertyTypeLowering
{
    public const string INLINE_WIDTHS = 'typephpInlineWidths';
    public const string STORAGE_TYPE_ATTRIBUTE = 'typephpNativePropertyStorageType';

    public static function lowerClass(Stmt\Class_ $class): void
    {
        foreach ($class->stmts as $stmt) {
            if ($stmt instanceof Stmt\Property) {
                $stmt->type = self::lowerDeclaration($stmt, $stmt->type);
                continue;
            }
            if (!$stmt instanceof Stmt\ClassMethod || $stmt->name->toLowerString() !== '__construct') {
                continue;
            }
            foreach ($stmt->params as $param) {
                if ($param->isPromoted()) {
                    $param->type = self::lowerDeclaration($param, $param->type);
                }
            }
        }
    }

    /**
     * Mark only a literal in the callback position. Receiver and ABI checks
     * happen during method resolution, once the container type is known.
     * Slot zero denotes the result, as in callback signatures.
     */
    public static function lowerAlgorithm(Node\Expr\MethodCall $call): void
    {
        if (!$call->name instanceof Node\Identifier
            || !in_array($call->name->toLowerString(), ['map', 'filter', 'sort', 'reduce', 'transform', 'removeif'], true)) {
            return;
        }
        $arg = $call->args[0] ?? null;
        if (!$arg instanceof Node\Arg || $arg->name !== null || $arg->unpack || $arg->byRef) {
            return;
        }
        $closure = $arg->value;
        if (!$closure instanceof Node\Expr\ArrowFunction && !$closure instanceof Node\Expr\Closure) {
            return;
        }
        $widths = [];
        foreach ([$closure, ...$closure->params] as $slot => $node) {
            $type = $slot === 0 ? $closure->returnType : $node->type;
            $width = self::findFixedType($type);
            if ($width === null) {
                continue;
            }
            if (!$type instanceof Node\Name && !$type instanceof Node\Identifier) {
                throw new SyntaxError("Inline callback type {$width} cannot be nullable or composite");
            }
            $widths[$slot] = $width;
            $scalar = new Node\Identifier(FixedWidthType::TYPES[$width]['php'], $type->getAttributes());
            if ($slot === 0) {
                $closure->returnType = $scalar;
            } else {
                $node->type = $scalar;
            }
        }
        if ($widths) {
            $closure->setAttribute(self::INLINE_WIDTHS, $widths);
        }
    }

    public static function validateDeclaration(Node $node): void
    {
        $type = match (true) {
            $node instanceof Node\FunctionLike => $node->getReturnType(),
            $node instanceof Stmt\Enum_ => $node->scalarType,
            default => $node->type,
        };
        if (($name = self::findFixedType($type)) !== null) {
            throw new SyntaxError("Fixed-width type {$name} is only allowed on Native properties and in C++ Std containers or their direct inline callbacks");
        }
    }

    public static function getStorageType(Node $declaration): string
    {
        $type = $declaration->getAttribute(self::STORAGE_TYPE_ATTRIBUTE, '');
        return is_string($type) ? $type : '';
    }

    private static function lowerDeclaration(
        Node $declaration,
        Node\ComplexType|Node\Identifier|Node\Name|null $type,
    ): Node\ComplexType|Node\Identifier|Node\Name|null {
        $fixedType = self::findFixedType($type);
        if ($fixedType === null) {
            return $type;
        }
        if (!$type instanceof Node\Name && !$type instanceof Node\Identifier) {
            throw new SyntaxError(
                "Native property type `{$fixedType}` must be declared directly and cannot be nullable or composite",
            );
        }

        $mapping = FixedWidthType::TYPES[$fixedType];
        $declaration->setAttribute(self::STORAGE_TYPE_ATTRIBUTE, $mapping['cpp']);
        return new Node\Identifier($mapping['php'], $type->getAttributes());
    }

    private static function findFixedType(?NodeAbstract $type): ?string
    {
        if ($type === null) {
            return null;
        }
        if ($type instanceof Node\NullableType) {
            return self::findFixedType($type->type);
        }
        if ($type instanceof Node\UnionType || $type instanceof Node\IntersectionType) {
            foreach ($type->types as $member) {
                $matchedType = self::findFixedType($member);
                if ($matchedType !== null) {
                    return $matchedType;
                }
            }
            return null;
        }
        if ((!$type instanceof Node\Name || !$type->isUnqualified()) && !$type instanceof Node\Identifier) {
            return null;
        }

        $name = strtolower($type->toString());
        return isset(FixedWidthType::TYPES[$name]) ? $name : null;
    }
}

<?php

namespace TypePhp\NativeClass;

use PhpParser\Modifiers;
use PhpParser\Node;
use PhpParser\Node\Stmt\Class_;
use TypePhp\Exception\CompileTimeAttributeError;
use TypePhp\Transform\CompileTimeAttribute;
use TypePhp\Transform\NativeClassAttributeLowering;

/** Layout decisions for a named Native stub after PHP name resolution. */
final class NativeStubDeclaration
{
    private function __construct(
        public ?string $cppBase,
        public bool $hasOpaqueFields,
        public int $flags,
    ) {
    }

    public function isCxxNative(): bool
    {
        return $this->cppBase !== null || $this->hasOpaqueFields;
    }

    /** Discovery sees the resolved Native attribute, preprocessing sees the lowered marker. */
    public static function analyze(Class_ $class, bool $isStub): ?self
    {
        if (!$isStub || $class->name === null
            || (!NativeClassAttributeLowering::isNative($class) && CompileTimeAttribute::find($class, 'Native') === null)
        ) {
            return null;
        }

        $base = null;
        foreach ($class->attrGroups as $group) {
            foreach ($group->attrs as $attribute) {
                if (!CompileTimeAttribute::is($attribute, 'CxxExtends')) {
                    continue;
                }
                if ($base !== null) {
                    throw new CompileTimeAttributeError(
                        'CxxExtends cannot be repeated', $class, 'CxxExtends', $attribute,
                    );
                }
                $base = self::resolveBase($class, $attribute);
            }
        }

        $opaque = false;
        foreach ($class->getProperties() as $property) {
            $type = CompileTimeAttribute::find($property, 'CxxType');
            if ($type === null) {
                continue;
            }
            if ($property->isStatic() || $property->type !== null) {
                throw new CompileTimeAttributeError(
                    'CxxType requires an untyped instance property', $property, 'CxxType', $type,
                );
            }
            $opaque = true;
        }

        $declaration = new self($base, $opaque, $class->flags);
        if (!$declaration->isCxxNative()) {
            return $declaration;
        }
        if ($class->isAbstract() || $class->extends !== null || $class->implements !== []
            || $class->getTraitUses() !== [] || $class->getMethod('__clone') !== null
        ) {
            throw new CompileTimeAttributeError(
                'C++ Native Classes cannot be abstract, extend PHP classes, implement interfaces, use traits or declare __clone',
                $class,
                'Native',
            );
        }
        // Keep the original AST and the PHP inheritance graph independent of the C++ base.
        $declaration->flags |= Modifiers::FINAL;
        return $declaration;
    }

    private static function resolveBase(Class_ $class, Node\Attribute $attribute): string
    {
        $arg = $attribute->args[0] ?? null;
        if (count($attribute->args) === 1 && $arg instanceof Node\Arg && !$arg->unpack && $arg->name === null) {
            $value = $arg->value;
            if ($value instanceof Node\Expr\ClassConstFetch && $value->class instanceof Node\Name
                && !$value->class->isSpecialClassName() && $value->name instanceof Node\Identifier
                && $value->name->toLowerString() === 'class'
            ) {
                $name = $value->class->getAttribute('resolvedName') ?? $value->class;
                return str_replace('\\', '::', $name->toString());
            }
            if ($value instanceof Node\Scalar\String_ && self::isSingleBase($value->value)) {
                return trim($value->value);
            }
        }
        throw new CompileTimeAttributeError(
            'CxxExtends expects one C++ base class as Name::class or a type string', $class, 'CxxExtends', $attribute,
        );
    }

    /** Check the base clause boundary. C++ resolves template arguments and validates the base itself. */
    private static function isSingleBase(string $type): bool
    {
        if (!preg_match('/\A[ \t]*(?:::)?[A-Za-z_]\w*(?:::[A-Za-z_]\w*)*(?:[ \t]*<[\w: ,<>&*]*>)?[ \t]*\z/', $type)) {
            return false;
        }
        $depth = 0;
        for ($i = 0, $length = strlen($type); $i < $length; $i++) {
            $char = $type[$i];
            if ($char === '<') {
                $depth++;
            } elseif ($char === '>') {
                $depth--;
                if ($depth < 0) {
                    return false;
                }
            } elseif ($char === ',' && $depth === 0) {
                return false;
            }
        }
        return $depth === 0;
    }
}

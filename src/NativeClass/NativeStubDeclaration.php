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
    /** @var list<string> Resolved include directives, in declaration order. */
    public array $headers = [];
    /** @var array<string, string> Opaque property name to C++ storage type. */
    public array $fields = [];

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
                $base = self::resolveType($class, $attribute, 'CxxExtends');
            }
        }

        $fields = [];
        foreach ($class->getProperties() as $property) {
            $type = CompileTimeAttribute::find($property, 'CxxType');
            if ($type === null) {
                continue;
            }
            if ($property->isStatic() || $property->isReadonly() || $class->isReadonly()
                || $property->type !== null || $property->hooks !== []) {
                throw new CompileTimeAttributeError(
                    'CxxType requires an untyped instance property', $property, 'CxxType', $type,
                );
            }
            $storage = self::resolveType($property, $type, 'CxxType');
            foreach ($property->props as $prop) {
                $fields[$prop->name->toString()] = $storage;
            }
        }

        $declaration = new self($base, $fields !== [], $class->flags);
        $declaration->fields = $fields;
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

    public function resolveHeaders(Class_ $class, string $file): void
    {
        $attribute = CompileTimeAttribute::find($class, 'CxxInclude');
        if ($attribute === null) {
            return;
        }
        $arg = $attribute->args[0] ?? null;
        if (count($attribute->args) !== 1 || !$arg instanceof Node\Arg || $arg->unpack || $arg->name !== null
            || !$arg->value instanceof Node\Expr\Array_
        ) {
            throw new CompileTimeAttributeError('CxxInclude expects a list of headers', $class, 'CxxInclude', $attribute);
        }
        $headers = [];
        foreach ($arg->value->items as $item) {
            if (!$item || $item->key || $item->unpack || !$item->value instanceof Node\Scalar\String_) {
                throw new CompileTimeAttributeError('Expected a header string', $class, 'CxxInclude', $item ?? $attribute);
            }
            $header = $item->value->value;
            if (preg_match('/\A<[^<>"\x00-\x1f]+>\z/', $header)) {
                $headers[$header] = true;
                continue;
            }
            if ($header === '' || preg_match('/[<>"\x00-\x1f]/', $header)) {
                throw new CompileTimeAttributeError('Invalid header name', $class, 'CxxInclude', $item);
            }
            $path = realpath(dirname($file) . '/' . $header);
            if ($path === false || !is_file($path) || preg_match('/["\r\n]/', $path)) {
                throw new CompileTimeAttributeError("Cannot resolve local header $header", $class, 'CxxInclude', $item);
            }
            $headers['"' . str_replace('\\', '/', $path) . '"'] = true;
        }
        $this->headers = array_keys($headers);
    }

    private static function resolveType(Node $target, Node\Attribute $attribute, string $kind): string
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
            if ($value instanceof Node\Scalar\String_ && self::isSingleType($value->value)) {
                return trim($value->value);
            }
        }
        throw new CompileTimeAttributeError(
            "$kind expects one C++ type as Name::class or a type string", $target, $kind, $attribute,
        );
    }

    /** Check the base clause boundary. C++ resolves template arguments and validates the base itself. */
    private static function isSingleType(string $type): bool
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

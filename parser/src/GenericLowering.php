<?php declare(strict_types=1);

namespace TypePhp\Syntax;

use PhpParser\Error;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use PhpParser\Node\Name\FullyQualified;
use PhpParser\NodeVisitorAbstract;
use TypePhp\Syntax\Node\GenericCall;
use TypePhp\Syntax\Node\GenericConversion;
use TypePhp\Syntax\Node\GenericType;

/** Keep declarations printable as PHP, including exported library stubs. */
final class GenericLowering extends NodeVisitorAbstract
{
    public const GENERATED = 'typephpGenericDeclaration';
    public const CONTAINER_ATTRIBUTE = 'TypePhp\Internal\StdContainer';
    public const CLOSURE_CONVERSION = 'typephpClosureConversion';
    public const BOX_CONVERSION = 'typephpBoxConversion';
    public const ARRAY_CONVERSION = 'typephpArrayConversion';
    public const FACTORY = 'typephpGenericFactory';
    public const RETURN_ATTRIBUTE = 'TypePhp\Internal\StdReturn';
    public const SIGNATURE_ATTRIBUTE = 'TypePhp\Internal\StdSignature';

    public const CONTAINERS = ['array', 'vector', 'map', 'orderedmap', 'list', 'dict'];

    private const TYPES = [
        'int' => 'Int', 'float' => 'Float', 'bool' => 'Bool', 'string' => 'Str',
        'array' => 'Array', 'object' => 'Object', 'any' => 'Any', 'var' => 'Any',
        'stream' => 'Stream', 'box' => 'Box', 'bigint' => 'BigInt',
        'bigfloat' => 'BigFloat', 'decimal' => 'Decimal',
    ];

    public function enterNode(Node $node): ?Node
    {
        if ($node instanceof Node\FunctionLike && !$node instanceof Node\Stmt\Function_
            && !$node instanceof Node\Stmt\ClassMethod) {
            foreach ($node->getParams() as $param) {
                if ($param->type instanceof GenericType) {
                    throw new Error('Generic parameters require a named function or method', $param->getAttributes());
                }
            }
        }
        return null;
    }

    public function leaveNode(Node $node): ?Node
    {
        if ($node instanceof Expr\StaticCall && $node->class instanceof Name && !$node->class instanceof Name\Relative
            && strcasecmp($node->class->toString(), 'std') === 0 && $node->name instanceof Node\Identifier
            && in_array(strtolower($node->name->name), self::CONTAINERS, true)) {
            throw new Error('std::' . $node->name->name . ' requires explicit generic type arguments', $node->getAttributes());
        }
        if (($node instanceof Expr\MethodCall || $node instanceof Expr\NullsafeMethodCall)
            && $node->name instanceof Node\Identifier && strncasecmp($node->name->name, 'toStd', 5) === 0
            && in_array(strtolower(substr($node->name->name, 5)), self::CONTAINERS, true)) {
            throw new Error($node->name->name . ' requires explicit generic type arguments', $node->getAttributes());
        }
        if ($node instanceof GenericConversion) {
            return $this->conversion($node->receiver, $node->generic, $node->getAttributes());
        }
        if ($node instanceof GenericCall) {
            $kind = strtolower($node->generic->name->name);
            $source = $node->args[0]->value ?? null;
            // Array literals are checked statically. Existing values use the
            // same strict conversion and COW fast path as the keyword methods.
            if (($kind === 'list' || $kind === 'dict') && $source !== null && !$source instanceof Expr\Array_) {
                return $this->conversion($source, $node->generic, $node->getAttributes());
            }
            $call = new Expr\StaticCall(new Name('std'), $node->generic->name, $node->args, $node->getAttributes());
            $call->setAttribute(self::FACTORY, $this->contract($node->generic));
            return $call;
        }
        if (($node instanceof Node\Param || $node instanceof Node\Stmt\Property) && $node->type instanceof GenericType) {
            $type = $node->type;
            if ($type->result !== null) {
                if ($node instanceof Node\Stmt\Property) {
                    // Zend can enforce the Closure class but not the function signature.
                    $node->type = new FullyQualified('Closure', $type->getAttributes());
                } else {
                    if ($node->byRef || $node->variadic || $node->default !== null || $node->isPromoted()) {
                        throw new Error('std::func requires a simple callback parameter', $type->getAttributes());
                    }
                    $node->type = new Node\Identifier('callable', $type->getAttributes());
                }
            } else {
                $node->type = null;
            }
            $node->attrGroups[] = new Node\AttributeGroup([$this->contract($type)], $type->getAttributes());
        }
        if ($node instanceof Node\FunctionLike) {
            $type = $node->getReturnType();
            if ($type instanceof GenericType) {
                if ((!$node instanceof Node\Stmt\Function_ && !$node instanceof Node\Stmt\ClassMethod)
                    || $node->byRef) {
                    throw new Error('Generic returns require a named function or method returning by value', $type->getAttributes());
                }
                $attribute = $this->contract($type);
                if ($type->result === null) {
                    $attribute->name = new FullyQualified(self::RETURN_ATTRIBUTE);
                }
                $node->attrGroups[] = new Node\AttributeGroup([$attribute], $type->getAttributes());
                $storage = in_array(strtolower($type->name->name), ['list', 'dict'], true) ? 'array' : 'mixed';
                $node->returnType = new Node\Identifier($type->result ? 'callable' : $storage, $type->getAttributes());
            }
        }
        return null;
    }

    private function conversion(Expr $source, GenericType $type, array $attributes): Expr\MethodCall
    {
        $kind = strtolower($type->name->name);
        $method = $kind === 'orderedmap' ? 'toStdOrderedMap' : 'toStd' . ucfirst($kind);
        $attribute = match ($kind) {
            'func' => self::CLOSURE_CONVERSION,
            'list', 'dict' => self::ARRAY_CONVERSION,
            default => self::BOX_CONVERSION,
        };
        $call = new Expr\MethodCall($source, $method, [], $attributes);
        $call->setAttribute($attribute, $this->contract($type));
        return $call;
    }

    private function contract(GenericType $type): Node\Attribute
    {
        $args = [];
        $kind = strtolower($type->name->name);
        if ($type->result !== null) {
            foreach ([$type->result, ...$type->arguments] as $name) {
                // Keep class names as AST nodes so the PHP library stub resolver
                // can qualify imports before dropping the file's use statements.
                $key = strtolower($name->toCodeString());
                if (!$name->getAttribute('byRef') && !isset(self::TYPES[$key])
                    && !in_array($key, ['mixed', 'void', 'never', 'null', 'callable', 'static', 'true', 'false', 'iterable', 'resource'], true)) {
                    $args[] = new Arg(new Expr\ClassConstFetch($name, 'class', $name->getAttributes()));
                    continue;
                }
                $signatureType = $name->toCodeString() . ($name->getAttribute('byRef') ? '&' : '');
                $args[] = new Arg(new Node\Scalar\String_($signatureType, $name->getAttributes()));
            }
            $attribute = self::SIGNATURE_ATTRIBUTE;
        } else {
            $attribute = self::CONTAINER_ATTRIBUTE;
            $args[] = new Arg(new Node\Scalar\String_($kind, $type->name->getAttributes()));
            foreach ($type->arguments as $arg) {
                if ($arg instanceof Name) {
                    $builtin = $arg->isUnqualified() ? self::TYPES[strtolower($arg->toString())] ?? null : null;
                    if ($builtin === null && in_array(strtolower($arg->toString()), ['void', 'never', 'null', 'mixed'], true)) {
                        throw new Error('Invalid Std element type ' . $arg->toString(), $arg->getAttributes());
                    }
                    $arg = new Expr\ClassConstFetch($builtin === null ? $arg : new FullyQualified('Type'),
                        $builtin ?? 'class', $arg->getAttributes());
                }
                $args[] = new Arg($arg, false, false, $arg->getAttributes());
            }
        }
        return new Node\Attribute(new FullyQualified($attribute), $args, [self::GENERATED => true] + $type->getAttributes());
    }
}

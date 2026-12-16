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
use TypePhp\Syntax\Node\GenericType;

/** Keep declarations printable as PHP, including exported library stubs. */
final class GenericLowering extends NodeVisitorAbstract
{
    public const FACTORY = 'typephpGenericFactory';
    public const RETURN_ATTRIBUTE = 'TypePhp\Internal\StdReturn';
    public const SIGNATURE_ATTRIBUTE = 'TypePhp\Internal\StdSignature';

    private const CONTAINERS = [
        'array' => 'StdArray', 'vector' => 'StdVector', 'map' => 'StdMap',
        'orderedmap' => 'StdOrderedMap', 'list' => 'StdList', 'dict' => 'StdDict',
    ];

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
        if ($node instanceof GenericCall) {
            $call = new Expr\StaticCall(new Name('std'), $node->generic->name, $node->args, $node->getAttributes());
            $call->setAttribute(self::FACTORY, $this->contract($node->generic));
            return $call;
        }
        if (($node instanceof Node\Param || $node instanceof Node\Stmt\Property) && $node->type instanceof GenericType) {
            $type = $node->type;
            if ($type->result !== null) {
                if (!$node instanceof Node\Param || $node->byRef || $node->variadic || $node->default !== null || $node->isPromoted()) {
                    throw new Error('std::func requires a simple callback parameter', $type->getAttributes());
                }
                $node->type = new Node\Identifier('callable', $type->getAttributes());
            } else {
                $node->type = null;
            }
            $node->attrGroups[] = new Node\AttributeGroup([$this->contract($type)], $type->getAttributes());
        }
        if ($node instanceof Node\FunctionLike) {
            $type = $node->getReturnType();
            if ($type instanceof GenericType) {
                if ((!$node instanceof Node\Stmt\Function_ && !$node instanceof Node\Stmt\ClassMethod)
                    || $type->result !== null || $node->byRef) {
                    throw new Error('Generic returns require a named function or method returning a container by value', $type->getAttributes());
                }
                $attribute = $this->contract($type);
                array_unshift($attribute->args, new Arg(new Node\Scalar\String_($attribute->name->toString())));
                $attribute->name = new FullyQualified(self::RETURN_ATTRIBUTE);
                $node->attrGroups[] = new Node\AttributeGroup([$attribute], $type->getAttributes());
                $storage = in_array(strtolower($type->name->name), ['list', 'dict'], true) ? 'array' : 'mixed';
                $node->returnType = new Node\Identifier($storage, $type->getAttributes());
            }
        }
        return null;
    }

    private function contract(GenericType $type): Node\Attribute
    {
        $args = [];
        $kind = strtolower($type->name->name);
        if ($type->result !== null) {
            foreach ([$type->result, ...$type->arguments] as $name) {
                $args[] = new Arg(new Node\Scalar\String_($name->toCodeString(), $name->getAttributes()));
            }
            $attribute = self::SIGNATURE_ATTRIBUTE;
        } else {
            $attribute = self::CONTAINERS[$kind];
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
        return new Node\Attribute(new FullyQualified($attribute), $args, $type->getAttributes());
    }
}

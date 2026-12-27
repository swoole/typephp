<?php
/**
 * This file is part of TypePHP.
 *
 * @link     https://www.swoole.com/
 * @contact  service@swoole.com
 */

namespace TypePhp\Transform;

use PhpParser\Node;
use PhpParser\NodeVisitorAbstract;

final class NativeClassAttributeLowering extends NodeVisitorAbstract
{
    public const string ATTRIBUTE = 'typephpNativeClass';

    public function enterNode(Node $node): null
    {
        self::lower($node);
        return null;
    }

    public static function lower(Node $node): void
    {
        if (!$node instanceof Node\Stmt\Class_ && !$node instanceof Node\Stmt\Enum_ && !$node instanceof Node\Stmt\Function_) {
            return;
        }
        if (CompileTimeAttribute::consume($node, 'Native') || self::hasCxxClassAttribute($node)) {
            $node->setAttribute(self::ATTRIBUTE, true);
        }
    }

    private static function hasCxxClassAttribute(Node $node): bool
    {
        return $node instanceof Node\Stmt\Class_
            && (CompileTimeAttribute::find($node, 'CxxInclude') !== null
                || CompileTimeAttribute::find($node, 'CxxExtends') !== null);
    }

    /** Discovery and library stubs also inspect trees before attribute lowering. */
    public static function declaresNativeClass(Node\Stmt\ClassLike $class): bool
    {
        return self::isNative($class) || CompileTimeAttribute::find($class, 'Native') !== null
            || self::hasCxxClassAttribute($class);
    }

    public static function isNative(Node $node): bool
    {
        return ($node instanceof Node\Stmt\Class_ || $node instanceof Node\Stmt\Enum_ || $node instanceof Node\Stmt\Function_)
            && $node->getAttribute(self::ATTRIBUTE, false) === true;
    }
}

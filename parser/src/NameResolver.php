<?php

namespace TypePhp\Syntax;

use PhpParser\Node\Name;

/** Built-in Zend classes must retain their identity in generated arginfo. */
final class NameResolver extends \PhpParser\NodeVisitor\NameResolver
{
    protected function resolveClassName(Name $name): Name
    {
        if ($name->isUnqualified() && $name->toLowerString() === 'buffer') {
            // Preserve explicit imports (e.g. use Vendor\Buffer), but don't
            // implicitly prefix the built-in type with the current namespace.
            $resolved = $this->nameContext->getResolvedClassName($name);
            $local = Name::concat($this->nameContext->getNamespace(), $name);
            if ($resolved->toLowerString() === $local->toLowerString()) {
                $name = new Name\FullyQualified('buffer', $name->getAttributes());
            }
        }
        return parent::resolveClassName($name);
    }
}

<?php

namespace TypePhp\Syntax;

use PhpParser\Node\Name;

/** Built-in Zend classes must retain their identity in generated arginfo. */
final class NameResolver extends \PhpParser\NodeVisitor\NameResolver
{
    protected function resolveClassName(Name $name): Name
    {
        $builtin = $name->isUnqualified() ? match ($name->toLowerString()) {
            'readbuffer' => 'ReadBuffer',
            'writebuffer' => 'WriteBuffer',
            'bin' => 'Bin',
            default => null,
        } : null;
        if ($builtin !== null) {
            // Preserve explicit imports (e.g. use Vendor\ReadBuffer), but don't
            // implicitly prefix the built-in type with the current namespace.
            $resolved = $this->nameContext->getResolvedClassName($name);
            $local = Name::concat($this->nameContext->getNamespace(), $name);
            if ($resolved->toLowerString() === $local->toLowerString()) {
                $name = new Name\FullyQualified($builtin, $name->getAttributes());
            }
        }
        return parent::resolveClassName($name);
    }
}

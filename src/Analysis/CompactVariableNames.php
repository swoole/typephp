<?php

namespace TypePhp\Analysis;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar;

/** Resolve compact() names identically during escape analysis and code generation. */
final class CompactVariableNames
{
    /**
     * Analysis treats unsupported inputs as unknown. Code generation reports the
     * precise diagnostic at the original node.
     *
     * @param (callable(Node, string): never)|null $onError
     * @return ($onError is null ? list<Scalar\String_>|null : list<Scalar\String_>)
     */
    public static function resolve(Expr $expression, ?callable $onError = null): ?array
    {
        if ($expression instanceof Scalar\String_) {
            return [$expression];
        }
        if (!$expression instanceof Expr\Array_) {
            if ($onError !== null) {
                $onError($expression, 'compact() names must be literal strings or literal arrays of names');
            }
            return null;
        }

        // Apply PHP array key coercion and overwrites before flattening names.
        $entries = [];
        foreach ($expression->items as $item) {
            if ($item === null || $item->byRef || $item->unpack) {
                if ($onError !== null) {
                    $onError($expression, 'compact() name arrays cannot contain references, holes or unpacking');
                }
                return null;
            }
            $names = self::resolve($item->value, $onError);
            if ($names === null) {
                return null;
            }
            if ($item->key === null) {
                $entries[] = $names;
                continue;
            }
            if ($item->key instanceof Scalar\String_ || $item->key instanceof Scalar\Int_) {
                $key = $item->key->value;
            } elseif ($item->key instanceof Expr\UnaryMinus && $item->key->expr instanceof Scalar\Int_) {
                $key = -$item->key->expr->value;
            } else {
                if ($onError !== null) {
                    $onError($item->key, 'compact() name array keys must be literal integers or strings');
                }
                return null;
            }
            $entries[$key] = $names;
        }

        $names = [];
        foreach ($entries as $entry) {
            foreach ($entry as $variable) {
                $names[] = $variable;
            }
        }
        return $names;
    }
}

<?php

// Counts are lexical syntax upper bounds, not runtime profiles or type proofs.
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use PhpParser\Node;
use PhpParser\Node\Expr;

$manifest = json_decode(file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR);
$parser = (new PhpParser\ParserFactory())->createForNewestSupportedVersion();
function fourthLiteral(Node $node): bool
{
    if ($node instanceof Node\Scalar) { return true; }
    if ($node instanceof Expr\ConstFetch) {
        return in_array(strtolower($node->name->toString()), ['true', 'false', 'null'], true);
    }
    if ($node instanceof Expr\UnaryMinus || $node instanceof Expr\UnaryPlus) {
        return fourthLiteral($node->expr);
    }
    if (!$node instanceof Expr\Array_) { return false; }
    foreach ($node->items as $item) {
        if ($item === null || $item->unpack || $item->byRef
            || ($item->key !== null && !fourthLiteral($item->key)) || !fourthLiteral($item->value)) {
            return false;
        }
    }
    return true;
}
$out = [];
foreach ($manifest as $label => $entry) {
    $files = array_keys($entry['source_sha256']);
    $result = ['files' => count($files), 'patterns' => [], 'calls' => [], 'examples' => [], 'errors' => [], 'source_sha256' => []];
    $record = function (string $kind, Node $node, int $depth, string $file) use (&$result): void {
        $row = &$result['patterns'][$kind];
        $row['total'] = ($row['total'] ?? 0) + 1;
        $row['in_loop'] = ($row['in_loop'] ?? 0) + (int)($depth > 0);
        if (count($result['examples'][$kind] ?? []) < 6) {
            $result['examples'][$kind][] = $file . ':' . $node->getStartLine();
        }
    };
    $visit = function ($node, int $depth, string $file, bool $excluded = false) use (&$visit, &$result, $record): void {
        if (is_array($node)) {
            foreach ($node as $child) { $visit($child, $depth, $file, $excluded); }
            return;
        }
        if (!$node instanceof Node) { return; }
        if ($node instanceof Node\FunctionLike) { $depth = 0; }
        if ($node instanceof Node\Stmt\For_ || $node instanceof Node\Stmt\Foreach_
            || $node instanceof Node\Stmt\While_ || $node instanceof Node\Stmt\Do_) { ++$depth; }
        $excluded = $excluded || $node instanceof Node\Stmt\Static_ || $node instanceof Node\Stmt\Property
            || $node instanceof Node\Stmt\ClassConst || $node instanceof Node\Stmt\Const_
            || $node instanceof Node\Param || $node instanceof Node\Attribute;
        if ($node instanceof Expr\FuncCall && $node->name instanceof Node\Name) {
            $name = strtolower(ltrim($node->name->toString(), '\\'));
            $row = &$result['calls'][$name];
            $row['total'] = ($row['total'] ?? 0) + 1;
            $row['in_loop'] = ($row['in_loop'] ?? 0) + (int)($depth > 0);
            if (in_array($name, ['str_contains', 'str_starts_with', 'str_ends_with', 'strpos', 'str_replace',
                'substr', 'explode', 'implode', 'trim', 'strtolower', 'strtoupper', 'sprintf', 'array_merge',
                'array_push', 'array_pop', 'array_key_exists'], true)) {
                $record('call_' . $name, $node, $depth, $file);
            }
        }
        if ($node instanceof Expr\Array_ && !$excluded && !fourthLiteral($node)) {
            $stringKeys = $node->items !== [];
            foreach ($node->items as $item) {
                $stringKeys = $stringKeys && $item !== null && !$item->byRef && !$item->unpack
                    && $item->key instanceof Node\Scalar\String_;
            }
            if ($stringKeys) {
                $record('runtime_string_key_array', $node, $depth, $file);
                $keys = [];
                $distinctNonnumeric = true;
                foreach ($node->items as $item) {
                    $key = $item->key->value;
                    $normalized = array_key_first([$key => null]);
                    if (!is_string($normalized) || isset($keys[$key])) { $distinctNonnumeric = false; }
                    $keys[$key] = true;
                }
                if ($distinctNonnumeric) { $record('runtime_distinct_nonnumeric_string_key_array', $node, $depth, $file); }
            }
            elseif ($node->items !== [] && array_filter($node->items, fn($item) => $item && $item->key !== null)) {
                $record('runtime_mixed_or_integer_key_array', $node, $depth, $file);
            }
        }
        if ($node instanceof Expr\Assign && $node->var instanceof Expr\ArrayDimFetch) {
            $record($node->var->dim === null ? 'array_append_assignment' : 'array_key_assignment', $node, $depth, $file);
            if ($node->var->dim !== null && $node->var->var instanceof Expr\Variable) {
                $record('array_simple_key_assignment', $node, $depth, $file);
            }
            if ($node->var->dim instanceof Node\Scalar\String_) { $record('array_literal_string_key_assignment', $node, $depth, $file); }
            if ($node->expr instanceof Node\Scalar\Int_ || $node->expr instanceof Node\Scalar\Float_
                || $node->expr instanceof Node\Scalar\String_ || $node->expr instanceof Expr\ConstFetch) {
                $record('array_assignment_literal_value', $node, $depth, $file);
            }
        }
        if ($node instanceof Expr\AssignOp && $node->var instanceof Expr\ArrayDimFetch) {
            $record('array_compound_assignment', $node, $depth, $file);
        }
        if ($node instanceof Expr\BinaryOp\Coalesce || $node instanceof Expr\AssignOp\Coalesce) {
            $record($node instanceof Expr\AssignOp ? 'coalesce_assignment' : 'coalesce', $node, $depth, $file);
            $left = $node instanceof Expr\AssignOp ? $node->var : $node->left;
            if ($left instanceof Expr\ArrayDimFetch) {
                $record($node instanceof Expr\AssignOp ? 'coalesce_assignment_array_dimension' : 'coalesce_array_dimension', $node, $depth, $file);
                if ($node instanceof Expr\BinaryOp\Coalesce) {
                    if ($left->dim instanceof Node\Scalar\String_ || $left->dim instanceof Node\Scalar\Int_) {
                        $record('coalesce_literal_key_dimension', $node, $depth, $file);
                        if ($left->var instanceof Expr\Variable) {
                            $record('coalesce_simple_dimension_literal_key', $node, $depth, $file);
                        }
                    }
                }
                if ($left->var instanceof Expr\ArrayDimFetch) { $record('coalesce_nested_dimension', $node, $depth, $file); }
            }
        }
        if ($node instanceof Expr\Isset_ || $node instanceof Expr\Empty_) {
            $record($node instanceof Expr\Isset_ ? 'isset' : 'empty', $node, $depth, $file);
            $values = $node instanceof Expr\Isset_ ? $node->vars : [$node->expr];
            foreach ($values as $value) {
                if ($node instanceof Expr\Isset_ && $value instanceof Expr\ArrayDimFetch) {
                    $record('isset_array_dimension', $value, $depth, $file);
                    if ($value->var instanceof Expr\Variable
                        && ($value->dim instanceof Node\Scalar\String_ || $value->dim instanceof Node\Scalar\Int_)) {
                        $record('isset_simple_dimension_literal_key', $value, $depth, $file);
                    }
                }
                if ($value instanceof Expr\ArrayDimFetch && $value->var instanceof Expr\ArrayDimFetch) {
                    $record('nested_dimension_presence', $value, $depth, $file);
                }
            }
        }
        if ($node instanceof Expr\BinaryOp\Plus) { $record('plus', $node, $depth, $file); }
        if ($node instanceof Expr\Instanceof_) { $record('instanceof', $node, $depth, $file); }
        foreach ($node->getSubNodeNames() as $field) { $visit($node->$field, $depth, $file, $excluded); }
    };
    foreach ($files as $file) {
        try {
            $result['source_sha256'][$file] = hash_file('sha256', $file);
            $visit($parser->parse(file_get_contents($file)), 0, $file);
        } catch (Throwable $error) { $result['errors'][$file] = $error->getMessage(); }
    }
    uasort($result['calls'], fn($a, $b) => $b['total'] <=> $a['total']);
    $out[$label] = $result;
    echo $label, ': ', json_encode($result['patterns']), ' errors=', count($result['errors']), "\n";
}
file_put_contents($argv[2], json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

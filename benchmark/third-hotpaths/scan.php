<?php

// Syntax counts are upper bounds, not inferred types or runtime profiles.
require dirname(__DIR__, 2) . '/vendor/autoload.php';
use PhpParser\Node;
use PhpParser\Node\Expr;

$manifest = json_decode(file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR);
$parser = (new PhpParser\ParserFactory())->createForNewestSupportedVersion();
function cachedLiteral(Node $n): bool
{
    if ($n instanceof Node\Scalar\Int_ || $n instanceof Node\Scalar\Float_ || $n instanceof Node\Scalar\String_) {
        return true;
    }
    if ($n instanceof Expr\ConstFetch) {
        return in_array(strtolower($n->name->toString()), ['true','false','null'], true);
    }
    if ($n instanceof Expr\UnaryMinus || $n instanceof Expr\UnaryPlus) {
        return $n->expr instanceof Node\Scalar\Int_ || $n->expr instanceof Node\Scalar\Float_;
    }
    if (!$n instanceof Expr\Array_) {
        return false;
    }
    foreach ($n->items as $item) {
        if ($item === null || $item->byRef || $item->unpack || ($item->key && !($item->key instanceof Node\Scalar\Int_ || $item->key instanceof Node\Scalar\String_)) || !cachedLiteral($item->value)) {
            return false;
        }
    }
    return true;
}
$out = [];
foreach ($manifest as $label => $entry) {
    $files = isset($entry['source_sha256']) ? array_keys($entry['source_sha256']) : $entry;
    $r = ['files' => count($files),'patterns' => [],'examples' => [],'errors' => [],'source_sha256' => []];
    $record = function (string $k, Node $n, int $depth, string $f) use (&$r): void {
        $p = &$r['patterns'][$k];
        $p['total'] = ($p['total'] ?? 0) + 1;
        $p['in_loop'] = ($p['in_loop'] ?? 0) + (int)($depth > 0);
        if (count($r['examples'][$k] ?? []) < 6) {
            $r['examples'][$k][] = $f.':'.$n->getStartLine();
        }
    };
    $visit = function ($n, $parent, int $depth, string $f, bool $excluded = false) use (&$visit, $record): void {
        if (is_array($n)) {
            foreach ($n as $v) {
                $visit($v, $parent, $depth, $f, $excluded);
            }
            return;
        }
        if (!$n instanceof Node) {
            return;
        }
        if ($n instanceof Node\FunctionLike) {
            $depth = 0;
        }
        $excluded = $excluded || $n instanceof Node\Stmt\Static_ || $n instanceof Node\Stmt\Property || $n instanceof Node\Stmt\ClassConst || $n instanceof Node\Stmt\Const_ || $n instanceof Node\Param || $n instanceof Node\Attribute;
        if ($n instanceof Node\Stmt\For_ || $n instanceof Node\Stmt\Foreach_ || $n instanceof Node\Stmt\While_ || $n instanceof Node\Stmt\Do_) {
            $depth++;
        }
        if ($n instanceof Expr\BinaryOp\Identical || $n instanceof Expr\BinaryOp\NotIdentical) {
            $record('strict_comparison', $n, $depth, $f);
            foreach (['left','right'] as $side) {
                $v = $n->$side;
                $other = $n->{($side === 'left' ? 'right' : 'left')};
                $kind = $v instanceof Node\Scalar\String_ ? 'string' : ($v instanceof Node\Scalar\Int_ ? 'int' : ($v instanceof Expr\ConstFetch && in_array(strtolower($v->name->toString()), ['true','false'], true) ? 'bool' : null));
                if ($kind !== null) {
                    if ($other instanceof Expr\ArrayDimFetch) {
                        $record('strict_array_element_literal_'.$kind, $n, $depth, $f);
                    }
                    $record('strict_literal_'.$kind, $n, $depth, $f);
                    if ($v instanceof Node\Scalar\String_ && $v->value === '') {
                        $record('strict_empty_string', $n, $depth, $f);
                    }
                    break;
                }
            }
            if ($n->left instanceof Expr\ArrayDimFetch || $n->right instanceof Expr\ArrayDimFetch) {
                $record('strict_array_element', $n, $depth, $f);
            }
            if ($n->left instanceof Expr\PropertyFetch || $n->right instanceof Expr\PropertyFetch) {
                $record('strict_property', $n, $depth, $f);
            }
        }
        if ($n instanceof Expr\PropertyFetch) {
            if ($parent instanceof Expr\BinaryOp\Smaller || $parent instanceof Expr\BinaryOp\SmallerOrEqual || $parent instanceof Expr\BinaryOp\Greater || $parent instanceof Expr\BinaryOp\GreaterOrEqual) {
                $record('property_order_operand', $n, $depth, $f);
            }
            if (($parent instanceof Node\Stmt\If_ || $parent instanceof Node\Stmt\ElseIf_ || $parent instanceof Node\Stmt\While_ || $parent instanceof Expr\Ternary) && $parent->cond === $n || $parent instanceof Expr\BooleanNot || $parent instanceof Expr\BinaryOp\BooleanAnd || $parent instanceof Expr\BinaryOp\BooleanOr) {
                $record('property_condition', $n, $depth, $f);
            }
        }
        if ($n instanceof Expr\BinaryOp\Concat && !$parent instanceof Expr\BinaryOp\Concat) {
            $flat = function ($n) use (&$flat): array {
                return $n instanceof Expr\BinaryOp\Concat ? [...$flat($n->left),...$flat($n->right)] : [$n];
            };
            $parts = $flat($n);
            $record(count($parts) > 2 ? 'concat_three_or_more' : 'concat_two', $n, $depth, $f);
            if (count($parts) > 2 && !array_filter($parts, fn ($p) => !($p instanceof Node\Scalar\String_ || $p instanceof Expr\Variable))) {
                $record('concat_three_or_more_simple_operands', $n, $depth, $f);
            }
        }
        if ($n instanceof Expr\FuncCall && $n->name instanceof Node\Name) {
            $name = strtolower(ltrim($n->name->toString(), '\\'));
            if (in_array($name, ['is_string','is_array','abs','round','sqrt','ord','str_contains','str_starts_with','array_key_exists'], true)) {
                $record('call_'.$name, $n, $depth, $f);
                if (isset($n->args[0]) && $n->args[0]->value instanceof Expr\BinaryOp) {
                    $record('call_'.$name.'_computed', $n, $depth, $f);
                }
                if ($name === 'ord' && isset($n->args[0]) && $n->args[0]->value instanceof Expr\ArrayDimFetch) {
                    $record('ord_dimension', $n, $depth, $f);
                }
            }
        }
        if ($n instanceof Expr\Array_ && $n->items !== [] && !array_filter($n->items, fn ($p) => $p === null || $p->key !== null || $p->byRef || $p->unpack)) {
            $record('packed_array_literal', $n, $depth, $f);
            if (!$excluded && !cachedLiteral($n)) {
                $record('runtime_nonliteral_packed_array', $n, $depth, $f);
            }
        }
        foreach ($n->getSubNodeNames() as $field) {
            $visit($n->$field, $n, $depth, $f, $excluded);
        }
    };
    foreach ($files as $f) {
        try {
            $r['source_sha256'][$f] = hash_file('sha256', $f);
            $visit($parser->parse(file_get_contents($f)), null, 0, $f);
        } catch (Throwable $e) {
            $r['errors'][$f] = $e->getMessage();
        }
    }
    $out[$label] = $r;
    echo $label,': ',json_encode($r['patterns'])," errors=",count($r['errors']),"\n";
}
file_put_contents($argv[2],json_encode($out,JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");

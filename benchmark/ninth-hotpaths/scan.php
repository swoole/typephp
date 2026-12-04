<?php

// Counts describe syntax candidates, not execution profiles or inferred ABI.
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use PhpParser\Node;
use PhpParser\Node\Expr;

if ($argc !== 3) {
    fwrite(STDERR, "Usage: php scan.php MANIFEST.json OUTPUT.json\n");
    exit(2);
}

function ninthLiteral(Node $node): bool
{
    if ($node instanceof Node\Scalar\Int_ || $node instanceof Node\Scalar\Float_ || $node instanceof Node\Scalar\String_) {
        return true;
    }
    if ($node instanceof Expr\ConstFetch) {
        return in_array(strtolower($node->name->toString()), ['true', 'false', 'null'], true);
    }
    if ($node instanceof Expr\UnaryMinus || $node instanceof Expr\UnaryPlus) {
        return $node->expr instanceof Node\Scalar\Int_ || $node->expr instanceof Node\Scalar\Float_;
    }
    if (!$node instanceof Expr\Array_) {
        return false;
    }
    foreach ($node->items as $item) {
        if ($item === null || $item->byRef || $item->unpack || !ninthLiteral($item->value)
            || ($item->key !== null && !$item->key instanceof Node\Scalar\String_ && !$item->key instanceof Node\Scalar\Int_)) {
            return false;
        }
    }
    return true;
}

function ninthSyntaxType(Node $node, array $parameters): ?string
{
    if ($node instanceof Node\Scalar\String_ || $node instanceof Expr\Cast\String_) { return 'string'; }
    if ($node instanceof Node\Scalar\Int_ || $node instanceof Expr\Cast\Int_) { return 'int'; }
    if ($node instanceof Node\Scalar\Float_ || $node instanceof Expr\Cast\Double) { return 'float'; }
    if ($node instanceof Expr\ConstFetch && in_array(strtolower($node->name->toString()), ['true', 'false'], true)) { return 'bool'; }
    if ($node instanceof Expr\Variable && is_string($node->name)) { return $parameters[$node->name] ?? null; }
    return null;
}

$manifest = json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);
$parser = (new PhpParser\ParserFactory())->createForNewestSupportedVersion();
$output = [];
foreach ($manifest as $label => $entry) {
    $row = ['files' => 0, 'patterns' => [], 'filename_subset_patterns' => [], 'calls' => [],
        'examples' => [], 'source_sha256' => [], 'errors' => []];
    $record = static function (string $kind, Node $node, int $depth, string $file) use (&$row): void {
        $buckets = ['patterns'];
        if (!preg_match('/(?:Check|Probe|Test)\.php$/i', basename($file))) { $buckets[] = 'filename_subset_patterns'; }
        foreach ($buckets as $bucket) {
            $row[$bucket][$kind]['total'] = ($row[$bucket][$kind]['total'] ?? 0) + 1;
            $row[$bucket][$kind]['in_loop'] = ($row[$bucket][$kind]['in_loop'] ?? 0) + (int)($depth > 0);
        }
        if (count($row['examples'][$kind] ?? []) < 6) { $row['examples'][$kind][] = $file . ':' . $node->getStartLine(); }
    };
    $walk = function ($node, ?Node $parent, array $parameters, int $depth, bool $excluded, string $file) use (&$walk, $record, &$row): void {
        if (is_array($node)) {
            foreach ($node as $child) { $walk($child, $parent, $parameters, $depth, $excluded, $file); }
            return;
        }
        if (!$node instanceof Node) { return; }
        if ($node instanceof Node\FunctionLike) {
            $parameters = [];
            $depth = 0;
            foreach ($node->getParams() as $parameter) {
                if (!$parameter->byRef && $parameter->var instanceof Expr\Variable && is_string($parameter->var->name)
                    && $parameter->type instanceof Node\Identifier) {
                    $parameters[$parameter->var->name] = $parameter->type->toString();
                }
            }
        }
        // Mirrors the narrow source shape accepted by getOptimizableMultiReturn;
        // resolution, generated ABI and caller use still require inspection.
        if ($node instanceof Node\Stmt\Function_ && !$node->byRef && $node->stmts
            && ($node->returnType === null || ($node->returnType instanceof Node\Identifier && $node->returnType->toString() === 'array'))) {
            $last = $node->stmts[array_key_last($node->stmts)];
            if ($last instanceof Node\Stmt\Return_ && $last->expr instanceof Expr\Array_ && count($last->expr->items) >= 2
                && count((new PhpParser\NodeFinder())->findInstanceOf($node->stmts, Node\Stmt\Return_::class)) === 1
                && !array_filter($last->expr->items, fn($item) => $item === null || $item->key !== null || $item->byRef || $item->unpack
                    || !($item->value instanceof Expr\Variable || $item->value instanceof Node\Scalar || $item->value instanceof Expr\ConstFetch))) {
                $record('multi_return_function_shape', $node, $depth, $file);
            }
        }
        $excluded = $excluded || $node instanceof Node\Param || $node instanceof Node\Stmt\Property
            || $node instanceof Node\Stmt\ClassConst || $node instanceof Node\Stmt\Const_
            || $node instanceof Node\Stmt\Static_ || $node instanceof Node\Attribute;
        if ($node instanceof Node\Stmt\For_ || $node instanceof Node\Stmt\Foreach_ || $node instanceof Node\Stmt\While_ || $node instanceof Node\Stmt\Do_) { ++$depth; }
        if (!$excluded && $node instanceof Expr\Array_ && $node->items !== []
            && !array_filter($node->items, fn($item) => $item === null || $item->key !== null || $item->byRef || $item->unpack)
            && !ninthLiteral($node)) {
            $record('runtime_packed_literal', $node, $depth, $file);
            $record('runtime_packed_size_' . min(count($node->items), 9), $node, $depth, $file);
        }
        if ($node instanceof Expr\BinaryOp\Identical || $node instanceof Expr\BinaryOp\NotIdentical) {
            $record('strict_comparison', $node, $depth, $file);
            foreach (['left', 'right'] as $side) {
                $value = $node->$side;
                $other = $node->{$side === 'left' ? 'right' : 'left'};
                if ($value instanceof Expr\ConstFetch && in_array(strtolower($value->name->toString()), ['true', 'false'], true)) {
                    $record('strict_literal_bool', $node, $depth, $file);
                    if ($other instanceof Expr\ArrayDimFetch) { $record('strict_array_literal_bool', $node, $depth, $file); }
                    break;
                }
            }
            if (!ninthLiteral($node->left) && !ninthLiteral($node->right)) {
                $record('strict_nonliteral_pair', $node, $depth, $file);
                $left = ninthSyntaxType($node->left, $parameters);
                $right = ninthSyntaxType($node->right, $parameters);
                if ($left === 'string' && $right === 'string') { $record('strict_string_pair_syntax', $node, $depth, $file); }
                foreach (['string', 'int', 'bool', 'float'] as $type) {
                    if (($left === $type) !== ($right === $type)) { $record('strict_one_' . $type . '_syntax', $node, $depth, $file); }
                }
            }
        }
        $condition = (($parent instanceof Node\Stmt\If_ || $parent instanceof Node\Stmt\ElseIf_
            || $parent instanceof Node\Stmt\While_ || $parent instanceof Expr\Ternary) && $parent->cond === $node)
            || $parent instanceof Expr\BooleanNot || $parent instanceof Expr\BinaryOp\BooleanAnd || $parent instanceof Expr\BinaryOp\BooleanOr;
        if ($condition && ($node instanceof Expr\Variable || $node instanceof Expr\ArrayDimFetch || $node instanceof Expr\PropertyFetch)) {
            $record('value_condition', $node, $depth, $file);
        }
        if ($node instanceof Expr\FuncCall && $node->name instanceof Node\Name) {
            $name = strtolower(ltrim($node->name->toString(), '\\'));
            $row['calls'][$name] = ($row['calls'][$name] ?? 0) + 1;
            if (in_array($name, ['floor', 'ceil', 'sqrt', 'abs', 'ord'], true)) {
                $record('call_' . $name, $node, $depth, $file);
            }
            if ($name === 'ord' && isset($node->args[0]) && $node->args[0] instanceof Node\Arg
                && $node->args[0]->value instanceof Expr\ArrayDimFetch) {
                $record('ord_dimension', $node, $depth, $file);
                if (ninthSyntaxType($node->args[0]->value->var, $parameters) === 'string') {
                    $record('ord_string_parameter_dimension', $node, $depth, $file);
                }
            }
        }
        if ($node instanceof Expr\ArrayDimFetch && ninthSyntaxType($node->var, $parameters) === 'string') {
            $record('string_parameter_dimension', $node, $depth, $file);
        }
        foreach ($node->getSubNodeNames() as $name) { $walk($node->$name, $node, $parameters, $depth, $excluded, $file); }
    };
    foreach ($entry['source_sha256'] as $file => $hash) {
        try {
            $source = file_get_contents($file);
            if (hash('sha256', $source) !== $hash) { throw new RuntimeException('Source fingerprint changed'); }
            $row['source_sha256'][$file] = $hash;
            $walk($parser->parse($source), null, [], 0, false, $entry['original_paths'][$file] ?? $file);
            ++$row['files'];
        } catch (Throwable $error) { $row['errors'][$file] = $error->getMessage(); }
    }
    arsort($row['calls']);
    $output[$label] = $row;
    echo $label, ': ', $row['files'], ' files, ', count($row['errors']), " errors\n";
}
file_put_contents($argv[2], json_encode($output, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");

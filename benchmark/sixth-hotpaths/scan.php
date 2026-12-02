<?php

// Counts are lexical upper bounds. Parameter-only subsets do not infer locals,
// property storage, native ABI or namespaced builtin fallback eligibility.
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use PhpParser\Node;
use PhpParser\Node\Expr;

if ($argc !== 3) {
    fwrite(STDERR, "Usage: php scan.php MANIFEST.json OUTPUT.json\n");
    exit(2);
}
function sixthSyntaxType(Node $node, array $parameters): ?string
{
    if ($node instanceof Node\Scalar\Int_) { return 'int'; }
    if ($node instanceof Node\Scalar\Float_) { return 'float'; }
    if ($node instanceof Node\Scalar\String_) { return 'string'; }
    if ($node instanceof Expr\Variable && is_string($node->name)) { return $parameters[$node->name] ?? null; }
    if ($node instanceof Expr\UnaryMinus || $node instanceof Expr\UnaryPlus) {
        return sixthSyntaxType($node->expr, $parameters);
    }
    return null;
}
$manifest = json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);
$parser = (new PhpParser\ParserFactory())->createForNewestSupportedVersion();
$output = [];
foreach ($manifest as $label => $entry) {
    $row = ['files' => 0, 'patterns' => [], 'examples' => [], 'source_sha256' => [], 'errors' => []];
    $record = static function (string $kind, Node $node, int $depth, string $file) use (&$row): void {
        $row['patterns'][$kind]['total'] = ($row['patterns'][$kind]['total'] ?? 0) + 1;
        $row['patterns'][$kind]['in_loop'] = ($row['patterns'][$kind]['in_loop'] ?? 0) + (int)($depth > 0);
        if (count($row['examples'][$kind] ?? []) < 6) { $row['examples'][$kind][] = $file . ':' . $node->getStartLine(); }
    };
    $walk = function ($node, array $parameters, int $depth, string $file) use (&$walk, $record): void {
        if (is_array($node)) { foreach ($node as $child) { $walk($child, $parameters, $depth, $file); } return; }
        if (!$node instanceof Node) { return; }
        if ($node instanceof Node\FunctionLike) {
            $parameters = [];
            $depth = 0;
            foreach ($node->getParams() as $parameter) {
                if (!$parameter->byRef && $parameter->var instanceof Expr\Variable && is_string($parameter->var->name)
                    && $parameter->type instanceof Node\Identifier) {
                    $parameters[$parameter->var->name] = strtolower($parameter->type->toString());
                }
            }
        }
        if ($node instanceof Node\Stmt\For_ || $node instanceof Node\Stmt\Foreach_ || $node instanceof Node\Stmt\While_ || $node instanceof Node\Stmt\Do_) { ++$depth; }
        if ($node instanceof Expr\FuncCall && $node->name instanceof Node\Name) {
            $name = strtolower(ltrim($node->name->toString(), '\\'));
            if (in_array($name, ['intdiv', 'round', 'is_finite'], true)) { $record($name, $node, $depth, $file); }
            if ($name === 'intdiv' && count($node->args) === 2 && $node->args[0] instanceof Node\Arg && $node->args[1] instanceof Node\Arg
                && !$node->args[0]->unpack && !$node->args[1]->unpack
                && sixthSyntaxType($node->args[0]->value, $parameters) === 'int'
                && sixthSyntaxType($node->args[1]->value, $parameters) === 'int') {
                $record('intdiv_int_parameters_or_literals', $node, $depth, $file);
            }
        }
        $equality = $node instanceof Expr\BinaryOp\Equal || $node instanceof Expr\BinaryOp\NotEqual;
        $order = $node instanceof Expr\BinaryOp\Smaller || $node instanceof Expr\BinaryOp\SmallerOrEqual
            || $node instanceof Expr\BinaryOp\Greater || $node instanceof Expr\BinaryOp\GreaterOrEqual;
        if ($equality || $order) {
            $left = sixthSyntaxType($node->left, $parameters);
            $right = sixthSyntaxType($node->right, $parameters);
            if ($equality) {
                $record('loose_equality', $node, $depth, $file);
                if (in_array($right, ['int', 'float'], true) && !in_array($left, ['int', 'float', 'bool'], true)) {
                    $record('loose_equality_numeric_rhs_syntax', $node, $depth, $file);
                }
                if ($node->right instanceof Node\Scalar\String_ || $node->left instanceof Node\Scalar\String_) {
                    $record('loose_equality_string_literal_syntax', $node, $depth, $file);
                }
            }
            if ($left === 'string' && $right === 'string') {
                $record($equality ? 'loose_string_parameter_or_literal_equality' : 'loose_string_parameter_or_literal_order', $node, $depth, $file);
            }
        }
        foreach ($node->getSubNodeNames() as $name) { $walk($node->{$name}, $parameters, $depth, $file); }
    };
    foreach (array_keys($entry['source_sha256']) as $file) {
        try {
            $source = file_get_contents($file);
            $row['source_sha256'][$file] = hash('sha256', $source);
            $walk($parser->parse($source), [], 0, $file);
            ++$row['files'];
        } catch (Throwable $error) { $row['errors'][$file] = $error->getMessage(); }
    }
    $output[$label] = $row;
    echo $label, ': ', json_encode($row['patterns']), ' errors=', count($row['errors']), "\n";
}
file_put_contents($argv[2], json_encode($output, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");

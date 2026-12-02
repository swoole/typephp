<?php

// Lexical counts only: neither profiles nor proof of generated C++ storage.
require dirname(__DIR__, 2) . '/vendor/autoload.php';

use PhpParser\Node;
use PhpParser\Node\Expr;

if ($argc !== 3) {
    fwrite(STDERR, "Usage: php scan.php MANIFEST.json OUTPUT.json\n");
    exit(2);
}
function seventhSyntaxType(Node $node, array $parameters, array $fields): ?string
{
    if ($node instanceof Node\Scalar\Float_ || $node instanceof Expr\Cast\Double) { return 'float'; }
    if ($node instanceof Node\Scalar\Int_ || $node instanceof Expr\Cast\Int_) { return 'int'; }
    if ($node instanceof Expr\Variable && is_string($node->name)) { return $parameters[$node->name] ?? null; }
    if ($node instanceof Expr\UnaryMinus || $node instanceof Expr\UnaryPlus) {
        return seventhSyntaxType($node->expr, $parameters, $fields);
    }
    if ($node instanceof Expr\PropertyFetch && $node->var instanceof Expr\Variable && $node->var->name === 'this'
        && $node->name instanceof Node\Identifier) {
        return $fields[$node->name->toString()]['type'] ?? null;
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
    $walk = function ($node, array $parameters, array $fields, int $depth, string $file, ?Node $parent = null) use (&$walk, $record): void {
        if (is_array($node)) { foreach ($node as $child) { $walk($child, $parameters, $fields, $depth, $file, $parent); } return; }
        if (!$node instanceof Node) { return; }
        if ($node instanceof Node\Stmt\Class_) {
            $fields = [];
            $native = ($node->flags & PhpParser\Modifiers::READONLY) !== 0;
            foreach ($node->attrGroups as $group) {
                foreach ($group->attrs as $attribute) {
                    $name = strtolower($attribute->name->toString());
                    $native = $native || $name === 'native' || str_ends_with($name, '\\native');
                }
            }
            foreach ($native ? [] : $node->getProperties() as $property) {
                if (!$property->type instanceof Node\Identifier
                    || ($property->flags & (PhpParser\Modifiers::READONLY | PhpParser\Modifiers::STATIC)) !== 0
                    || $property->hooks !== []) { continue; }
                foreach ($property->props as $field) {
                    $fields[$field->name->toString()] = ['type' => $property->type->toString(), 'default' => $field->default !== null];
                }
            }
        }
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
        $write = ($parent instanceof Expr\Assign || $parent instanceof Expr\AssignOp || $parent instanceof Expr\AssignRef
            || $parent instanceof Expr\PreInc || $parent instanceof Expr\PostInc || $parent instanceof Expr\PreDec || $parent instanceof Expr\PostDec)
            && $parent->var === $node;
        if ($node instanceof Expr\PropertyFetch && !$write && $node->var instanceof Expr\Variable && $node->var->name === 'this'
            && $node->name instanceof Node\Identifier && isset($fields[$node->name->toString()])) {
            $field = $fields[$node->name->toString()];
            $record('this_declared_read_' . $field['type'], $node, $depth, $file);
            if (!$field['default']) { $record('this_declared_read_no_default_' . $field['type'], $node, $depth, $file); }
        }
        if ($node instanceof Expr\FuncCall && $node->name instanceof Node\Name) {
            $name = strtolower(ltrim($node->name->toString(), '\\'));
            if ($name === 'min' || $name === 'max') {
                $record($name, $node, $depth, $file);
                if (count($node->args) === 2 && $node->args[0] instanceof Node\Arg && $node->args[1] instanceof Node\Arg
                    && !$node->args[0]->unpack && !$node->args[1]->unpack) {
                    $left = seventhSyntaxType($node->args[0]->value, $parameters, $fields);
                    $right = seventhSyntaxType($node->args[1]->value, $parameters, $fields);
                    if ($left === 'float' && $right === 'float') { $record('float_pair_' . $name, $node, $depth, $file); }
                    elseif ($left === 'int' && $right === 'int') { $record('integer_pair_' . $name, $node, $depth, $file); }
                    elseif (in_array($left, ['int', 'float'], true) && in_array($right, ['int', 'float'], true)) {
                        $record('mixed_numeric_pair_' . $name, $node, $depth, $file);
                    }
                }
            }
            if ($name === 'count' && count($node->args) === 1 && $node->args[0] instanceof Node\Arg
                && $node->args[0]->value instanceof Expr\PropertyFetch
                && seventhSyntaxType($node->args[0]->value, $parameters, $fields) === 'array') {
                $record('count_this_declared_array', $node, $depth, $file);
            }
        }
        foreach ($node->getSubNodeNames() as $name) { $walk($node->{$name}, $parameters, $fields, $depth, $file, $node); }
    };
    foreach (array_keys($entry['source_sha256']) as $file) {
        try {
            $source = file_get_contents($file);
            $row['source_sha256'][$file] = hash('sha256', $source);
            $walk($parser->parse($source), [], [], 0, $file);
            ++$row['files'];
        } catch (Throwable $error) { $row['errors'][$file] = $error->getMessage(); }
    }
    $output[$label] = $row;
    echo $label, ': ', $row['files'], ' files, ', count($row['errors']), " errors\n";
}
file_put_contents($argv[2], json_encode($output, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");

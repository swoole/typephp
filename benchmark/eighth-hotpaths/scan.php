<?php

// Source frequencies are syntax counts, not execution profiles or ABI proofs.
require dirname(__DIR__, 2) . '/vendor/autoload.php';
use PhpParser\Node;
use PhpParser\Node\Expr;

if ($argc !== 3) {
    fwrite(STDERR, "Usage: php scan.php MANIFEST.json OUTPUT.json\n");
    exit(2);
}
function eighthSyntaxType(Node $node, array $parameters): ?string
{
    if ($node instanceof Node\Scalar\Int_ || $node instanceof Expr\Cast\Int_) { return 'int'; }
    if ($node instanceof Node\Scalar\String_ || $node instanceof Expr\Cast\String_) { return 'string'; }
    if ($node instanceof Expr\Variable && is_string($node->name)) { return $parameters[$node->name] ?? null; }
    return null;
}
$manifest = json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);
$parser = (new PhpParser\ParserFactory())->createForNewestSupportedVersion();
$output = [];
foreach ($manifest as $label => $entry) {
    $row = ['files' => 0, 'filename_test_or_probe_files' => 0, 'patterns' => [], 'runtime_filename_patterns' => [],
        'examples' => [], 'runtime_filename_examples' => [], 'source_sha256' => [], 'errors' => []];
    $record = static function (string $kind, int $depth, string $file, Node $node) use (&$row): void {
        $test = preg_match('/(?:Check|Probe|Test)\.php$/i', basename($file)) === 1;
        foreach ($test ? ['patterns'] : ['patterns', 'runtime_filename_patterns'] as $bucket) {
            $row[$bucket][$kind]['total'] = ($row[$bucket][$kind]['total'] ?? 0) + 1;
            $row[$bucket][$kind]['in_loop'] = ($row[$bucket][$kind]['in_loop'] ?? 0) + (int)($depth > 0);
        }
        foreach ($test ? ['examples'] : ['examples', 'runtime_filename_examples'] as $bucket) {
            if (count($row[$bucket][$kind] ?? []) < 6) { $row[$bucket][$kind][] = $file . ':' . $node->getStartLine(); }
        }
    };
    $visit = function ($node, array $parameters, int $depth, bool $function, string $file, ?Node $parent = null) use (&$visit, $record): void {
        if (is_array($node)) { foreach ($node as $child) { $visit($child, $parameters, $depth, $function, $file, $parent); } return; }
        if (!$node instanceof Node) { return; }
        if ($node instanceof Node\FunctionLike) {
            $function = true;
            $depth = 0;
            $parameters = [];
            foreach ($node->getParams() as $parameter) {
                if (!$parameter->byRef && $parameter->var instanceof Expr\Variable && is_string($parameter->var->name)
                    && $parameter->type instanceof Node\Identifier) { $parameters[$parameter->var->name] = $parameter->type->toString(); }
            }
        }
        if ($node instanceof Node\Stmt\For_ || $node instanceof Node\Stmt\Foreach_ || $node instanceof Node\Stmt\While_ || $node instanceof Node\Stmt\Do_) { ++$depth; }
        if ($function && $node instanceof Expr\Array_ && $node->items === []) {
            $record('empty_literal', $depth, $file, $node);
            if ($parent instanceof Node\Stmt\Return_) { $record('empty_literal_return', $depth, $file, $node); }
            if ($parent instanceof Expr\Assign) { $record('empty_literal_assignment', $depth, $file, $node); }
        }
        if ($function && $node instanceof Expr\Assign && $node->var instanceof Expr\Variable && is_string($node->var->name)
            && $node->expr instanceof Expr\Array_) { $record('local_literal_array_assignment', $depth, $file, $node); }
        if ($node instanceof Expr\FuncCall && $node->name instanceof Node\Name) {
            $name = strtolower(ltrim($node->name->toString(), '\\'));
            if (in_array($name, ['substr', 'array_fill', 'bin2hex', 'hex2bin', 'array_merge'], true)) { $record($name, $depth, $file, $node); }
            $plain = true;
            foreach ($node->args as $arg) { $plain = $plain && $arg instanceof Node\Arg && !$arg->unpack && $arg->name === null; }
            if ($plain && $name === 'substr' && count($node->args) >= 2) {
                if (count($node->args) === 2) { $record('substr_without_length', $depth, $file, $node); }
                if (count($node->args) === 3 && eighthSyntaxType($node->args[2]->value, $parameters) === 'int') {
                    $record('substr_integer_length_syntax', $depth, $file, $node);
                }
                if (count($node->args) === 3 && $node->args[2]->value instanceof Node\Scalar\Int_ && $node->args[2]->value->value === 1) {
                    $record('substr_length_one', $depth, $file, $node);
                }
                if ($node->args[1]->value instanceof Node\Scalar\Int_ && $node->args[1]->value->value === 0) { $record('substr_offset_zero', $depth, $file, $node); }
            }
            if ($plain && $name === 'array_fill' && count($node->args) === 3) {
                $count = $node->args[1]->value;
                if ($count instanceof Node\Scalar\Int_ && $count->value <= 32) { $record('array_fill_count_literal_le_32', $depth, $file, $node); }
            }
            if ($plain && $name === 'bin2hex' && count($node->args) === 1 && eighthSyntaxType($node->args[0]->value, $parameters) === 'string') {
                $record('bin2hex_string_syntax', $depth, $file, $node);
            }
        }
        foreach ($node->getSubNodeNames() as $name) { $visit($node->{$name}, $parameters, $depth, $function, $file, $node); }
    };
    foreach (array_keys($entry['source_sha256']) as $file) {
        try {
            $source = file_get_contents($file);
            $row['source_sha256'][$file] = hash('sha256', $source);
            $visit($parser->parse($source), [], 0, false, $file);
            ++$row['files'];
            $row['filename_test_or_probe_files'] += (int)(preg_match('/(?:Check|Probe|Test)\.php$/i', basename($file)) === 1);
        } catch (Throwable $error) { $row['errors'][$file] = $error->getMessage(); }
    }
    $output[$label] = $row;
    echo $label, ': ', $row['files'], ' files; errors=', count($row['errors']), "\n";
}
file_put_contents($argv[2], json_encode($output, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");

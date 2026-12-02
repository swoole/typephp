<?php
// Syntax counts are upper bounds, not runtime profiles or C++ storage proofs.
require dirname(__DIR__, 2) . '/vendor/autoload.php';
use PhpParser\Node;
use PhpParser\Node\Expr;
use TypePhp\Analysis\ArrayCapacityAnalyzer;

$manifest = json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);
$parser = (new PhpParser\ParserFactory())->createForNewestSupportedVersion();
$analyzer = new ArrayCapacityAnalyzer();
$result = [];
foreach ($manifest as $label => $entry) {
    $row = ['files' => 0, 'all' => [], 'excluding_test_filenames' => [], 'examples' => [], 'source_sha256' => [], 'errors' => []];
    $record = static function (string $kind, string $file, Node $node) use (&$row): void {
        $row['all'][$kind] = ($row['all'][$kind] ?? 0) + 1;
        if (!preg_match('/(?:Check|Probe|Test)\.php$/i', basename($file))) {
            $row['excluding_test_filenames'][$kind] = ($row['excluding_test_filenames'][$kind] ?? 0) + 1;
            if (count($row['examples'][$kind] ?? []) < 5) { $row['examples'][$kind][] = $file . ':' . $node->getStartLine(); }
        }
    };
    $visit = function ($node, array $parameters, string $file) use (&$visit, $analyzer, $record): void {
        if (is_array($node)) {
            if ($node !== [] && reset($node) instanceof Node\Stmt) { $analyzer->annotate($node); }
            foreach ($node as $child) { $visit($child, $parameters, $file); }
            return;
        }
        if (!$node instanceof Node) { return; }
        if ($node instanceof Node\FunctionLike) {
            $parameters = [];
            foreach ($node->getParams() as $param) {
                if (!$param->byRef && $param->var instanceof Expr\Variable && $param->type instanceof Node\Identifier) {
                    $parameters[$param->var->name] = $param->type->name;
                }
            }
        }
        if ($node instanceof Expr\Array_) {
            $hint = $node->getAttribute('aotArrayCapacityHint');
            if ($hint !== null && (!isset($hint['bound']) || !is_int($hint['bound']) || ($hint['bound'] > 8 && $hint['bound'] <= 1048576))) {
                $kind = $hint['kind'];
                $record('structural_' . $kind, $file, $node);
                $strong = $kind === 'foreach' ? ($parameters[$hint['source']] ?? null) === 'array'
                    : is_int($hint['bound']) || ($parameters[$hint['bound']] ?? null) === 'int';
                if ($strong) { $record('strong_parameter_' . $kind, $file, $node); }
            }

        }
        foreach ($node->getSubNodeNames() as $field) { $visit($node->{$field}, $parameters, $file); }
    };
    foreach (array_keys($entry['source_sha256']) as $file) {
        try { $source = file_get_contents($file); $row['source_sha256'][$file] = hash('sha256', $source); $visit($parser->parse($source), [], $file); ++$row['files']; }
        catch (Throwable $error) { $row['errors'][$file] = $error->getMessage(); }
    }
    $result[$label] = $row;
    echo $label, ': ', json_encode($row['all']), ' filtered=', json_encode($row['excluding_test_filenames']), ' errors=', count($row['errors']), "\n";
}
file_put_contents($argv[2], json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");

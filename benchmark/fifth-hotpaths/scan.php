<?php
// Syntax frequencies are upper bounds, not profiles or static storage proofs.
require dirname(__DIR__, 2) . '/vendor/autoload.php';
use PhpParser\Node;
use PhpParser\Node\Expr;
$manifest = json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);
$parser = (new PhpParser\ParserFactory())->createForNewestSupportedVersion();
$out = [];
foreach ($manifest as $label => $entry) {
    $result = ['files' => 0, 'patterns' => [], 'examples' => [], 'source_sha256' => [], 'errors' => []];
    $record = function(string $kind, Node $node, int $depth, string $file) use (&$result): void {
        $row = &$result['patterns'][$kind];
        $row['total'] = ($row['total'] ?? 0) + 1;
        $row['in_loop'] = ($row['in_loop'] ?? 0) + (int)($depth > 0);
        if (count($result['examples'][$kind] ?? []) < 5) { $result['examples'][$kind][] = $file . ':' . $node->getStartLine(); }
    };
    $visit = function($node, int $depth, string $file, ?Node $parent = null, array $fields = [], bool $constructor = false) use (&$visit, $record): void {
        if (is_array($node)) { foreach ($node as $child) { $visit($child, $depth, $file, $parent, $fields, $constructor); } return; }
        if (!$node instanceof Node) { return; }
        if ($node instanceof Node\FunctionLike) { $depth = 0; }
        if ($node instanceof Node\Stmt\Class_) {
            $fields = [];
            $native = ($node->flags & PhpParser\Modifiers::READONLY) !== 0;
            foreach ($node->attrGroups as $group) {
                foreach ($group->attrs as $attribute) { $name = strtolower($attribute->name->toString()); $native = $native || $name === 'native' || str_ends_with($name, '\\native'); }
            }
            foreach ($native ? [] : $node->getProperties() as $property) {
                if (!$property->type instanceof Node\Identifier || ($property->flags & (PhpParser\Modifiers::READONLY | PhpParser\Modifiers::STATIC)) !== 0 || $property->hooks !== []) { continue; }
                $type = $property->type->toString();
                if (!in_array($type, ['int', 'float', 'bool', 'string'], true)) { continue; }
                foreach ($property->props as $field) { $fields[$field->name->toString()] = $type; }
            }
        }
        if ($node instanceof Node\Stmt\ClassMethod) { $constructor = strtolower($node->name->toString()) === '__construct'; }
        if ($node instanceof Node\Stmt\For_ || $node instanceof Node\Stmt\Foreach_ || $node instanceof Node\Stmt\While_ || $node instanceof Node\Stmt\Do_) { ++$depth; }
        if ($node instanceof Expr\Assign || $node instanceof Expr\AssignOp || $node instanceof Expr\PreInc || $node instanceof Expr\PostInc || $node instanceof Expr\PreDec || $node instanceof Expr\PostDec) {
            $target = $node->var;
            $kind = $node instanceof Expr\Assign ? 'assign' : ($node instanceof Expr\AssignOp ? 'compound' : 'incdec');
            $receiver = $target instanceof Expr\ArrayDimFetch ? 'array' : ($target instanceof Expr\PropertyFetch ? 'property' : ($target instanceof Expr\StaticPropertyFetch ? 'static_property' : 'local'));
            $record($receiver . '_' . $kind, $node, $depth, $file);
            if ($receiver === 'property' && $node instanceof Expr\Assign && $target->var instanceof Expr\Variable && $target->var->name === 'this' && $target->name instanceof Node\Identifier && isset($fields[$target->name->toString()])) {
                $fieldType = $fields[$target->name->toString()];
                $record('this_declared_scalar_write_' . $fieldType, $node, $depth, $file);
                if (!$constructor) { $record('this_declared_scalar_write_outside_constructor_' . $fieldType, $node, $depth, $file); }
            }
            if ($receiver === 'property' && $node instanceof Expr\Assign && ($node->expr instanceof Node\Scalar\Int_ || $node->expr instanceof Node\Scalar\Float_ || $node->expr instanceof Node\Scalar\String_ || $node->expr instanceof Expr\ConstFetch)) { $record('property_literal_assignment', $node, $depth, $file); }
            if ($node instanceof Expr\AssignOp\Plus) { $record($receiver . '_plus_assign', $node, $depth, $file); }
            if ($receiver === 'array' && $target->var instanceof Expr\Variable && ($kind !== 'assign')) { $record('simple_array_' . $kind, $node, $depth, $file); }
            if ($parent instanceof Node\Stmt\Expression) { $record($receiver . '_' . $kind . '_unused', $node, $depth, $file); }
        }
        if ($node instanceof Node\Scalar\InterpolatedString) {
            $record('interpolated_string', $node, $depth, $file);
            if (count($node->parts) >= 3) {
                $record('interpolated_string_three_parts', $node, $depth, $file);
                $simple = true;
                foreach ($node->parts as $part) { $simple = $simple && ($part instanceof Node\InterpolatedStringPart || $part instanceof Expr\Variable); }
                if ($simple) { $record('interpolated_string_simple_three_parts', $node, $depth, $file); }
            }
        }
        if ($node instanceof Expr\Cast\Int_ && $node->expr instanceof Expr\ArrayDimFetch) {
            $record('integer_array_read', $node, $depth, $file);
            if ($node->expr->var instanceof Expr\Variable) { $record('integer_simple_array_read', $node, $depth, $file); }
        }
        if ($node instanceof Expr\BinaryOp && ($node instanceof Expr\BinaryOp\Plus || $node instanceof Expr\BinaryOp\Minus || $node instanceof Expr\BinaryOp\Mul || $node instanceof Expr\BinaryOp\Smaller || $node instanceof Expr\BinaryOp\SmallerOrEqual || $node instanceof Expr\BinaryOp\Greater || $node instanceof Expr\BinaryOp\GreaterOrEqual || $node instanceof Expr\BinaryOp\Equal || $node instanceof Expr\BinaryOp\NotEqual)) {
            $record('numeric_arithmetic_or_comparison', $node, $depth, $file);
            if ($node->left instanceof Expr\ArrayDimFetch || $node->right instanceof Expr\ArrayDimFetch) {
                $record('numeric_array_operand', $node, $depth, $file);
                if ($node->left instanceof Node\Scalar\Int_ || $node->right instanceof Node\Scalar\Int_ || $node->left instanceof Node\Scalar\Float_ || $node->right instanceof Node\Scalar\Float_) { $record('numeric_array_literal_operand', $node, $depth, $file); }
            }
        }
        if ($node instanceof Expr\BinaryOp && !($node instanceof Expr\BinaryOp\Coalesce)) {
            foreach ([$node->left, $node->right] as $operand) {
                if ($operand instanceof Expr\ArrayDimFetch) { $record('array_read_binary_operand', $operand, $depth, $file); }
            }
        }
        if ($node instanceof Expr\Instanceof_) { $record($node->class instanceof Node\Name ? 'instanceof_named' : 'instanceof_dynamic', $node, $depth, $file); }
        if ($node instanceof Expr\FuncCall && $node->name instanceof Node\Name) {
            $name = strtolower(ltrim($node->name->toString(), '\\'));
            $record('call_' . $name, $node, $depth, $file);
        }
        if ($node instanceof Expr\MethodCall) { $record('method_call', $node, $depth, $file); }
        if ($node instanceof Expr\BinaryOp\Mod) { $record('modulo', $node, $depth, $file); }
        if ($node instanceof Expr\BinaryOp\Div) { $record('division', $node, $depth, $file); }
        foreach ($node->getSubNodeNames() as $name) { $visit($node->$name, $depth, $file, $node, $fields, $constructor); }
    };
    foreach (array_keys($entry['source_sha256']) as $file) {
        try {
            $source = file_get_contents($file);
            $result['source_sha256'][$file] = hash('sha256', $source);
            $visit($parser->parse($source), 0, $file);
            ++$result['files'];
        } catch (Throwable $error) { $result['errors'][$file] = $error->getMessage(); }
    }
    $out[$label] = $result;
    echo $label, ': ', $result['files'], ' files, ', count($result['errors']), " errors\n";
}
file_put_contents($argv[2], json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

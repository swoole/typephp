--TEST--
Cached literal arrays retain fresh nested values, keys, references, and defaults
--FILE--
<?php
function literalTemplate(): array { return ['nested' => [1, 2], 'bytes' => "a\0b", 'flags' => [true, false, null, -0.5]]; }
function literalKeys(): array { return ['1' => 'first', 1 => 'last', '01' => 'leading', 'x' => 4, 'x' => 5]; }
function dynamicLiteral(int &$calls): array { return [++$calls]; }
function defaultLiteral(array $value = ['nested' => [1, 2]]): array { $value['nested'][0] = 7; return $value; }
class LiteralDefault { public array $value = ['nested' => [1, 2]]; }
function main(): void
{
    $a = literalTemplate();
    $b = literalTemplate();
    $a['nested'][0] = 9;
    $a['extra'] = 10;
    echo json_encode([$a['nested'], $b['nested'], literalTemplate()['nested']]), "\n";
    $a['alias'] =& $a['nested'][1];
    $a['alias'] = 8;
    echo json_encode([$a['nested'], literalTemplate()['nested']]), "\n";
    echo bin2hex(literalTemplate()['bytes']), "\n";
    echo json_encode(literalTemplate()['flags']), "\n";
    echo json_encode(literalKeys()), "\n";
    $calls = 0;
    echo json_encode([dynamicLiteral($calls), dynamicLiteral($calls)]), ':', $calls, "\n";
    echo json_encode([defaultLiteral(), defaultLiteral()]), "\n";
    $first = new LiteralDefault();
    $second = new LiteralDefault();
    $first->value['nested'][0] = 9;
    echo json_encode($second->value), "\n";
}
?>
--EXPECT--
[[9,2],[1,2],[1,2]]
[[9,8],[1,2]]
610062
[true,false,null,-0.5]
{"1":"last","01":"leading","x":5}
[[1],[2]]:2
[{"nested":[7,2]},{"nested":[7,2]}]
{"nested":[1,2]}

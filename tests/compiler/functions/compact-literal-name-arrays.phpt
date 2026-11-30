--TEST--
compact expands nested literal name arrays with key overwrites and value snapshots
--FILE--
<?php
final class CompactContext
{
    public function collect(string $value): array
    {
        return compact([['this'], 'value']);
    }
}

function main(): void
{
    $a = 'alpha';
    $b = 2;
    $c = ['item' => 3];
    $result = compact(['a', ['b', [], ['c']]], 'a', [['b']]);
    echo json_encode($result), "\n";
    $a = 'changed';
    $c['item'] = 9;
    echo json_encode($result), "\n";

    echo json_encode(compact([
        'same' => 'undefinedOverwrittenName',
        'same' => ['b', ['a']],
        '0' => 'c',
        0 => 'a',
        '01' => 'c',
    ])), "\n";
    echo json_encode(compact([-2 => 'a', 'b', 0 => 'c'])), "\n";
    echo json_encode(compact([], [[]])), "\n";

    $context = new CompactContext();
    $captured = $context->collect('method');
    echo get_class($captured['this']), ':', $captured['value'], "\n";
}
?>
--EXPECT--
{"a":"alpha","b":2,"c":{"item":3}}
{"a":"alpha","b":2,"c":{"item":3}}
{"b":2,"a":"changed","c":{"item":9}}
{"a":"changed","b":2,"c":{"item":9}}
[]
CompactContext:method

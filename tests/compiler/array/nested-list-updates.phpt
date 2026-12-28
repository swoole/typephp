--TEST--
Grouped append, nested unset and selected keys preserve COW, references and evaluation order
--FILE--
<?php
declare(strict_types=1);

function changeIndex(int &$i): int
{
    return ++$i;
}

function main(): void
{
    $groups = [];
    for ($i = 0; $i < 6; $i++) {
        $groups[$i & 1]['values'][] = $i;
        $groups[$i & 1]['size'] = count($groups[0]['values']);
    }
    $copy = $groups;
    $groups[0]['values'][] = 9;
    unset($groups[0]['size'], $groups[9]['size']);
    echo json_encode($groups), "\n", json_encode($copy), "\n";

    $leaf = std::any([4]);
    $data = ['r' => ['list' => &$leaf, 'key' => 12]];
    $data['r']['list'][] = 5;
    $data['r']['key'] = 42;
    $data['r']['tmp'] = 99;
    $previous = $data;
    unset($data['r']['tmp']);
    echo json_encode($leaf), '/', $previous['r']['tmp'], "\n";
    for ($i = 0; $i < 2; $i++) {
        echo (int)isset($data['r'][($i & 1) ? 'key' : 'tmp']), '/', $data['r']['tmp'] ?? 8, "\n";
    }

    $i = 0;
    $keys = [];
    $keys[(string)($i + 1)] = changeIndex($i);
    $keys[(string)($i - 3)] = changeIndex($i);
    $groups[$i & 1]['values'][] = changeIndex($i);
    $groups[$i]['values'][] = changeIndex($i);
    echo json_encode($keys), '/', json_encode($groups), "\n";

    $items = new ArrayObject([3]);
    $objects = [['items' => $items]];
    $objects[0]['items'][] = 4;
    echo json_encode($items->getArrayCopy()), "\n";
    $row = std::any(['keep' => 3, 'gone' => 4]);
    $shared = ['ref' => &$row];
    $shared['ref']['items'][] = $row['keep'];
    unset($shared['ref']['gone']);
    echo json_encode($row), "\n";

    $full = [];
    $full[0]['a'] = [PHP_INT_MAX => 'original'];
    try {
        $full[0]['a'][] = 'extra';
    } catch (Error $error) {
        echo $full[0]['a'][PHP_INT_MAX], "\n";
    }
}
?>
--EXPECT--
[{"values":[0,2,4,9]},{"values":[1,3,5],"size":3}]
[{"values":[0,2,4],"size":3},{"values":[1,3,5],"size":3}]
[4,5]/99
0/8
1/8
{"1":1,"-2":2}/{"0":{"values":[0,2,4,9,3]},"1":{"values":[1,3,5],"size":3},"4":{"values":[4]}}
[3,4]
{"keep":3,"items":[3]}
original

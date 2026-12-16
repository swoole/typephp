--TEST--
Array builtins preserve local reference identity, copies, insertion indices and callback exceptions
--FILE--
<?php
declare(strict_types=1);

function mutateList(array $a, mixed $replacement): void {
    $saved = $a;
    $old = array_splice($a, -3, -1, $replacement);
    $size = array_unshift($a, "head", $a);
    $a[] = "after";
    echo json_encode([$saved, $old, $size, $a, current($a)]), "\n";
}

function mutateRanges(array $a): void {
    end($a);
    $before = array_splice($a, 1, 0, $a);
    $middle = array_splice($a, 2, 2);
    $after = array_splice($a, 99, null, "final");
    echo json_encode([$before, $middle, $after, $a, key($a)]), "\n";
    $all = array_splice($a, PHP_INT_MIN);
    $a[] = "restart";
    echo json_encode([$all, $a]), "\n";
}

function mutateRefs(mixed $x): void {
    $items = [&$x, 2, &$x];
    $taken = array_splice($items, 0, 2, [&$x]);
    array_unshift($items, $x);
    $x = 12;
    echo json_encode([$items, $taken]), "\n";
}

function bumpAndThrow(int &$v, int $key): void {
    $v += 10;
    if ($key === 1) {
        throw new Exception("interrupt");
    }
}

function mutateCallbacks(array $a): void {
    $copy = $a;
    try {
        array_walk($a, 'bumpAndThrow');
    } catch (Exception $e) {
        $a[] = 7;
    }
    $b = ['a','b','c','d'];
    array_multisort($a, $b);
    echo json_encode([$a, $b, $copy]), "\n";
    try {
        array_splice($a, "bad");
    } catch (TypeError $e) {
        array_unshift($a, 0);
    }
    echo json_encode($a), "\n";
}

function orderedPush(array $a): void {
    $i = 1;
    array_push($a, $i, $i++, $i, array_pop($a), $a);
    echo json_encode($a), "\n";
    array_splice($a, 0);
    $a[-3] = 1;
    $a[] = 2;
    echo json_encode($a), "\n";
}

function main(): void {
    mt_srand(321);
    $a = ['x' => 'a', 3 => 'b', 't' => 'c', 12 => 'd'];
    $saved = $a;
    $shuffled = shuffle($a);
    echo json_encode([$shuffled, $a, $saved, mt_rand()]), "\n";
    orderedPush([7, 8]);
    mutateList([], null);
    mutateList([1, 2, 3, 4], ["a" => "x", 9 => "y"]);
    mutateList([1, 2, 3, 4], false);
    mutateList([0 => 1, 2 => 2, 3 => 3], []);
    mutateList(["k" => 1, 3 => 2, "z" => 3], "s");
    mutateRanges([10, 20, 30]);
    mutateRefs(8);
    mutateCallbacks([3, 2, 1]);
}
?>
--EXPECT--
[true,["b","c","d","a"],{"x":"a","3":"b","t":"c","12":"d"},1653560719]
[7,1,1,2,8,[7]]
{"-3":1,"-2":2}
[[],[],2,["head",[],"after"],"head"]
[[1,2,3,4],[2,3],6,["head",[1,"x","y",4],1,"x","y",4,"after"],"head"]
[[1,2,3,4],[2,3],5,["head",[1,false,4],1,false,4,"after"],"head"]
[{"0":1,"2":2,"3":3},[1,2],3,["head",[3],3,"after"],"head"]
[{"k":1,"3":2,"z":3},{"k":1,"0":2},4,{"0":"head","1":{"0":"s","z":3},"2":"s","z":3,"3":"after"},"head"]
[[],[20,30],[],[10,10,20,30,"final"],0]
[[10,10,20,30,"final"],["restart"]]
[[8,12,12],[12,2]]
[[1,7,12,13],["c","d","b","a"],[3,2,1]]
[0,1,7,12,13]

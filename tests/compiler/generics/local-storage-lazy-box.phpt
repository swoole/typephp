--TEST--
Conditional Std escapes publish one resource and preserve aliases, iteration and failures
--FILE--
<?php
function resources(): int { return count(get_resources()); }
function change(std::vector<int> $v): void { $v[0] = 7; }
function clearItems(std::vector<int> $v): void { $v->clear(); }

function publish(bool $share, array $bad): void {
    $before = resources();
    $v = std::vector<int>([1, 2]);
    echo resources() - $before, ' ';
    if ($share) {
        change($v);
        $boxes = [$v, $v];
        $alias = $v->toStdVector<int>();
        echo $alias[0], ' ', resources() - $before, ' ';
        $alias[0] = 8;
        try { $v = std::vector<int>($bad); } catch (TypeError $e) { echo $v[0], ' '; }
        $v = std::vector<int>([$v[0] + 1]);
        change($v);
        echo resources() - $before, ' ', $v[0], ' ', $alias[0], ' ';
        unset($v);
        $same = $boxes[1]->toStdVector<int>();
        $same[0] = 11;
        echo $alias[0], ' ', resources() - $before, ' ';
    }
    echo resources() - $before, "\n";
}

function increment(std::vector<int> $v): int {
    $v[0] += 1;
    return $v[0];
}
function failValue(): int { throw new Exception("stop"); }
function replaceOld(bool $run): void {
    $v = std::vector<int>([4]);
    if ($run) {
        try { $v = std::vector<int>([increment($v), failValue()]); }
        catch (Exception $e) { echo $e->getMessage(), ' ', $v[0], "\n"; }
        $snapshot = ['before' => $v, 'n' => increment($v)];
        unset($v);
        $old = $snapshot['before']->toStdVector<int>();
        echo $old[0], ' ', $snapshot['n'], "\n";
    }
}

function guarded(): void {
    $v = std::vector<int>([3, 4]);
    foreach ($v as $n) {
        try { clearItems($v); } catch (Error $e) { echo "guard ", $n, "\n"; }
    }
}

function selected(bool $take): std::array<int, 2> {
    $a = std::array<int, 2>([5, 6]);
    if ($take) { return $a; }
    return std::array<int, 2>([7, 8]);
}

function missing(bool $bind, bool $publish): void {
    if ($bind) { $m = std::map<int, int>([1]); }
    if ($publish) {
        try { $boxes = [$m]; } catch (Error $e) { echo $e->getMessage(), "\n"; }
    }
}

class Holder {
    public std::vector<int> $data;
    public static std::vector<int> $shared;
}
function properties(Holder $obj, bool $save): void {
    $v = std::vector<int>([5]);
    if ($save) {
        $obj->data = $v;
        Holder::$shared = $v;
        $v[] = 9;
        echo $obj->data[1], ' ', Holder::$shared[1], "\n";
    }
}

function repeat(): void {
    for ($i = std::int(0); $i < 3; ++$i) {
        $tree = std::orderedMap<string, int>();
        $tree['id'] = $i;
        if ($i === 1) { $saved = $tree->toStdOrderedMap<string, int>(); }
    }
    echo $tree['id'], ' ', $saved['id'], "\n";
}

function main(): void {
    $before = resources();
    publish(false, [1, 'bad']);
    publish(true, [1, 'bad']);
    echo resources() - $before, "\n";
    replaceOld(true);
    guarded();
    echo selected(true)[0], ' ', selected(false)[0], "\n";
    missing(false, true);
    repeat();
    properties(new Holder(), true);
}
?>
--EXPECT--
0 0
0 7 1 8 2 7 8 11 1 1
0
stop 5
6 6
guard 3
guard 4
5 7
Uninitialized Std container $m
2 1
9 9

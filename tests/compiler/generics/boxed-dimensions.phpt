--TEST--
Boxed property and return value operations retain the receiver and evaluate it once
--FILE--
<?php
class State {
    public std::vector<int> $v;
    public static std::map<string, int> $m;
    public std::array<int, [1, 2]> $a;
}
function instance(State $s): State {
    echo "receiver\n";
    return $s;
}
function identity(std::vector<int> $v): std::vector<int> {
    echo "identity\n";
    return $v;
}
function replace(State $s): int {
    $s->v = std::vector<int>([99]);
    return 7;
}
function main(): void {
    $s = new State();
    $s->v = std::vector<int>([3]);
    $v = $s->v->toStdVector<int>();
    instance($s)->v[] = 4;
    var_dump($s->v[0], count($s->v));
    identity($v)[] = 5;
    identity($v)[1] = 6;
    foreach ($s->v as $i) { var_dump($i); }
    $s->v[] = replace($s);
    var_dump($v[3], $s->v[0]);
    State::$m = std::map<string, int>();
    State::$m['a'] = 3;
    State::$m['a'] += 2;
    var_dump(State::$m['a'], isset(State::$m['a']));
    unset(State::$m['a']);
    var_dump(isset(State::$m['a']), count(State::$m));
    $s->a = std::array<int, [1, 2]>();
    $s->a[0][1] = 8;
    var_dump($s->a[0][1]);
}
?>
--EXPECT--
receiver
int(3)
int(2)
identity
identity
int(3)
int(6)
int(5)
int(7)
int(99)
int(5)
bool(true)
bool(false)
int(0)
int(8)

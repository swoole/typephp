--TEST--
Foreach and clear respect instance and static typed array properties
--FILE--
<?php
class State {
    public std::list<int> $ids = [];
    public std::vector<int> $v;
    public static std::dict<string,int> $map = [];
}
function collect(State $s, array $vals): void {
    foreach ($vals as $s->ids[]) {}
    foreach ($vals as State::$map['k']) {}
    var_dump($s->ids[0], State::$map['k']);
    $s->ids->clear();
    State::$map->clear();
    var_dump(count($s->ids), count(State::$map));
    $s->v = std::vector<int>([5]);
    $alias = $s->v->toStdVector<int>();
    $s->v->clear();
    var_dump(count($alias));
}
function main(): void {collect(new State(), [3]);}
?>
--EXPECT--
int(3)
int(3)
int(0)
int(0)
int(0)

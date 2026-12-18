--TEST--
Container defaults on Zend and Native instance and static properties
--FILE--
<?php
class Zed {
    public std::vector<int> $v;
    public std::map<string,int> $m;
    public std::orderedMap<int,int> $o;
    public std::array<int,3> $a;
    public std::list<int> $l;
    public std::dict<string,int> $d;
    public static std::vector<int> $sv;
    public static std::map<string,int> $sm;
    public static std::orderedMap<int,int> $so;
    public static std::array<int,3> $sa;
    public static std::list<int> $sl;
    public static std::dict<string,int> $sd;
}
#[Native]
class Nat {
    public std::vector<int> $v;
    public std::map<string,int> $m;
    public std::orderedMap<int,int> $o;
    public std::array<int,3> $a;
    public std::list<int> $l;
    public std::dict<string,int> $d;
    public static std::vector<int> $sv;
    public static std::map<string,int> $sm;
    public static std::orderedMap<int,int> $so;
    public static std::array<int,3> $sa;
    public static std::list<int> $sl;
    public static std::dict<string,int> $sd;
}
class ChildStore extends Zed {
    public std::array<bigint, 2> $numbers;
    public std::list<int> $ids = [7];
}

function main(): void {
    $z = new Zed();
    $n = new Nat();
    echo count($z->v), count($z->m), count($z->o), count($z->a), count($z->l), count($z->d), "\n";
    echo count(Zed::$sv), count(Zed::$sm), count(Zed::$so), count(Zed::$sa), count(Zed::$sl), count(Zed::$sd), "\n";
    echo count($n->v), count($n->m), count($n->o), count($n->a), count($n->l), count($n->d), "\n";
    echo count(Nat::$sv), count(Nat::$sm), count(Nat::$so), count(Nat::$sa), count(Nat::$sl), count(Nat::$sd), "\n";
    var_dump(isset($z->v, $z->a, $z->d, Zed::$sm, Zed::$sl), empty($z->v), empty(Zed::$sa));
    var_dump(isset($n->v, $n->a, $n->d, Nat::$sm, Nat::$sl), empty($n->v), empty(Nat::$sa));
    $child = new ChildStore();
    var_dump($child->numbers[0]->toString(), $child->ids[0]);
    $z->v[] = 9;
    $z->l[] = 1;
    Zed::$sm['x'] = 42;
    var_dump(empty($z->v), count($child->v), count($child->l), ChildStore::$sm['x']);

    $n->m['x'] = 8;
    var_dump(empty($n->m), empty(Zed::$sm), count($z->v), count($z->l));
}
?>
--EXPECT--
000300
000300
000300
000300
bool(true)
bool(true)
bool(false)
bool(true)
bool(true)
bool(false)
string(1) "0"
int(7)
bool(false)
int(0)
int(0)
int(42)
bool(false)
bool(false)
int(1)
int(1)

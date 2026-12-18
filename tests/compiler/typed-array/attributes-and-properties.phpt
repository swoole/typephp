--TEST--
Generic properties preserve array and box storage and sparse property list writes
--FILE--
<?php
class PropertyState
{
    public std::list<int> $values = [];
    public std::dict<string, int> $counts = [];
    public std::list<string> $names = [];
    public static std::dict<int, string> $labels = [];
    public std::vector<int> $vector;
}
#[Native]
class NativePropertyState
{
    public std::list<int> $values = [];
}
function append_vector(std::vector<int> $v): void { $v[] = 5; }
function write_map(std::map<string, int> $m): void { $m['a'] = 6; }
function write_ordered(std::orderedMap<int, string> $m): void { $m[1] = 'one'; }
function copy_list(std::list<int> $a): void { $a[] = 7; }
function append_list(std::list<int> &$a): void { $a[] = 8; }
function write_dict(std::dict<string, int> &$a): void { $a['a'] = 9; }
function write_property(PropertyState $s, $key): void { $s->values[$key] = 40; }
function main(): void
{
    $v = std::vector<int>();
    append_vector($v);
    echo $v[0], "\n";
    $m = std::map<string, int>();
    write_map($m);
    echo $m['a'], "\n";
    $o = std::orderedMap<int, string>();
    write_ordered($o);
    echo $o[1], "\n";
    $a = std::list<int>();
    copy_list($a);
    append_list($a);
    echo count($a), ':', $a[0], "\n";
    $d = std::dict<string, int>();
    write_dict($d);
    echo $d['a'], "\n";
    $s = new PropertyState();
    $s->values[-5] = 10;
    $s->values[100] = 20;
    $s->values[] = 30;
    write_property($s, 200);
    echo $s->values[-5], ':', $s->values[100], ':', $s->values[101], ':', $s->values[200], "\n";
    try { write_property($s, '200'); }
    catch (TypeError $error) { echo "strict property key\n"; }
    $s->counts['123'] = 2;
    $s->names[100] = 'sparse';
    PropertyState::$labels[-3] = 'negative';
    echo $s->counts['123'], ':', $s->names[100], ':', PropertyState::$labels[-3], "\n";
    $n = new NativePropertyState();
    $n->values[-2] = 11;
    $n->values[100] = 12;
    $n->values[] = 13;
    echo $n->values[-2], ':', $n->values[100], ':', $n->values[101], "\n";
}
?>
--EXPECT--
5
6
one
1:8
9
10:20:30:40
strict property key
2:sparse:negative
11:12:13

--TEST--
Fused Native callbacks elide slot checks only for initialized local storage
--FILE--
<?php
#[Native]
class Sample {
    public int $id;
    public function __construct(int $id) {
        $this->id = $id;
    }
}

#[Native]
function invalidate(std::vector<Sample> $v): void {
    $v[1] = null;
}

function checkParameter(std::vector<Sample> $v): void {
    var_dump($v->filter(fn(Sample $r): bool => true)->first()->id);
}

function main(): void {
    $items = std::vector<Sample>();
    for ($i = 0; $i < 10000; ++$i) {
        $items->push(new Sample($i));
    }
    $hit = $items->filter(fn(Sample $r): bool => $r->id >= 10)->first();
    var_dump($hit->id);
    $filtered = $items->filter(fn(Sample $r): bool => $r->id < 8);
    $last = $filtered->slice(-2)[1];
    var_dump($last->id);
    $sum = 0;
    foreach ($items->filter(fn(Sample $r): bool => $r->id < 5) as $item) {
        $sum += $item->id;
    }
    var_dump($sum);
    var_dump(count($items->map(fn(Sample $r): int => $r->id)));
    $hit->id = 20;
    var_dump($items[10] === $hit, $items[10]->id);

    $v = std::vector<Sample>();
    $v[] = new Sample(1);
    $v[] = new Sample(2);
    var_dump($v->map(fn(Sample $r): int => $r->id)->first());
    invalidate($v);
    try {
        var_dump($v->map(fn(Sample $r): int => $r->id)->first());
    } catch (Error $e) { echo "escaped\n"; }
    try {
        checkParameter($v);
    } catch (Error $e) { echo "parameter\n"; }

    $array = std::array<Sample, 2>();
    $array[0] = new Sample(3);
    $array[0] = new Sample(4);
    try {
        var_dump($array->filter(fn(Sample $r): bool => true)->first()->id);
    } catch (Error $e) { echo "duplicate index\n"; }
    try {
        $array[1] = new Sample($array->map(fn(Sample $r): int => $r->id)->first());
    } catch (Error $e) { echo "rhs before write\n"; }
    $array[1] = new Sample(5);
    var_dump($array->map(fn(Sample $r): int => $r->id)->last());
    $array[1] = null;
    try {
        var_dump($array->map(fn(Sample $r): int => $r->id)->slice(0, 0)->count());
    } catch (Error $e) { echo "later null\n"; }

    $sized = std::vector<Sample>(2);
    $sized->fill(new Sample(6));
    var_dump($sized->filter(fn(Sample $r): bool => true)->first()->id);
    $sized->resize(3);
    try {
        var_dump($sized->map(fn(Sample $r): int => $r->id)->first());
    } catch (Error $e) { echo "resized\n"; }

    $map = std::map<string, Sample>();
    $map['a'] = new Sample(7);
    $map['b'] = new Sample(8);
    var_dump($map->filter(fn(Sample $r): bool => $r->id > 0)->keyExists('a'));
    $map['b'] = null;
    try {
        var_dump($map->filter(fn(Sample $r): bool => true)->keyExists('a'));
    } catch (Error $e) { echo "other key\n"; }

    $tree = std::orderedMap<int, Sample>();
    $tree[2] = new Sample(8);
    $tree[1] = new Sample(7);
    var_dump($tree->values()->map(fn(Sample $r): int => $r->id)->first());

    $loop = std::vector<Sample>();
    $loop->push(new Sample(9));
    $loop->push(new Sample(10));
    for ($k = 0; $k < 2; ++$k) {
        try {
            var_dump($loop->map(fn(Sample $r): int => $r->id)->first());
        } catch (Error $e) { echo "loop back edge\n"; }
        $loop[1] = null;
    }
    $empty = std::vector<Sample>();
    try {
        $missing = $empty->filter(fn(Sample $r): bool => true)->first();
    } catch (UnderflowException $e) { echo "empty\n"; }
}
?>
--EXPECT--
int(10)
int(7)
int(10)
int(10000)
bool(true)
int(20)
int(1)
escaped
parameter
duplicate index
rhs before write
int(5)
later null
int(6)
resized
bool(true)
other key
int(7)
int(9)
loop back edge
empty

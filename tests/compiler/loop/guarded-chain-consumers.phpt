--TEST--
Getter chains, static arrays, nested constants and lazy defaults keep PHP evaluation semantics
--FILE--
<?php
class ChainLeaf {
    public int $v = 2;
    public array $data = ['k' => 4, 's' => '0'];
    public function number(): int { return $this->v; }
}
class ChainOwner {
    public ?ChainLeaf $child = null;
    public static array $history = [];
    public const CONFIG = ['a' => ['b' => 123], 'c' => ['b' => '05']];
    public function leaf(): ?ChainLeaf { return $this->child; }
}
class ChainSubclass extends ChainOwner {
    public function leaf(): ?ChainLeaf {
        echo "called\n";
        return null;
    }
}
function collectValues(ChainOwner $owner): void
{
    $sum = 0;
    for ($i = 0; $i < 2; $i++) {
        $k = $i ? 'missing' : 'k';
        $sum += $owner->leaf()?->data[$k] ?? 7;
        $sum += $owner->leaf()?->number() ?? 8;
        $sum += match ($owner?->child?->v ?? -1) {
            -1 => 1,
            2 => 4,
            default => 8,
        };
    }
    echo $sum, "\n";
}
function main(): void
{
    $owner = new ChainOwner();
    collectValues($owner);
    $owner->child = new ChainLeaf();
    collectValues($owner);
    $sub = new ChainSubclass();
    $sub->child = new ChainLeaf();
    collectValues($sub);
    $leaf = new ChainLeaf();
    $a = ['a' => 0, 'b' => 6, 'c' => '0'];
    $b = ['v' => 3];
    $sum = 0;
    $old = ChainOwner::$history;
    for ($i = 0; $i < 4; ++$i) {
        $key = ['a', 'b', 'c', 'd'][$i];
        $section = ($i & 1) ? 'a' : 'c';
        $name = ($i & 2) ? 'missing' : 'b';
        $sum += strlen((string)(ChainOwner::CONFIG[$section][$name] ?? 10));
        $sum += ($a[$key] ?? null) ?: ($b['v'] ?? null) ?: 5;
        $k = $i ? 's' : 'k';
        $sum += empty($leaf->data[$k] ?? null) ? 10 : 1;
        $sum += count($leaf->data ?? []);
        ChainOwner::$history[] = $i & 3;
        $sum += count(ChainOwner::$history ?? []) + ($i & 1);
    }
    echo json_encode([$sum, $old, ChainOwner::$history]), "\n";
}
?>
--EXPECT--
32
23
called
called
called
called
38
[75,[],[0,1,2,3]]

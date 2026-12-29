--TEST--
Loop property probes preserve getter dispatch, null branches, reference rebinding and column fallback
--FILE--
<?php
class ProjectionChild {
    public int $n = 3;
}
class ProjectionHolder {
    public ?ProjectionChild $child = null;
    public ?int $other = null;
    public array $values = [1, 2, 3];
    public array $data = ['a' => 0, 'b' => 5];
    public static array $cache = ['x' => 0];
    public function getChild(): ?ProjectionChild {
        return $this->child;
    }
}
class ProjectionOverride extends ProjectionHolder {
    public function getChild(): ?ProjectionChild {
        echo "override\n";
        return null;
    }
}
class ProjectionMagic {
    public function __isset(string $key): bool {
        echo "isset:", $key, "\n";
        return true;
    }
    public function __get(string $key): int {
        echo "get:", $key, "\n";
        return 9;
    }
}
function readChild(ProjectionHolder $o): int {
    $sum = 0;
    for ($i = 0; $i < 2; ++$i) {
        $sum += $o->getChild()?->n ?? 7;
    }
    return $sum;
}
function main(): void {
    $o = new ProjectionHolder();
    echo readChild($o), "\n";
    $o->child = new ProjectionChild();
    echo readChild($o), "\n";
    $sub = new ProjectionOverride();
    $sub->child = new ProjectionChild();
    echo readChild($sub), "\n";
    $snapshot = $o->values;
    $sum = 0;
    for ($i = 0; $i < 4; ++$i) {
        $key = ($i & 1) ? 'b' : 'missing';
        $sum += count($o->data ?? []) + ($o->values[0] = $i & 7);
        $sum += ($o->data[$key] ?? 0) ?: 11;
        $o->child->n ??= 10;
        $o->child->n = ($i & 1) ? $i : 0;
        $sum += $o->child?->n ?: ($o->other ?? 7);
        ProjectionHolder::$cache[$key] ??= $i & 3;
        $sum += ProjectionHolder::$cache[$key];
    }
    echo json_encode([$sum, $snapshot, $o->values, ProjectionHolder::$cache]), "\n";
    $shared = $o->values;
    for ($i = 0; $i < 4; ++$i) {
        $ref =& $o->values;
        $k = $i & 1;
        $ref[$k] = $i & 7;
        $sum += $ref[$k];
        unset($ref);
        if ($i == 1) {
            $o = new ProjectionHolder();
        }
    }
    echo json_encode([$sum, $shared, $o->values]), "\n";
    $rows = [new ProjectionChild(), new ProjectionChild()];
    for ($i = 0; $i < 2; ++$i) {
        $col = array_column($rows, 'n');
        echo json_encode($col), "\n";
        $rows[1] = new ProjectionMagic();
    }
}
?>
--EXPECT--
14
6
override
override
14
[66,[1,2,3],[3,2,3],{"x":0,"missing":0,"b":1}]
[72,[3,2,3],[2,3,3]]
[3,3]
isset:n
get:n
[3,9]

--TEST--
Strict comparisons, nullsafe calls, Elvis and string searches keep dynamic PHP semantics
--FILE--
<?php
const PICKS = ['1' => 0, 'b' => 5];
class SelectionLeaf {
    public array $data = ['value' => '20'];
    public function amount(): int {
        return (int)($this->data['value'] ?? 9);
    }
    public function detach(SelectionRoot $root): int {
        $root->child = null;
        return $this->amount();
    }
}
class SelectionRoot {
    public ?SelectionLeaf $child = null;
}
function chooseNumber(int $i): ?int {
    return ($i & 1) ? null : ($i & 15);
}
function main(): void {
    $root = new SelectionRoot();
    $first = [1 => 0, 'b' => null, 'c' => '3'];
    $second = ['b' => 4];
    $needles = ['x', '', '0'];
    $text = 'ax0';
    $sum = 0;
    for ($i = 0; $i < 3; $i++) {
        $key = $i === 0 ? '1' : ($i === 1 ? 'b' : 'c');
        $sum += $root?->child?->amount() ?? 7;
        $x = chooseNumber($i);
        $sum += $x === null ? 11 : $x;
        $sum += $first[$key] ?: 6;
        $sum += $first[$key] ?? $second[$key] ?? 100;
        $sum += isset(PICKS[$key]) ? PICKS[$key] : 8;
        $sum += strpos($text, $needles[$i]) !== false ? 1 : 0;
        $target = $i + 1;
        if ($first[$key] === $target) {
            echo "unexpected\n";
        }
        echo $sum, "\n";
        $root->child = new SelectionLeaf();
    }
    for ($i = 0; $i < 2; $i++) {
        $result = $root?->child?->detach($root) ?? 7;
        echo $result, "\n";
    }
}
?>
--EXPECT--
14
61
98
20
7

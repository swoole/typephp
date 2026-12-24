--TEST--
Direct integer magic writes preserve recursion, exceptions, and declared array lookups
--FILE--
<?php
class MagicNumbers {
    private array $data = ['0' => 7, 'missing' => null];
    public function __get(string $key): int { return $this->data[$key] ?? -1; }
    public function __set(string $key, int $value): void {
        if ($value < 0) { throw new Exception('negative'); }
        $this->data[$key] = $value;
    }
    public function has(string $key): bool { return isset($this->data[$key]); }
}
#[AllowDynamicProperties]
class OnceOnly {
    public int $calls = 0;
    public function __set(string $key, mixed $value): void {
        ++$this->calls;
        $this->{$key} = $value;
    }
}
function main(): void {
    $box = new MagicNumbers();
    $once = new OnceOnly();
    for ($i = 0; $i < 4; ++$i) {
        $box->number = $i & 1;
        echo $box->number, '/', $box->missing, '/', $box->{'0'}, "\n";
        $once->number = $i;
    }
    var_dump($box->has('number'), $box->has('missing'), $once->calls, $once->number);
    try { $box->number = -1; } catch (Exception $e) { echo $e->getMessage(), "\n"; }
    $box->number = 42;
    var_dump($box->number);
}
?>
--EXPECT--
0/-1/7
1/-1/7
0/-1/7
1/-1/7
bool(true)
bool(false)
int(1)
int(3)
negative
int(42)

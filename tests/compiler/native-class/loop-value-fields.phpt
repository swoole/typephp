--TEST--
Native loop slots own independent array and string fields and unwind on constructor failure
--FILE--
<?php
#[Native]
class LoopBuffer {
    public array $values = [];
}
#[Native]
class LoopLabel {
    public string $name = '';
    public function __construct(string $name) {
        $this->name = $name;
        if ($name === '') {
            throw new RuntimeException('empty');
        }
    }
}
function main(): void {
    $sum = 0;
    for ($i = 0; $i < 4; $i++) {
        $buffer = new LoopBuffer();
        $buffer->values[] = $i;
        $buffer->values['delta'] = 2;
        $sum += $buffer->values[0];
        $sum += $buffer->values['delta'];
    }
    echo $sum, "\n";
    foreach (["a\0b", '', 'done'] as $word) {
        try {
            $label = new LoopLabel($word);
            echo strlen($label->name), "\n";
        } catch (RuntimeException $e) {
            echo $e->getMessage(), "\n";
        }
    }
    $a = new LoopBuffer();
    $b = clone $a;
    $b->values[] = 1;
    echo count($a->values), '/', count($b->values), "\n";
}
?>
--EXPECT--
14
3
empty
4
0/1

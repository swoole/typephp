--TEST--
Mixed property probes keep per-site names, caller scope, uninitialized values and magic calls
--FILE--
<?php
final class ProbeDeclared {
    public function __construct(public mixed $value) {}
}
final class ProbePrivate {
    private int $value = 13;
    public function lookup(mixed $row): void {
        echo (int)isset($row->value), (int)empty($row->value), ':', $row->value ?? -1, "\n";
    }
}
final class ProbeMagic {
    public function __construct(public int $mode) {}
    public function __isset(string $name): bool {
        echo "I";
        return $this->mode !== 0;
    }
    public function __get(string $name): mixed {
        echo "G";
        if ($this->mode === 2) { throw new Exception('stop'); }
        return '15';
    }
}
function main(): void {
    $unset = new ProbeDeclared(9);
    unset($unset->value);
    $private = new ProbePrivate();
    $private->lookup($private);
    $rows = [new ProbeDeclared(2), new ProbeDeclared(null), new ProbeDeclared('0'), $private,
        $unset, null, 7, (object)['value'=>8], new ProbeMagic(0), new ProbeMagic(1),
        new ProbeMagic(2), new ProbeDeclared(7)];
    foreach ($rows as $row) {
        try {
            echo (int)isset($row->value), (int)empty($row->value), ':';
            echo $row->value ?? 'none', ':', (int)($row->value ?? -1), "\n";
        } catch (Exception $error) { echo "caught\n"; }
    }
}
?>
--EXPECT--
10:13
10:2:2
01:none:-1
11:0:0
01:none:-1
01:none:-1
01:none:-1
01:none:-1
10:8:8
I0I1:Inone:I-1
I1IG0:IG15:IG15
I1IGcaught
10:7:7

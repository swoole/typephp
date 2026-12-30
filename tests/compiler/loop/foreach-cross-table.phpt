--TEST--
Cross-table foreach lookups preserve keys, empty inputs and mixed values
--FILE--
<?php
class LookupGroup {
    public array $rows = [];
    public array $names = [];
    public ?LookupGroup $child = null;
}
function main(): void {
    $o = new LookupGroup();
    $o->child = new LookupGroup();
    $o->rows = ['p' => [2 => 5, 'a' => 9], 'q' => [2 => 7]];
    $o->child->rows = ['q' => ['n' => 4]];
    $o->names = [2 => 1, 's' => 5, -4 => 10];
    $o->child->names = ['s' => "z\0", -4 => -12];
    $sum = 0;
    for ($i = 0; $i < 3; ++$i) {
        foreach ($o->rows as $g => $row) {
            $sum += $o->child->rows[$g]['n'] ?? 3;
        }
        foreach ($o->names as $k => $v) {
            $sum += strlen((string)($o->child->names[$k] ?? 'no'));
        }
        foreach ($o->rows['p'] as $a => $b) {
            $sum += $o->rows['q'][$a] ?? 8;
        }
        foreach (array_keys($o->names ?? []) as $key) {
            $sum += $o->names[$key] ?? 7;
        }
        echo json_encode([$sum, $g, $row, $k, $v, $a, $b, $key]), "\n";
        if ($i === 0) {
            $o->child->names['s'] = false;
            $o->child->rows['q']['n'] = '14';
            $o->rows['q']['a'] = '5';
        } else {
            $o->rows = ['p' => [], 'q' => []];
            $o->names = [];
        }
    }
}
?>
--EXPECT--
[45,"q",{"2":7},-4,10,"a",9,-4]
[95,"q",{"2":7,"a":"5"},-4,10,"a",9,-4]
[112,"q",[],-4,10,"a",9,-4]

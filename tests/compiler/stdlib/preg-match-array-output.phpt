--TEST--
preg_match writes a fixed array on misses and hits, preserving old snapshots and aliases
--FILE--
<?php
class MatchMarker {
    public function __destruct() { echo "released\n"; }
}
function main(): void {
    $matches = [];
    for ($i = 0; $i < 3; ++$i) {
        $old = $matches;
        $ok = preg_match('/^id([0-9]+)$/', 'id' . $i, $matches);
        echo json_encode([$ok, $old, $matches]), "\n";
    }
    $matches = [new MatchMarker()];
    $subject = 'miss';
    var_dump(preg_match('/^id([0-9]+)$/', $subject, $matches));
    echo json_encode($matches), "\n";
    $n = std::any(9);
    $matches = [&$n];
    $subject = 'id4';
    var_dump(preg_match('/^id([0-9]+)$/', $subject, $matches));
    echo json_encode([$n, $matches]), "\n";
    for ($i = 0; $i < 2; ++$i) {
        if (preg_match('/^id(?<id>[0-9]+)$/', $subject, $matches) === 1) {
            echo json_encode($matches), "\n";
        }
    }
}
?>
--EXPECT--
[1,[],["id0","0"]]
[1,["id0","0"],["id1","1"]]
[1,["id1","1"],["id2","2"]]
released
int(0)
[]
int(1)
[9,["id4","4"]]
{"0":"id4","id":"4","1":"4"}
{"0":"id4","id":"4","1":"4"}

--TEST--
Loop merges preserve input snapshots, key normalization and reference behavior
--FILE--
<?php
declare(strict_types=1);

class ChunkSource
{
    public int $calls = 0;

    public function chunk(int $i): array
    {
        ++$this->calls;
        return [$i, $i + 1];
    }
}

function collectChunks(array $groups): array
{
    $out = [];
    foreach ($groups as $part) {
        $out = array_merge($out, $part);
    }
    return $out;
}

function changeTarget(array &$out): array
{
    $out[] = 'changed';
    return [3];
}

function checkChunkReference(mixed $v): void
{
    $result = collectChunks([[1], [2], [3], [&$v], [4]]);
    $v = 9;
    echo json_encode($result), "\n";
}

function main(): void
{
    $source = new ChunkSource();
    $out = [];
    for ($i = 0; $i < 4; ++$i) {
        $out = array_merge($out, $source->chunk($i));
    }
    echo json_encode([$source->calls, $out]), "\n";

    $first = [1, 2];
    echo json_encode(collectChunks([$first, [3], [4], [], [5]])), "\n";
    echo json_encode($first), "\n";
    echo json_encode(collectChunks([[], [3 => 11], [-2 => 22], ['x' => 1], ['x' => 4, '08' => 8]])), "\n";
    checkChunkReference(7);

    $out = [1];
    for ($i = 0; $i < 2; ++$i) {
        $out = array_merge($out, changeTarget($out));
    }
    echo json_encode($out), "\n";
    try {
        collectChunks([[1], [2], [3], false]);
    } catch (TypeError $e) {
        echo "type error\n";
    }

    foreach ([[[1], [2], [3]], [[4], [], [5]]] as $groups) {
        $part = [];
        foreach ($groups as $chunk) {
            $part = array_merge($part, $chunk);
        }
        echo json_encode($part), "\n";
    }
}
?>
--EXPECT--
[4,[0,1,1,2,2,3,3,4]]
[1,2,3,4,5]
[1,2]
{"0":11,"1":22,"x":4,"08":8}
[1,2,3,9,4]
[1,3,3]
type error
[1,2,3]
[4,5]

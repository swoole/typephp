--TEST--
Proven String concatenation preserves binary bytes, ordered snapshots and property reads
--FILE--
<?php
function changeConcatWord(string &$word): string { $word = 'new'; return 'tail'; }
function joinConcatWords(string $left, string $right): string { return $left . ':' . $right; }
class ConcatReadBox {
    public int $reads = 0;
    public string $word { get { ++$this->reads; return 'boxed'; } }
}
function joinConcatProperty(ConcatReadBox $box, string $right): string { return $box->word . ':' . $right; }
final class ConcatPathRoot {
    public function path(): string { return "root\0dir"; }
}
final class ConcatPathBuilder {
    private ConcatPathRoot $root;
    public function __construct(ConcatPathRoot $root) { $this->root = $root; }
    public function file(string $name): string { return $this->root->path() . '/' . $name . '.php'; }
}
function main(): void {
    $left = "a\0b";
    $joined = joinConcatWords($left, 'tail');
    $left = 'changed';
    echo bin2hex($joined), "\n";
    $word = 'old';
    $joined = $word . ':' . changeConcatWord($word);
    echo $joined, '/', $word, "\n";
    $word = 'old';
    $joined = $word . changeConcatWord($word);
    echo $joined, '/', $word, "\n";
    $box = new ConcatReadBox();
    echo joinConcatProperty($box, 'value'), '/', $box->reads, "\n";
    $builder = new ConcatPathBuilder(new ConcatPathRoot());
    echo bin2hex($builder->file('item')), "\n";
}
?>
--EXPECT--
6100623a7461696c
old:tail/new
newtail/new
boxed:value/1
726f6f74006469722f6974656d2e706870

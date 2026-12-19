--TEST--
Arrow function returning a property assignment keeps the enclosing $this binding
--FILE--
<?php
class ArrowThisHolder
{
    public int $value = 0;

    public function assignInferred(int $v): int
    {
        $setter = fn(int $v) => $this->value = $v;
        return $setter($v);
    }

    public function assignDeclared(int $v): int
    {
        $setter = fn(int $v): int => $this->value = $v;
        return $setter($v);
    }
}

function main(): void
{
    $holder = new ArrowThisHolder();
    var_dump($holder->assignInferred(7));
    var_dump($holder->value);
    var_dump($holder->assignDeclared(11));
    var_dump($holder->value);
}
?>
--EXPECT--
int(7)
int(7)
int(11)
int(11)

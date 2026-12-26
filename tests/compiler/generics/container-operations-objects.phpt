--TEST--
Vector resize and map values keep Zend objects alive, typed PHP arrays retain their own keys and values
--FILE--
<?php
final class Item {
    public int $value = 1;
}
function main(): void {
    $a = new Item();
    $b = new Item();
    $v = std::vector<Item>();
    $v->push($a);
    $v->insert(0, $b);
    $v->insert(0, $v[1]);
    var_dump($v->first() === $a, $v->last() === $a);
    $v->resize(1);
    $v->fill($b);
    var_dump($v->count(), $v->first() === $b);
    $table = std::map<string, Item>();
    $table->insert('a', $v->first());
    $items = $table->values();
    $table->remove('a');
    $v->resize(0);
    $items->first()->value = 7;
    var_dump($b->value);
    $str = std::vector<string>();
    $str->push('a');
    $str->resize(3);
    $str->fill($str[0]);
    var_dump($str->last());
    $data = std::dict<string,int>(['one' => 1]);
    $keys = $data->keys();
    $values = $data->values();
    var_dump(is_array($keys), is_array($values), $keys[0], $values[0]);
}
?>
--EXPECT--
bool(true)
bool(true)
int(1)
bool(true)
int(7)
string(1) "a"
bool(true)
bool(true)
string(3) "one"
int(1)

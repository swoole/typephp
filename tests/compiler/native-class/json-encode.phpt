--TEST--
Native jsonEncode shares typed object encoders with Std containers
--FILE--
<?php
#[Native]
class Item {
    public int $id = 1;
    public std::vector<Item> $children;
    private int $hidden = 99;

    public function render(): string {
        return $this->jsonEncode();
    }
}

#[Native]
class Envelope {
    public ?Item $item;
}

#[Native]
class Custom {
    public function jsonEncode(int $value): int {
        return $value + 1;
    }
}

function makeItem(): Item {
    echo "make\n";
    return new Item();
}

function flags(): int {
    echo "flags\n";
    return JSON_FORCE_OBJECT;
}

function main(): void {
    $root = new Item();
    $leaf = new Item();
    $leaf->id = 2;
    $root->children[] = $leaf;
    $envelope = new Envelope();
    echo $envelope->jsonEncode(), "\n";
    $envelope->item = $leaf;
    echo $envelope->jsonEncode(), "\n";
    echo $root->render(), "\n";
    echo $root->children[0]->jsonEncode(), "\n";
    var_dump($root->children->jsonEncode() === '[' . $leaf->jsonEncode() . ']');
    echo makeItem()->jsonEncode(flags(), 8), "\n";
    try { $root->jsonEncode(JSON_THROW_ON_ERROR, 1); } catch (JsonException $e) { echo $e->getCode(), "\n"; }
    $leaf->children[] = $root;
    try { $root->jsonEncode(JSON_THROW_ON_ERROR); } catch (JsonException $e) { echo $e->getCode(), "\n"; }
    echo $root->jsonEncode(JSON_PARTIAL_OUTPUT_ON_ERROR), "\n";
    echo json_last_error(), "\n";
    $root = null;
    var_dump($root?->jsonEncode(flags()));
    try { $root->jsonEncode(flags()); } catch (Error $e) { echo "null receiver\n"; }
    $custom = new Custom();
    var_dump($custom->jsonEncode(41));
}
?>
--EXPECT--
{"item":null}
{"item":{"id":2,"children":[]}}
{"id":1,"children":[{"id":2,"children":[]}]}
{"id":2,"children":[]}
bool(true)
make
flags
{"id":1,"children":{}}
1
6
{"id":1,"children":[{"id":2,"children":[null]}]}
6
NULL
null receiver
int(42)

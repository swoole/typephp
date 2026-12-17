--TEST--
Generic conversion methods resolve class aliases and support typed array access after conversion
--FILE--
<?php
namespace Model {
    class Entry {
        public int $id = 42;
    }
}

namespace Example {
    use Model\Entry as Item;

    class Type {
        public const Int = 7;
    }

    function read(array $data): void
    {
        $items = $data['box']->toStdVector<Item>();
        var_dump($items[0]->id, $data['rows']->toStdList<Item>()[0]->id);
        var_dump($data['index']->toStdDict<string, \Model\Entry>()['key']->id, Type::Int);
    }
}

namespace {
    function main(): void
    {
        $entry = new Model\Entry();
        $items = std::vector<Model\Entry>([$entry]);
        Example\read(['box' => $items, 'rows' => [$entry], 'index' => ['key' => $entry]]);
    }
}
?>
--EXPECT--
int(42)
int(42)
int(42)
int(7)

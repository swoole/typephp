--TEST--
Native instance containers trace reachable entries without rooting unreachable cycles
--FILE--
<?php
#[Native]
class Element
{
    public int $id;
    public std::vector<Element> $links;

    public function linkSelf(): void
    {
        $this->links[] = $this;
    }

    public function __destruct()
    {
        global $freed;
        $freed += $this->id;
    }
}

#[Native]
class ParentGraph
{
    protected std::map<string, Element> $nodes;

    public function add(): void
    {
        $this->nodes['root'] = node(1);
    }
    public function root(): Element
    {
        return $this->nodes['root'];
    }
}

#[Native]
class Graph extends ParentGraph
{
    public std::orderedMap<int, Element> $ordered;
    public std::array<Element, [2, 2]> $grid;
}

#[Native]
class Temporary
{
    public function __destruct() {}
}

function node(int $id): Element
{
    $entry = new Element();
    $entry->id = $id;
    return $entry;
}

function build(): Graph
{
    $graph = new Graph();
    $graph->add();
    $graph->root()->links[] = node(2);
    $graph->ordered[7] = node(4);
    $graph->grid[1][1] = node(8);
    $cycle = node(16);
    $cycle->linkSelf();
    return $graph;
}

function collect(): void
{
    for ($i = 0; $i < 1100000; $i++) {
        $tmp = new Temporary();
    }
}

function exercise(): void
{
    global $freed;
    $graph = build();
    collect();
    var_dump($freed, $graph->root()->links[0]->id, $graph->ordered[7]->id, $graph->grid[1][1]->id);
}

function main(): void
{
    global $freed;
    $freed = 0;
    exercise();
    collect();
    var_dump($freed);
}
?>
--EXPECT--
int(16)
int(2)
int(4)
int(8)
int(31)

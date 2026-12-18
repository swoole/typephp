--TEST--
Native fields preserve Zend callback types, copy ordinary containers and guard iteration through aliases
--FILE--
<?php
class Callback
{
    public std::func<(int): int> $fn;
}

#[Native]
class Handlers
{
    public std::map<int, Callback> $map;
    public std::vector<Handlers> $links;
    public std::vector<int> $ids;

    public function link(): void
    {
        $this->links[] = $this;
        var_dump(isset($this->links), empty($this->map));
    }
}

function resetLinks(std::vector<Handlers> $links): void
{
    $links->clear();
}

function main(): void
{
    $s = new Handlers();
    $s->link();
    $handler = new Callback();
    $handler->fn = fn(int $x): int => $x + 10;
    $s->map[1] = $handler;
    var_dump(($s->map[1]->fn)(7));
    $s->ids[] = 1;
    $copy = std::vector<int>($s->ids);
    $copy[] = 2;
    var_dump(count($s->ids), count($copy));
    foreach ($s->links as $original) {
        try {
            resetLinks($original->links);
        } catch (Error $e) {
            echo "blocked\n";
        }
    }
    resetLinks($s->links);
    var_dump(count($s->links));
}
?>
--EXPECT--
bool(true)
bool(true)
int(17)
int(1)
int(2)
blocked
int(0)

--TEST--
Loop class queries preserve trait aliases, visibility, method case and autoload misses
--FILE--
<?php
trait FirstPart { public function run(): void {} }
trait SecondPart {}
class BaseParts {
    use FirstPart;
    private function hidden(): void {}
}
class MoreParts extends BaseParts {
    use FirstPart, SecondPart;
    public function extra(): void {}
}
class MagicParts {
    public function __call(string $name, array $args): mixed { return null; }
}
function main(): void {
    class_alias(MoreParts::class, 'AliasParts');
    $object = new BaseParts();
    $magic = new MagicParts();
    for ($i = 0; $i < 4; ++$i) {
        $class = ($i === 0 || $i === 3) ? BaseParts::class : ($i === 1 ? MoreParts::class : 'AliasParts');
        echo count(class_uses($class)), ' ', method_exists($class, 'RUN') ? 1 : 0, ' ',
            method_exists($class, 'hidden') ? 1 : 0, "\n";
    }
    for ($i = 0; $i < 2; ++$i) {
        $method = $i ? 'absent' : 'run';
        echo is_callable([$object, $method]) ? 1 : 0, ' ', is_callable([$magic, $method]) ? 1 : 0, "\n";
    }
    spl_autoload_register(static function (string $name): void {
        echo "autoload ", $name, "\n";
    });
    for ($i = 0; $i < 2; ++$i) {
        var_dump(method_exists('MissingParts', 'run'));
    }
}
?>
--EXPECT--
1 1 1
2 1 0
2 1 0
1 1 1
1 1
0 1
autoload MissingParts
bool(false)
autoload MissingParts
bool(false)

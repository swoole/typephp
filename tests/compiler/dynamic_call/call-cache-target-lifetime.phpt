--TEST--
Dynamic calls bind the original receiver, method and callback before evaluating arguments
--FILE--
<?php

class CacheBase
{
    public function __construct(public string $id) {}
    public function run(int $x): string { return $this->id . ':run:' . $x; }
    public function read(int $x): string { return $this->id . ':read:' . $x; }
    private function hidden(): string { return $this->id . ':private'; }

    public function scopedCalls(array $names): void
    {
        foreach ($names as $method) {
            echo $this->$method(), "\n";
        }
    }

    public function label(): string { return $this->id . ':label'; }
    public function __call(string $method, array $args): string { return $this->id . ':magic:' . $method; }
}

class CacheChild extends CacheBase
{
    public function hidden(): string { return $this->id . ':public'; }
    public function run(int $x): string { return $this->id . ':override:' . $x; }
}

function changeTarget(mixed &$receiver, mixed &$method): int
{
    $receiver = new CacheChild('new');
    $method = 'read';
    return 7;
}

function captureTarget(mixed $receiver, mixed $method): string
{
    return $receiver->$method(changeTarget($receiver, $method));
}

function captureFixed(mixed $receiver, mixed $method): string
{
    return $receiver->run(changeTarget($receiver, $method));
}

function replaceCallback(mixed &$cb): int
{
    $cb = [new CacheChild('new'), 'read'];
    return 8;
}

function invokeCallback(mixed $cb): string
{
    return $cb(replaceCallback($cb));
}

function invokeWithExpression(mixed $cb): string
{
    return $cb(1 + (replaceCallback($cb) & 255));
}

function invokeAndReplace(mixed &$cb, int $index): string
{
    return $cb($index & 255);
}

function dispatch(array $objects, array $names): void
{
    foreach ($objects as $i => $receiver) {
        $method = $names[$i];
        echo $receiver->$method($i), "\n";
    }
}

function main(): void
{
    $a = new CacheBase('a');
    $b = new CacheChild('b');
    $c = new CacheBase('c');
    dispatch([$a, $b, $a, $b, $c, $b, $a, $b, $c, $b, $a, $c],
        ['run', 'run', 'read', 'read', 'run', 'RUN', 'run', 'absent', 'read', 'CacheBase::run', 'run', 'run']);
    $b->scopedCalls(['hidden', 'label', 'hidden', 'label']);
    $method = 'hidden';
    echo $b->$method(), "\n";
    echo captureTarget($a, 'run'), "\n";
    echo captureFixed($a, "run"), "\n";
    echo invokeCallback([$a, "run"]), "\n";
    echo invokeWithExpression(static fn(int $x): string => "original:" . $x), "\n";
    $cb = std::any(null);
    $cb = static function (int $x) use (&$cb): string {
        replaceCallback($cb);
        return "replaced:" . $x;
    };
    echo invokeAndReplace($cb, 257), "\n";
    echo invokeAndReplace($cb, 258), "\n";
}
?>
--EXPECT--
a:run:0
b:override:1
a:read:2
b:read:3
c:run:4
b:override:5
a:run:6
b:magic:absent
c:read:8
b:magic:CacheBase::run
a:run:10
c:run:11
b:private
b:label
b:private
b:label
b:public
a:run:7
a:run:7
a:run:8
original:9
replaced:1
new:read:2

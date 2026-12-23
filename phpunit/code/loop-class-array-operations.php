<?php

class LoopFirst { public int $id = 1; }
class LoopSecond { public int $id = 2; }

function inspectMetadata(array $values, string $name, string $text, string $set): void
{
    for ($i = 0; $i < 4; $i++) {
        $item = $values[$i];
        $parents = count(class_parents($name));
        $interfaces = count(class_implements($item));
        $fields = count(get_object_vars($item));
        $length = strlen(strpbrk($text . $i, "a\0b"));
        $noAutoload = count(class_implements($name, false));
        $recursive = count(class_parents($name), COUNT_RECURSIVE);
        $all = get_object_vars($item);
        $dynamic = strlen(strpbrk($text, $set));
    }
}

function inspectLoop(array $left, array $right): void
{
    $sum = 0;
    for ($i = 0; $i < 4; $i++) {
        $reflection = $i ? new ReflectionClass(LoopFirst::class) : new ReflectionClass(LoopSecond::class);
        $o = $reflection->newInstance();
        $sum += $o->id;
        $right['row'][0] = $i;
        $merged = array_merge_recursive($left, $right);
        $replaced = array_replace_recursive($left, $right);
        $sum += $merged['row'][0];
        $sum += $replaced['row']['id'] ?? 0;
        $sum += count(get_class_methods($o));
    }
    $keys = array_combine($left, $right);
    $more = array_merge_recursive($left, $right, $keys);
}

function inspectRelations(string $name): void
{
    for ($j = 0; $j < 2; $j++) {
        $object = $j ? new LoopFirst() : new LoopSecond();
        $check = is_a($object, $name);
        $subclass = is_subclass_of($object, $name);
        $explicit = is_subclass_of($object, $name, false);
    }
}

function inspectCallableMetadata(string $class, string $method, int $n): void
{
    $item = new LoopFirst();
    for ($i = 0; $i < $n; ++$i) {
        $uses = count(class_uses($class));
        $all = class_uses($class);
        $exists = method_exists($class, $method);
        $callable = is_callable([$item, $method]);
        $syntax = is_callable([$item, $method], true);
    }
    $bytes = str_repeat('ab', 3) . chr($n);
    $encoded = serialize(['k' => $n, 's' => 'x']);
    $dynamic = serialize([$method => $n]);
}

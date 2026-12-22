<?php

final class ProbeTarget
{
    public function __isset(string $name): bool
    {
        return true;
    }
}

function probeFields(ProbeTarget $target, mixed $other, array $data, array $keys): void
{
    $row = new stdClass();
    $total = 0;
    $total += $row?->child?->value ?? 0;
    var_dump(isset($target->field), isset($other->field), empty($target->field));
    $filtered = array_intersect_key($data, $keys);
    $more = array_intersect_key($data, $keys, $filtered);
    $object = new ArrayObject($more);
}

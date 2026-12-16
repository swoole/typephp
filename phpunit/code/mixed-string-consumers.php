<?php

function mixedConsumers(array $values, array $map, string $key): array
{
    $out = [];
    $text = '';
    foreach ($values as $v) {
        $out[] = trim($v);
        $out[] = strtolower($v->name);
        $out[] = strtoupper($v['name']);
        $out[] = strlen($v);
        $out[] = strlen($v['name']);
        $out[] = strlen($v[0]);
        $out[] = strlen($v[$key]);
        $out[] = strlen($v[strtolower($key)]);
        $out[] = $v['price'] * $v[$key];
        $out[] = array_key_exists('name', $v);
        $out[] = array_key_exists($key, $v);
        $out[] = array_key_exists($v->name, $map);
        $out[] = isset($map[$v->name]);
        $out[] = (int)($map[$v->name] ?? 0);
        $out[] = is_string($v->name);
        $out[] = count($v->items);
        $out[] = count($v['items']);
        $text .= $v->name;
        $out[] = strpos($v, 'ab') !== false;
        $out[] = 0 === strpos($v['name'], 'ab');
        $out[] = str_contains($v->name, 'ab');
        $out[] = str_starts_with($v, 'ab');
        $out[] = $v->name === '1';
        $out[] = $v->name != 'item';
        $out[] = $v['name'] == 'item';
        $out[] = $v->type . ':' . $v->name;
        $text .= "<{$v['name']}>";
    }
    return [$out, $text];
}

function genericConsumers(mixed $v, string $needle): array
{
    return [
        trim($v, 'z'),
        count($v->items, COUNT_RECURSIVE),
        strpos($v, 'a', 1) === 0,
        strpos($v, 'a') == 0,
        strpos($v, $needle) !== false,
        str_starts_with($v, $needle),
        $v->name == ' 01 ',
        $v['name'] != '1e2',
        $v->name . $v->type,
        $v->name . (':' . $v->type),
    ];
}

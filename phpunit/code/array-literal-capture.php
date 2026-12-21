<?php
function capturedStringMap(mixed $value): array { return ['first' => $value, 'second' => 2]; }
function duplicateStringMap(mixed $value): array { return ['same' => $value, 'same' => 2]; }
function constantStringMap(): array { return ['first' => 1, 'second' => 2]; }
function referencedStringMap(mixed &$value): array { return ['value' => &$value]; }
function computedStringMap(string $key, mixed $value): array { return [$key => $value]; }
function mixedKeyMap(mixed $value): array { return ['first' => $value, 1 => 2]; }
function numericStringMap(mixed $value): array { return ['01' => $value, '1' => $value]; }

function captureFields(array $rows): array
{
    $out = [];
    foreach ($rows as $row) {
        $out[] = ['id' => $row->id, 'type' => 'item', 'name' => $row->name, 'text' => $row['text']];
    }
    return $out;
}

function captureWithCall(mixed $row): array
{
    return ['id' => $row->id, 'name' => $row->name()];
}

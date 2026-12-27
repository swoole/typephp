<?php
declare(strict_types=1);

function splitFields(array $rows): array
{
    $out = [];
    foreach ($rows as $row) {
        $out[] = explode(':', $row['text'] ?? '', 2)[0];
        $out[$row['id']] = explode(':', $row['meta']['text'], 2)[1] ?? 'none';
        $out[] = explode('::', $row['text'], -1)[1] ?? null;
    }
    return $out;
}

function dynamicTokens(array $rows, int $index, int $limit): array
{
    $out = [];
    foreach ($rows as $row) {
        $out[] = explode(':', $row['text'])[1];
        $out[] = explode(':', $row['text'], -1)[0];
        $out[] = explode(':', $row['text'], $limit)[1] ?? null;
        $out[] = explode(':', $row['text'])[$index++] ?? '';
        $out[] = explode(':', $row['text'])[1] ?? trim($row['name']);
        $out[] = explode('', $row['text'])[0] ?? '';
    }
    return $out;
}

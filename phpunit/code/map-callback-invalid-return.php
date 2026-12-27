<?php
declare(strict_types=1);

function invalidMapReturn(array $rows): array
{
    return array_map(fn($r): int => strtolower($r['name']), $rows);
}

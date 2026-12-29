<?php
function snapshotRows(): array {return [1,2];}
function snapshotValues(array $rows): int {$sum=0;foreach($rows as $v){$sum+=(int)$v;}return $sum;}
function snapshotKeys(array $rows): mixed {foreach($rows as $k=>$v){}return $v;}
function snapshotSame(array $rows): mixed {foreach($rows as $v=>$v){}return $v;}
function snapshotTyped(array $rows): int {$v=0;foreach($rows as $v){}return $v;}
function snapshotProduced(): int {$sum=0;foreach(snapshotRows() as $v){$sum+=(int)$v;}return $sum;}
function snapshotRefs(array $rows): array {foreach($rows as &$v){$v=1;}return $rows;}
function snapshotMixed(mixed $rows): int {$sum=0;foreach($rows as $v){$sum+=(int)$v;}return $sum;}
function snapshotObject(object $rows): int {$sum=0;foreach($rows as $v){$sum+=(int)$v;}return $sum;}
function snapshotDimension(mixed $row): mixed {foreach($row['items'] as $k=>$v){}return $v;}
function snapshotProperty(mixed $row): mixed {foreach($row->items as $v){}return $v;}
function snapshotMixedTyped(mixed $rows): int {$v=0;foreach($rows as $v){}return $v;}
function snapshotMixedRef(mixed $rows): mixed {foreach($rows as &$v){$v=1;}return $rows;}
function snapshotTypedPair(mixed $rows): int {$k=0;$v=0;foreach($rows as $k=>$v){}return $k+$v;}
function snapshotValuePair(array $rows): int {$v=0;foreach($rows as $k=>$v){}return $v;}
function snapshotList(array $rows): mixed {foreach($rows as [$a,$b]){}return $a;}
function snapshotAssignment(mixed $row): mixed {$first=$row[0];$last=$row['last'];return [$first,$last];}
function snapshotOptionalItems(array $row): int
{
    $sum = 0;
    foreach ($row['items'] ?? [] as $k => $v) {
        $sum += $v;
    }
    return $sum;
}
function snapshotOptionalNested(mixed $row, string $key): int
{
    $v = 0;
    foreach ($row['data'][$key] ?? [] as $v) {}
    return $v;
}
function snapshotOptionalLookup(mixed $row, mixed $key): mixed
{
    foreach ($row[$key] ?? [] as $v) {}
    return $v;
}
function snapshotKey(): string {return 'items';}
function snapshotOnlyKeys(array $rows): array
{
    $out = [];
    foreach (array_keys($rows) as $key) {
        $out[] = [$key, $rows[$key]];
        if (count($out) === 4) break;
    }
    return $out;
}
function snapshotIndexedKeys(array $rows): array
{
    $out = [];
    foreach (array_keys($rows) as $i => $key) {
        $out[] = [$i, $key];
    }
    return $out;
}
function snapshotTypedIndex(array $rows): int
{
    $i = -1;
    foreach (array_keys($rows) as $i => $key) {}
    return $i;
}
function snapshotModifiedKeys(array $rows): array
{
    foreach (array_keys($rows) as $key) {
        unset($rows[$key]);
    }
    return $rows;
}
function snapshotSortedKeys(array $rows): array
{
    foreach (array_keys($rows) as $key) {
        sort($rows);
    }
    return $rows;
}
function snapshotAliasedKeys(array &$rows, array &$alias): array
{
    foreach (array_keys($rows) as $key) {
        unset($alias[$key]);
    }
    return $rows;
}
function snapshotFilteredKeys(array $rows): array
{
    $out = [];
    foreach (array_keys($rows, true, true) as $key) {
        $out[] = $key;
    }
    return $out;
}
function snapshotOtherDefaults(array $row): int
{
    $sum = 0;
    foreach ($row[snapshotKey()] ?? [] as $v) { $sum += $v; }
    foreach ($row['items'] ?? [9] as $v) { $sum += $v; }
    foreach ($row['items'] ?: [] as $v) { $sum += $v; }
    return $sum;
}

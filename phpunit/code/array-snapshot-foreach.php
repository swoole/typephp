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

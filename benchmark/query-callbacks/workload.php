<?php
declare(strict_types=1);

function queryRows(string $case, int $n): int
{
    $rows = [];
    $byCode = [];
    for ($i = 0; $i < 64; ++$i) {
        $row = [
            'id' => $i, 'active' => $i % 7 === 3,
            'status' => $i === 47 ? 'paid' : 'open',
            'info' => ['rank' => $i], 'bonus' => $i < 48 ? null : $i,
        ];
        $rows[] = $row;
        $byCode['item-' . $i] = $row;
    }
    $sum = 0;
    if ($case === 'findFirst') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find($rows, static fn(array $r, int $k): bool => $r['id'] === 0)['id'] ?? -1);
        }
    } else if ($case === 'findEarly') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find($rows, static fn(array $r, int $k): bool => $r['active'])['id'] ?? -1);
        }
    } else if ($case === 'findFinal') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find($rows, static fn(array $r, int $k): bool => $r['id'] === 63)['id'] ?? -1);
        }
    } else if ($case === 'findMissing') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find($rows, static fn(array $r, int $k): bool => $r['status'] === 'missing')['id'] ?? -1);
        }
    } else if ($case === 'findNested') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find($rows, static fn(array $r, int $k): bool => $r['info']['rank'] >= 60)['id'] ?? -1);
        }
    } else if ($case === 'findLabel') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find($rows, static fn(array $r, int $k): bool => $r['status'] === 'paid')['id'] ?? -1);
        }
    } else if ($case === 'findExists') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find($rows, static fn(array $r, int $k): bool => isset($r['bonus']))['id'] ?? -1);
        }
    } else if ($case === 'findBoth') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find($rows, static fn(array $r, int $k): bool => $r['active'] && $r['id'] > 40)['id'] ?? -1);
        }
    } else if ($case === 'findCode') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find($byCode, static fn(array $r, string $k): bool => $k === 'item-58')['id'] ?? -1);
        }
    } else if ($case === 'findPair') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find($rows, static fn(array $r, int $k): bool => $k >= 32 && $r['active'])['id'] ?? -1);
        }
    } else if ($case === 'keyFirst') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find_key($rows, static fn(array $r, int $k): bool => $r['id'] === 0) ?? -1);
        }
    } else if ($case === 'keyEarly') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find_key($rows, static fn(array $r, int $k): bool => $r['active']) ?? -1);
        }
    } else if ($case === 'keyFinal') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find_key($rows, static fn(array $r, int $k): bool => $r['id'] === 63) ?? -1);
        }
    } else if ($case === 'keyMissing') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find_key($rows, static fn(array $r, int $k): bool => $r['status'] === 'missing') ?? -1);
        }
    } else if ($case === 'keyNested') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find_key($rows, static fn(array $r, int $k): bool => $r['info']['rank'] >= 60) ?? -1);
        }
    } else if ($case === 'keyLabel') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find_key($rows, static fn(array $r, int $k): bool => $r['status'] === 'paid') ?? -1);
        }
    } else if ($case === 'keyExists') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find_key($rows, static fn(array $r, int $k): bool => isset($r['bonus'])) ?? -1);
        }
    } else if ($case === 'keyBoth') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find_key($rows, static fn(array $r, int $k): bool => $r['active'] && $r['id'] > 40) ?? -1);
        }
    } else if ($case === 'keyCode') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) (array_find_key($byCode, static fn(array $r, string $k): bool => $k === 'item-58') === 'item-58');
        }
    } else if ($case === 'keyPair') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (array_find_key($rows, static fn(array $r, int $k): bool => $k >= 32 && $r['active']) ?? -1);
        }
    } else if ($case === 'anyFirst') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_any($rows, static fn(array $r, int $k): bool => $r['id'] === 0);
        }
    } else if ($case === 'anyEarly') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_any($rows, static fn(array $r, int $k): bool => $r['active']);
        }
    } else if ($case === 'anyFinal') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_any($rows, static fn(array $r, int $k): bool => $r['id'] === 63);
        }
    } else if ($case === 'anyMissing') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_any($rows, static fn(array $r, int $k): bool => $r['status'] === 'missing');
        }
    } else if ($case === 'anyNested') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_any($rows, static fn(array $r, int $k): bool => $r['info']['rank'] >= 60);
        }
    } else if ($case === 'anyLabel') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_any($rows, static fn(array $r, int $k): bool => $r['status'] === 'paid');
        }
    } else if ($case === 'anyExists') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_any($rows, static fn(array $r, int $k): bool => isset($r['bonus']));
        }
    } else if ($case === 'anyBoth') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_any($rows, static fn(array $r, int $k): bool => $r['active'] && $r['id'] > 40);
        }
    } else if ($case === 'anyCode') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_any($byCode, static fn(array $r, string $k): bool => $k === 'item-58');
        }
    } else if ($case === 'anyPair') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_any($rows, static fn(array $r, int $k): bool => $k >= 32 && $r['active']);
        }
    } else if ($case === 'allFirst') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_all($rows, static fn(array $r, int $k): bool => !($r['id'] === 0));
        }
    } else if ($case === 'allEarly') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_all($rows, static fn(array $r, int $k): bool => !($r['active']));
        }
    } else if ($case === 'allFinal') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_all($rows, static fn(array $r, int $k): bool => !($r['id'] === 63));
        }
    } else if ($case === 'allMissing') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_all($rows, static fn(array $r, int $k): bool => !($r['status'] === 'missing'));
        }
    } else if ($case === 'allNested') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_all($rows, static fn(array $r, int $k): bool => !($r['info']['rank'] >= 60));
        }
    } else if ($case === 'allLabel') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_all($rows, static fn(array $r, int $k): bool => !($r['status'] === 'paid'));
        }
    } else if ($case === 'allExists') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_all($rows, static fn(array $r, int $k): bool => !(isset($r['bonus'])));
        }
    } else if ($case === 'allBoth') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_all($rows, static fn(array $r, int $k): bool => !($r['active'] && $r['id'] > 40));
        }
    } else if ($case === 'allCode') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_all($byCode, static fn(array $r, string $k): bool => !($k === 'item-58'));
        }
    } else if ($case === 'allPair') {
        for ($i = 0; $i < $n; ++$i) {
            $sum += (int) array_all($rows, static fn(array $r, int $k): bool => !($k >= 32 && $r['active']));
        }
    } else {
        return -1;
    }
    return $sum;
}

function main(int $argc, array $argv): void
{
    $n = (int)$argv[1];
    $cases = [
        'findFirst', 'findEarly', 'findFinal', 'findMissing', 'findNested', 'findLabel', 'findExists', 'findBoth',
        'findCode', 'findPair', 'keyFirst', 'keyEarly', 'keyFinal', 'keyMissing', 'keyNested', 'keyLabel',
        'keyExists', 'keyBoth', 'keyCode', 'keyPair', 'anyFirst', 'anyEarly', 'anyFinal', 'anyMissing',
        'anyNested', 'anyLabel', 'anyExists', 'anyBoth', 'anyCode', 'anyPair', 'allFirst', 'allEarly',
        'allFinal', 'allMissing', 'allNested', 'allLabel', 'allExists', 'allBoth', 'allCode', 'allPair',
    ];
    foreach ($cases as $case) {
        queryRows($case, 500);
        $start = hrtime(true);
        $checksum = queryRows($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}

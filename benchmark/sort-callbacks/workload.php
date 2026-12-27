<?php
declare(strict_types=1);

function sortCallbacks(string $case, int $n): int
{
    $rows = [];
    $numbers = [];
    $strings = [];
    for ($i = 0; $i < 64; ++$i) {
        $id = ($i * 37) % 64;
        $score = $id % 11;
        $name = ($id % 3 ? 'tag-' : 'TAG-') . ($id % 17);
        $numbers[] = $score;
        $strings[] = $name;
        $rows['key-' . $i] = [
            'id' => $id, 'score' => $score, 'name' => $name,
            'group' => $id % 4, 'meta' => ['rank' => $id % 7],
        ];
    }
    $sum = 0;
    $out = [];
    if ($case === 'sortNumbers') {
        for ($i = 0; $i < $n; ++$i) {
            $out = $numbers;
            usort($out, static fn(int $a, int $b): int => $a <=> $b);
            $sum += count($out);
        }
    } else if ($case === 'sortNumbersDesc') {
        for ($i = 0; $i < $n; ++$i) {
            $out = $numbers;
            usort($out, static fn(int $a, int $b): int => $b <=> $a);
            $sum += count($out);
        }
    } else if ($case === 'sortStrings') {
        for ($i = 0; $i < $n; ++$i) {
            $out = $strings;
            usort($out, static fn(string $a, string $b): int => $a <=> $b);
            $sum += count($out);
        }
    } else if ($case === 'sortBinary') {
        for ($i = 0; $i < $n; ++$i) {
            $out = $strings;
            usort($out, static fn(string $a, string $b): int => strcmp($a, $b));
            $sum += count($out);
        }
    } else if ($case === 'sortFolded') {
        for ($i = 0; $i < $n; ++$i) {
            $out = $strings;
            usort($out, static fn(string $a, string $b): int => strcasecmp($a, $b));
            $sum += count($out);
        }
    } else if ($case === 'sortId') {
        for ($i = 0; $i < $n; ++$i) {
            $out = $rows;
            usort($out, static fn(array $a, array $b): int => $a['id'] <=> $b['id']);
            $sum += count($out);
        }
    } else if ($case === 'sortScore') {
        for ($i = 0; $i < $n; ++$i) {
            $out = $rows;
            usort($out, static fn(array $a, array $b): int => $a['score'] <=> $b['score']);
            $sum += count($out);
        }
    } else if ($case === 'sortScoreDesc') {
        for ($i = 0; $i < $n; ++$i) {
            $out = $rows;
            usort($out, static fn(array $a, array $b): int => $b['score'] <=> $a['score']);
            $sum += count($out);
        }
    } else if ($case === 'sortGroup') {
        for ($i = 0; $i < $n; ++$i) {
            $out = $rows;
            usort($out, static fn(array $a, array $b): int => $a['group'] <=> $b['group']);
            $sum += count($out);
        }
    } else if ($case === 'sortName') {
        for ($i = 0; $i < $n; ++$i) {
            $out = $rows;
            usort($out, static fn(array $a, array $b): int => $a['name'] <=> $b['name']);
            $sum += count($out);
        }
    } else if ($case === 'sortNameDesc') {
        for ($i = 0; $i < $n; ++$i) {
            $out = $rows;
            usort($out, static fn(array $a, array $b): int => $b['name'] <=> $a['name']);
            $sum += count($out);
        }
    } else if ($case === 'sortNameBinary') {
        for ($i = 0; $i < $n; ++$i) {
            $out = $rows;
            usort($out, static fn(array $a, array $b): int => strcmp($a['name'], $b['name']));
            $sum += count($out);
        }
    } else if ($case === 'sortNameFolded') {
        for ($i = 0; $i < $n; ++$i) {
            $out = $rows;
            usort($out, static fn(array $a, array $b): int => strcasecmp($a['name'], $b['name']));
            $sum += count($out);
        }
    } else if ($case === 'sortRank') {
        for ($i = 0; $i < $n; ++$i) {
            $out = $rows;
            usort($out, static fn(array $a, array $b): int => $a['meta']['rank'] <=> $b['meta']['rank']);
            $sum += count($out);
        }
    } else if ($case === 'sortRankDesc') {
        for ($i = 0; $i < $n; ++$i) {
            $out = $rows;
            usort($out, static fn(array $a, array $b): int => $b['meta']['rank'] <=> $a['meta']['rank']);
            $sum += count($out);
        }
    } else if ($case === 'sortScoreId') {
        for ($i = 0; $i < $n; ++$i) {
            $out = $rows;
            usort($out, static fn(array $a, array $b): int => ($a['score'] <=> $b['score']) ?: ($a['id'] <=> $b['id']));
            $sum += count($out);
        }
    } else if ($case === 'sortTop') {
        for ($i = 0; $i < $n; ++$i) {
            $out = $rows;
            usort($out, static fn(array $a, array $b): int => ($b['score'] <=> $a['score']) ?: ($a['id'] <=> $b['id']));
            $sum += count($out);
        }
    } else if ($case === 'sortGroupName') {
        for ($i = 0; $i < $n; ++$i) {
            $out = $rows;
            usort($out, static fn(array $a, array $b): int => ($a['group'] <=> $b['group']) ?: strcmp($a['name'], $b['name']));
            $sum += count($out);
        }
    } else if ($case === 'sortGroupScore') {
        for ($i = 0; $i < $n; ++$i) {
            $out = $rows;
            usort($out, static fn(array $a, array $b): int => ($a['group'] <=> $b['group']) ?: ($b['score'] <=> $a['score']));
            $sum += count($out);
        }
    } else if ($case === 'sortRankId') {
        for ($i = 0; $i < $n; ++$i) {
            $out = $rows;
            usort($out, static fn(array $a, array $b): int => ($a['meta']['rank'] <=> $b['meta']['rank']) ?: ($b['id'] <=> $a['id']));
            $sum += count($out);
        }
    } else if ($case === 'assocNumbers') {
        for ($i = 0; $i < $n; ++$i) {
            $out = $numbers;
            uasort($out, static fn(int $a, int $b): int => $a <=> $b);
            $sum += count($out);
        }
    } else if ($case === 'assocNumbersDesc') {
        for ($i = 0; $i < $n; ++$i) {
            $out = $numbers;
            uasort($out, static fn(int $a, int $b): int => $b <=> $a);
            $sum += count($out);
        }
    } else if ($case === 'assocStrings') {
        for ($i = 0; $i < $n; ++$i) {
            $out = $strings;
            uasort($out, static fn(string $a, string $b): int => $a <=> $b);
            $sum += count($out);
        }
    } else if ($case === 'assocBinary') {
        for ($i = 0; $i < $n; ++$i) {
            $out = $strings;
            uasort($out, static fn(string $a, string $b): int => strcmp($a, $b));
            $sum += count($out);
        }
    } else if ($case === 'assocFolded') {
        for ($i = 0; $i < $n; ++$i) {
            $out = $strings;
            uasort($out, static fn(string $a, string $b): int => strcasecmp($a, $b));
            $sum += count($out);
        }
    } else if ($case === 'assocId') {
        for ($i = 0; $i < $n; ++$i) {
            $out = $rows;
            uasort($out, static fn(array $a, array $b): int => $a['id'] <=> $b['id']);
            $sum += count($out);
        }
    } else if ($case === 'assocScore') {
        for ($i = 0; $i < $n; ++$i) {
            $out = $rows;
            uasort($out, static fn(array $a, array $b): int => $a['score'] <=> $b['score']);
            $sum += count($out);
        }
    } else if ($case === 'assocScoreDesc') {
        for ($i = 0; $i < $n; ++$i) {
            $out = $rows;
            uasort($out, static fn(array $a, array $b): int => $b['score'] <=> $a['score']);
            $sum += count($out);
        }
    } else if ($case === 'assocGroup') {
        for ($i = 0; $i < $n; ++$i) {
            $out = $rows;
            uasort($out, static fn(array $a, array $b): int => $a['group'] <=> $b['group']);
            $sum += count($out);
        }
    } else if ($case === 'assocName') {
        for ($i = 0; $i < $n; ++$i) {
            $out = $rows;
            uasort($out, static fn(array $a, array $b): int => $a['name'] <=> $b['name']);
            $sum += count($out);
        }
    } else if ($case === 'assocNameDesc') {
        for ($i = 0; $i < $n; ++$i) {
            $out = $rows;
            uasort($out, static fn(array $a, array $b): int => $b['name'] <=> $a['name']);
            $sum += count($out);
        }
    } else if ($case === 'assocNameBinary') {
        for ($i = 0; $i < $n; ++$i) {
            $out = $rows;
            uasort($out, static fn(array $a, array $b): int => strcmp($a['name'], $b['name']));
            $sum += count($out);
        }
    } else if ($case === 'assocNameFolded') {
        for ($i = 0; $i < $n; ++$i) {
            $out = $rows;
            uasort($out, static fn(array $a, array $b): int => strcasecmp($a['name'], $b['name']));
            $sum += count($out);
        }
    } else if ($case === 'assocRank') {
        for ($i = 0; $i < $n; ++$i) {
            $out = $rows;
            uasort($out, static fn(array $a, array $b): int => $a['meta']['rank'] <=> $b['meta']['rank']);
            $sum += count($out);
        }
    } else if ($case === 'assocRankDesc') {
        for ($i = 0; $i < $n; ++$i) {
            $out = $rows;
            uasort($out, static fn(array $a, array $b): int => $b['meta']['rank'] <=> $a['meta']['rank']);
            $sum += count($out);
        }
    } else if ($case === 'assocScoreId') {
        for ($i = 0; $i < $n; ++$i) {
            $out = $rows;
            uasort($out, static fn(array $a, array $b): int => ($a['score'] <=> $b['score']) ?: ($a['id'] <=> $b['id']));
            $sum += count($out);
        }
    } else if ($case === 'assocTop') {
        for ($i = 0; $i < $n; ++$i) {
            $out = $rows;
            uasort($out, static fn(array $a, array $b): int => ($b['score'] <=> $a['score']) ?: ($a['id'] <=> $b['id']));
            $sum += count($out);
        }
    } else if ($case === 'assocGroupName') {
        for ($i = 0; $i < $n; ++$i) {
            $out = $rows;
            uasort($out, static fn(array $a, array $b): int => ($a['group'] <=> $b['group']) ?: strcmp($a['name'], $b['name']));
            $sum += count($out);
        }
    } else if ($case === 'assocGroupScore') {
        for ($i = 0; $i < $n; ++$i) {
            $out = $rows;
            uasort($out, static fn(array $a, array $b): int => ($a['group'] <=> $b['group']) ?: ($b['score'] <=> $a['score']));
            $sum += count($out);
        }
    } else if ($case === 'assocRankId') {
        for ($i = 0; $i < $n; ++$i) {
            $out = $rows;
            uasort($out, static fn(array $a, array $b): int => ($a['meta']['rank'] <=> $b['meta']['rank']) ?: ($b['id'] <=> $a['id']));
            $sum += count($out);
        }
    } else {
        return -1;
    }
    return $sum + crc32(serialize($out));
}

function main(int $argc, array $argv): void
{
    $n = (int)$argv[1];
    $cases = [
        'sortNumbers', 'sortNumbersDesc', 'sortStrings', 'sortBinary', 'sortFolded', 'sortId', 'sortScore', 'sortScoreDesc',
        'sortGroup', 'sortName', 'sortNameDesc', 'sortNameBinary', 'sortNameFolded', 'sortRank', 'sortRankDesc', 'sortScoreId',
        'sortTop', 'sortGroupName', 'sortGroupScore', 'sortRankId', 'assocNumbers', 'assocNumbersDesc', 'assocStrings', 'assocBinary',
        'assocFolded', 'assocId', 'assocScore', 'assocScoreDesc', 'assocGroup', 'assocName', 'assocNameDesc', 'assocNameBinary',
        'assocNameFolded', 'assocRank', 'assocRankDesc', 'assocScoreId', 'assocTop', 'assocGroupName', 'assocGroupScore', 'assocRankId',
    ];
    foreach ($cases as $case) {
        sortCallbacks($case, 100);
        $start = hrtime(true);
        $checksum = sortCallbacks($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}

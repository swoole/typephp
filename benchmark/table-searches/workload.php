<?php
declare(strict_types=1);

function searchTables(string $case, int $n): int
{
    $rows = [];
    $numbers = [];
    $names = [];
    for ($i = 0; $i < 64; ++$i) {
        $code = [200, 204, 403, 404, 500, 200, 301, 101][$i % 8];
        $role = ['admin', 'guest', 'staff', 'other', 'editor', 'admin', 'user'][$i % 7];
        $rows[] = ['code' => $code, 'meta' => ['role' => $role], 'alias' => $i % 4 ? $role : null];
        $numbers[] = $code;
        $names[] = $role;
    }
    $codeMap = ['first' => 200, 'second' => 301, 'third' => 404, 'last' => 500];
    $roleMap = ['first' => 'admin', 'second' => 'editor', 'third' => 'user', 'last' => 'guest'];
    $codes = array_values($codeMap);
    $roles = array_values($roleMap);
    $codeSet = array_flip($codes);
    $roleSet = array_flip($roles);
    $sum = 0;
    if ($case === 'numStrict') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($numbers as $value) {
                if (in_array($value, $codes, true)) {
                    ++$sum;
                }
            }
        }
    } else if ($case === 'numLoose') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($numbers as $value) {
                if (in_array($value, $codes)) {
                    ++$sum;
                }
            }
        }
    } else if ($case === 'numFound') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($numbers as $value) {
                if (array_search($value, $codes, true) !== false) {
                    ++$sum;
                }
            }
        }
    } else if ($case === 'numMissing') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($numbers as $value) {
                if (array_search($value, $codes) === false) {
                    ++$sum;
                }
            }
        }
    } else if ($case === 'numFirst') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($numbers as $value) {
                if (array_search($value, $codes, true) === 0) {
                    ++$sum;
                }
            }
        }
    } else if ($case === 'numKey') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($numbers as $value) {
                if (array_search($value, $codeMap, true) === 'first') {
                    ++$sum;
                }
            }
        }
    } else if ($case === 'numKeyLoose') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($numbers as $value) {
                if (array_search($value, $codeMap) === 'first') {
                    ++$sum;
                }
            }
        }
    } else if ($case === 'numExists') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($numbers as $value) {
                if (array_key_exists($value, $codeSet)) {
                    ++$sum;
                }
            }
        }
    } else if ($case === 'strStrict') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($names as $value) {
                if (in_array($value, $roles, true)) {
                    ++$sum;
                }
            }
        }
    } else if ($case === 'strLoose') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($names as $value) {
                if (in_array($value, $roles)) {
                    ++$sum;
                }
            }
        }
    } else if ($case === 'strFound') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($names as $value) {
                if (array_search($value, $roles, true) !== false) {
                    ++$sum;
                }
            }
        }
    } else if ($case === 'strMissing') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($names as $value) {
                if (array_search($value, $roles) === false) {
                    ++$sum;
                }
            }
        }
    } else if ($case === 'strFirst') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($names as $value) {
                if (array_search($value, $roles, true) === 0) {
                    ++$sum;
                }
            }
        }
    } else if ($case === 'strKey') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($names as $value) {
                if (array_search($value, $roleMap, true) === 'first') {
                    ++$sum;
                }
            }
        }
    } else if ($case === 'strKeyLoose') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($names as $value) {
                if (array_search($value, $roleMap) === 'first') {
                    ++$sum;
                }
            }
        }
    } else if ($case === 'strExists') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($names as $value) {
                if (array_key_exists($value, $roleSet)) {
                    ++$sum;
                }
            }
        }
    } else if ($case === 'fieldStrict') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (in_array($row['code'], $codes, true)) {
                    ++$sum;
                }
            }
        }
    } else if ($case === 'fieldLoose') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (in_array($row['code'], $codes)) {
                    ++$sum;
                }
            }
        }
    } else if ($case === 'fieldFound') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (array_search($row['code'], $codes, true) !== false) {
                    ++$sum;
                }
            }
        }
    } else if ($case === 'fieldMissing') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (array_search($row['code'], $codes) === false) {
                    ++$sum;
                }
            }
        }
    } else if ($case === 'fieldFirst') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (array_search($row['code'], $codes, true) === 0) {
                    ++$sum;
                }
            }
        }
    } else if ($case === 'fieldKey') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (array_search($row['code'], $codeMap, true) === 'first') {
                    ++$sum;
                }
            }
        }
    } else if ($case === 'fieldKeyLoose') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (array_search($row['code'], $codeMap) === 'first') {
                    ++$sum;
                }
            }
        }
    } else if ($case === 'fieldExists') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (array_key_exists($row['code'], $codeSet)) {
                    ++$sum;
                }
            }
        }
    } else if ($case === 'pathStrict') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (in_array($row['meta']['role'], $roles, true)) {
                    ++$sum;
                }
            }
        }
    } else if ($case === 'pathLoose') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (in_array($row['meta']['role'], $roles)) {
                    ++$sum;
                }
            }
        }
    } else if ($case === 'pathFound') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (array_search($row['meta']['role'], $roles, true) !== false) {
                    ++$sum;
                }
            }
        }
    } else if ($case === 'pathMissing') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (array_search($row['meta']['role'], $roles) === false) {
                    ++$sum;
                }
            }
        }
    } else if ($case === 'pathFirst') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (array_search($row['meta']['role'], $roles, true) === 0) {
                    ++$sum;
                }
            }
        }
    } else if ($case === 'pathKey') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (array_search($row['meta']['role'], $roleMap, true) === 'first') {
                    ++$sum;
                }
            }
        }
    } else if ($case === 'pathKeyLoose') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (array_search($row['meta']['role'], $roleMap) === 'first') {
                    ++$sum;
                }
            }
        }
    } else if ($case === 'pathExists') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (array_key_exists($row['meta']['role'], $roleSet)) {
                    ++$sum;
                }
            }
        }
    } else if ($case === 'optionalStrict') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (in_array($row['alias'] ?? 'guest', $roles, true)) {
                    ++$sum;
                }
            }
        }
    } else if ($case === 'optionalLoose') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (in_array($row['alias'] ?? 'guest', $roles)) {
                    ++$sum;
                }
            }
        }
    } else if ($case === 'optionalFound') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (array_search($row['alias'] ?? 'guest', $roles, true) !== false) {
                    ++$sum;
                }
            }
        }
    } else if ($case === 'optionalMissing') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (array_search($row['alias'] ?? 'guest', $roles) === false) {
                    ++$sum;
                }
            }
        }
    } else if ($case === 'optionalFirst') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (array_search($row['alias'] ?? 'guest', $roles, true) === 0) {
                    ++$sum;
                }
            }
        }
    } else if ($case === 'optionalKey') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (array_search($row['alias'] ?? 'guest', $roleMap, true) === 'first') {
                    ++$sum;
                }
            }
        }
    } else if ($case === 'optionalKeyLoose') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (array_search($row['alias'] ?? 'guest', $roleMap) === 'first') {
                    ++$sum;
                }
            }
        }
    } else if ($case === 'optionalExists') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                if (array_key_exists($row['alias'] ?? 'guest', $roleSet)) {
                    ++$sum;
                }
            }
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
        'numStrict', 'numLoose', 'numFound', 'numMissing', 'numFirst', 'numKey', 'numKeyLoose', 'numExists',
        'strStrict', 'strLoose', 'strFound', 'strMissing', 'strFirst', 'strKey', 'strKeyLoose', 'strExists',
        'fieldStrict', 'fieldLoose', 'fieldFound', 'fieldMissing', 'fieldFirst', 'fieldKey', 'fieldKeyLoose', 'fieldExists',
        'pathStrict', 'pathLoose', 'pathFound', 'pathMissing', 'pathFirst', 'pathKey', 'pathKeyLoose', 'pathExists',
        'optionalStrict', 'optionalLoose', 'optionalFound', 'optionalMissing', 'optionalFirst', 'optionalKey', 'optionalKeyLoose', 'optionalExists',
    ];
    foreach ($cases as $case) {
        searchTables($case, 500);
        $start = hrtime(true);
        $checksum = searchTables($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}

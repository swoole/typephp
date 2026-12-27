<?php
declare(strict_types=1);

function sumSwitches(string $case, int $n): int
{
    $rows = [];
    for ($i = 0; $i < 64; ++$i) {
        $role = ['admin', 'editor', 'user', 'guest', 'other'][$i % 5];
        $rows[] = [
            'code' => [200, 201, 204, 403, 404, 500, 503, 200][$i % 8],
            'type' => ($i * 3) % 10, 'role' => $role, 'meta' => ['role' => $role],
            'key' => ['a', 'b', 'd', 'x', 'c'][$i % 5],
            'method' => ['GET', 'POST', 'PUT', 'DELETE', 'PATCH', 'HEAD', 'GET'][$i % 7],
            'num' => (string)($i % 4), 'id' => [0, '0', false, '1', null, '2', '3'][$i % 7], 'active' => $i % 3 !== 0,
            'qty' => ($i * 13) % 19, 'price' => $i % 11 + 1, 'off' => $i % 4 ? $i % 7 : null,
        ];
    }
    $codeValues = array_column($rows, 'code');
    $typeValues = array_column($rows, 'type');
    $roleValues = array_column($rows, 'role');
    $methodValues = array_column($rows, 'method');
    $keyValues = array_column($rows, 'key');
    $idValues = array_column($rows, 'id');
    $activeValues = array_column($rows, 'active');
    $sum = 0;
    if ($case === 'code') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                switch ($row['code']) {
                    case 200:
                        $sum += 1;
                        break;
                }
            }
        }
    } elseif ($case === 'status') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                switch ($row['code']) {
                    case 200:
                        $sum += 1;
                        break;
                    case 404:
                        $sum += 2;
                        break;
                    case 500:
                        $sum += 3;
                        break;
                    default:
                        $sum += 4;
                        break;
                }
            }
        }
    } elseif ($case === 'group') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                switch ($row['code']) {
                    case 200:
                    case 201:
                    case 204:
                        $sum += 1;
                        break;
                    case 400:
                    case 404:
                        $sum += 2;
                        break;
                    default:
                        $sum += 3;
                        break;
                }
            }
        }
    } elseif ($case === 'dense') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                switch ($row['type']) {
                    case 0:
                        $sum += 1;
                        break;
                    case 1:
                        $sum += 2;
                        break;
                    case 2:
                        $sum += 3;
                        break;
                    case 3:
                        $sum += 4;
                        break;
                    case 4:
                        $sum += 5;
                        break;
                    case 5:
                        $sum += 6;
                        break;
                    case 6:
                        $sum += 7;
                        break;
                    default:
                        $sum += 8;
                        break;
                }
            }
        }
    } elseif ($case === 'sparse') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                switch ($row['code']) {
                    case 100:
                        $sum += 1;
                        break;
                    case 200:
                        $sum += 2;
                        break;
                    case 201:
                        $sum += 3;
                        break;
                    case 204:
                        $sum += 4;
                        break;
                    case 400:
                        $sum += 5;
                        break;
                    case 401:
                        $sum += 6;
                        break;
                    case 403:
                        $sum += 7;
                        break;
                    case 404:
                        $sum += 8;
                        break;
                    case 500:
                        $sum += 9;
                        break;
                    default:
                        $sum += 10;
                        break;
                }
            }
        }
    } elseif ($case === 'early') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                switch ($row['code']) {
                    default:
                        $sum += 1;
                        break;
                    case 200:
                    case 201:
                        $sum += 2;
                        break;
                    case 404:
                        $sum += 3;
                        break;
                }
            }
        }
    } elseif ($case === 'multi') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                switch ($row['type']) {
                    case 0:
                    case 1:
                    case 2:
                        $sum += 1;
                        break;
                    case 3:
                    case 4:
                    case 5:
                        $sum += 2;
                        break;
                    case 6:
                    case 7:
                    case 8:
                        $sum += 3;
                        break;
                }
            }
        }
    } elseif ($case === 'quantity') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                switch ($row['code']) {
                    case 200:
                    case 201:
                        $sum += $row['qty'];
                        break;
                    case 404:
                        $sum += $row['price'];
                        break;
                    default:
                        $sum += 3;
                        break;
                }
            }
        }
    } elseif ($case === 'role') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                switch ($row['role']) {
                    case 'admin':
                        $sum += 1;
                        break;
                }
            }
        }
    } elseif ($case === 'roles') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                switch ($row['role']) {
                    case 'admin':
                        $sum += 1;
                        break;
                    case 'editor':
                        $sum += 2;
                        break;
                    case 'user':
                        $sum += 3;
                        break;
                    default:
                        $sum += 4;
                        break;
                }
            }
        }
    } elseif ($case === 'staff') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                switch ($row['role']) {
                    case 'admin':
                    case 'editor':
                        $sum += 1;
                        break;
                    case 'guest':
                    case 'user':
                        $sum += 2;
                        break;
                    default:
                        $sum += 3;
                        break;
                }
            }
        }
    } elseif ($case === 'method') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                switch ($row['method']) {
                    case 'GET':
                        $sum += 1;
                        break;
                    case 'POST':
                        $sum += 2;
                        break;
                    case 'PUT':
                        $sum += 3;
                        break;
                    case 'DELETE':
                        $sum += 4;
                        break;
                    case 'PATCH':
                        $sum += 5;
                        break;
                    default:
                        $sum += 6;
                        break;
                }
            }
        }
    } elseif ($case === 'verbs') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                switch ($row['method']) {
                    case 'GET':
                    case 'HEAD':
                        $sum += 1;
                        break;
                    case 'POST':
                    case 'PUT':
                    case 'PATCH':
                        $sum += 2;
                        break;
                    case 'DELETE':
                        $sum += 3;
                        break;
                    default:
                        $sum += 4;
                        break;
                }
            }
        }
    } elseif ($case === 'letters') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                switch ($row['key']) {
                    case 'a':
                        $sum += 1;
                        break;
                    case 'b':
                        $sum += 2;
                        break;
                    case 'c':
                        $sum += 3;
                        break;
                    case 'x':
                        $sum += 4;
                        break;
                    default:
                        $sum += 5;
                        break;
                }
            }
        }
    } elseif ($case === 'nested') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                switch ($row['meta']['role']) {
                    case 'admin':
                        $sum += 1;
                        break;
                    case 'user':
                        $sum += 2;
                        break;
                    default:
                        $sum += 3;
                        break;
                }
            }
        }
    } elseif ($case === 'price') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                switch ($row['role']) {
                    case 'admin':
                        $sum += $row['qty'];
                        break;
                    case 'editor':
                        $sum += $row['price'];
                        break;
                    default:
                        $sum += 3;
                        break;
                }
            }
        }
    } elseif ($case === 'numeric') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                switch ($row['num']) {
                    case '0':
                        $sum += 1;
                        break;
                    case '1':
                        $sum += 2;
                        break;
                    case '2':
                        $sum += 3;
                        break;
                    default:
                        $sum += 4;
                        break;
                }
            }
        }
    } elseif ($case === 'numbers') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                switch ($row['num']) {
                    case 0:
                        $sum += 1;
                        break;
                    case 1:
                        $sum += 2;
                        break;
                    case 2:
                        $sum += 3;
                        break;
                    default:
                        $sum += 4;
                        break;
                }
            }
        }
    } elseif ($case === 'loose') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                switch ($row['id']) {
                    case 0:
                        $sum += 1;
                        break;
                    case 1:
                        $sum += 2;
                        break;
                    case 2:
                        $sum += 3;
                        break;
                    default:
                        $sum += 4;
                        break;
                }
            }
        }
    } elseif ($case === 'strings') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                switch ($row['id']) {
                    case '0':
                        $sum += 1;
                        break;
                    case '1':
                        $sum += 2;
                        break;
                    case '2':
                        $sum += 3;
                        break;
                    default:
                        $sum += 4;
                        break;
                }
            }
        }
    } elseif ($case === 'optional') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                switch ($row['off']) {
                    case null:
                        $sum += 1;
                        break;
                    case 1:
                    case 2:
                        $sum += 2;
                        break;
                    default:
                        $sum += 3;
                        break;
                }
            }
        }
    } elseif ($case === 'active') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                switch ($row['active']) {
                    case true:
                        $sum += 1;
                        break;
                    case false:
                        $sum += 2;
                        break;
                }
            }
        }
    } elseif ($case === 'coalesce') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                switch ($row['off'] ?? 0) {
                    case 0:
                        $sum += 1;
                        break;
                    case 1:
                        $sum += 2;
                        break;
                    default:
                        $sum += 3;
                        break;
                }
            }
        }
    } elseif ($case === 'range') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($rows as $row) {
                switch (true) {
                    case $row['qty'] > 15:
                        $sum += 1;
                        break;
                    case $row['qty'] > 5:
                        $sum += 2;
                        break;
                    default:
                        $sum += 3;
                        break;
                }
            }
        }
    } elseif ($case === 'codes') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($codeValues as $value) {
                switch ($value) {
                    case 200:
                        $sum += 1;
                        break;
                    case 404:
                        $sum += 2;
                        break;
                    case 500:
                        $sum += 3;
                        break;
                    default:
                        $sum += 4;
                        break;
                }
            }
        }
    } elseif ($case === 'accepted') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($codeValues as $value) {
                switch ($value) {
                    case 200:
                    case 201:
                    case 204:
                        $sum += 1;
                        break;
                    case 400:
                    case 404:
                        $sum += 2;
                        break;
                    default:
                        $sum += 3;
                        break;
                }
            }
        }
    } elseif ($case === 'types') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($typeValues as $value) {
                switch ($value) {
                    case 0:
                        $sum += 1;
                        break;
                    case 1:
                        $sum += 2;
                        break;
                    case 2:
                        $sum += 3;
                        break;
                    case 3:
                        $sum += 4;
                        break;
                    case 4:
                        $sum += 5;
                        break;
                    case 5:
                        $sum += 6;
                        break;
                    case 6:
                        $sum += 7;
                        break;
                    default:
                        $sum += 8;
                        break;
                }
            }
        }
    } elseif ($case === 'words') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($roleValues as $value) {
                switch ($value) {
                    case 'admin':
                        $sum += 1;
                        break;
                    case 'editor':
                        $sum += 2;
                        break;
                    case 'user':
                        $sum += 3;
                        break;
                    default:
                        $sum += 4;
                        break;
                }
            }
        }
    } elseif ($case === 'routes') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($methodValues as $value) {
                switch ($value) {
                    case 'GET':
                        $sum += 1;
                        break;
                    case 'POST':
                        $sum += 2;
                        break;
                    case 'PUT':
                        $sum += 3;
                        break;
                    case 'DELETE':
                        $sum += 4;
                        break;
                    case 'PATCH':
                        $sum += 5;
                        break;
                    default:
                        $sum += 6;
                        break;
                }
            }
        }
    } elseif ($case === 'chars') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($keyValues as $value) {
                switch ($value) {
                    case 'a':
                        $sum += 1;
                        break;
                    case 'b':
                        $sum += 2;
                        break;
                    case 'c':
                        $sum += 3;
                        break;
                    case 'x':
                        $sum += 4;
                        break;
                    default:
                        $sum += 5;
                        break;
                }
            }
        }
    } elseif ($case === 'ids') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($idValues as $value) {
                switch ($value) {
                    case 0:
                        $sum += 1;
                        break;
                    case 1:
                        $sum += 2;
                        break;
                    case 2:
                        $sum += 3;
                        break;
                    default:
                        $sum += 4;
                        break;
                }
            }
        }
    } elseif ($case === 'flags') {
        for ($i = 0; $i < $n; ++$i) {
            foreach ($activeValues as $value) {
                switch ($value) {
                    case true:
                        $sum += 1;
                        break;
                    case false:
                        $sum += 2;
                        break;
                }
            }
        }
    }
    return $sum;
}

function main(int $argc, array $argv): void
{
    $n = (int)$argv[1];
    $cases = [
        'code', 'status', 'group', 'dense', 'sparse', 'early', 'multi', 'quantity',
        'role', 'roles', 'staff', 'method', 'verbs', 'letters', 'nested', 'price',
        'numeric', 'numbers', 'loose', 'strings', 'optional', 'active', 'coalesce', 'range',
        'codes', 'accepted', 'types', 'words', 'routes', 'chars', 'ids', 'flags',
    ];
    foreach ($cases as $case) {
        sumSwitches($case, 500);
        $start = hrtime(true);
        $checksum = sumSwitches($case, $n);
        $elapsed = hrtime(true) - $start;
        echo $case, ' ', $checksum, ' ', $elapsed, "\n";
    }
}

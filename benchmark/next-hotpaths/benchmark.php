<?php
function freshLiterals(int $index): int {
    $values = ['north' => [3, 5, 7, 11], 'south' => [13, 17, 19, 23]];
    return (int)$values['north'][$index & 3];
}
function cachedLiterals(int $index): int {
    static $values = ['north' => [3, 5, 7, 11], 'south' => [13, 17, 19, 23]];
    return (int)$values['north'][$index & 3];
}
function nestedRead(array $rows, int $index): int { return (int)$rows[$index & 3]['qty']; }
function clampExpression(int $value, int $offset): int { return min(255, max(0, $value + $offset)); }
function clampControl(int $value, int $offset): int { $sum=$value+$offset; return $sum < 0 ? 0 : ($sum > 255 ? 255 : $sum); }
class AuditEntity { public int $x = 3; public int $scale = 7; }
function propertyMath(AuditEntity $entity, int $value): int { return ($entity->x + $value) * $entity->scale; }
function propertyCastMath(AuditEntity $entity, int $value): int { return ((int)$entity->x + $value) * (int)$entity->scale; }
function runNextAudit(string $case, int $iterations): int {
    $sum = 0;
    switch ($case) {
        case 'literal_construct':
            for ($i=0; $i<$iterations; $i++) { $sum += freshLiterals($i); }
            break;
        case 'literal_cached':
            for ($i=0; $i<$iterations; $i++) { $sum += cachedLiterals($i); }
            break;
        case 'clamp_computed':
            for ($i=0; $i<$iterations; $i++) { $sum += clampExpression(($i & 511)-128, 7); }
            break;
        case 'clamp_control':
            for ($i=0; $i<$iterations; $i++) { $sum += clampControl(($i & 511)-128, 7); }
            break;
        case 'nested_read':
            $rows = [['qty'=>3], ['qty'=>5], ['qty'=>7], ['qty'=>11]];
            for ($i=0; $i<$iterations; $i++) { $sum += nestedRead($rows, $i); }
            break;
        case 'property_arithmetic':
            $entity = new AuditEntity();
            for ($i=0; $i<$iterations; $i++) { $sum += propertyMath($entity, $i & 15); }
            break;
        case 'property_cast':
            $entity = new AuditEntity();
            for ($i=0; $i<$iterations; $i++) { $sum += propertyCastMath($entity, $i & 15); }
            break;
        default:
            throw new RuntimeException('Unknown case');
    }
    return $sum;
}
function auditCpuNs(): int {
    $usage = getrusage();
    return ((int)$usage['ru_utime.tv_sec']+(int)$usage['ru_stime.tv_sec'])*1000000000
        + ((int)$usage['ru_utime.tv_usec']+(int)$usage['ru_stime.tv_usec'])*1000;
}
function main(int $argc, array $argv): void {
    $case = $argv[1];
    $iterations = (int)$argv[2];
    runNextAudit($case, 1000);
    $cpuStart = auditCpuNs();
    $start = hrtime(true);
    $checksum = runNextAudit($case, $iterations);
    $elapsed = hrtime(true)-$start;
    $cpuElapsed = auditCpuNs()-$cpuStart;
    echo json_encode(['case'=>$case,'iterations'=>$iterations,'ns'=>$elapsed,'cpu_ns'=>$cpuElapsed,'checksum'=>$checksum]), "\n";
}

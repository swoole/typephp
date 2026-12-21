--TEST--
Loose literal membership and field predicates retain PHP conversions, references and single evaluation
--FILE--
<?php
declare(strict_types=1);

final class MembershipSource implements ArrayAccess {
    private const TYPES = ['post', 'page', "a\0b"];
    public static function contains(mixed $value): bool {
        return in_array($value, self::TYPES, false);
    }
    public function __get(string $key): mixed {
        echo "get ", $key, "\n";
        if ($key === 'broken') { throw new RuntimeException('broken'); }
        return 'page';
    }
    public function offsetGet(mixed $key): mixed {
        echo "offset ", $key, "\n";
        return $key === 'items' ? [1] : 'post';
    }
    public function offsetExists(mixed $key): bool { return false; }
    public function offsetSet(mixed $key, mixed $value): void {}
    public function offsetUnset(mixed $key): void {}
}

final class MembershipLabel {
    public mixed $owner;
    public function __toString(): string {
        echo "cast\n";
        $this->owner->name = 'changed';
        return 'page';
    }
}

function membershipCheck(mixed $value): void {
    echo (int)MembershipSource::contains($value), (int)in_array($value, [0, 2]),
        (int)in_array($value, ['01', '0e123']), (int)in_array($value, [0, 'page']), "\n";
}

function membershipFields(mixed $row): void {
    var_dump(in_array($row->name, ['post', 'page']));
    var_dump(in_array($row['name'], ['post', 'page'], false));
    var_dump(is_array($row['items']) && is_string($row->name));
    try { in_array($row->broken, ['post']); } catch (RuntimeException $e) { echo "caught\n"; }
}

function membershipTypes(mixed $row): void {
    echo (int)is_null($row['v']), (int)is_array($row['v']), (int)is_bool($row['v']),
        (int)is_int($row['v']), (int)is_float($row['v']), (int)is_object($row['v']),
        (int)is_numeric($row['v']), (int)is_scalar($row['v']), "\n";
}

function membershipComputed(): mixed {
    echo "compute\n";
    return 'page';
}

function membershipObject(mixed $row): void {
    var_dump(in_array($row->name, ['post', 'page']));
    echo $row->name, "\n";
}

function main(): void {
    foreach (['post', "a\0b", 'page', '1', '0e9', 0, 2.0, '2', true, false, null, []] as $value) {
        membershipCheck($value);
    }
    foreach ([null, [], true, 2, 1.5, new stdClass(), '2e3', 'str'] as $v) {
        membershipTypes(['v' => &$v]);
    }
    membershipFields(new MembershipSource());
    var_dump(in_array(membershipComputed(), ['post', 'page']));
    $holder = new stdClass();
    $label = new MembershipLabel();
    $label->owner = $holder;
    $holder->name = $label;
    membershipObject($holder);
}
?>
--EXPECT--
1000
1000
1001
0010
0111
0111
0100
0100
1111
0101
0101
0000
10000000
01000000
00100001
00010011
00001011
00000100
00000011
00000001
get name
bool(true)
offset name
bool(true)
offset items
get name
bool(true)
get broken
caught
compute
bool(true)
cast
cast
bool(true)
changed

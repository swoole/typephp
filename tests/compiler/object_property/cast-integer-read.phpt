--TEST--
Object and array casts preserve property visibility, shared values and dynamic integer reads
--FILE--
<?php
class CastRecord {
    public int $id = 2;
    private int $hidden = 3;
}
function main(): void {
    $data = ['id' => 4];
    $sum = 0;
    for ($i = 0; $i < 4; ++$i) {
        $data['id'] = $i;
        $object = (object) $data;
        $data['id'] = 100;
        $sum += $object->id;
        $object->id = '3';
        $sum += $object->id;
    }
    echo $sum, '/', $data['id'], "\n";
    $record = new CastRecord();
    for ($i = 0; $i < 3; ++$i) {
        $snapshot = (array) $record;
        $record->id++;
        echo count($snapshot), '/', $snapshot['id'], "\n";
    }
}
?>
--EXPECT--
18/100
2/2
2/3
2/4

--TEST--
Object JSON decoding preserves stdClass properties and native errors
--FILE--
<?php

function main(): void
{
    $json = '{"0":"zero","-2":"two","":{},"x":[{},[]],"a\u0000b":"v","x":[{"id":7},[]]}';
    $obj = json_decode($json);
    var_dump($obj instanceof stdClass);
    var_dump($obj->{'0'} === 'zero', $obj->{'-2'} === 'two', $obj->{''} instanceof stdClass);
    var_dump($obj->x[0]->id === 7, $obj->x[1] === [], $obj->{"a\0b"} === 'v');
    var_dump($json->jsonDecodeToObject() == $obj);
    var_dump($json->jsonDecodeToObject(flags: JSON_THROW_ON_ERROR) == $obj);
    var_dump(json_decode($json, false, 512, JSON_OBJECT_AS_ARRAY) == $obj);
    var_dump(json_decode('{"a":[{}]}', false, 3) === null && json_last_error() === JSON_ERROR_DEPTH);
    $bad = '[{"v":1},{"\u0000bad":2}]';
    var_dump(json_decode($bad) === null && json_last_error() === JSON_ERROR_INVALID_PROPERTY_NAME);
    $ok = json_decode('{"ok":true}', null, 512, JSON_THROW_ON_ERROR);
    var_dump($ok->ok, json_last_error() === JSON_ERROR_INVALID_PROPERTY_NAME);
    try {
        json_decode($bad, false, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $e) {
        var_dump($e->getCode() === JSON_ERROR_INVALID_PROPERTY_NAME);
    }
    var_dump(is_array(json_decode($bad, true)), json_last_error() === JSON_ERROR_NONE);
}
?>
--EXPECT--
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)

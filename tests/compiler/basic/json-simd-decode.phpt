--TEST--
Associative JSON decoding preserves values, error state and Zend fallback semantics
--FILE--
<?php

function main(): void
{
    $json = '{"k":[true,null,"x\u0000y",0.25],"01":"a","-2":1,"-2":2}';
    json_decode('{', true);
    $saved = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    var_dump(json_last_error() === JSON_ERROR_SYNTAX);
    var_dump(json_decode('{"k":[]}', true) === ['k' => []]);
    var_dump(json_last_error() === JSON_ERROR_NONE);
    var_dump($saved === ['k' => [true, null, "x\0y", 0.25], '01' => 'a', -2 => 2]);
    var_dump($json->jsonDecode() === $saved);
    var_dump(json_decode($json, null, 512, JSON_OBJECT_AS_ARRAY) === $saved);
    var_dump(json_decode($json, false) instanceof stdClass);
    var_dump(json_decode("[[]]", true, 2) === null && json_last_error() === JSON_ERROR_DEPTH);
    var_dump(json_decode("[[]]", true, 3) === [[]]);
    var_dump(json_decode("\xef\xbb\xbf{}", true) === null && json_last_error() === JSON_ERROR_SYNTAX);
    var_dump(json_decode('9223372036854775808', true, 512, JSON_BIGINT_AS_STRING) === '9223372036854775808');
    var_dump(json_decode("\"a\xff\"", true, 512, JSON_INVALID_UTF8_IGNORE) === 'a');
    try {
        json_decode('["\ud800"]', true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $error) {
        var_dump($error->getCode() === JSON_ERROR_UTF16);
    }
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

--TEST--
Native class: long-running allocation triggers automatic tracing collection
--FILE--
<?php

#[Native]
class NativeGcThresholdValue
{
    public function __destruct()
    {
        global $nativeGcFinalized;
        $nativeGcFinalized++;
    }
}

function main(): void
{
    global $nativeGcFinalized;
    $nativeGcFinalized = 0;
    // Cross the 1 MiB probe threshold, but stay well below the previous 16 MiB budget.
    for ($i = 0; $i < 100000; $i++) {
        $value = new NativeGcThresholdValue();
    }
    var_dump($nativeGcFinalized > 0);
}

?>
--EXPECT--
bool(true)

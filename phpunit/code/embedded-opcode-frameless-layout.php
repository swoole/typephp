<?php

// Simulate a CLI/embed frameless-table mismatch without changing the host PHP
// installation. Only run the simulation after proving that the generated
// opcodes were loaded, rather than recompiling the source in the reader.
$library = PHP_OS_FAMILY === 'Windows'
    ? dirname(PHP_BINARY) . DIRECTORY_SEPARATOR . (PHP_ZTS ? 'php8ts.dll' : 'php8.dll')
    : null;
$executorBacktraceFields = PHP_VERSION_ID >= 80500
    ? 'bool fatal_error_backtrace_on; Zval last_fatal_error_backtrace;'
    : '';
$ffi = FFI::cdef(<<<C
typedef struct { uint32_t refcount; uint32_t type_info; uintptr_t hash; size_t length; char value[1]; } ZendString;
typedef struct { unsigned char type; unsigned char arg_flags[3]; uint32_t flags; ZendString *name; } ZendFunction;
typedef struct { uintptr_t value; uint32_t type_info; uint32_t extra; } Zval;
typedef struct { Zval value; uintptr_t hash; ZendString *key; } Bucket;
typedef struct {
    uint32_t refcount, type_info, flags, table_mask;
    Bucket *data;
    uint32_t used, elements, table_size, internal_pointer;
    int64_t next_free_element;
    void *destructor;
} HashTable;
typedef struct {
    Zval uninitialized, error;
    void *symbol_table_cache[32];
    void *symbol_table_cache_limit, *symbol_table_cache_pointer;
    HashTable symbol_table, included_files;
    void *bailout;
    int error_reporting;
    $executorBacktraceFields
    int exit_status;
    HashTable *function_table;
} ExecutorGlobals;
void zend_hash_rehash(HashTable *table);
extern ZendFunction **zend_flf_functions;
extern void **zend_flf_handlers;
extern char zend_system_id[32];
C . (PHP_ZTS ? "\nextern size_t executor_globals_offset;\nvoid *tsrm_get_ls_cache(void);"
    : "\nextern ExecutorGlobals executor_globals;"), $library);

$header = file_get_contents($argv[2], false, null, 0, 40);
if (strlen($header) !== 40 || substr($header, 0, 8) !== "OPCACHE\0") {
    throw new RuntimeException('Invalid test opcode cache header');
}
// TypePHP's loader intentionally ignores this identifier: build OPcache hooks
// and runtime hooks differ. Mirror that policy in a test-only cache copy for
// Zend's stricter reader. Both processes use the same PHP_BINARY and ABI.
$systemId = FFI::string($ffi->zend_system_id, 32);
$cachedSystemId = substr($header, 8, 32);
if ($systemId !== $cachedSystemId) {
    $runtimeCache = str_replace(
        '/' . $cachedSystemId . '/', '/' . $systemId . '/', str_replace('\\', '/', $argv[2]), $replacements,
    );
    if ($replacements !== 1) {
        throw new RuntimeException('Invalid test opcode cache path');
    }
    $directory = dirname($runtimeCache);
    if (!is_dir($directory)) {
        mkdir($directory, 0777, true);
    }
    $bytes = file_get_contents($argv[2]);
    file_put_contents($runtimeCache, substr_replace($bytes, $systemId, 8, 32));
}
$origin = require $argv[1];
if ($origin !== 'cached') {
    throw new RuntimeException('OPcache did not replay the generated cache');
}

// Reorder two ordinary function-table buckets while keeping lookup by name
// valid. INIT_FCALL's cached bucket offsets must not survive serialization.
$globals = PHP_ZTS
    ? $ffi->cast('ExecutorGlobals *', $ffi->cast('char *', $ffi->tsrm_get_ls_cache()) + $ffi->executor_globals_offset)
    : FFI::addr($ffi->executor_globals);
$table = $globals->function_table;
$implode = $lcfirst = null;
for ($index = 0; $index < $table->used; ++$index) {
    $bucket = $table->data[$index];
    if (($bucket->value->type_info & 0xff) === 0 || FFI::isNull($bucket->key)) {
        continue;
    }
    $name = FFI::string(FFI::addr($bucket->key->value[0]), $bucket->key->length);
    if ($name === 'implode') {
        $implode = $index;
    } elseif ($name === 'lcfirst') {
        $lcfirst = $index;
    }
}
if ($implode === null || $lcfirst === null) {
    throw new RuntimeException('Missing ordinary string functions');
}
$swapBuckets = static function () use ($ffi, $table, $implode, $lcfirst): void {
    $temporary = $ffi->new('Bucket');
    FFI::memcpy(FFI::addr($temporary), FFI::addr($table->data[$implode]), FFI::sizeof($temporary));
    FFI::memcpy(FFI::addr($table->data[$implode]), FFI::addr($table->data[$lcfirst]), FFI::sizeof($temporary));
    FFI::memcpy(FFI::addr($table->data[$lcfirst]), FFI::addr($temporary), FFI::sizeof($temporary));
    $ffi->zend_hash_rehash($table);
};

$contains = $starts = null;
for ($index = 0; !FFI::isNull($ffi->zend_flf_functions[$index]); ++$index) {
    $name = $ffi->zend_flf_functions[$index]->name;
    $text = FFI::string(FFI::addr($name->value[0]), $name->length);
    if ($text === 'str_contains') {
        $contains = $index;
    } elseif ($text === 'str_starts_with') {
        $starts = $index;
    }
}
if ($contains === null || $starts === null) {
    throw new RuntimeException('Missing frameless string handlers');
}
$indices = [$contains, $starts];
$handlers = [];
foreach ($indices as $index) {
    $handlers[] = $ffi->cast('uintptr_t', $ffi->zend_flf_handlers[$index])->cdata;
}
foreach ($indices as $position => $index) {
    $ffi->zend_flf_handlers[$index] = $ffi->cast('void *', $handlers[1 - $position]);
}
$swapBuckets();
try {
    $result = embeddedBuiltinCalls('AbZ');
} finally {
    $swapBuckets();
    foreach ($indices as $position => $index) {
        $ffi->zend_flf_handlers[$index] = $ffi->cast('void *', $handlers[$position]);
    }
}
echo json_encode($result);

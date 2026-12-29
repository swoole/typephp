# PHPX JSON decode benchmark

The Linux embed driver calls the built-in `json_decode` and the actual PHPX
`php::fn::json_decode` in a single request. It registers two temporary functions
for this executable only. The comparison uses the PHPX runtime directly and
does not require PHP source changes or any extra PHP extension.

## Build and run

Use matching PHP 8.5 NTS CLI, headers and embed library, plus a Release build of
PHPX with the default `PHPX_WITH_SIMDJSON=ON`. Follow the repository's resource
and serialization rules for compilation and linking. The tested GCC settings
are C++17, `-O3 -DNDEBUG` and the following paths and libraries.

- Compile `runtime.cc` with the output of `php-config --includes`, plus the
  PHPX directories `include`, `src/misc`, `thirdparty/wren-gc/include`,
  `thirdparty/mpdecimal/libmpdec` and `thirdparty/mpdecimal/libmpdec++`.
- Link the object against the PHPX and PHP library directories using
  `-lphpx -lphp -pthread -lgmp -lgmpxx -lmpfr -lmpdecimal -lwren_gc`.
  Set the runtime search path to the same libraries and verify with `ldd`.
- From the compiler repository root, run the executable using a clean
  `php.ini` and an empty `PHP_INI_SCAN_DIR`. Pass optional paths to valid JSON
  documents after the executable. Use `--verify` before the paths to skip
  timing. Pin the process to one CPU for repeatable measurements.

## What is measured

Each run checks PHP serialization, exception code and message, and the previous
JSON error state against Zend. The cases cover escaped characters, Unicode,
invalid strings, depth, numeric boundaries, associative arrays and objects.
Before timing, the driver also checks each complete input and probes whether
the decoder can materialize it directly in the requested mode. Each file is
measured as both an associative array and a tree of stdClass objects. The
latter row has the suffix `-objects`. JSON lists remain PHP arrays in both modes.

The same PHP loop invokes both functions with four arguments. Timings include
argument handling, parsing, PHP value construction and destruction. File I/O,
input generation, comparison and the separate fast-path probe are excluded.
The PHPX bridge adds a function call and a result copy by reference.
`getrusage()` measures process user plus system CPU time. After calibration and
one warm-up round, the driver alternates the call order over twelve rounds and
reports the median CPU nanoseconds per call. Speedup is Zend time divided by
PHPX time. Application CPU savings also depend on the fraction spent decoding.

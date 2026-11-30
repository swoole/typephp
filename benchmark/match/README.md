# Match lowering benchmark

The cases isolate nested match conditions with native integer variables,
native integer expressions, mixed values, and 64 integer labels. Inputs change
on every iteration and the program prints a checksum. Timing uses `hrtime()`
inside the process after warm-up, excluding process startup.

With a matching PHP/PHPX installation, from this directory:

```sh
php ../../bin/tpc.php project.yml --job 1 --no-progress -o match_benchmark
./match_benchmark match_nested_expr 10000000
php -d opcache.enable_cli=1 -d opcache.jit_buffer_size=0 run.php match_nested_expr 10000000
```

Available cases: `match_nested_small`, `match_nested_expr`,
`match_nested_mixed`, `match_nested_64`, and `match_flat_64`.
For ten million iterations their expected checksums are respectively
`247500000`, `247500000`, `247500000`, `80000000`, and `12968750`.
Ensure OPcache is loaded for the Zend comparison. Match the PHP version,
debug/ZTS mode and runtime libraries; debug builds are not representative of
production PHP performance.

Build the baseline and candidate into separate directories with identical
compiler flags. Alternate execution order, discard a warm-up round and compare
medians of at least nine samples, checking every checksum. Dense integer cases
can be reduced to lookup tables or vectorized by the C++ optimizer; these are
isolated workloads, not application-wide speedups.

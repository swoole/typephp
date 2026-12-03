#!/usr/bin/env bash
set -euo pipefail
native=$1
before_lib=$2
after_lib=$3
zend=$4
source_dir=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)
rounds=${TYPEPHP_BENCH_ROUNDS:-10}
items=${TYPEPHP_BENCH_ITEMS:-16777216}
cpu=${TYPEPHP_BENCH_CPU:-0}
engines=(before after zend)
for ((round = 0; round < rounds; ++round)); do
    for kind in int float numeric-string numeric-float-string; do
        for ((i = 0; i < 3; ++i)); do
            engine=${engines[$(((round + i) % 3))]}
            printf '%s\t%s\t' "$round" "$engine"
            if [[ $engine == zend ]]; then
                taskset -c "$cpu" "$zend" -n -d opcache.enable_cli=1 -d opcache.jit_buffer_size=0 -d opcache.file_update_protection=0 "$source_dir/run.php" map "$kind" packed 4096 "$((items / 4096))"
            else
                lib=$before_lib
                if [[ $engine == after ]]; then lib=$after_lib; fi
                taskset -c "$cpu" env LD_LIBRARY_PATH="$lib:${LD_LIBRARY_PATH:-}" "$native" map "$kind" packed 4096 "$((items / 4096))"
            fi
        done
    done
done

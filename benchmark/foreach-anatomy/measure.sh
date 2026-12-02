#!/usr/bin/env bash
set -euo pipefail
native=$1
zend=$2
probes=$3
source_dir=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)
rounds=${TYPEPHP_BENCH_ROUNDS:-10}
items=${TYPEPHP_BENCH_ITEMS:-8388608}
affinity=()
if [[ -n ${TYPEPHP_BENCH_CPU:-} ]]; then affinity=(taskset -c "$TYPEPHP_BENCH_CPU"); fi
engines=(native base fused scalar zend)
for ((round = 0; round < rounds; ++round)); do
    for size in 64 4096; do
        for name in scan math append append_int map map_int keys for; do
            for ((i = 0; i < ${#engines[@]}; ++i)); do
                engine=${engines[$(((round + i) % ${#engines[@]}))]}
                printf '%s\t%s\t' "$round" "$engine"
                if [[ $engine == zend ]]; then
                    "${affinity[@]}" "$zend" -n -d opcache.enable_cli=1 -d opcache.jit_buffer_size=0 -d opcache.file_update_protection=0 "$source_dir/run.php" "$name" "$size" "$((items / size))"
                elif [[ $engine == native ]]; then
                    "${affinity[@]}" "$native" "$name" "$size" "$((items / size))"
                else
                    "${affinity[@]}" env LD_PRELOAD="$probes/$engine.so" "$native" "$name" "$size" "$((items / size))"
                fi
            done
        done
    done
done

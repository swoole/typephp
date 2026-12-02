#!/usr/bin/env bash
set -euo pipefail
native=$1
before_lib=$2
after_lib=$3
zend=$4
source_dir=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)
rounds=${TYPEPHP_BENCH_ROUNDS:-10}
items=${TYPEPHP_BENCH_ITEMS:-8388608}
cpu=${TYPEPHP_BENCH_CPU:-0}
engines=(before after zend)
specs=(
    'scan int packed 4096' 'copy int packed 4096' 'keys int packed 4096'
    'filter int packed 4096' 'map int packed 4096' 'reduce int packed 4096'
    'assign int packed 4096'
    'scan float packed 4096' 'copy float packed 4096' 'map float packed 4096'
    'reduce float packed 4096'
    'scan string packed 4096' 'copy string packed 4096' 'keys string packed 4096'
    'assign string packed 4096'
    'copy array packed 4096' 'copy object packed 4096'
    'copy string mixed 4096' 'keys string mixed 4096'
    'copy int holes 4096' 'keys int holes 4096' 'copy object mixed 4096'
    'scan int packed 64' 'copy int packed 64' 'keys int packed 64' 'map int packed 64'
    'control int packed 4096'
)
for ((round = 0; round < rounds; ++round)); do
    for spec in "${specs[@]}"; do
        read -r name kind shape size <<< "$spec"
        for ((i = 0; i < ${#engines[@]}; ++i)); do
            engine=${engines[$(((round + i) % ${#engines[@]}))]}
            printf '%s\t%s\t' "$round" "$engine"
            if [[ $engine == zend ]]; then
                taskset -c "$cpu" "$zend" -n -d opcache.enable_cli=1 -d opcache.jit_buffer_size=0 -d opcache.file_update_protection=0 "$source_dir/run.php" "$name" "$kind" "$shape" "$size" "$((items / size))"
            else
                lib=$before_lib
                if [[ $engine == after ]]; then lib=$after_lib; fi
                binary=$native
                if [[ $engine == after ]]; then binary=${TYPEPHP_BENCH_AFTER_BINARY:-$native}; fi
                taskset -c "$cpu" env LD_LIBRARY_PATH="$lib:${LD_LIBRARY_PATH:-}" "$binary" "$name" "$kind" "$shape" "$size" "$((items / size))"
            fi
        done
    done
done

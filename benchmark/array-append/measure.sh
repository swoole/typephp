#!/usr/bin/env bash
set -euo pipefail
if (( $# != 5 )); then
    printf 'Usage: %s BEFORE_BINARY AFTER_BINARY BEFORE_LIBRARY AFTER_LIBRARY PHP\n' "$0" >&2
    exit 2
fi
before_binary=$1
after_binary=$2
before_library=$3
after_library=$4
zend=$5
benchmark_dir=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)
rounds=${TYPEPHP_BENCH_ROUNDS:-10}
items=${TYPEPHP_BENCH_ITEMS:-16777216}
cpu=${TYPEPHP_BENCH_CPU:-2}
engines=(before library header after zend)
case ${TYPEPHP_BENCH_SUITE:-runtime} in
    runtime)
        source_dir=$benchmark_dir/foreach-runtime
        specs=(
            'scan int packed 4096' 'keys int packed 4096'
            'copy int packed 4096' 'copy string packed 4096'
            'copy array packed 4096' 'copy object packed 4096'
            'map int packed 4096' 'reduce float packed 4096'
        )
        ;;
    capacity)
        source_dir=$benchmark_dir/array-capacity
        specs=('for 64' 'for 4096' 'for 65536' 'foreach 4096')
        ;;
    *) printf 'Unknown TYPEPHP_BENCH_SUITE\n' >&2; exit 2;;
esac
for ((round = 0; round < rounds; ++round)); do
    for spec in "${specs[@]}"; do
        read -r -a parameters <<< "$spec"
        size=${parameters[${#parameters[@]} - 1]}
        parameters+=("$((items / size))")
        for ((i = 0; i < ${#engines[@]}; ++i)); do
            engine=${engines[$(((round + i) % ${#engines[@]}))]}
            printf '%s\t%s\t' "$round" "$engine"
            if [[ $engine == zend ]]; then
                taskset -c "$cpu" "$zend" -n -d opcache.enable_cli=1 -d opcache.jit_buffer_size=0 -d opcache.file_update_protection=0 "$source_dir/run.php" "${parameters[@]}"
            else
                binary=$before_binary
                library=$before_library
                case $engine in
                    library) library=$after_library;;
                    header) binary=$after_binary;;
                    after) binary=$after_binary; library=$after_library;;
                esac
                taskset -c "$cpu" env LD_LIBRARY_PATH="$library:${LD_LIBRARY_PATH:-}" "$binary" "${parameters[@]}"
            fi
        done
    done
done

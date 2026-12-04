#!/usr/bin/env bash
set -euo pipefail
# Use matching SDK RUNPATHs; keep PHPX out of a shared LD_LIBRARY_PATH.
typephp_before=$1
typephp_after=$2
typephp_zend=$3
typephp_dir=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)
typephp_affinity=()
if [[ -n ${TYPEPHP_BENCH_CPU:-} ]]; then typephp_affinity=(taskset -c "$TYPEPHP_BENCH_CPU"); fi
typephp_engines=(before after zend)
for typephp_round in {0..9}; do
    for typephp_case in unpack unpack_star unpack_named_star unpack_fixed unpack_little unpack_floats unpack_floats_decode unpack_floats_typed unpack_text unpack_dynamic_star header; do
        for ((typephp_index=0; typephp_index<3; ++typephp_index)); do
            typephp_engine=${typephp_engines[$(((typephp_round+typephp_index)%3))]}
            printf '%s\t%s\t' "$typephp_round" "$typephp_engine"
            case $typephp_engine in
                before) "${typephp_affinity[@]}" "$typephp_before" "$typephp_case" 1048576 16;;
                after) "${typephp_affinity[@]}" "$typephp_after" "$typephp_case" 1048576 16;;
                zend) "${typephp_affinity[@]}" "$typephp_zend" -n -d opcache.enable_cli=1 -d opcache.jit_buffer_size=0 -d opcache.file_update_protection=0 "$typephp_dir/run.php" "$typephp_case" 1048576 16;;
            esac
        done
    done
done

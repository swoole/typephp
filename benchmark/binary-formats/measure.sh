#!/usr/bin/env bash
set -euo pipefail
# Each native executable must use its own SDK through RUNPATH. A shared
# PHPX directory in LD_LIBRARY_PATH would invalidate this comparison.
typephp_before=$1
typephp_after=$2
typephp_zend=$3
typephp_dir=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)
typephp_affinity=()
if [[ -n ${TYPEPHP_BENCH_CPU:-} ]]; then typephp_affinity=(taskset -c "$TYPEPHP_BENCH_CPU"); fi
typephp_engines=(before after zend)
for typephp_round in {0..9}; do
    for typephp_case in header packet segments unpack unpack_star dynamic; do
        typephp_lengths=16
        if [[ $typephp_case == packet || $typephp_case == segments ]]; then typephp_lengths='16 256'; fi
        for typephp_length in $typephp_lengths; do
            for ((typephp_index=0; typephp_index<3; ++typephp_index)); do
                typephp_engine=${typephp_engines[$(((typephp_round+typephp_index)%3))]}
                printf '%s\t%s\t' "$typephp_round" "$typephp_engine"
                case $typephp_engine in
                    before) "${typephp_affinity[@]}" "$typephp_before" "$typephp_case" 1048576 "$typephp_length";;
                    after) "${typephp_affinity[@]}" "$typephp_after" "$typephp_case" 1048576 "$typephp_length";;
                    zend) "${typephp_affinity[@]}" "$typephp_zend" -n -d opcache.enable_cli=1 -d opcache.jit_buffer_size=0 -d opcache.file_update_protection=0 "$typephp_dir/run.php" "$typephp_case" 1048576 "$typephp_length";;
                esac
            done
        done
    done
done

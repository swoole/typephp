#!/usr/bin/env bash
set -euo pipefail
typephp_before=$1
typephp_storage=$2
typephp_fused=$3
typephp_zend=$4
typephp_dir=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)
typephp_iterations=${TYPEPHP_BENCH_ITERATIONS:-4194304}
typephp_cases=${TYPEPHP_BENCH_CASES:-'byte_ord byte_pair byte_equal string_element strict_integer packed4_string scalar_control'}
typephp_affinity=()
if [[ -n ${TYPEPHP_BENCH_CPU:-} ]]; then typephp_affinity=(taskset -c "$TYPEPHP_BENCH_CPU"); fi
typephp_engines=(before storage fused zend)
for typephp_round in {0..9}; do
    for typephp_case in $typephp_cases; do
        for ((typephp_index=0; typephp_index<4; ++typephp_index)); do
            typephp_engine=${typephp_engines[$(((typephp_round+typephp_index)%4))]}
            printf '%s\t%s\t' "$typephp_round" "$typephp_engine"
            case $typephp_engine in
                zend) "${typephp_affinity[@]}" "$typephp_zend" -n -d opcache.enable_cli=1 -d opcache.jit_buffer_size=0 -d opcache.file_update_protection=0 "$typephp_dir/run.php" "$typephp_case" "$typephp_iterations";;
                before) "${typephp_affinity[@]}" "$typephp_before" "$typephp_case" "$typephp_iterations";;
                storage) "${typephp_affinity[@]}" "$typephp_storage" "$typephp_case" "$typephp_iterations";;
                fused) "${typephp_affinity[@]}" "$typephp_fused" "$typephp_case" "$typephp_iterations";;
            esac
        done
    done
done

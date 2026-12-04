#!/usr/bin/env bash
set -euo pipefail
# Keep PHPX directories out of a shared LD_LIBRARY_PATH: each executable
# must load its matching SDK through its own RPATH (verify with the loader).
typephp_before_ord=$1
typephp_after_ord=$2
typephp_before_chr=$3
typephp_after_chr=$4
typephp_zend=$5
typephp_dir=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)
typephp_affinity=()
if [[ -n ${TYPEPHP_BENCH_CPU:-} ]]; then typephp_affinity=(taskset -c "$TYPEPHP_BENCH_CPU"); fi
typephp_engines=(before after zend)
for typephp_round in {0..9}; do
    for typephp_case in byte_ord byte_pair byte_equal chr_int chr_mixed encode append xor; do
        typephp_lengths=256
        if [[ $typephp_case == encode || $typephp_case == append || $typephp_case == xor ]]; then
            typephp_lengths='32 256 4096'
        fi
        for typephp_length in $typephp_lengths; do
            for ((typephp_index=0; typephp_index<3; ++typephp_index)); do
                typephp_engine=${typephp_engines[$(((typephp_round+typephp_index)%3))]}
                printf '%s\t%s\t' "$typephp_round" "$typephp_engine"
                if [[ $typephp_case == byte_* ]]; then
                    case $typephp_engine in
                        before) "${typephp_affinity[@]}" "$typephp_before_ord" "$typephp_case" 4194304;;
                        after) "${typephp_affinity[@]}" "$typephp_after_ord" "$typephp_case" 4194304;;
                        zend) "${typephp_affinity[@]}" "$typephp_zend" -n -d opcache.enable_cli=1 -d opcache.jit_buffer_size=0 -d opcache.file_update_protection=0 "$typephp_dir/run.php" "$typephp_case" 4194304;;
                    esac
                else
                    case $typephp_engine in
                        before) "${typephp_affinity[@]}" "$typephp_before_chr" "$typephp_case" 4194304 "$typephp_length";;
                        after) "${typephp_affinity[@]}" "$typephp_after_chr" "$typephp_case" 4194304 "$typephp_length";;
                        zend) "${typephp_affinity[@]}" "$typephp_zend" -n -d opcache.enable_cli=1 -d opcache.jit_buffer_size=0 -d opcache.file_update_protection=0 "$typephp_dir/chr-run.php" "$typephp_case" 4194304 "$typephp_length";;
                    esac
                fi
            done
        done
    done
done

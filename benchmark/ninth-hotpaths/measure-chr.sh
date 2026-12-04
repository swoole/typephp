#!/usr/bin/env bash
set -euo pipefail
typephp_before=$1
typephp_prototype=$2
typephp_zend=$3
typephp_dir=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)
typephp_bytes=${TYPEPHP_BENCH_BYTES:-4194304}
typephp_affinity=()
if [[ -n ${TYPEPHP_BENCH_CPU:-} ]]; then typephp_affinity=(taskset -c "$TYPEPHP_BENCH_CPU"); fi
typephp_engines=(before prototype zend)
for typephp_round in {0..9}; do
    for typephp_case in chr_int chr_mixed encode append xor; do
        typephp_lengths='32 256 4096'
        if [[ $typephp_case == chr_* ]]; then typephp_lengths=256; fi
        for typephp_length in $typephp_lengths; do
            for ((typephp_index=0; typephp_index<3; ++typephp_index)); do
                typephp_engine=${typephp_engines[$(((typephp_round+typephp_index)%3))]}
                printf '%s\t%s\t' "$typephp_round" "$typephp_engine"
                case $typephp_engine in
                    zend) "${typephp_affinity[@]}" "$typephp_zend" -n -d opcache.enable_cli=1 -d opcache.jit_buffer_size=0 -d opcache.file_update_protection=0 "$typephp_dir/chr-run.php" "$typephp_case" "$typephp_bytes" "$typephp_length";;
                    before) "${typephp_affinity[@]}" "$typephp_before" "$typephp_case" "$typephp_bytes" "$typephp_length";;
                    prototype) "${typephp_affinity[@]}" "$typephp_prototype" "$typephp_case" "$typephp_bytes" "$typephp_length";;
                esac
            done
        done
    done
done

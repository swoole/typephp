#!/usr/bin/env python3
"""Check exact baseline preservation and explicitly record existing Zend gaps."""
import json
from pathlib import Path
import sys

work = Path(sys.argv[1]).resolve()
before, prototype, zend, regular = [json.loads((work / (name + '.json')).read_text())
                                  for name in ('before', 'prototype', 'zend', 'zend-regular')]
assert before == prototype, 'Prototype changes existing semantics'
assert [len(group) for group in before] == [12, 49, 25]
assert before[0][:6] == zend[0][:6] and before[2] == zend[2]
assert before[0][6:] == [True, 0, 4, False, 0, 0], 'Existing fixed-property reset behavior changed'
assert before[1] == regular[1], 'Float selection differs from ordinary Zend dispatch'
comparison = {
    'prototype_matches_all_baseline_results': True,
    'initialized_and_reference_property_results_match_zend': True,
    'integer_boundary_pairs_match_zend': True,
    'all_float_pairs_match_ordinary_zend_dispatch': True,
    'float_pair_indices_differing_from_direct_zend': [i for i, pair in enumerate(before[1]) if pair != zend[1][i]],
    'unset_property_indices_differing_from_zend': [i for i, value in enumerate(before[0]) if value != zend[0][i]],
    'limits': [
        'Fixed TypePHP properties restore defaults/zero on unset; Zend retains an uninitialized state.',
        'Regular and frameless Zend float min/max differ for NaN and signed zero; the baseline uses regular calls.',
        'Prototype domain is known mutable public properties, not arbitrary hooks/visibility/lazy receivers.',
    ],
}
(work / 'comparison.json').write_text(json.dumps(comparison, indent=2) + '\n')
print(json.dumps(comparison, indent=2))

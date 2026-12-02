#!/usr/bin/env python3
"""Require type-sensitive equality, including all isolated factory variants."""
import json
from pathlib import Path
import sys

work = Path(sys.argv[1]).resolve()
names = ('before', 'prototype', 'factory-after', 'factory-bulk', 'zend')
data = [json.loads((work / (name + '.json')).read_text()) for name in names]
canonical = lambda value: json.dumps(value, sort_keys=True, separators=(',', ':'), ensure_ascii=True)
assert all(canonical(value) == canonical(data[0]) for value in data)
assert [len(group) for group in data[0]] == [30, 3, 327]
print('360 observations match baseline, prototype, both isolated factories and Zend')

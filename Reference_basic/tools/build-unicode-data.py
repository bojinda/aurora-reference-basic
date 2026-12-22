"""Export the pinned Unicode 16 data used by the PHP heading detector."""
import json
from pathlib import Path
import unicodedata as ud

if ud.unidata_version != '16.0.0':
    raise SystemExit('Use the qualified CPython 3.14 Unicode data.')
decompositions, classes, pairs, fold, canonical = {}, {}, {}, {}, {}
heading_sets = {name: [] for name in ('letters', 'numbers', 'decimal', 'marks', 'upper')}
for number in range(0x110000):
    char = chr(number)
    if char.isalpha():
        heading_sets['letters'].append(number)
    elif char.isdecimal():
        heading_sets['decimal'].append(number)
    elif char.isalnum():
        heading_sets['numbers'].append(number)
    if ud.category(char) == 'Mn':
        heading_sets['marks'].append(number)
    if char.isupper():
        heading_sets['upper'].append(number)
    if number < 128:
        continue
    direct = ud.decomposition(char).split()
    separated = ud.normalize('NFKD', char)
    if separated != char and not 0xac00 <= number <= 0xd7a3:
        decompositions[char] = separated
        if (decomposed := ud.normalize('NFD', char)) != char:
            canonical[char] = decomposed
    if klass := ud.combining(char):
        classes[char] = klass
    if len(direct) == 2 and not direct[0].startswith('<'):
        pair = ''.join(chr(int(part, 16)) for part in direct)
        if ud.normalize('NFC', pair) == char:
            pairs[pair] = char
    if char.casefold() != char:
        fold[char] = char.casefold()


def character_class(numbers):
    """Render sorted Unicode points as a fragment of a PCRE character class."""
    ranges = []
    start = last = numbers[0]
    for point in numbers[1:]:
        if point == last + 1:
            last = point
            continue
        ranges.append((start, last))
        start = last = point
    ranges.append((start, last))
    return ''.join(fr'\x{{{start:x}}}' + (fr'-\x{{{end:x}}}' if end != start else '')
                   for start, end in ranges)


headings = {name: character_class(points) for name, points in heading_sets.items()}
target = Path(__file__).resolve().parents[1] / 'plugin/aurora-reference-basic/resources/unicode-16.json'
target.parent.mkdir(exist_ok=True)
target.write_text(json.dumps([decompositions, classes, pairs, fold, canonical, headings],
                             ensure_ascii=False, separators=(',', ':')) + '\n', encoding='utf-8')

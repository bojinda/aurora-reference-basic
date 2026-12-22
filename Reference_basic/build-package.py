"""Build the Basic installer and corresponding source ZIP from a clean export."""
import argparse
from hashlib import sha256
from pathlib import Path
import re
import stat
from zipfile import ZipFile, ZipInfo, ZIP_STORED


def write_archive(destination, entries):
    """Write a ZIP with fixed timestamps, modes, ordering and compression."""
    inventory = []
    with ZipFile(destination, 'w', compression=ZIP_STORED) as archive:
        for name, path in sorted(entries.items()):
            data = path if isinstance(path, bytes) else path.read_bytes()
            item = ZipInfo(name)
            item.create_system = 3
            item.external_attr = (stat.S_IFREG | 0o644) << 16
            archive.writestr(item, data)
            inventory.append(f'{sha256(data).hexdigest()}  {name}\n')
    destination.with_suffix('.sha256').write_text(''.join(inventory), encoding='utf-8', newline='\n')


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('output', type=Path)
    args = parser.parse_args()
    output = args.output.resolve()
    source = Path(__file__).resolve().parent
    if output.is_relative_to(source):
        parser.error('Use an output directory outside Reference_basic.')
    plugin_parent = source / 'plugin'
    plugin = plugin_parent / 'aurora-reference-basic'
    header = (plugin / 'aurora-reference-basic.php').read_text(encoding='utf-8')
    readme = (plugin / 'readme.txt').read_text(encoding='utf-8')
    versions = [
        re.search(r'^ \* Version: (\d+\.\d+\.\d+)$', header, re.M),
        re.search(r"^const VERSION = '(\d+\.\d+\.\d+)';$", header, re.M),
        re.search(r'^Stable tag: (\d+\.\d+\.\d+)$', readme, re.M),
    ]
    if not all(versions) or len({m[1] for m in versions}) != 1:
        parser.error('The plugin header, version constant and readme must agree.')
    version = versions[0][1]
    top_files = [plugin / name for name in ('aurora-reference-basic.php', 'uninstall.php', 'LICENSE', 'NOTICE.txt', 'readme.txt')]
    contents = [*top_files, *sorted((plugin / 'assets').glob('*.css')),
                *sorted((plugin / 'assets').glob('*.js')), *sorted((plugin / 'src').glob('*.php')),
                *sorted((plugin / 'resources').glob('*.txt')), plugin / 'resources/unicode-16.json',
                plugin / 'resources/cl100k_base.tiktoken']
    if any(p.is_symlink() or not p.is_file() for p in contents):
        parser.error('Expected regular installer files.')
    if set(contents) != {p for p in plugin.rglob('*') if p.is_file() or p.is_symlink()}:
        parser.error('Unexpected file in the installer tree.')
    supplements = [source / name for name in (
        'README.md', 'docs/openai-setup.md', 'build-package.py', 'tools/build-unicode-data.py',
    )]
    supplements.extend(source.parent / name for name in ('.gitignore', 'BUILD.md', 'LICENSE', 'README.md'))
    output.mkdir(parents=True, exist_ok=True)
    provider = plugin / 'src/OpenAIProvider.php'
    if provider.read_bytes().count(b'private const LIVE_ENABLED = true;') != 1:
        parser.error('The distribution source must have its live execution gate enabled.')
    base = f'aurora-reference-basic-{version}'
    write_archive(output / f'{base}.zip', {
        p.relative_to(plugin_parent).as_posix(): p for p in contents})
    write_archive(output / f'{base}-source.zip', {
        p.relative_to(source.parent).as_posix(): p for p in contents + supplements})
    for name in (f'{base}.zip', f'{base}-source.zip'):
        print(f'{sha256((output / name).read_bytes()).hexdigest()}  {name}')


if __name__ == '__main__':
    main()

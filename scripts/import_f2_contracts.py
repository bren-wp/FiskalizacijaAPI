#!/usr/bin/env python3
"""Verify and install immutable F2 XML contracts without executing archive contents."""
import argparse
import hashlib
import json
from pathlib import Path, PurePosixPath
import zipfile

ROOT = Path(__file__).resolve().parents[1] / 'resources/f2'
PACKAGES = {
    'efiskalizacija-2026-02-12.zip': ('efiskalizacija', '', '7ca59ff821069acee929fc53f9872670206b831d034f70c27960cb1d2346eebd'),
    'eizvjestavanje-2026-02-12.zip': ('eizvjestavanje', 'eIzvjestavanjeSchema/', 'a559b9ef7dc413ada4b81cc6ce56030f1efc1e0abf8e7f2712d834080ae79103'),
    'hr-cius-validator-2026-03-13.zip': ('hr-cius', 'HRUBLSchematron_13032026-2/HRUBLSchematron/', 'd6250b00b1cd385c835e3dd4c3abc71a683e9b890f04f41c0ae1e04f3c3e790c'),
    'ubl21-2026-04-15.zip': ('ubl21', 'UBL2.1 eRačun/XsdUbl/', '549ced211d2b463db0e5821ed9e604580140aa1870ee8636d207206d872c8388'),
}
def sha(data):
    return hashlib.sha256(data).hexdigest()

def verified_contracts():
    data = {}
    manifest = json.loads((ROOT / 'source/manifest.json').read_text(encoding='utf-8'))
    listed = {p['file']: p for p in manifest['packages']}
    if set(listed) != set(PACKAGES):
        raise ValueError('Unexpected official package inventory')
    for name, (directory, prefix, digest) in PACKAGES.items():
        archive_path = ROOT / 'source' / name
        if archive_path.stat().st_size > 25_000_000 or sha(archive_path.read_bytes()) != digest or listed[name]['sha256'] != digest:
            raise ValueError('Archive SHA-256 mismatch: '+name)
        with zipfile.ZipFile(archive_path) as archive:
            members = archive.infolist()
            if len(members) > 5000 or sum(i.file_size for i in members) > 150_000_000:
                raise ValueError('Archive exceeds resource limits')
            for entry in members:
                if entry.is_dir() or not entry.filename.startswith(prefix):
                    continue
                relative = PurePosixPath(entry.filename[len(prefix):])
                if relative.suffix.lower() not in {'.xsd', '.wsdl', '.sch'}:
                    continue
                if relative.is_absolute() or '..' in relative.parts or '\\' in str(relative) or ':' in str(relative):
                    raise ValueError('Unsafe contract path')
                target = directory+'/'+str(relative)
                if target in data or entry.file_size > 20_000_000:
                    raise ValueError('Duplicate or oversized contract')
                data[target] = archive.read(entry)
    return data

def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--install', action='store_true')
    parser.add_argument('--verify', action='store_true')
    args = parser.parse_args()
    if not (args.install or args.verify):
        parser.error('specify --install or --verify')
    contracts = verified_contracts()
    output = ROOT / 'contracts'
    expected = {name: sha(raw) for name, raw in sorted(contracts.items())}
    index = ROOT / 'contracts.json'
    if args.install:
        for name, raw in contracts.items():
            dest = output / name
            dest.parent.mkdir(parents=True, exist_ok=True)
            dest.write_bytes(raw)
        index.write_text(json.dumps(expected, ensure_ascii=False, indent=2)+'\n', encoding='utf-8')
    actual = {p.relative_to(output).as_posix() for p in output.rglob('*') if p.is_file()}
    if actual != set(expected) or json.loads(index.read_text(encoding='utf-8')) != expected:
        raise ValueError('Installed contract inventory mismatch')
    for name, digest in expected.items():
        if sha((output / name).read_bytes()) != digest:
            raise ValueError('Installed contract SHA-256 mismatch: '+name)
    print(f'{len(expected)} original F2 XML contracts verified from four official archives.')

if __name__ == '__main__':
    main()

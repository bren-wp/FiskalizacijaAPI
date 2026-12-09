#!/usr/bin/env python3
"""Import exact F1.0 packages supplied by the operator. Never use WSDL addresses for routing."""
import argparse
import hashlib
import io
import json
from pathlib import Path
import tempfile
import zipfile
import xml.etree.ElementTree as ET

ROOT = Path(__file__).resolve().parents[1] / "resources/f1/v1.10"
MANIFEST = json.loads((ROOT / "manifest.json").read_text(encoding="utf-8"))

def sha(data):
    return hashlib.sha256(data).hexdigest()

def verified_files(source):
    result = {}
    for env, spec in MANIFEST["packages"].items():
        archive = source / spec["archive"]
        if archive.stat().st_size > 100_000:
            raise ValueError(f"{env}: archive too large")
        data = archive.read_bytes()
        if sha(data) != spec["sha256"]:
            raise ValueError(f"{env}: archive SHA-256 mismatch")
        with zipfile.ZipFile(io.BytesIO(data)) as z:
            prefix = spec["archive"][:-4] + "/"
            for rel, expected in spec["files"].items():
                name = prefix + prefix + rel
                matches = [i for i in z.infolist() if i.filename == name]
                if len(matches) != 1 or matches[0].file_size > 200_000:
                    raise ValueError(f"{env}: invalid archive entry {rel}")
                raw = z.read(matches[0])
                if sha(raw) != expected:
                    raise ValueError(f"{env}: file SHA-256 mismatch: {rel}")
                result[(env, rel)] = raw
    return result

def verify_installed():
    for env, spec in MANIFEST["packages"].items():
        for rel, expected in spec["files"].items():
            p = ROOT / env / rel
            if sha(p.read_bytes()) != expected:
                raise ValueError(f"{env}: invalid installed file {rel}")
        wsdl = ET.parse(ROOT / env / "wsdl/FiskalizacijaService.wsdl")
        addresses = [el.attrib["location"] for el in wsdl.iter("{http://schemas.xmlsoap.org/wsdl/soap/}address")]
        if addresses != [spec["reported_wsdl_endpoint"]]:
            raise ValueError(f"{env}: unexpected WSDL endpoint")
    print("Both v1.10 packages verified. WSDL endpoint is not a routing authority.")

def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--source", type=Path, help="directory with the two original v1.10 ZIPs")
    parser.add_argument("--verify", action="store_true", help="verify imported files")
    args = parser.parse_args()
    if not args.source and not args.verify:
        parser.error("provide --source or --verify")
    if args.source:
        files = verified_files(args.source)
        # Verify both packages completely before writing any file.
        for (env, rel), data in files.items():
            dest = ROOT / env / rel
            dest.parent.mkdir(parents=True, exist_ok=True)
            with tempfile.NamedTemporaryFile(dir=dest.parent, delete=False) as tmp:
                tmp.write(data)
                path = Path(tmp.name)
            try:
                path.replace(dest)
            finally:
                path.unlink(missing_ok=True)
    verify_installed()

if __name__ == "__main__":
    main()

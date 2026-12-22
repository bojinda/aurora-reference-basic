# Reproduce Basic 0.5.13

Use the `source-0.5.13` Git tag or its source archive. Run these commands from the repository root with Python 3.10 or later.

```sh
python3 Reference_basic/build-package.py ./dist
(cd dist && sha256sum aurora-reference-basic-0.5.13.zip aurora-reference-basic-0.5.13-source.zip)
```

The builder runs offline using the Python standard library. It writes sorted ZIP members with fixed metadata and stored bytes. It produces the WordPress installer with one top-level `aurora-reference-basic/` folder, a corresponding source ZIP and a SHA-256 member inventory for each. Compare both archive digests with the checksum record for the package you are reviewing.

The included Unicode data is ready to use. To regenerate it, run `python3.14 Reference_basic/tools/build-unicode-data.py` on CPython with Unicode data version 16.0.0. The vocabulary and other runtime assets ship with their notices. [License](LICENSE) · [Third-party notices](Reference_basic/plugin/aurora-reference-basic/NOTICE.txt)

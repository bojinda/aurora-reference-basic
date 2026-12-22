# Aurora Reference Basic

Aurora Reference Basic prepares a private text library in WordPress. Upload UTF-8 TXT or Markdown, or paste text. Review the passages in **Aurora Reference → Documents**, publish to start indexing. Use **Research** to ask the library and reopen citations. The website assistant is optional and shares the published library with the audience you select.

Basic 0.5.13 supports prepared-document interchange and local preview. Ordinary file upload still accepts TXT and Markdown. Prepared imports can include the original and reviewed extraction for supported structured PDFs. **Settings → OpenAI connection** and **Usage** expose configuration for Fast, Evidence-first and Economy. Live OpenAI execution requires a configured project, administrator authorization and available allowance. See the [plugin readme](plugin/aurora-reference-basic/readme.txt) for supported formats, hosting requirements and data handling. The [OpenAI setup guide](docs/openai-setup.md) describes the provider configuration and automatic recovery.

## Build from source

Run `python3 Reference_basic/build-package.py OUTPUT_DIRECTORY` from the directory containing `Reference_basic`, or invoke the script by path. Use the versioned source distribution or a clean export of the versioned source. The build writes an installer ZIP, a source ZIP and matching SHA-256 inventories. Each archive uses sorted entries, fixed ZIP metadata and stored bytes. Build output belongs outside the source directory.

To regenerate the Unicode dataset, use CPython 3.14 with `unicodedata.unidata_version == '16.0.0'` and run `python3.14 Reference_basic/tools/build-unicode-data.py`. The generator reads CPython's bundled Unicode data. Python is used at build time. See [ownership and licensing](plugin/aurora-reference-basic/NOTICE.txt) and the [Unicode license](plugin/aurora-reference-basic/resources/unicode-LICENSE.txt).

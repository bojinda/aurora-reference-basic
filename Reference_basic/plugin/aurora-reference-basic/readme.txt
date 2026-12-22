=== Aurora Reference Basic ===
Contributors: aurorahomesystems
Tags: document research, citations
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 0.5.15
License: GPL-3.0-or-later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Research a private document library in WordPress and verify citations against your original sources.

== Description ==

Aurora Reference Basic lets administrators prepare and publish a private text
library. Offline preview uses deterministic local similarity to return cited
selections. You can ask from WordPress administration or enable the website
assistant for an audience you choose. Offline research processes documents
and questions on your site. Live OpenAI indexing and research are optional.

= Prepare a library =

Upload UTF-8 TXT or Markdown files, or paste text. Each input can be up to
256 KiB. The index is limited to 8,192 passages. Ordinary upload accepts text. The prepared-document action can also import a supported reviewed PDF package with its retained extraction and provenance. Basic does not prepare raw PDFs, scans or office files. Basic uses the structure it can recognize, including numbered
articles and clauses, headings and continuation passages. It can also index
ordinary text. It preserves the uploaded original and binds each citation to
a reviewed revision and an exact passage. Markdown is processed as text.

Use Documents to review passages. If a passage depends on another passage in
the same revision, record that link under Review required relationships.
Printed references alone do not establish required relationships. A reviewed
revision becomes available only after approval and completion of indexing.
Review ambiguous references and conflicting or amended provisions against
originals. Basic has no general cross-document amendment resolution.

= Research =

Use Research to search relevant published documents or select one document.
Supported exact provision requests can return cited evidence directly when
the requested references can be resolved. Review cited excerpts and reopen
the source before relying on a result.

Usage lets an administrator configure the installation-wide OpenAI research
mode. These modes apply to the metered provider workflow. Offline preview
uses its local research path.

* Fast uses the selected evidence for the answer.
* Evidence-first adds an evidence protection pass to identify passages to retain.
* Economy adds a refinement pass that can remove eligible evidence before the
  answer. Protected and required evidence stays in the packet. Cost and time
  depend on the request and the stages that run.

== Installation ==

1. Use single-site WordPress 6.5 or newer, PHP 8.2 or newer on a 64-bit host, and the standard WordPress database connection with InnoDB. The tested database families are MySQL 8.4 and MariaDB 10.11. Basic runs in PHP. The Unicode data is bundled.
2. In Plugins, upload and activate the Basic ZIP. Keep one Aurora Reference edition active at a time. On a new installation, open Aurora Reference to start setup.
3. Add text in Documents. Review passages, publish and wait for the passage counts to finish. Ask a question in Research and reopen a citation.
4. Website placement is off by default. In Website assistant you can opt in to a page with [aurora_reference], a floating widget, or both. The configured audience can see the whole shared published library. Choose Administrators only, Signed-in WordPress users, or Everyone. Everyone requires HTTPS and permits visitors to research published documents and open their cited originals.
5. Before upgrading, back up the site and database, finish pending library work and pause any saved spending approval. Approval for an unchanged compatible configuration can carry over from a previous installer. Replace the plugin through Plugins and open Aurora Reference as an administrator to finish any schema update.

== Source and builds ==

* [Public source repository](https://github.com/bojinda/aurora-reference-basic)
* [Source for version 0.5.15](https://github.com/bojinda/aurora-reference-basic/tree/source-0.5.15)
* [Build instructions for version 0.5.15](https://github.com/bojinda/aurora-reference-basic/blob/source-0.5.15/BUILD.md)

== External service and OpenAI configuration ==

Settings → OpenAI connection and Usage let an administrator prepare an
OpenAI project ID and write-only API key, set a single monthly USD spending
ceiling and token limit, and approve transfers and spending. Approval stays saved for the selected configuration until paused or replaced.
Saving a connection works locally. Live requests use api.openai.com after
authorized indexing or research. OpenAI bills the configured project.
Offline preview works without a provider key.

The implemented provider workflow uses text-embedding-3-small for embeddings,
gpt-6-luna for evidence passes and gpt-6.2-sol for the grounded answer. A
live host needs HTTPS administration, PHP Sodium, site
secrets for protecting credentials, TLS-capable cURL, and WordPress outbound
access to api.openai.com. The provider workflow limits dispatch to an
80-second window. A full Fast, Evidence-first or Economy request can make up
to 3, 5 or 7 exchanges respectively. Verify host worker and proxy limits,
provider availability and billing before authorizing live use.

== Privacy and data retention ==

WordPress administrators can find suggested policy text in Settings →
Privacy. Basic stores originals, revisions, indexes, protected credentials
and accounting records in the WordPress database. Treat backups as private
site data. Readers can download a copy of their conversation.

With live execution authorized, approved indexing
sends passages for embeddings. Metered research sends the question
for embedding, and the question, selected excerpts and citation context for
token counting, evidence selection as applicable, and answer generation.
Basic turns off response storage and tools in generation requests. Provider
processing and retention are governed by the site's OpenAI agreement and
API data controls.

* [OpenAI Services Agreement](https://openai.com/policies/services-agreement/)
* [OpenAI API data controls](https://developers.openai.com/api/docs/guides/your-data)
* [OpenAI privacy policy](https://openai.com/policies/privacy-policy/)

Replacement retains earlier revisions and their authorized citations.
Unpublishing withdraws access while retaining originals. Republishing can
restore access to retained revisions. Open a research citation to verify
its excerpt, open the original at the cited PDF page or text passage, or
download the verified original.

In Documents, choose Delete this edition or Delete all editions and confirm
once. The selected editions become unavailable immediately. Basic removes
their originals, passage boundaries, associated index data and index cache
entries in bounded steps from Documents. Reopen Documents to resume an
interruption. Basic preserves other documents and financial records.

Use Settings → Data and uninstall to reset Basic and return to first-time
setup, or opt in to removing Basic's data through Delete on the WordPress
Plugins page. Ordinary deactivation, upgrades and reinstalls preserve
data. Factory reset clears documents, editions, indexes, credentials,
spending approvals and settings. Basic retains financial records needed
to account for unresolved usage. Local removal does not cancel OpenAI
charges or revoke an OpenAI API key. Downloaded copies, provider records
and hosting backups remain outside local removal.

Basic automatically releases unsent reservations, records confirmed usage
and counts the maximum reserved cost of an uncertain dispatch against the
allowance. Usage identifies estimates separately. Verified late usage
replaces the corresponding estimate. Basic never automatically resends an
uncertain request.

== Changelog ==

= 0.5.15 =
* Check stored passages before paid research and offer a reviewed rebuild if the published index is damaged.

= 0.5.14 =
* Declare the bundled tokenizer and Unicode data licenses in the plugin header.
* Update the corresponding source and reproducible build links.

= 0.5.13 =
* Link to the public source and reproducible build instructions.

= 0.5.12 =
* Format indexing progress for WordPress translation and output standards.
* Load the standalone citation viewer stylesheet through WordPress.

= 0.5.11 =
* Enable live OpenAI execution with the existing administrator authorization and spending controls.
* Document OpenAI requirements and data transfers for customer installations.

= 0.5.10 =
* Simplify the research assistant disclosure and retain provider-specific privacy information.

= 0.5.9 =
* Require a current website settings review after placement or audience changes.

= 0.5.8 =
* Simplify setup, publication and the research interface.
* Offer public research with visitor session and request limits.
* Show current spending, token and question allowances in Usage.

= 0.5.7 =
* Require a fresh review for spending after a connection change or reinstall.
* Reject reset confirmations from a previous installation.
* Release indexing allowance when Basic proves the request was stopped before transmission.

= 0.5.6 =
* Continue permanent deletion from the Documents list.
* Reset Basic from Settings or opt in to permanent removal through WordPress.
* Open a verified original directly at the cited PDF page or text passage.
* Recover interrupted requests automatically and show confirmed and estimated usage in Usage.

= 0.5.5 =
* Keep overlapping reset requests within the generation being cleared.
* Validate retained embeddings before publishing an incremental index.
* Show carried-forward, reused and newly generated counts when indexing finishes.

= 0.5.4 =
* Keep reviewed passages in a scrollable viewer with download, export and publication controls alongside.
* Open setup on fresh activation and allow administrators to empty the library while retaining accounting.
* Confirm permanent deletion once and automatically continue the bounded removal.
* Stage only changed documents when a compatible index can be extended, and show reused and newly indexed passages separately.

= 0.5.3 =
* Reject prepared PDF imports with a blank first Chunker record or an invalid Chunker printed label.

= 0.5.2 =
* Validate retained PDF preparation proof and governing heading paths before creating a prepared draft.

= 0.5.1 =
* Added verified token input and exact usage settlement for prepared PDF indexing.

= 0.5.0 =
* Added separately versioned prepared-document import and export for reviewed text and bounded structured PDF records.
* Preserved original bytes, reviewed passage boundaries, structure, proof and local relationships. Acknowledge original applicability and dates before publishing in Basic.
* Supported prepared PDF indexing in local preview.

= 0.4.2 =
* Identified editions consistently across document review and deletion and retained observed publication history.
* Clarified setup saves and completion, OpenAI data transfers and saved spending approval.

= 0.4.1 =
* Restored guided setup on fresh installs and aligned connection, spending, research and document views with Aurora Reference Lite.
* Added a single USD spending ceiling and moved interrupted operations into Advanced recovery.

= 0.4.0 =
* Added structured text preparation, reviewed passage relationships, and direct provision retrieval.
* Added configuration for the Fast, Evidence-first and Economy provider workflows. Live execution remains disabled.
* Preserved existing library revisions, citations and usage records on upgrade.

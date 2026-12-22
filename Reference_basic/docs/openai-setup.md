# Set up OpenAI for Basic

Install and activate Basic from WordPress Plugins. On a fresh installation, open **Aurora Reference** to start setup. Use **Setup** to reopen the guide. You can use the local preview immediately after publishing a compatible local index. This build supports OpenAI indexing and research after administrator authorization. Saving a connection never contacts OpenAI.

## Project, key and spending

In **Settings → OpenAI connection**, open WordPress administration over HTTPS. Enter an OpenAI project ID and a project-specific key. The form never returns the key. Basic encrypts it using PHP Sodium and the site's WordPress secret keys. A database restored with different WordPress secrets needs a replacement project key. Keep site backups and WordPress secrets protected.

In **Usage**, set one monthly USD spending ceiling for indexing and research, a monthly token ceiling and a daily question limit. Zero monthly dollars or tokens blocks paid work. Zero daily questions removes the daily count cap. Review the transfer disclosure and confirm consent and spending together. A stricter indexing ceiling previously approved for the site still applies. The saved authorization is tied to the selected project, credential and supported model contract. Approval persists across a compatible installer change. Pause spending before replacement and review authorization before resuming paid work.

After live execution is authorized, approved OpenAI indexing sends the passages that need embeddings. Research sends the question for embedding. It sends the question and selected excerpts with citation context for counting, evidence selection when configured, and answering. Generation requests disable response storage and tools. OpenAI processes submitted data under its [Services Agreement](https://openai.com/policies/services-agreement/) and [API data controls](https://developers.openai.com/api/docs/guides/your-data). Authorization binds the project, credential and supported rate contract. Basic reserves before transport and can record valid measured usage even when a result is unusable. Site limits follow Basic across OpenAI projects.

For a prepared PDF, Basic encodes each exact reviewed passage with the verified cl100k_base vocabulary and sends its token IDs. The original PDF, reviewed source and citation locations stay local. It keeps the existing request limit of 24 passages and 8,192 embedding tokens per batch. It reserves the exact token count before the exchange. If measured usage differs, Basic records valid usage, pauses spending and keeps the affected vectors out of the published index. Ordinary text and question embeddings keep their existing conservative reservations.

Review and publish documents in **Documents**. The final setup step reports whether the published index is compatible with local preview or OpenAI research. Paid indexing requires document review and a separate indexing approval.

## Research modes

Set the installation-wide mode in **Usage**. Fast sends selected evidence to the answer stage. Evidence-first adds the Luna protection pass. Economy adds the Luna refinement pass, which can remove eligible evidence while keeping protected and required passages. Direct exact requests can resolve locally when eligible. Offline preview uses deterministic local retrieval regardless of the saved provider mode.

## Hosting and worker lifetime

Use standard single-site WordPress with one InnoDB writer and the regular WordPress database connection. The metered database path was qualified on MariaDB 10.11 and MySQL 8.4 under those conditions. **Setup → Hosting** checks HTTPS administration, PHP Sodium and WordPress secret configuration, 64-bit PHP, WordPress Requests with TLS cURL, WordPress's outbound HTTP policy and the local accounting database.

Live operation requires direct HTTPS access to OpenAI with DNS and certificate verification. WordPress HTTP hooks and the hosting stack must preserve provider requests and keep credentials, documents and questions out of logs. Verify provider model access, rates, input counting, receipts and invoice reconciliation separately. Hosting support can help diagnose connection failures and check whether an interrupted worker is still running.

Each exchange has up to 5 seconds to connect within a 25-second cURL transfer cap. The cap is shortened by the remaining portion of Basic's 80-second dispatch window, which begins when metered execution starts. The full OpenAI workflow can make up to three exchanges in Fast, five in Evidence-first and seven in Economy, counting token-count requests. WordPress URL checks, database waits and other PHP work can continue outside cURL. Basic uses its database execution owner and durable dispatch records for automatic recovery. Browser timeouts and dispatch deadlines cannot establish that a PHP worker has stopped.

## Interrupted work

Basic releases unused reservations and records verified usage as it arrives. When Basic cannot confirm a dispatched request's usage, it counts the maximum reserved amount against the allowance and shows it in **Usage** as estimated. A verified receipt replaces the estimate for the same request. Basic never resends an interrupted dispatch on its own.

If a question ends without an answer, the assistant shows whether the usage was recorded, estimated or released when it can verify the outcome. A new question can incur new charges. If indexing ends without saving all results, use **Documents** to review the interruption, cancel the incomplete build and review the document before approving new work.

Use **Pause spending** in **Usage** to stop new paid work. An outstanding request may still finish and report usage. Once Basic finishes checking its work, you can change or remove the key in **Settings → OpenAI connection → Manage saved connection**. Changing the project or key requires fresh spending approval.

For exceptional metering faults, support can inspect the ledger via `wp aurora-basic usage status --user=<admin>` and use its authorized receipt reconciliation controls. Keep the original receipt and verified token counts for a late settlement.

## Reset and uninstall

Open **Settings → Data and uninstall** and choose **Factory reset Basic**. Basic removes documents, editions, indexes, the saved OpenAI connection, spending approval and setup settings, then opens first-time setup. Financial history is retained for the allowance and reconciliation.

To remove data when uninstalling, save **Remove Basic data when I delete the plugin through WordPress**, deactivate Basic, then choose **Delete** on the WordPress Plugins page. Basic retains financial records needed for unresolved usage. Ordinary deactivation, updates and reinstalls preserve the library and settings. Removing local data does not cancel charges at OpenAI or revoke the key. Manage those in OpenAI.

## Index readiness

The existing readiness check validates the published index manifest and availability. A damaged retained vector can still appear under an available publication. The next incremental publication verifies the retained vectors and refuses selection if it detects damage. Restore the affected data or rebuild the index before retrying.


## Website audiences

Website placement starts disabled. Administrators only is the default audience. Signed-in WordPress users and Everyone share the published library and its cited originals. Enable Everyone over HTTPS only after reviewing the published material. Public visitors share the site's approved research mode and spending and query allowances. Basic applies short visitor and network request limits. The secure visitor cookie binds source access to that browser and expires after eight hours. Changing the public audience or placement revokes existing visitor sessions.

Usage shows consumed spending, tokens and counted questions against the existing ceilings. Confirmed charges and conservative estimates are shown separately. The account's reporting time zone controls the day and month boundaries.

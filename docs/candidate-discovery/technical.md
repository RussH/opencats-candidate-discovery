# Technical design

## Request and data flow

1. The Job Orders module loads the native Job Order and checks the Job Order and candidate search/view access levels. Recognised headings and dictionary phrases produce editable requirements. Ambiguous requirements and unknown mandatory wording produce review excerpts.
2. The Composer Sphinx client retrieves weighted matches for direct and related roles, skills, qualifications, sector and wording. Its queries are scoped to the named candidate index. Each search batches results and detects rotation across nonempty responses.
3. MariaDB loads each hit's current visibility, candidate data, valid attachment-backed evidence and optional geometry. Candidate authorization is checked again before results are used. Current activity and availability data are applied before ordering and pagination. Results refresh the displayed candidate records and validate any attachment link through the native attachment authorization helper.
4. Native PHP ranking uses evidence tier, mandatory coverage, strength of role evidence and weighted match points. It deduplicates support for the same canonical skill. Recent CV work carries more weight than older roles or a structured sought title. Desirable credit is capped. Contact recency and distance can break ties. Missing coordinates do not penalise an unrestricted location search.
5. The pipeline form sends the native session token with POST. The handler checks the Job Order and candidate, repeats native ACL checks, respects read-only mode and the configured closed Job Order status group, then calls the existing pipeline and activity classes. A MariaDB advisory lock per pair protects all native `Pipelines::add()` callers. Discovery holds the lock through the transaction and uses row locks for the current Job Order and candidate. A retry on an existing pair returns an already-present result without appending an activity.

The current upstream schema has no persisted frozen Job Order field. Discovery uses the native status group to suppress writes on closed/canceled orders and honors the native Consider Candidate and pipeline hooks. Installations with custom restrictions in hook code should verify them on both the Job Order and Discovery routes.

## Derived data

The candidate index uses candidate IDs as Sphinx document IDs. It has one document for each visible registered candidate. Conventional CV indexes use attachment IDs. They share a daemon and a client package. Discovery fields store role, skills, sector, qualifications and scrubbed career wording. A generated bigint identifies the index generation, and a profile fingerprint prevents older index hints from being mistaken for current CV evidence.

`candidate_match_profile` stores at most one profile per candidate, source attachment IDs, content hashes, a versioned fingerprint, searchable summaries and JSON evidence. Python processes the latest two distinct stored CV texts and tracks which attachment supports each clue. The scheduled PHP worker reuses upstream full-text decoding, writes only derived fields and skips unchanged fingerprints. It verifies owner, type, text hash and the presence of a newer differing CV when reading the derived profile. Both candidate and attachment references cascade on removal. Candidate and attachment IDs in the Sphinx file are used as search hints only.

`postcode_coordinates` stores country/postcode centroids. MariaDB joins by normalised native candidate postcode and country using the table's composite key. All coordinate values are numeric and the great-circle calculation uses bounded latitude and longitude. A conventional CV radius search uses native MariaDB keyword semantics, including when conventional Sphinx is enabled.

The extractor and vacancy parser are rule based. Strict qualification scoring requires explicit ownership, attainment or usable validity evidence and rejects recognised negation, expiry, incompletion and ambiguity. Conflicting claims in a single CV are resolved conservatively. A newer explicit claim takes priority over older CV claims. The application rechecks parsed expiry dates at query time. Unknown free-form qualification terms need an affirmative claim in a configured structured field to contribute Strict qualification evidence.

## Security review and remaining checks

- The candidate index and XML feed are private. Search output rechecks candidate visibility, then validates attachments using current candidate ownership. Hiding a candidate removes it from Discovery even for administrators. An administrator can run Discovery for a hidden Job Order they are allowed to view, with pipeline writes disabled.
- MariaDB inputs go through native escaping or typed numeric formatting. Sphinx terms are bounded and escaped as phrases, and field names come from code. Candidate Discovery uses bounded batches, socket and query limits, worker deadlines and a maintenance wall-clock timeout. The browser never supplies a command or a path.
- Displayed recruiter data and state are output escaped. Pipeline forms use upstream session CSRF validation and preserve editable criteria on redirect. Hook code and configured dictionaries are trusted local code/data.
- Routine enrichment consumes bounded native attachment text through private worker pipes. It executes a fixed Python argument vector and does not open raw files. Historical recovery is a separate CLI command using the native converters. Follow the operations guide for its timeout and isolation.
- Candidate and attachment deletions remove dependent database evidence. Stale index references are rechecked at request time. Structured field changes and document uploads can take a maintenance cycle to be discoverable. After deletion or replacement, concurrent searches can return a shorter page while the index is being rebuilt.
- Runtime verification of ACLs, hidden and closed records, CSRF, attachment links, concurrent pipeline requests and timeout handling is part of the acceptance guide. Native converter and web server security also depend on the installed upstream runtime, configuration and packages.

## File disposition

| Legacy area | Feature branch files and disposition |
| --- | --- |
| Find Candidates routes and Job Order button | `modules/joborders/JobOrdersUI.php`, `Show.tpl`, `FindCandidates.tpl`. Ported with current ACL, CSRF, routes, Bootstrap form controls, native attachments and pipeline feedback. |
| Pipeline duplicate guard and button follow-up | `lib/Pipelines.php` and Discovery view/handler. Shared advisory locking, native pipeline and activity, progress feedback and repeat-request handling. |
| Criteria and ranking | `lib/CandidateMatchCriteria.php`, `CandidateMatchSettings.php`, `CandidateMatcher.php`, `candidate-match-terms.json`. Preserves the strategies and weights, with single-site queries and opt-in extra-field mappings. |
| Qualification claims | `lib/CandidateQualificationEvidence.php`, `scripts/candidate_match_extract.py` and shared dictionary rules. Require positive evidence and preserve expiry/negation handling. |
| Activity history | `lib/CandidateContactHistory.php`. Uses native activity constants and occurrence dates, leaving custom activity types excluded. |
| Candidate Sphinx wrapper | `lib/CandidateSphinx.php`. Uses Composer's native API client instead of the extra vendored client. |
| Radius search | `lib/PostcodeCoordinates.php`, `lib/Search.php`, `modules/candidates/CandidatesUI.php`, `Search.tpl`. Adapted to local country-scoped centroids, units and native search routes. |
| Schema and data access | `modules/install/scripts/396.sql`, `modules/install/Schema.php`, `db/cats_schema.sql`, `lib/CandidateMatchProfile.php`. Two additive tables, shared current-attachment checks and no data import. |
| Extraction and legacy one-off recovery | `scripts/candidate_match_index.php` and `scripts/candidate_match_extract.py`. Uses native attachment text with optional single-document native recovery. The legacy recovery table, scheduled raw file conversion and OCR are omitted. |
| Reindex, coordination and service setup | `scripts/candidate-match-maintain.sh`, `config/sphinx/candidate-discovery.conf`, `config/sphinx/sphinx.conf`, `scripts/sphinx_reindex.sh`, `scripts/sphinx_rotate.sh`. Uses one daemon and independent named index builds with validation and health. |
| Feature and container configuration | `config.php`, `docker/docker-compose.sphinx.yml`, `docker/sphinx/Dockerfile`, `.gitignore`. Optional flags, checked-in templates and private local config. |
| Regression coverage and guides | `CandidateDiscoveryTest.php`, `CandidateDiscoverySchemaTest.php`, `test/features/candidate-discovery.feature`, `README.md` and this documentation directory. Uses the existing upstream PHPUnit and Behat structure. |
| Organisation-specific deployment material | Production configuration, packages, local benchmarks and fixtures, custom fields and activity codes, postcode remediation, global style changes, backups and original CVs were left out. |

OpenCATS retains its upstream license files. The Sphinx PHP client remains a Composer dependency with its own notices.

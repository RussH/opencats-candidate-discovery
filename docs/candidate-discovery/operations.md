# Installation and maintenance

## Requirements

| Component | Requirement |
| --- | --- |
| PHP | Target PHP 8.5.x. Composer's upstream minimum is PHP 8.4.1. Use the same PHP release for the web server, Composer and maintenance. |
| PHP extensions | Follow the OpenCATS installer and Docker image. The application needs mysqli and mbstring. Enable the upstream extensions for the features you use, including GD, ZIP, SOAP and LDAP where applicable. |
| MariaDB | Use a currently supported MariaDB release. At the baseline upstream tests use MariaDB 10.7 in CI. MariaDB 10.11 LTS is a suitable acceptance target. Run the application tests on the exact release you plan to deploy. |
| Search engine | Use **Sphinx 2.2.11-id64** for this port. Debian Bookworm packages it as `sphinxsearch`. The GPL release supports XMLPipe2, seamless rotation, 64-bit attributes and the protocol of the existing `neutron/sphinxsearch-api` Composer dependency. Its age makes a private listener important. A packaged maintained revision with the same upstream version is preferable to an old binary tarball. Later Sphinx releases need their own compatibility checks. |
| Enrichment | Python 3.10 or newer with the standard library. The worker was checked with Python 3.12.3. |
| Maintenance | Linux, Bash, GNU coreutils, `flock`, `indexer`, `indextool` and `searchd`. Schedule with cron or a systemd timer. |
| Document extraction | The optional upstream system converters are antiword, pdftotext, HTML conversion and RTF conversion. Keep them patched. The routine Discovery worker reads native extracted text. |
| Geography | Optional country-scoped local postcode centroids. Choose licensed reference data for the countries you recruit in. |

See [upstream documentation](https://github.com/opencats/gitbook) and the [Sphinx 2.2.11 manual](https://sphinxsearch.com/docs/manual-2.2.11.html).

## Fresh install and upgrade

1. Clone the feature branch and run `composer install --no-dev --prefer-dist` with the application PHP. Follow the [OpenCATS installer](https://documentation.opencats.org/installation/run-the-installer) for a fresh database. Leave Discovery and postcode searching disabled until setup completes.
2. For an upgrade, back up the database, configuration and attachments. First rehearse on a restore. Deploy the feature checkout and merge the settings into the site's existing `config.php`. Use the normal OpenCATS installer **Maintenance** workflow for a database with an applied schema version. Temporarily remove `INSTALL_BLOCK` only on a maintenance-restricted instance. Run Maintenance from the installer and verify that the installer recreated the lock file.
3. Check `SELECT version FROM module_schema WHERE name='install';`. A fresh or upgraded installation should report 396. Revision 396 adds `candidate_match_profile` and `postcode_coordinates` with empty contents. The installer records the schema version for fresh installs from `db/cats_schema.sql`. A missing or unresolved schema version on an existing database must be investigated before running maintenance.
4. Test a standard candidate search with both feature flags disabled. Keep the existing MariaDB credentials and application settings private.

## OpenCATS settings

Add or update the following in the local `config.php`. The existing conventional CV setting `ENABLE_SPHINX` controls conventional keyword search separately.

```php
define('ENABLE_SPHINX', false);
define('SPHINX_HOST', '127.0.0.1');
define('SPHINX_PORT', 9312);
define('SPHINX_INDEX', 'cats catsdelta');
define('SPHINX_CANDIDATE_ENABLED', false);
define('SPHINX_CANDIDATE_INDEX', 'candidate_discovery');
define('POSTCODE_SEARCH_ENABLED', false);
define('POSTCODE_SEARCH_COUNTRY', '');
define('POSTCODE_SEARCH_UNIT', 'mi');
```

Set `SPHINX_CANDIDATE_ENABLED` to true after health passes. Both Sphinx features use the same host and port. The maintainer builds the named index `candidate_discovery`. Keep that name in the application setting and Sphinx configuration.

The following settings are optional.

| Setting | Purpose |
| --- | --- |
| `CANDIDATE_DISCOVERY_DICTIONARY` | Absolute path to a private JSON terminology file in the format of `lib/candidate-match-terms.json`. Keep readable by the web and maintenance accounts. The extractor fingerprints the file contents. |
| `CANDIDATE_DISCOVERY_TITLE_FIELD` | Existing candidate extra-field name for Position Sought. |
| `CANDIDATE_DISCOVERY_EDUCATION_FIELD` | Existing candidate extra-field name containing structured qualification claims. |
| `CANDIDATE_DISCOVERY_AVAILABILITY_FIELD` | Existing candidate extra-field name for availability notes. The native availability date always works. |
| `CANDIDATE_DISCOVERY_SECTOR_FIELD` | Existing Job Order extra-field name for industry. When absent, industry suggestions come from the vacancy description. |
| `CANDIDATE_DISCOVERY_EXTRACTION_REVISION` | Optional administrator string to invalidate existing fingerprints after an extraction-rule change outside the dictionary or worker. |

Keep local configuration and dictionaries that include organisation-specific data out of version control.

## Manual Sphinx setup

The examples use `/etc/sphinxsearch/opencats.conf`. Use the native service mechanisms on your distribution. On Debian Bookworm, install the packaged `sphinxsearch`, `python3` and `util-linux`. Ensure the service account can read the application configuration, Composer dependencies and terminology and that it owns its private index directories. Keep these directories outside the document root.

```sh
sudo install -d -m 0750 /etc/sphinxsearch
sudo sh -c 'cat config/sphinx/sphinx.conf config/sphinx/candidate-discovery.conf > /etc/sphinxsearch/opencats.conf'
sudo chmod 0640 /etc/sphinxsearch/opencats.conf
sudo chgrp sphinxsearch /etc/sphinxsearch/opencats.conf
sudo install -d -o sphinxsearch -g sphinxsearch -m 0700 \
  /var/lib/sphinx/index /var/lib/sphinx/var/log /var/lib/sphinx/var/run
sudo install -m 0644 config/sphinx/STOPWORDS /var/lib/sphinx/STOPWORDS
```

Use the actual Sphinx service account if your package names it differently. Edit the private config. The conventional Sphinx source needs a dedicated MariaDB login with `SELECT` on `attachment` and `candidate`, and `SELECT`, `INSERT` and `DELETE` on `sph_counter` for its existing `REPLACE` operation. The Discovery XML source uses the application's native MariaDB connection through the CLI. For an existing working Sphinx instance, you can append just `config/sphinx/candidate-discovery.conf`, preserving the current conventional indexes and their cutoff table. Adapt the candidate path and XML command together if your index directory differs.

Keep the listeners private, `seamless_rotate = 1`, `preopen_indexes = 1` and `unlink_old = 0`. Use the same configuration, path and native binary for administration and for the supervised service. Keep the Sphinx query log disabled unless you deliberately need it and can control its retention.

From the application checkout, while searchd is stopped, use:

```sh
sudo -u sphinxsearch indexer --config /etc/sphinxsearch/opencats.conf cats catsdelta
sudo -u sphinxsearch env PHP_BIN=/usr/bin/php scripts/candidate-match-maintain.sh initial \
  /etc/sphinxsearch/opencats.conf /var/lib/sphinx/index /var/lib/sphinx/var/run/searchd.pid
sudo -u sphinxsearch searchd --config /etc/sphinxsearch/opencats.conf
sudo -u sphinxsearch env PHP_BIN=/usr/bin/php scripts/candidate-match-maintain.sh health \
  /etc/sphinxsearch/opencats.conf /var/lib/sphinx/index /var/lib/sphinx/var/run/searchd.pid
```

For a systemd-managed installation, configure the service to use this config and start it through systemd in place of starting `searchd` directly. Confirm `health`, then enable Discovery and test **Find Candidates** on a Job Order. Install the candidate stanza during a scheduled restart if the conventional daemon is already in use.

Run conventional builds by name. `indexer --all` would also attempt the candidate index without the private staged feed. Serialize conventional rotation with Discovery when they share a daemon. For example, within the same maintenance window run:

```sh
flock /var/lib/sphinx/index/.candidate-discovery.lock \
  indexer --config /etc/sphinxsearch/opencats.conf --rotate cats catsdelta
```

## Docker option

Use the [Sphinx Compose overlay](../../docker/docker-compose.sphinx.yml) with the existing application Compose file. It adds one private Sphinx service using the Debian Bookworm 2.2.11 package. The same service image contains PHP CLI and Python for index maintenance. The standard image and Compose file need no extra components when Discovery is disabled.

From the repository root:

```sh
umask 077
cat config/sphinx/sphinx.conf config/sphinx/candidate-discovery.conf > docker/sphinx/opencats.local.conf
sed -i 's/sql_host = 127.0.0.1/sql_host = opencatsdb/; s/= 127.0.0.1:9312/= 9312/' docker/sphinx/opencats.local.conf
```

Edit the file with the conventional indexer's real MariaDB settings. Retain private permissions and grant read access to the container's `www-data` UID (33 in the Debian image), for example with `setfacl -m u:33:r docker/sphinx/opencats.local.conf`. Remove the SQL listener if unused. The overlay publishes no Sphinx ports. Bind-mounted `config.php` must also be readable by the maintenance UID. Set `SPHINX_HOST` to `sphinx`. Apply the database migrations and install Composer dependencies in the existing PHP service first.

```sh
dc() { docker compose -f docker/docker-compose.yml -f docker/docker-compose.sphinx.yml "$@"; }
export PHP_VERSION=8.5.12
dc build sphinx
dc stop sphinx
dc run --rm --no-deps --entrypoint indexer sphinx --config /etc/sphinx/opencats.conf cats catsdelta
dc run --rm --no-deps --entrypoint bash sphinx scripts/candidate-match-maintain.sh initial \
  /etc/sphinx/opencats.conf /var/lib/sphinx/index /var/lib/sphinx/var/run/searchd.pid
dc up -d sphinx
dc exec -T sphinx scripts/candidate-match-maintain.sh health \
  /etc/sphinx/opencats.conf /var/lib/sphinx/index /var/lib/sphinx/var/run/searchd.pid
```

Schedule `dc exec -T sphinx scripts/candidate-match-maintain.sh rotate …` on the host with full Compose file paths. The same service owns the index files and handles rotation. Keep the named `sphinx-data` volume private and persistent. A fresh volume inherits the image's directory contents and permissions. If reusing a volume, verify `www-data` owns its index, log and run directories.

## Geography

When using geography, set `POSTCODE_SEARCH_ENABLED` to true. Load country-scoped postcode centroids into `postcode_coordinates` through your normal database import process. Use uppercase ISO alpha-2 country codes and uppercase alphanumeric postcodes with spaces and hyphens removed. Import degrees with latitude in −90 to 90 and longitude in −180 to 180. The table's primary key is `(country_code, postcode)`. For UK data, use `GB` and full postcodes. The native `zipcodes` table at the baseline has no centroid columns in the fresh schema. This separate additive table supports countries with non-numeric postcodes and avoids assumptions about upgraded installations.

Example synthetic rows for a disposable test:

```sql
INSERT INTO postcode_coordinates VALUES
  ('GB', 'SW1A1AA', 51.501000, -0.141000),
  ('GB', 'SW1A2AA', 51.503000, -0.127000),
  ('US', '90210', 34.090000, -118.406000);
```

An explicit radius requires an origin with coordinates. Blank radius searches leave candidates with missing geography eligible. An optional default country covers records with a blank country field and should be used only if that assumption is appropriate for the installation. Distance is straight-line using the postcode centroid. Local data can be prepared offline and the feature does not call a geocoding service.

## Schedule and recover

The scheduler fingerprints stored text and extractor rules. Initial enrichment is typically the largest run. Changed profiles are updated in batches. Each indexing run builds a full immutable candidate index from a consistent database snapshot and compares its count before publication. Searchd serves the previous generation until a new index passes validation and is rotated. The `health` command checks the recorded generation through the native API. An empty index can verify the document count only.

Example crontab entry for the Sphinx service account:

```cron
15 * * * * PHP_BIN=/usr/bin/php /srv/opencats/scripts/candidate-match-maintain.sh rotate /etc/sphinxsearch/opencats.conf /var/lib/sphinx/index /var/lib/sphinx/var/run/searchd.pid
```

The command emits aggregate counts and returns nonzero on failures. Send standard output and error to the host's normal cron reporting or journal. Investigate persistent failures using the searchd log, the private `.candidate-discovery.last-error.log` when present, and the exit status. Size the schedule and storage using representative synthetic data. The build needs space for the served index, old files, staged files and a temporary XML feed.

- An enrichment, export or index validation failure leaves the previous generation available. Correct the underlying issue and retry `rotate`.
- A pending rotation is recorded in `.candidate-discovery.pending`. Check the searchd log, then run `health`. It promotes a pending record once the daemon serves its generation. A crash can leave a temporary feed, a hidden `.discovery-build.*` directory, or `.new` files. Inspect these only while no writer holds the lock. If searchd rejected the staged generation, stop it before removing the rejected files and pending record. Keep the live index files and their generation record intact. Restart and check health before retrying.
- To roll back data after a successful rotation, turn off Discovery first. Stop searchd and restore a known-good **complete** candidate index generation and its matching `.candidate-discovery` record from a backup. The immediate previous index may be in `candidate_discovery.old.*` if `unlink_old = 0`. The saved record must match that fallback. Restart and confirm health before enabling Discovery again.
- To roll back the feature, disable the two application flags, unschedule candidate maintenance, remove the candidate stanza during a service restart and use the preceding checkout if needed. Keep revision 396 installed unless doing a coordinated restoration of the pre-upgrade database and application snapshot. Leaving the additive tables in place allows re-enable without replaying a migration.
- If local postcode data or index state are unavailable after enabling, use the default disabled configuration while resolving the issue.

## Historical CV recovery and retention

Routine maintenance opens no attachment files. A recruiter can upload a replacement CV or reassign a bulk CV through the native application. For a single historical attachment that has no stored text, run the following in a controlled maintenance context with the native patched converters, a low-privilege account and suitable operating-system controls:

```sh
timeout -k 5s 60s php -d memory_limit=128M scripts/candidate_match_index.php recover 12345
```

Recovery resolves the file under the attachment directory, checks owner, eligibility and size, converts locally, then updates native attachment text only if the record is still eligible and unchanged. Use a separate time-limited offline OCR workflow for scanned documents, then review and upload the resulting searchable CV through the native application. The feature schedules neither bulk recovery nor OCR.

Treat indexes, temporary feeds, database backups and restored profile extracts as CV data. Their permissions and backup retention should match the application. Candidate or attachment deletion removes dependent profiles through foreign keys. Hiding or reassigning a document revokes it from live Discovery immediately and maintenance prunes stored derivatives. The previous generation and backups can contain deleted data until their retention window ends. Stop and purge the candidate index generations and rebuild when immediate physical erasure is required.

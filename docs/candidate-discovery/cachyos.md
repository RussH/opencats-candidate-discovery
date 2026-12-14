# CachyOS acceptance testing

Run this on CachyOS with your existing MariaDB test environment and synthetic data. Reserve separate databases for browser testing and PHPUnit integration testing. Never point these commands at a legacy or live database. Use the PHP 8.5 runtime for CLI and web tests and repeat relevant checks under PHP 8.4.1.

## Checkout and runtime

```sh
git clone --branch feature/candidate-discovery --single-branch \
  https://github.com/RussH/opencats-candidate-discovery.git
cd opencats-candidate-discovery
git rev-parse HEAD
sudo pacman -Syu php php-gd php-fpm composer python mariadb-clients util-linux
php -v
php --ini
php -m
composer install --no-interaction --prefer-dist
composer check-platform-reqs
```

Verify PHP reports 8.5.x. On CachyOS use the CLI INI shown by `php --ini` and enable the available modules needed for upstream testing, including mysqli, GD, ZIP and SOAP. Check `mbstring`, `dom`, `xml`, `xmlwriter` and `libxml` for Composer and the test tools. For native extraction configuration install the distro's supported PDF/text and office converters. Use the paths detected by OpenCATS or configure the `*_PATH` settings. See the [CachyOS PHP package](https://packages.cachyos.org/package/extra/x86_64/php) and [PHP configuration on Arch](https://wiki.archlinux.org/title/PHP).

## Databases and installation

Use the existing local MariaDB server and its existing test credentials. Use `cats_test_web` for browser tests and a separate disposable schema for PHPUnit. The stock integration fixture uses host `integrationtestdb`, login `dev`, password `dev` and `DATABASE_NAME` from local `config.php`. It drops and recreates that schema. If your test listener is local, map `integrationtestdb` to the approved test host in local name resolution and use `php -d mysqli.default_port=3307` if that listener uses port 3307. The integration login needs permission to create and drop only the test schema. Test connectivity before proceeding.

```sh
mariadb -h 127.0.0.1 -P 3306 -u YOUR_TEST_USER -p cats_test_web \
  -e 'SELECT DATABASE(), VERSION()'
mariadb -h integrationtestdb -P 3307 -u dev -p \
  -e 'SELECT CURRENT_USER(), VERSION()'
```

Edit the checkout's local `config.php` for the browser test database. Set `DATABASE_HOST`, `DATABASE_USER`, `DATABASE_PASS` and `DATABASE_NAME`. PHP mysqli accepts a host with port in `DATABASE_HOST`. Set application and Sphinx flags to false for the first pass.

For a normal fresh install use the installer at `http://127.0.0.1:8085/installwizard.php`. The loopback PHP server is adequate for synthetic BrowserKit tests. Use your configured Apache or nginx/PHP-FPM for web acceptance and the instance's normal web server security rules.

```sh
php -S 127.0.0.1:8085
```

To build the upstream synthetic browser fixture in an empty disposable schema, with the same `config.php`:

```sh
mariadb -h 127.0.0.1 -P 3306 -u YOUR_TEST_USER -p cats_test_web < db/cats_schema.sql
mariadb -h 127.0.0.1 -P 3306 -u YOUR_TEST_USER -p cats_test_web < test/data/securityTests.sql
php test/scripts/finalizeInstallSchemaVersion.php
touch INSTALL_BLOCK
```

Rehearse upgrade separately. On another disposable schema, import `db/cats_schema.sql` from the upstream baseline, then finalise the schema from that baseline or set its existing `module_schema.name = 'install'` row to 395 after verifying its revision. Point the feature checkout at that schema. Back up the schema, invoke OpenCATS installer Maintenance and confirm revision 396 with both flags disabled. Verify tables and the existing records. Restore the browser configuration to continue.

## Sphinx and the feature

Use an isolated Sphinx 2.2.11-id64 installation with its own config and index directories. CachyOS has rolling packages. Check the version that the package or deployment provides. The [Debian Bookworm Sphinx package](https://packages.debian.org/bookworm/sphinxsearch) is the release tested by this port. Use the repository's Docker Sphinx option for deployment if appropriate. Keep the existing test MariaDB for the CachyOS test matrix.

Use the manual steps in the [operations guide](operations.md#manual-sphinx-setup) to configure the listener and both conventional indexes. To use a separate user-owned directory for the synthetic Sphinx run:

```sh
discovery_state=$(mktemp -d /tmp/opencats-sphinx.XXXXXXXX)
mkdir -m 700 "$discovery_state/index" "$discovery_state/var" \
  "$discovery_state/var/log" "$discovery_state/var/run"
cp config/sphinx/STOPWORDS "$discovery_state/STOPWORDS"
(
  umask 077
  cat config/sphinx/sphinx.conf config/sphinx/candidate-discovery.conf |
    sed "s@/var/lib/sphinx@$discovery_state@g; s@127.0.0.1:9312@127.0.0.1:19312@; s@127.0.0.1:9306@127.0.0.1:19306@" \
      > "$discovery_state/sphinx.conf"
)
```

Edit `"$discovery_state/sphinx.conf"` with the Sphinx indexer MariaDB credentials for `cats_test_web`. Set `SPHINX_HOST` to `127.0.0.1` and `SPHINX_PORT` to `19312` in the PHP application config. Load the synthetic postcode rows from the [operations guide](operations.md#geography), then enable postcode search. Use the configured web account and preserve the database grants. From the checkout:

```sh
indexer --config "$discovery_state/sphinx.conf" cats catsdelta
maintain() {
  scripts/candidate-match-maintain.sh "$1" "$discovery_state/sphinx.conf" \
    "$discovery_state/index" "$discovery_state/var/run/searchd.pid"
}
maintain initial
searchd --config "$discovery_state/sphinx.conf"
maintain health
```

Enable `SPHINX_CANDIDATE_ENABLED` only after health passes. Test conventional CV search with both values of `ENABLE_SPHINX`. For initial manual fixture data, create a synthetic Job Order titled **Warehouse Operative** with a description containing **Essential: forklift licence** and **Desirable: Excel**. Create six visible synthetic candidates on the test site. Use native uploads for their CVs and populate differing dates, countries, postcodes and activities. Suggested CV text:

```text
Employment
Warehouse Operative 2021 - Present
Used Excel for stock checks.
Qualifications
Holds a forklift licence valid until 2035-01-20.
```

In additional CVs substitute an expired licence, a pending licence, a negated licence and a mere mention. Use a bookkeeping or related-warehouse role on another profile with a transferable skill. Include a hidden candidate and a bulk CV without an assigned profile. Finish by running `maintain rotate` and `maintain health`.

## Automated tests

Run UnitTests in the checkout. For IntegrationTests use a second checkout or temporarily change only the test checkout's `DATABASE_NAME` to the integration schema reserved for dropping and recreation. Do not serve the browser instance with integration configuration.

```sh
php vendor/bin/phpunit --testsuite UnitTests
php -d mysqli.default_port=3307 vendor/bin/phpunit --testsuite IntegrationTests
php -d mysqli.default_port=3307 vendor/bin/phpunit --testsuite IntegrationTests --filter CandidateDiscoverySchemaTest
```

Use the existing Behat suites. For a loopback web instance, override Mink's base URL. With Discovery disabled and the upstream security fixture loaded:

```sh
export BEHAT_PARAMS='{"extensions":{"OpenCATS\\Tests\\Behat\\ServiceContainer\\MinkExtension":{"base_url":"http://127.0.0.1:8085"}}}'
php vendor/bin/behat -c test/behat.yml --suite security --tags candidateDiscoveryDisabled
php vendor/bin/behat -c test/behat.yml --suite security
php vendor/bin/behat -c test/behat.yml --suite default --tags '~javascript'
```

Run the JavaScript suite against the existing Selenium browser environment using Behat's existing Selenium configuration. If Selenium is on another host make the *synthetic* browser fixture reachable from that host using the normal test-network configuration.

## Manual acceptance matrix

| Area | Check |
| --- | --- |
| Baseline | With both flags disabled and searchd stopped, sign in, use candidate name, skill and CV searches, and open a Job Order. Repeat CV search using both conventional Sphinx indexes. Verify bulk resumes appear only in conventional search before assignment. |
| Ranking | Check mandatory and desirable suggestions, ambiguous alternatives and editing. Strict must exclude expired, pending, negated and purely mentioned credentials. Broad should keep unconfirmed profiles below comparable evidenced profiles. Check recent role ordering, transferable skills, freshness filters and scores across pages. |
| Postcode | Search with local UK centroids and the equivalent kilometre/mile radii. Check missing origins, missing centroid, candidate country mismatch, unknown distance and nearest sort. Clear the radius and confirm that candidates without a centroid return. Repeat on the conventional candidate search and Resume Keywords routes. |
| Activity and availability | Record a confirmed conversation, a not-reached event and an email for synthetic candidates. Search with different occurrence dates and verify the distinction between contact, attempt and unknown outcome. Check native availability dates including unset dates. |
| Authorization | Test read-only, edit and administrator accounts. Try an unavailable Job Order, a hidden candidate and their CV link. Verify that read-only, disabled, hidden and closed Job Orders cannot accept Discovery writes. Confirm posted changes require the session CSRF token. |
| Pipeline | Add one visible candidate, reload and repeat. In two signed-in sessions attempt the same addition concurrently and verify a single relationship and activity. Compare the conventional Add Candidate workflow. |
| Attachment lifecycle | Add, replace, remove and reassign a synthetic CV. Verify changes after rotation, and check that stale index evidence from deletion, reassigning or editing a CV cannot be used before rotation. Delete or hide a candidate and verify the older Sphinx ID is no longer usable. Check a plain-text CV and a UTF-8 native converter upload. |
| Index and error recovery | With a working generation, use a deliberately missing test dictionary or unavailable converter as appropriate and verify that maintenance reports the failure. Restore the configuration, rotate and check the served generation. Test loss of searchd on the Discovery page and verify the standard SQL search still works. Stop the test instance with `searchd --config "$discovery_state/sphinx.conf" --stopwait`. |
| Performance and load | Measure first and subsequent pages, known and missing radius, Strict/Broad and index generation on a larger synthetic dataset. Record timings, peak resident memory, index size and document counts. Repeat on each tested PHP/MariaDB version. |

## Validation record

| Class | Status |
| --- | --- |
| Source checks on KDE Neon | Changed PHP and templates parsed with an independent PHP 8.4 grammar. Bash syntax, dictionary JSON, XML and Git whitespace checks passed. |
| Python and standalone PHP logic | Eight synthetic CV qualification cases passed under Python 3.12.3. Country-sensitive postcode normalisation and unit conversion ran under PHP 5.6.40. |
| Sphinx compatibility | Sphinx 2.2.11-id64, XMLPipe2, UTF-8 fields, field-weighted queries and native API responses were exercised with the pinned Composer client on PHP 5.6. Synthetic files used the two conventional index names and the Discovery name together. A synthetic exporter exercised the maintenance script's initial build, integrity validation, rotation, an enrichment failure that kept the previous generation, health checks and an empty index. A separate 25,000-document synthetic native API run retrieved all documents in three batches. The index build used about 67 MiB peak RSS and 0.70 s. The PHP client process used about 105 MiB peak RSS and 1.03 s. These figures cover only the minimal synthetic Sphinx source and client, without MariaDB or application scoring. |
| PHP 8.4.1 and PHP 8.5.x | Target runtimes were unavailable on the development host. Full lint, Composer installation, PHPUnit, Behat, browser acceptance and the PHP application's CLI-to-database path await target-runtime execution. |
| MariaDB and Docker | The local MariaDB 10.11.14 listener rejected the available test login. Native schema installation, upgrade, locking and application integration await the existing CachyOS test environment. The Docker overlay awaits a build and service test. |
| Before proposing upstream merge | Complete the full matrix and record runtime versions, reviewer decisions on matching, representative performance and rollback rehearsal results. |

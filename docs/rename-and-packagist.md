# Owner checklist for the rename and first Composer release

The project name will be **MySQL SQLite Bridge**. [ADR 0005](adr/0005-name-and-namespace.md)
records the decision to keep `MysqlShim\`. On 2026-12-29 GitHub returned 404 for
`erseco/mysql-sqlite-bridge` and Packagist returned 404 for the package, stable
metadata and development metadata. These checks do not reserve either name.

## 1. Review the two changes separately

- [ ] Review [#30](https://github.com/erseco/mysql-shim/pull/30) and the [distribution terms](adr/0004-distribute-the-patched-translator.md).
  Confirm the license metadata and corresponding source obligations before distribution.
  Merge #30 first and wait for main CI, including full mutation testing.
- [ ] Retarget [#32](https://github.com/erseco/mysql-shim/pull/32) to main after #30 lands.
  Confirm the effective diff contains only identity, documentation, archive naming and
  test updates. Verify both installation paths and the unchanged PHP namespace.
  Merge #32 separately and wait for main CI. Do not tag an intermediate identity.
- [ ] Repeat the GitHub and Packagist checks just before renaming. Check the owner
  account and the Packagist vendor rights separately.

## 2. Remove archive-name assumptions before the rename

The following revisions all pin `902aa59a26a3710e4543a1f526c065096b1c4811`
(v0.2.4). The links point to the exact scripts inspected. None installs this
library from Composer. Each script calls `bin/build-dist.sh` from an archive.

| Consumer | Must change before renaming | Update immediately after renaming |
|---|---|---|
| [Moodle](https://github.com/ateeducacion/moodle-playground/blob/821a277c2491e4ba1ddb7c1e4d12aa4c9ee4a08b/scripts/fetch-mysql-shim.sh#L28-L66) | Remove the fixed extraction root at lines 56–58. Test both roots in `tests/scripts/build-scripts.test.js`. | Change the URL at line 40, its comment and the archive mock near line 589 in the test. `SOURCE.json` contains only the revision and digest. |
| [Omeka S](https://github.com/ateeducacion/omeka-s-playground/blob/6cd8e5b263952072c930520b6181450148a1a8f7/scripts/fetch-mysql-shim.sh#L33-L128) | Remove `PREFIX` at lines 79–86. Check `bin/build-dist.sh` inside the extracted directory. Exercise both cached archive names in `tests/fetch-mysql-shim.test.mjs`. | Update `MYSQL_SHIM_REPOSITORY` on line 34, comments, generated `SOURCE.json` and expectations in the fetch test and `tests/e2e/mysql-shim.spec.mjs`. |
| [FacturaScripts](https://github.com/erseco/facturascripts-playground/blob/2ab0c61180d51e532b74ca93e9bacac77fc42534/scripts/fetch-mysql-shim.sh#L21-L57) | Stop moving a directory named `mysql-shim-$REF` from the tarball at lines 47–49. | Change the URL on line 45, its comment, the repository field on line 57 and the expected value in `tests/mysql-shim.test.mjs` and `tests/e2e/mysql-shim.spec.mjs`. |

Use an empty directory in each script's existing temporary workspace.
Keep full-SHA validation, checks for required files, cleanup and concurrent
cache handling. For example, with the path to the downloaded file in `archive`,

```sh
mkdir "$WORK/source"
tar -xzf "$archive" -C "$WORK/source" --strip-components=1
test -f "$WORK/source/bin/build-dist.sh"
test -f "$WORK/source/autoload.php"
```

Use that directory directly or move it to the existing cache path. Keep the
download URL pointing at the current repository until the rename.

**Local control.** With [#30's tree](https://github.com/erseco/mysql-shim/commit/695ce357e6df547d0cb5719875de319852e8f969),
create two archives using `git archive --format=tar.gz --prefix="$name-$sha/" "$sha"`
for `mysql-shim` and `mysql-sqlite-bridge`. In disposable copies of each fetch
script, set `MYSQL_SHIM_REF` to that SHA and supply the archive through a local
download fixture with an empty cache. All three original scripts failed on the
future root. All three adapted copies passed with both roots, using either URL,
the same PHP checksum and `php tests/smoke.php <target>`. These fixtures did not
exercise a real redirect or change a consumer repository.

## 3. Rename and update live consumers

- [ ] The owner renames the GitHub repository to `erseco/mysql-sqlite-bridge`.
  Keep the old name unused. Update each clone's `origin`, the project description
  and topics, Composer `homepage` and `support`, README badge and installation
  commands. Replace the preview clone instructions with a working development
  install from the new main. Update `bin/build-translator.sh` and regenerate
  `translator/README.txt`. Run CI on these final metadata changes.
- [ ] Update the URLs and generated metadata listed above. Rebuild with empty
  caches and check each bundle, snapshots, `SOURCE.json`, CI and browser probes.
  Preserve local folder names, `MYSQL_SHIM_*` overrides and cache keys keyed
  by immutable commits. Clear stale tarball caches when testing.
- [ ] [Alpine Omeka S](https://github.com/erseco/alpine-omeka-s/blob/9987865fdbf1dfc71b8c4d1531c8e0a36b15279f/Dockerfile#L47-L54)
  downloads the release asset, outside the tarball path above. Update the repository
  URL immediately. Keep `mysql-shim-0.2.4.zip`, its `mysql-shim-0.2.4/` directory
  and SHA-256 `0273a5e45ec23faefc86dee961b804c591712828e2588042a434e8720957b72f`
  for that verified release. When upgrading, change the version, checksum, asset
  and extracted directory together. Keep `/opt/mysql-shim`, the configured
  DBAL class and the client identifier used by `run_tests.sh`.

## 4. Verify redirects before relying on them

[GitHub documents web and Git redirects](https://docs.github.com/en/repositories/creating-and-managing-repositories/renaming-a-repository).
Project Pages and calls to hosted actions have separate behavior. No direct
`uses:`, raw content URL, API endpoint, Git clone or Composer requirement for
this library was found in the four consumers' active download paths.

- [ ] Test both repository URLs with `git ls-remote`. Compare HEAD and the v0.2.4
  pin. Check old and new web, clone, raw README, archive, release asset, API and
  Actions badge URLs. Verify final destinations and file contents as well as HTTP
  status. Recheck Codecov and third-party integrations separately. A redirected
  tarball can have a different top-level directory.
- [ ] After verification only, ordinary links may temporarily rely on redirects.
  Refresh Moodle's AGENTS, known issues and troubleshooting, Omeka's README,
  development notes and internal guidance, FacturaScripts development notes,
  and the Alpine README. Public code search also found documentation links in
  [the owner profile](https://github.com/erseco/erseco/blob/master/README.md)
  and [Omeka S skills](https://github.com/omeka-s-contrib/omeka-s-skills)
  (`image-notes.md` and `support-notes.md`). These are documentation consumers.
- [ ] Preserve historical ADRs, changelogs, performance evidence, old release
  filenames and immutable revision references. Keep the `known-differences-from-mysql`
  README anchor used by external documentation.

## 5. Release and verify Packagist

- [ ] Confirm the release commit includes both changes, the final URLs, approved
  notices, source materials and green checks. Run `composer validate --strict`,
  `sh tests/consumer/run.sh` and the standalone build from a clean checkout.
- [ ] Choose the first suitable semantic version. Only with separate authorization,
  tag that commit, verify the archive, and publish the release with the new
  `mysql-sqlite-bridge-<version>.zip`, checksum and required source materials.
  Check the ZIP and its top-level directory before changing Alpine's pin.
- [ ] Submit the renamed repository to [Packagist](https://packagist.org/packages/submit)
  and configure updates. Verify the indexed package name, source, dist URL,
  release SHA, license, PHP requirements and visible versions. Earlier tags
  have a different name and lack a working Composer distribution.
- [ ] In an empty project with a clean Composer home and cache, no custom
  repositories and no existing lock, run `composer require erseco/mysql-sqlite-bridge`.
  Check the resolved release, run the README examples, reinstall from the lock
  with `--no-dev --no-scripts` and verify the database reopens offline. Only
  then replace preview instructions with the public installation command.

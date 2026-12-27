# The rename, and the first version on Packagist

What has to be done, in this order. Nothing of it was done on 27 December 2026: the repository is
`erseco/mysql-shim`, there is no package on Packagist, and no version works through Composer yet.
[Why this name](adr/0004-name-and-namespace.md).

## 1. Before the rename

- [ ] Merge the open pull requests that have to be in 0.3.0, and this one. No link here uses the future
  address, so nothing breaks if days pass before the next step.
- [ ] CI is green on `main`, also "Mutation testing" of the four parts, which only runs there.
- [ ] **Change the three playgrounds first.** GitHub names the top folder of an archive after the repository,
  also when the old address asks for it. Their `scripts/fetch-mysql-shim.sh` expects `mysql-shim-<commit>`, so
  from the moment of the rename it fails on every machine with a clean cache, CI included.

  | Repository, commit | Lines of `scripts/fetch-mysql-shim.sh` |
  |---|---|
  | moodle-playground `8fa51d2` | 56, 58 |
  | omeka-s-playground `796d258` | 79, 80, 82, 86 |
  | facturascripts-playground `a7a60c6` | 47, 49 |

  The change is the same in the three, and works before and after the rename:

  ```sh
  mkdir "$WORK/source"
  tar -xzf "$WORK/source.tar.gz" -C "$WORK/source" --strip-components=1
  ```

  and then use `$WORK/source`. It was tried with an archive of each name, and with the tests that each
  repository has for its script. Do not change the address yet: it would be a 404.
- [ ] Look for open pull requests there that still have the old lines. There were none on 27 December 2026.
- [ ] The name is still free. Each line has to say 404:

  ```sh
  for url in https://github.com/erseco/mysql-sqlite-bridge \
    https://repo.packagist.org/p2/erseco/mysql-sqlite-bridge.json \
    https://repo.packagist.org/p2/erseco/mysql-sqlite-bridge~dev.json
  do curl -s -o /dev/null -w '%{http_code} %{url}\n' "$url"; done
  ```

  The vendor `erseco` on Packagist has three packages, and their only maintainer is `erseco`.

## 2. The rename

- [ ] `gh repo rename mysql-sqlite-bridge -R erseco/mysql-shim`
- [ ] Never create another repository called `mysql-shim`: GitHub would stop redirecting.
- [ ] `git remote set-url origin https://github.com/erseco/mysql-sqlite-bridge.git` in each checkout.
- [ ] Change the description and the topics of the repository: they say `PHP-WASM playgrounds`.
- [ ] The old addresses still work. Each line has to say 200:

  ```sh
  old=https://github.com/erseco/mysql-shim
  for url in $old $old/archive/aa5330a16b323a0a8f87baa8ccfd9d6badbeae01.tar.gz \
    $old/releases/download/v0.2.0/mysql-shim-0.2.0.zip \
    $old/blob/v0.2.0/README.md $old/actions/workflows/ci.yml/badge.svg \
    https://raw.githubusercontent.com/erseco/mysql-shim/main/README.md
  do curl -sL -o /dev/null -w '%{http_code} %{url}\n' "$url"; done
  git ls-remote $old.git HEAD
  ```

  That was seen with other renamed repositories, and could not be tried with this one.
- [ ] Codecov finds a project by its name. See that the badge and the next upload work. Not tested.
- [ ] Run the job of each playground that builds its bundle, without a cache.

## 3. After the rename

Nothing breaks if this waits: the redirect covers it.

**In this repository**, change `erseco/mysql-shim` in the addresses, not in the texts that [have to
stay](adr/0004-name-and-namespace.md):

| File | What |
|---|---|
| `composer.json` | `homepage`, `support` |
| `README.md` | Two badges, the note about the old name, and the commands of "Installing" |
| `bin/build-translator.sh` | The address in the notice. Then run it, and commit `translator/README.txt` |
| `docs/rename-and-packagist.md` | Delete it when all is done |

**In the others**, by line, at the commits above, alpine-omeka-s `194d6bb` and erseco/erseco `753149c`:

| Repository | Files |
|---|---|
| moodle-playground | `scripts/fetch-mysql-shim.sh`:7, **40**, and with it `tests/scripts/build-scripts.test.js`:589; `AGENTS.md`:81; `docs/KNOWN-ISSUES.md`:342; `docs/TROUBLESHOOTING.md`:534; `docs/architecture/adr/ADR-0056-…`:165, 270 |
| omeka-s-playground | `scripts/fetch-mysql-shim.sh`:8, **34**, and with it `tests/fetch-mysql-shim.test.mjs`:141, 319 and `tests/e2e/mysql-shim.spec.mjs`:40; `README.md`:86, 95, 176; `docs/development.md`:204, 233; `docs/architecture/adr/ADR-0037-…`:171, 267 and `ADR-0038-…`:30, 73; `.agents/skills/omeka-s-internals/SKILL.md`:62 |
| facturascripts-playground | `scripts/fetch-mysql-shim.sh`:4, **45**, **57**, and with them `tests/mysql-shim.test.mjs`:94 and `tests/e2e/mysql-shim.spec.mjs`:222; `docs/development.md`:245, 265 |
| alpine-omeka-s | `README.md`:312. `Dockerfile`:47 to 52 with the next version: the ZIP and its folder will be `mysql-sqlite-bridge-0.3.0` |
| erseco/erseco | `README.md`:12 |

The commits that they pin (`MYSQL_SHIM_PINNED_REF`) do not change with the rename. Leave what tells the past, such as
`docs/performance.md` of omeka-s-playground and `CHANGELOG-TECHNICAL.md` of facturascripts-playground.

omeka-s-contrib/omeka-s-skills has a link to this repository, in `skills/omeka-s-docker/references/image-notes.md`. The redirect
covers it. GitHub's code search finds no other user.

## 4. Version 0.3.0

The first version for Packagist is **0.3.0**. The ones before it do not work through
Composer. It stays below 1.0 because the way to distribute it is new, and an official package may take the place
of the translator.

A stable version cannot be corrected on Packagist: if its tag moves, Packagist refuses it. So, on the exact commit
of the tag:

- [ ] CI is green, with every job run and not skipped.
- [ ] `sh tests/consumer/run.sh` passes.
- [ ] The archive has what an application needs, and nothing else:
  `git archive HEAD | tar -t | grep -vE '^(src|translator|bin|docs)/'` gives `CONTRIBUTING.md`, `LICENSE`, `README.md`,
  `autoload.php` and `composer.json`.
- [ ] `composer validate --strict` and `composer audit --abandoned=ignore` pass. There is no `version` in
  `composer.json`: the tag says it.
- [ ] Tag it `v0.3.0`, and make the release with the ZIP and the `SHA256SUMS` of
  `sh bin/build-release.sh 0.3.0 <directory>`.

A draft of the notes. Add what the other pull requests change:

> **`composer require` works.** The package has the translator inside, with its fixes. Before, it installed without
> an error and could not run.
>
> **The new name is `mysql-sqlite-bridge`.** The PHP namespace is still `MysqlShim\`, and no code has to change. The
> ZIP and its folder have the new name.
>
> **It says what it needs**: `ctype`, `mbstring` and PHP with integers of 64 bits. It needed them before.
>
> **Another copy of the translator is refused**, for example the one of the WordPress plugin. Before, it was used
> without the fixes.
>
> `bin/build-dist.sh` needs neither the network nor PHP. It does not use `MYSQL_SHIM_CACHE_DIR` any more, does not end
> with 3, and the `README.txt` of the copy is in `translator/`.

## 5. Packagist

- [ ] Log in as `erseco`, and give the address of the repository in
  [Submit](https://packagist.org/packages/submit). The name comes from the `composer.json` of `main`, and **cannot
  change later**.
- [ ] **Hide every version before 0.3.0** there at once: 0.1.0, 0.1.1, 0.2.0, 0.2.1 and any later one. Do not delete the tags: alpine-omeka-s downloads the release of one.

  *The trap.* Composer gives the old tags the name of `main`, so all of them are offered as `mysql-sqlite-bridge`. They
  install, and `Engine::open()` fails. It is worse when a machine lacks something that 0.3.0 asks for, such as
  `mbstring`: a plain `composer require` then takes the last of them, with one line that says why it is not the latest. This was seen with a
  local copy of the repository; hiding a version on Packagist was not tried.
- [ ] The page of the package says that it is updated automatically. If not, connect GitHub in the profile there.
- [ ] From an empty folder, with an empty cache:

  ```sh
  export COMPOSER_HOME=$(mktemp -d)
  composer require erseco/mysql-sqlite-bridge
  composer show erseco/mysql-sqlite-bridge     # v0.3.0, from api.github.com
  ```

  and run the first example of the README there.
- [ ] Take the "not on Packagist yet" out of the README, and leave `composer require erseco/mysql-sqlite-bridge`.
- [ ] Move the applications to 0.3.0, one by one, each with its own tests.

## How to go back

| When | How |
|---|---|
| After the rename, before Packagist | `gh repo rename mysql-shim -R erseco/mysql-sqlite-bridge`. The playgrounds work with both names once they have the change of step 1. Revert the commit that changed the name in `composer.json` |
| After Packagist | The name stays. A bad version is not corrected: hide it, and publish 0.3.1 |
| If the package has to go | Mark it as abandoned on Packagist, with what replaces it. The versions can still be installed |
| An application | Revert the commit that changed its pin. They pin a commit or a checksum, so nothing that happens on Packagist reaches them |

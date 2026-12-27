# 3. Keep the patched translator in the repository

Date: 2026-12-27. Status: accepted.

## Context

The library cannot work without the WordPress translator with our patches. Until v0.2.0,
`composer.json` had it as a development package, from a repository of its own, and scripts patched it
after the installation. Composer
[ignores](https://getcomposer.org/doc/04-schema.md) `require-dev` and `repositories` in a dependency,
and [runs only the scripts](https://getcomposer.org/doc/articles/scripts.md) of the root project. So
`composer require` gave no error, and `Engine::open()` failed.

What Composer and Packagist hand out is the archive that GitHub makes of a tag. A ZIP attached to a
release is not used.

## Options

Each one was tried from an unrelated project.

1. **Require the official component**, `wordpress/mysql-on-sqlite`. It is not on Packagist, and a
   dependency cannot tell Composer where else to look. Without our patches, 235 of the 2,457 tests
   that ran failed.
2. **Commit the patched translator.** Works with `--no-scripts`, `--no-dev`, from source and from the
   archive. It adds 21,700 generated lines to the repository.
3. **Commit it only in the tags.** `main` stays small, but it cannot be installed, so no pull request
   can be tested as a package, and a job has to push commits that are on no branch.
4. **A second package for the translator.** The patches call classes of this library, so each one would
   need the other, and it would look like a competing fork.
5. **The ZIP of the releases.** Works without Composer only.

## Decision

Option 2. `bin/build-translator.sh` writes `translator/` from the release that it pins by SHA-256, and CI
builds it again in every pull request and compares every byte. Nobody edits it by hand.

`composer.json` refuses `wordpress/mysql-on-sqlite`: its classes have the same names, and the first copy
that loads is the one that runs, without our fixes. `Engine` refuses another copy that something else
loaded.

There is one package. The adapters for `mysqli` and Doctrine need nothing when they are not used.

## Consequences

- A tag is complete. `tests/consumer/run.sh` installs the commit of each pull request in nine ways.
- `bin/build-dist.sh` only copies. It works in the archive of any commit, as before, so `bin/` has to
  stay in that archive.
- A pull request that changes a patch also changes `translator/`. The generated lines are folded in
  GitHub.
- The files that we change have a dated notice, and `translator/README.txt` says where they come from.
- When an official package has what we need, require it and delete `translator/`, the two scripts and
  the patches. An application only has to update.

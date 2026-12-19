# ADR-023: Migration commands for kariricode/console and a recipe for kcli add

**Status:** Accepted
**Date:** 2026-12-18
**Authors:** Walmir Silva

## Context

`MigrationExecutor`, `MigrationRepository` and `MigrationGenerator` apply,
record and write migrations, but nothing ran them: an application had to
write its own script to call `migrate()`. A KaririCode application built
by `kcli new` has a console entry, `bin/console`, and `kcli add` installs a
package and applies the recipe the package declares in its composer.json.

## Decision

- `MigrationDirectory` loads the migrations of a directory, one class per
  file, as `MigrationGenerator` names them, sorted by version.
- `MigrationGenerator::blank()` writes an empty migration with a
  description; `generate()` keeps writing the migration of schema diffs.
- Four commands of kariricode/console in `Integration\Console`: `migrate`,
  `migrate:rollback`, `migrate:status` and `make:migration`. A failure of
  the ORM is printed and exits 1.
- `MigrationServiceProvider` binds the directory, the executor and the
  commands; it takes the `DatabaseConnection` that `OrmServiceProvider`
  binds.
- kariricode/console becomes a dependency: the specification keeps tools,
  not libraries, out of `require-dev` (ADR-017), and the commands are part
  of the package.
- `extra.kariricode.recipe` declares what `kcli add orm` writes:
  `config/packages/orm.php` from `recipe/orm.php` (the two providers, the
  connection from `DATABASE_URL`, `DATABASE_USER` and `DATABASE_PASSWORD`,
  SQLite in `var/` without them, and the four commands), the directories
  `database/migrations` and `var`, and the three variables, for
  `.env.example`.

## Sources

- Composer, "composer.json schema", `extra`.
- Symfony Flex, recipes: configuration that a package installs and
  removes with it.

## Consequences

- `kcli add orm` and then `php bin/console migrate` run the migrations of
  an application without a script of its own.
- Every user of the ORM installs kariricode/console and kariricode/router,
  which it needs.
- The recipe file is part of the dist archive; it is not autoloaded.

## Alternatives Considered

- **kariricode/console in `suggest` only.** The specification forbids
  `require-dev` for libraries, so the commands could not be analysed or
  tested.
- **A separate orm-console package.** One more package to release in step
  with the ORM, for four small classes.
- **Commands in kcli.** Migrations need the application's connection and
  migration classes, which the application's console has and kcli does
  not.

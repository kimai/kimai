# Kimai Core Agent Guide

Use this file when working in the Kimai core repository.

## Stack

- Kimai is a professional open source time-tracking application
- PHP versions: 8.3, 8.4, 8.5
- Main framework: Symfony 6.4
- Core libraries: Doctrine, Twig
- API libraries: FOSRestBundle, NelmioApiDocBundle
- Frontend: Bootstrap with Tabler.io
- Frontend build: Webpack Encore via `symfony/webpack-encore`
- Package managers: Composer and pnpm
- Tests: PHPUnit
- Code styles: PhpCsFixer
- Static analysis: PHPStan
- Project information in README.md
- Translations managed with Weblate online service

## Scope

- This guide applies to Kimai core, and to plugins as described in "Plugin Development"
- Work in `var/plugins/` is out of scope unless explicitly requested
- Each subdirectory in `var/plugins/` is a separate Kimai plugin and its own Git repository
- In fresh installations, `var/data/` and `var/plugins/` are empty

## Repository Map

- `.docker/` Docker image build files
- `.github/` GitHub Actions and repository metadata
- `assets/` JavaScript and Sass sources
- `bin/` executable entry points, especially `bin/console`
- `config/` Symfony configuration and bundle setup
- `migrations/` Doctrine migrations for installs and upgrades
- `public/` web root with `index.php`
- `public/build/` generated frontend assets
- `public/bundles/` generated public bundle assets
- `src/` core PHP source code
- `src/API/` the JSON API
- `templates/` Twig templates
- `tests/` PHPUnit tests
- `translations/` XLIFF files named `<component>.<locale>.xlf`
- `var/` runtime storage and generated content
- `vendor/` Composer dependencies

## Never Touch

- Do not read from or write to `var/cache/`, it is Symfony-managed internal state
- Do not modify `vendor/`
- Do not modify `var/data/`
- Do not modify `var/log/`
- Agents may not modify `public/build/`, re-generated frontend assets may only be committed by @kevinpapst
- Do not modify `public/bundles/`, frontend assets from plugins

## Agent Workflow

- Read the surrounding code before editing
- Follow existing local patterns before introducing new abstractions
- Keep changes small and targeted
- Keep code, identifiers, comments, branches, commit text, and documentation in English
- Ask before touching security-sensitive areas such as authentication, authorization, or permissions

## Architecture Rules

- Do not introduce new composer packages without prior discussion
- Prefer services over static helper classes
- Keep business logic out of controllers
- Use Twig templates for HTML output
- Preserve backward compatibility for upgrades

## Database Rules

- Doctrine entity changes affecting the schema require a migration file
- Generate migration with `bin/console doctrine:migrations:diff`
- Prefer `Doctrine\DBAL\Schema` in migrations over inline SQL
- Activate `<env name="BOOTSTRAP_RESET_DATABASE" value="true"/>` in `phpunit.xml` when running tests that require a database change

## Frontend and Translation Rules

- Build on existing Bootstrap and Tabler patterns
- Do not introduce new frontend frameworks without prior discussion
- Keep English translations updated whenever translations change
- English is the Weblate default language and Kimai fallback language
- Use Twig `|trans` for user-facing text instead of hardcoded strings
- Use FontAwesome 6 names for icons

## Testing Rules

- Every PHP class in `src/`, except interfaces, should have a matching PHPUnit test
- Map `src/<directory>/<ClassName>.php` to `tests/<directory>/<ClassName>Test.php`
- Cover all public methods with tests
- Follow the existing test style in the target area such as controller, event, voter, or service tests

## Validation

These rules are for core changes, see "Plugin Development" for changes in `var/plugins/`.

- Always run `./php-cs-fixer.sh core`
- Run `./phpstan.sh core` for changes in `src/`
- Run `./phpstan.sh test` for changes in `tests/`
- For focused checks, run `vendor/bin/phpunit tests/<directory>/<TestClassName>.php`
- Use `composer tests-unit` for broader validation without expensive end-to-end coverage
- Use `composer tests` when the change justifies running the full suite
- If tests fail, remove stale cache with `rm -r ./var/cache/test/` to cause a rebuild of the service container

## Plugin Development

These rules apply to every change in a plugin (also called bundle) below `var/plugins/`.
The examples use the `DemoBundle` in `var/plugins/DemoBundle/`, replace the name with the plugin you work on.
Run all commands from the Kimai root directory. The helper scripts expect the plugin name without the `Bundle` suffix.

### Plugin tests

- Every change needs tests: extend the existing test, or create a new test file if the changed component has none
- Use the existing test directory of the plugin (`Tests/` or `tests/`), create `Tests/` if there is none
- Map `var/plugins/DemoBundle/<directory>/<ClassName>.php` to `var/plugins/DemoBundle/Tests/<directory>/<ClassName>Test.php`
- While working, run only the affected tests: `vendor/bin/phpunit var/plugins/DemoBundle/Tests/<directory>/<ClassName>Test.php`
- When the change is complete, run the full test suite of the plugin: `./phpunit.sh Demo`

### Plugin validation

- Run `./php-cs-fixer.sh Demo` to fix the code style
- Run `./phpstan.sh Demo` for static analysis and fix all reported issues

### Plugin dependencies

- Never ignore single security advisories in a plugin (e.g. `policy.advisories.ignore-id` in `composer.json`): the CI job only creates a release, all dependencies are always installed through Kimai
- If an advisory blocks `composer install` in the CI, turn off the blocking for the whole job in the workflow file, see `var/plugins/DemoBundle/.github/workflows/linting.yaml`
- Advisories are handled in Kimai core: report them to the maintainer

### Plugin version

1. Always run `git -C var/plugins/DemoBundle fetch --tags` first: release tags are created on GitHub, so the local repository may not know them yet. If the fetch fails, stop and report it instead of relying on local tags
2. Read the current version from the `version` field in `var/plugins/DemoBundle/composer.json`
3. Check if a Git tag exists for it in the plugin repository: `git -C var/plugins/DemoBundle tag --list '<version>'`
4. No tag: the version is unreleased, keep it
5. Tag exists: the version is released, increase the minor version by one, reset the patch version to zero (e.g. `2.10.1` becomes `2.11.0`) and write it to `composer.json`

### Plugin changelog

- `var/plugins/DemoBundle/CHANGELOG.md` needs an entry for the current version at the top of the file
- If the entry exists, add your change to its list, otherwise create it in the same format as the entries below it:

```markdown
## Version <version>

Compatibility: requires minimum Kimai <kimai-version>

- <change>
```

- `<kimai-version>` is the value of `extra.kimai.require` in the plugin's `composer.json`, e.g. `24400` is `2.44.0`
- If the change needs a newer Kimai version, update both places

## Git Rules

- Small fixes should target the active `release-x.y.z` branch
- Larger changes should go to descriptive `snake_case` feature branches
- Agents may create branches when needed
- Commits are created by the maintainer
- Agents must not create commits unless explicitly asked

## Coding Conventions

- Use strict comparisons such as `===` and `!==`
- Prefer constructor promotion for dependency injection
- Use PHP attributes for routing, mapping, and configuration where established
- Use `camelCase` for variables and methods
- Use 4-space indentation
- Use single quotes for strings in PHP, JavaScript, and CSS unless the local code style requires otherwise
- Use modern HTML5, Twig, and ES6+ syntax

## Security Focus

- Prevent XSS
- Prevent CSRF issues
- Prevent SQL or command injection patterns
- Prevent auth bypasses
- Prevent open redirects
- Apply Rate-Limiting in authentication flows

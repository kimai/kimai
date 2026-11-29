# Upgrading Kimai - Version 3.x

_Make sure to create a backup before you start!_ 

Read the [updates documentation](https://www.kimai.org/documentation/updates.html) to find out how you can upgrade your Kimai installation to the latest stable release.

Check below if there are more version specific steps required, which need to be executed after the normal update process.
Perform EACH version specific task between your version and the new one, otherwise you risk data inconsistency or a broken installation.

## 3.0

**!! This release requires minimum PHP version 8.4 !!**

### Rename .env

Rename your file `.env` to `.env.local` or even better: move all variables to your webserver/container environment.

### PostgreSQL

Kimai can now be installed on PostgreSQL 18 or later, see `.env.dist` for the `DATABASE_URL` format.
Only new installations are supported: there is no migration of existing MySQL / MariaDB data.

New PostgreSQL databases are created by `bin/console kimai:install` from the entity mapping (the old migrations contain MySQL specific SQL and are marked as executed).
Text columns use the case- and accent-insensitive ICU collation `kimai_unicode_ci`, which behaves like `utf8mb4_unicode_ci` on MySQL.

### Developer

Do not use method chaining: fluent interfaces, especially in Entities, are no longer supported. If they still exist, only for BC, but there is no BC promise and they can change at any time.

- Require PHP 8.5
- Support for PostgreSQL, plugins need to be adjusted to support it:
  - Migrations: use the Schema API (`$schema->createTable()`, `$table->addColumn()`, ...) instead of `addSql()` with MySQL specific SQL. Migrations extending `App\Doctrine\AbstractMigration` now run on PostgreSQL as well
  - Queries: write portable DQL / SQL, e.g. use the DQL functions `YEAR()`, `MONTH()`, `DAY()`, `DATE()` and `JSON_TEXT()` provided by Kimai, compare booleans with `true` / `false` literals and quote reserved words like `end` and `user`
  - Use `App\Doctrine\NullOrdering::addOrderBy()` when sorting by nullable columns, to get the same NULL ordering on all databases
  - Validate IDs from user input before querying: add `requirements: ['id' => App\Doctrine\Identifier::ROUTE_REQUIREMENT]` to routes with entity IDs and use `App\Doctrine\Identifier::isValid()` for IDs from query parameters (PostgreSQL fails on non-numeric and out-of-range values, where MySQL returns no result)
- Bump to Symfony 7.4
- Removed old API token `X-AUTH-USER` and `X-AUTH-TOKEN`
- Removed `TimesheetConstraint` - use a normal `Constraint` as base class and attach the `#[App\Validator\Attribute\TimesheetConstraint]` attribute 
- Removed `ProjectConstraint` - use a `FormExtension` and attach your custom constraints 
- Interface `MetaTableTypeInterface` has new methods: `getSection()`, `setSection()`
- Interface `ExportRendererInterface` has new methods: `getType()`, `isInternal()`
- Interface `ExportableItem` has new methods: `getTags()`, `getBreak()` 
- Removed and renamed translations, most important `action.edit` => `edit`, `my.profile` => `user_profile`
- Removed `User::isExportDecimal()`
  - Use duration format `HH:mm` in default PDF exports
- Replace Twig `AppVariable` with custom implementation
  - You need to adjust your templates if you access anything else then `app.locale`, `app.user`. `app.current_route`. 
  - Most often used: 
    - Replace `app.request.locale` with `app.locale`
    - Replace `app.request.attributes.get('_route')` with `app.current_route`
- Removed deprecated `self-registration` to harden security
- Removed container parameter `kimai.plugin_dir`

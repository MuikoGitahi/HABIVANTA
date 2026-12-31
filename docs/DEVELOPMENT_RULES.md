# Habivanta — Development Rules

## 1. General Development Principles

All development must prioritize:

1. Correctness and data integrity.
2. Security and organization isolation.
3. Preservation of existing functionality.
4. Maintainable and consistent architecture.
5. Adequate automated testing.
6. Clear communication about changes and limitations.

Do not prioritize implementation speed over correctness, security, or historical data integrity.

## 2. Mandatory Preparation Before Changes

Before modifying any application code:

1. Read the root `AGENTS.md`.
2. Read the relevant documentation under `docs/`.
3. Inspect the current Git status.
4. Inspect the existing implementation.
5. Inspect related models, actions, services, routes, migrations, and tests.
6. Understand the intended behavior before editing.

Never assume the current implementation matches an earlier conversation, documentation draft, or remembered code sample.

### Existing code must be inspected

Before changing a file, inspect its current complete contents.

Do not replace a file based on a partial excerpt when the complete implementation may contain important behavior.

Preserve unrelated functionality and existing user changes.

## 3. Code Modification Rules

- Prefer small, focused changes.
- Follow existing project conventions.
- Preserve existing class names, method signatures, and public interfaces unless a change is justified and approved.
- Avoid unnecessary refactoring.
- Do not duplicate existing business logic.
- Do not introduce unnecessary dependencies.
- Do not create placeholder implementations that appear functional but are not.
- Do not silently remove existing features to simplify a change.

When providing replacement PHP files for manual editing, provide the complete file contents rather than isolated fragments.

PHP files must be saved as UTF-8 without a byte-order mark (BOM).

## 4. Architecture and Business Logic

Use the established application architecture:

- Routes define entry points and middleware.
- Livewire Volt components handle presentation and interaction.
- Actions implement business operations.
- Services handle reusable domain calculations.
- Models define entities and relationships.
- Migrations define persistent database structure.

Do not move complex business rules into Livewire components.

Before introducing a new architectural pattern, explain why the existing architecture is insufficient and obtain approval for material changes.

Do not bypass established actions when implementing new interfaces.

## 5. Organization Isolation and Authorization

Organization isolation is mandatory.

For every organization-scoped operation:

- Resolve the authorized organization.
- Verify active membership.
- Apply the correct membership permission.
- Scope queries to the authorized organization.
- Validate ownership of referenced records.
- Prevent cross-organization relationships.

Do not rely on hiding buttons or navigation links as an authorization mechanism.

Server-side authorization and database integrity must protect the operation.

Use existing membership permission methods rather than duplicating role logic.

## 6. Database and Migration Safety

Database changes require special care.

Before creating or modifying a migration:

1. Inspect the current schema and related migrations.
2. Identify existing foreign keys, indexes, unique constraints, and deletion rules.
3. Consider historical data and backward compatibility.
4. Consider organization-level data isolation.
5. Identify the impact on existing SQLite and PostgreSQL workflows.
6. Explain any destructive or irreversible consequences.

### Prohibited without explicit approval

Never independently:

- Drop existing tables or columns.
- Truncate application tables.
- Delete historical financial records.
- Reset a database.
- Run destructive rollback or refresh operations.
- Modify production database records.
- Execute migrations against a production database.
- Replace an existing database with a test database.
- Change database configuration to bypass safeguards.

Never use commands such as `migrate:fresh` or `db:wipe` without explicit approval and confirmation of the target database.

### Migration implementation

Migrations must:

- Preserve existing data where possible.
- Define appropriate foreign keys and deletion behavior.
- Include suitable indexes and uniqueness constraints.
- Enforce organization ownership and cross-organization integrity where practical.
- Account for SQLite and PostgreSQL differences.
- Be accompanied by relevant tests.

Do not assume a migration is safe merely because it succeeds locally.

## 7. Financial Data Integrity

Financial workflows require strict controls.

- Use database transactions for multi-record financial operations.
- Apply row locking where concurrent operations could cause inconsistent results.
- Use BCMath or established precise arithmetic services for monetary calculations.
- Preserve currency consistency.
- Prevent over-allocation and over-reversal.
- Preserve original financial records.
- Record mandatory reasons for reversals and other controlled financial changes.
- Maintain relevant audit history.
- Do not silently overwrite issued invoices or payment history.

Before changing a financial action, inspect related actions, balance calculators, models, migrations, and tests.

## 8. Lease and Occupancy Integrity

Lease lifecycle transitions must use the existing application actions.

Preserve the distinction between:

- Draft.
- Pending approval.
- Rejected.
- Approved.
- Active.
- Expired.
- Terminated.
- Cancelled.

Approval does not equal possession. An approved lease becomes active through the possession-confirmation workflow.

Occupancy must be derived from qualifying lease records.

Do not introduce an `occupied` or `reserved` operational Unit status or use stored Unit status as the source of occupancy calculations.

Do not deactivate or move a unit into maintenance when a qualifying current or future lease reservation prevents that transition.

Preserve lease lifecycle history.

## 9. Date, Timezone, and Currency Rules

- Respect organization timezone settings when implementing organization-specific date behavior.
- Use the application's existing CarbonImmutable configuration.
- Do not introduce inconsistent date calculations across actions and services.
- Preserve billing schedule anchors and month-end recurrence behavior.
- Use the existing currency validation and monetary arithmetic conventions.
- Do not assume all organizations will permanently use KES.

Default organization timezone: `Africa/Nairobi`.

Default currency: `KES`.

These defaults do not remove the need to respect stored organization and transaction settings.

## 10. Testing Requirements

Every meaningful change must have appropriate verification.

Depending on the change, this may include:

- Unit tests.
- Feature tests.
- Livewire interaction tests.
- Authorization tests.
- Organization isolation tests.
- Database constraint tests.
- Financial reconciliation tests.
- PostgreSQL-specific tests.
- Concurrency tests.

Do not modify tests merely to make an implementation pass. Tests must continue to verify the intended business rules.

### Available project checks

The repository defines the following commands:

**Formatting check — does not apply formatting changes:**

```powershell
composer run lint:check
```

**Static analysis:**

```powershell
composer run types:check
```

**Laravel test suite:**

```powershell
php artisan test
```

**Combined Composer test workflow:**

```powershell
composer test
```

Inspect `composer.json` before using a command if its behavior is uncertain.

`composer run lint` applies formatting changes. Do not run it automatically because it modifies files.

### Test database safety

Before running tests:

- Inspect the selected PHPUnit configuration.
- Confirm which database is targeted.
- Confirm that the target is a disposable test database.
- Do not run tests against production or a database containing user data.

The PostgreSQL configuration references a dedicated test database named `habivanta_test`. Confirm that it is safe and correctly configured before running it.

Do not claim tests passed unless the command was actually executed and its result was inspected.

## 11. Git Safety

Before editing:

```powershell
git status --short --branch
```

Preserve all existing user changes.

Never independently:

- Run `git reset --hard`.
- Run destructive `git clean` commands.
- Force-push.
- Rewrite published history.
- Delete branches.
- Discard uncommitted changes.
- Revert unrelated work.
- Commit changes without the user's approval.

After implementation, inspect:

```powershell
git diff --check
git diff
git status --short --branch
```

Explain the changes and verification results before requesting permission to commit.

Do not assume a remote is configured or that a commit has been pushed.

## 12. Secrets and Environment Files

Never expose, reproduce, or unnecessarily inspect:

- `.env`
- `.env.testing`
- Database passwords.
- API keys.
- Authentication secrets.
- Private credentials.
- Production connection strings.

Use `.env.example` to understand configuration structure when necessary.

Do not include secrets in documentation, logs, test output, screenshots, or Git commits.

Do not modify environment files without explicit approval.

## 13. Dependency and Build Tool Safety

The
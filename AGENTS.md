# Habivanta — Codex Instructions

## 1. Mandatory reading

Before making any changes:

1. Read this entire `AGENTS.md`.
2. Read the relevant documents in `docs/`:
   - `PROJECT_OVERVIEW.md`
   - `ARCHITECTURE.md`
   - `DEVELOPMENT_RULES.md`
   - `DATABASE_DESIGN.md`
   - `BUSINESS_RULES.md`
   - `IMPLEMENTATION_STATUS.md`
   - `DECISIONS_LOG.md`
3. Inspect the relevant existing source files, migrations, models, actions, Livewire components and tests.
4. Check Git status before editing anything.

These documents describe established project decisions. Do not silently replace them with alternative designs.

If documentation conflicts with the current implementation, identify the discrepancy and ask for clarification when it materially affects the proposed change.

## 2. Project technology

Habivanta is a Laravel property and rental management application.

The declared dependency constraints include:

- PHP `^8.3`
- Laravel Framework `^13.17`
- Livewire `^4.4.12`
- Livewire Flux `^2.13.1`
- Laravel Fortify `^1.45`
- Tailwind CSS `^4`
- ApexCharts
- Vite Plus

Use the existing project dependencies and conventions.

Do not casually replace or upgrade frameworks, libraries, build tools or package managers.

The repository contains both `yarn.lock` and `package-lock.json`, alongside Yarn Plug'n'Play files. The authoritative package-manager workflow must be confirmed before changing dependency configuration.

## 3. Preserve existing architecture

Important architectural conventions:

- Business operations belong in dedicated action classes under `app/Actions/`.
- Reusable calculations and domain services belong in `app/Services/`.
- Eloquent models own relationships, casts and appropriate model-level behavior.
- Livewire Volt single-file components are used for application pages.
- Organization access is enforced through the `organization.access` middleware and membership authorization.
- Organization-specific records must always be scoped to the correct organization.
- Units belong to properties; organization ownership is established through the property relationship.
- Lease occupancy and reservations are derived from qualifying lease records, not a manually maintained `occupied` unit status.
- Financial records and their audit history must preserve historical integrity.

Do not introduce competing architectural patterns without discussing the reasons and implications first.

## 4. Security and organization isolation

Treat organization isolation as a critical security requirement.

- Never trust an organization ID supplied by a user without validating ownership and authorization.
- Scope organization-specific queries through the authorized organization.
- Validate unit ownership through its property.
- Reuse `OrganizationMembership` permission methods.
- Check that memberships are active before granting permissions.
- Do not duplicate role checks throughout the application.
- Do not assume managers have owner or administrator privileges.
- Prevent cross-organization access through both application logic and appropriate database constraints.

Do not weaken authorization or validation to make tests pass.

## 5. Database safety

Database changes require particular care.

- Inspect existing migrations, relationships, constraints and indexes before proposing schema changes.
- Preserve historical financial and contractual records.
- Use transactions for operations that modify multiple related records.
- Use consistent row-locking order in concurrent workflows.
- Consider duplicate requests, concurrent requests and transaction rollback behavior.
- Preserve organization ownership and cross-organization integrity.
- Do not remove constraints or weaken foreign keys without a documented reason.

Never run destructive migrations or database-reset commands without explicit user authorization.

Never connect to or modify a production database.

Never assume a database configured for testing is safe until its identity and purpose are verified.

## 6. Financial integrity

Invoices, payments, allocations, reversals and expenses are financially sensitive.

- Use existing monetary calculation services and established precision rules.
- Do not use floating-point arithmetic for financial calculations.
- Preserve original financial records when reversing or voiding transactions.
- Require appropriate reasons for reversals and cancellations.
- Preserve actor attribution and audit history.
- Prevent duplicate invoice generation and duplicate financial references.
- Do not silently alter issued invoices or historical payment records.
- Keep payment allocation and reversal calculations consistent with existing business rules.

Any proposed change affecting financial balances must explain how the result is calculated and how it will be tested.

## 7. Lease and occupancy integrity

Preserve the established lease lifecycle and reservation rules.

- Approval and activation are separate operations.
- Approval does not confirm possession.
- Activation records actual tenant possession.
- Expiration is distinct from termination.
- Cancellation is distinct from termination.
- Lease history must remain auditable.
- Approved leases can reserve units before possession.
- Unit occupancy must be derived from qualifying lease records and possession history.
- Respect organization timezones for date-sensitive operations where the existing workflow requires them.

Do not introduce automatic unit status changes to represent occupancy.

## 8. Coding and editing rules

Before modifying an existing file:

1. Read its current contents.
2. Understand its callers, dependencies and tests.
3. Identify the smallest appropriate change.
4. Preserve unrelated functionality and existing user modifications.
5. Explain material design decisions before implementing them.

Prefer focused changes over broad rewrites.

Do not:

- Replace complete modules unnecessarily.
- Delete existing functionality without approval.
- Introduce unnecessary dependencies.
- Duplicate existing services or authorization logic.
- Suppress exceptions merely to make an operation appear successful.
- Change unrelated formatting across the repository.

Follow Laravel conventions and the existing code style.

## 9. Testing and verification

Choose verification appropriate to the change.

Available project commands include:

- `composer run lint:check` — check PHP formatting.
- `composer run types:check` — run PHPStan/Larastan analysis.
- `php artisan test` — run the PHPUnit suite.
- `composer test` — runs the configured formatting check, static analysis and test suite.

There is also a PostgreSQL PHPUnit configuration in `phpunit.pgsql.xml`.

The project contains standalone PostgreSQL concurrency scripts under `tests/Concurrency/`. These are separate from ordinary PHPUnit tests.

Testing rules:

- Run focused tests first.
- Run broader regression tests when appropriate.
- Verify database-driver-specific behavior where relevant.
- Never claim a test passed unless it was actually executed successfully.
- Report skipped tests, failures and unverified behavior honestly.
- Do not weaken or remove tests simply to achieve a passing result.

Do not casually run `composer setup`: its script includes application key generation and `php artisan migrate --force`, as well as dependency installation and frontend builds.

Do not run commands that alter the database or dependency configuration without considering their effects first.

## 10. Git safety

Before editing, inspect:

- `git status`
- Current branch
- Relevant recent commits when useful

Preserve existing user changes.

Never:

- Discard uncommitted work.
- Run `git reset --hard`.
- Force-push.
- Rewrite Git history.
- Commit changes without user authorization.
- Modify unrelated files as part of a task.

After completing work, report changed files and verification results.

## 11. Secrets and local environment

Never expose, reproduce or request the contents of:

- `.env`
- `.env.testing`
- API keys
- Passwords
- Database credentials
- Private tokens
- Other secret configuration

Use `.env.example` only when configuration structure needs to be understood.

Do not inspect unrelated files or personal information outside the project.

Do not modify local environment settings without explaining why and obtaining approval.

## 12. Dependency and build-tool safety

Preserve the current dependency ecosystem.

Before changing dependencies:

- Inspect `composer.json` or `package.json`.
- Check the relevant lockfile.
- Understand the current package-manager setup.
- Explain the proposed change and its consequences.

Do not casually regenerate lockfiles, change package managers, upgrade Laravel, replace Vite Plus or disable existing security-related configuration.

The root `.npmrc` currently sets `ignore-scripts=true` and `audit=true`. Do not override these settings without explicit justification.

## 13. Future features and incomplete modules

Distinguish between:

- Implemented and verified functionality.
- Implemented functionality that has not been verified recently.
- Partially implemented functionality.
- Agreed designs awaiting implementation.
- Ideas that have not yet been approved.

Do not implement planned features merely because they appear in documentation.

In particular, the expense-management architecture is subject to further design review. Do not create expense migrations or implement expense workflows until the user explicitly approves the completed design.

## 14. Working relationship

Work incrementally.

For substantial changes:

1. Explain the proposed approach.
2. Identify affected files and risks.
3. Ask for clarification or approval when required.
4. Implement a focused change.
5. Run appropriate verification.
6. Summarize what changed and what remains.

When requirements are ambiguous, ask rather than inventing business rules.

The priority is to maintain Habivanta's security, correctness, maintainability and long-term architectural consistency—not simply to produce code quickly.
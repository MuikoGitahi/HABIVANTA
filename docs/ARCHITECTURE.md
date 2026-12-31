# Habivanta — Application Architecture

## 1. Architectural Overview

Habivanta is a Laravel application using Livewire and Volt for its server-driven user interface.

The application follows a layered structure:

- **Routes** define application entry points and middleware protection.
- **Middleware** handles request-level concerns, including organization access.
- **Livewire Volt components** handle page presentation, user interaction, and form coordination.
- **Actions** encapsulate individual business operations and lifecycle transitions.
- **Services** contain reusable calculations and domain-specific logic.
- **Eloquent models** represent application entities, relationships, and persistence.
- **Database migrations** define the database schema and integrity constraints.

AI coding agents must preserve these responsibilities. They should not move substantial business logic into page components simply because doing so appears quicker.

## 2. Repository Structure

Important application directories:

```text
app/
├── Actions/
│   ├── Billing/
│   ├── Fortify/
│   ├── Leases/
│   ├── Organizations/
│   ├── Properties/
│   ├── Tenants/
│   └── Units/
├── Concerns/
├── Console/
│   └── Commands/
├── Http/
│   ├── Controllers/
│   └── Middleware/
├── Livewire/
│   └── Actions/
├── Models/
├── Providers/
└── Services/
    ├── Billing/
    └── Portfolio/

bootstrap/
config/
database/
├── factories/
├── migrations/
└── seeders/

resources/
├── css/
├── js/
└── views/
    ├── components/
    ├── flux/
    ├── layouts/
    └── pages/

routes/
tests/
├── Concurrency/
├── Feature/
└── Unit/
```

This is a representative structure. Inspect the repository before assuming that a new directory, class, or module already exists.

## 3. Routes and Request Entry Points

### Main routes

`routes/web.php` defines:

- Public welcome page.
- Authenticated dashboard.
- Organization dashboard.
- Organization workspace.
- Property pages.
- Unit pages.
- Tenant pages.
- Lease pages.

Organization routes use:

- `auth`
- `verified`
- `organization.access`

Organization routes use the URL prefix:

```text
/organizations/{organization}
```

The organization route parameter represents the organization's slug.

### Settings routes

`routes/settings.php` defines profile, appearance, and security settings.

Security settings additionally require password confirmation.

### Console routes and scheduling

`routes/console.php` defines console commands and scheduled tasks.

The lease expiration command is scheduled daily with overlap prevention and single-server coordination:

```php
Schedule::command('leases:expire')
    ->daily()
    ->withoutOverlapping()
    ->onOneServer();
```

Do not assume that rent invoice generation or other billing operations are scheduled. Inspect the actual scheduler before introducing or documenting automation.

## 4. Organization Access Architecture

Organization isolation is a fundamental application boundary.

### Middleware

`app/Http/Middleware/EnsureOrganizationAccess.php` is responsible for organization route access.

Its workflow includes:

1. Resolve the authenticated user.
2. Read the organization slug from the route.
3. Resolve the organization.
4. Require the organization to be active.
5. Require an active membership for the authenticated user.
6. Attach the resolved organization and membership to the request.

The middleware makes the following request attributes available:

- `current_organization`
- `current_membership`

An unauthenticated request is rejected. A missing or inactive organization is not treated as an accessible organization. A user without active membership is denied access.

### Organization membership

`app/Models/OrganizationMembership.php` contains role and permission logic.

Current roles:

- owner
- admin
- manager
- member

Important permission methods include:

- `canManageLeases()`
- `canApproveLeases()`
- `canViewTenants()`
- `canManageTenants()`
- `canChangeTenantStatus()`
- `canManageOrganization()`
- `canManageMemberships()`
- `hasRole()`

Use the existing membership permission methods rather than recreating role checks in individual components.

### Organization ownership

Organization ownership is represented through the appropriate relationships.

For example:

- Properties belong directly to organizations.
- Units belong to properties, which belong to organizations.
- Tenants belong to organizations.
- Leases belong to organizations and reference tenants and units.
- Invoices and payments belong to organizations.

A unit does not need a redundant `organization_id` because its organization ownership is derived through its property.

Every new organization-scoped operation must verify that all referenced records belong to the same organization.

## 5. Livewire and Volt Architecture

The application uses Livewire 4 and Volt single-file components.

Page files are located under:

```text
resources/views/pages/
```

Organization pages are located under:

```text
resources/views/pages/organizations/
```

Files prefixed with the lightning-bolt character are Volt single-file components.

A Volt page may contain:

- PHP imports and component state.
- Authorization and validation.
- Methods that coordinate user actions.
- Blade markup.
- Livewire and Flux components.

### Responsibilities of a page component

A page component should:

- Load and present relevant data.
- Apply appropriate organization scoping.
- Validate user input.
- Check or delegate authorization.
- Invoke the relevant application action.
- Provide feedback to the user.
- Refresh displayed data when appropriate.

A page component should not become the primary home for reusable financial calculations, complex lifecycle rules, or multi-record transactional workflows.

### Existing page locations

```text
resources/views/pages/organizations/
├── leases/
│   ├── ⚡index.blade.php
│   └── ⚡show.blade.php
├── properties/
│   └── ⚡index.blade.php
├── tenants/
│   ├── ⚡index.blade.php
│   └── ⚡show.blade.php
├── units/
│   └── ⚡index.blade.php
├── ⚡dashboard.blade.php
└── ⚡workspace.blade.php
```

Inspect the existing page before adding a new page or changing its structure.

## 6. Application Actions

Actions are located under:

```text
app/Actions/
```

They represent business operations and should be the preferred location for significant application workflows.

Examples include:

### Billing

- `RecordPayment`
- `AllocatePayment`
- `ReversePayment`
- `GenerateRentInvoice`
- `IssueInvoice`
- `VoidInvoice`

### Leases

- `CreateLease`
- `SubmitLeaseForApproval`
- `ApproveLease`
- `RejectLease`
- `ActivateLease`
- `CancelLease`
- `TerminateLease`

### Other modules

- Property creation.
- Unit creation and updates.
- Tenant creation and updates.
- Tenant status changes.
- Organization creation.

### Action design principles

Actions should:

- Enforce business validation.
- Apply the relevant authorization checks.
- Scope records to the correct organization.
- Use database transactions for multi-record operations.
- Lock records when necessary to protect concurrent operations.
- Preserve historical and audit records.
- Return clear and predictable results or exceptions.

Do not bypass an existing action by directly updating models from a new interface.

Before modifying an action, inspect its callers and related tests.

## 7. Domain Services

Reusable domain calculations and specialized logic belong in services.

Current examples:

### Billing services

`app/Services/Billing/`

- `BillingScheduleCalculator`
- `RentProrationCalculator`
- `InvoiceNumberGenerator`
- `PaymentNumberGenerator`
- `PaymentBalanceCalculator`

These services handle billing periods, prorated amounts, sequential references, and financial balance calculations.

### Portfolio services

`app/Services/Portfolio/`

- `PortfolioOccupancyService`

This service derives portfolio occupancy information from qualifying lease records.

### Service design principles

Services should:

- Have focused responsibilities.
- Avoid duplicating business rules.
- Use precise financial arithmetic where monetary values are involved.
- Handle dates consistently with the application's timezone rules.
- Remain independently testable where practical.

Do not move existing business calculations into UI components or duplicate them in unrelated actions.

## 8. Models and Relationships

Eloquent models are located under:

```text
app/Models/
```

Models represent persistent entities and their relationships.

Important model groups include:

- Organizations and memberships.
- Properties and units.
- Tenants and tenant status history.
- Leases and lease lifecycle history.
- Invoices and invoice items.
- Payments, allocations, and reversals.

Models should define relationships and appropriate casts and constants.

Business workflows with authorization, multiple database changes, or significant validation should remain in their established action classes.

Before changing a relationship, inspect the associated migrations, existing model methods, and tests.

## 9. Lease Lifecycle and Historical Records

Lease lifecycle operations are implemented through dedicated actions.

The architecture separates current lease status from historical lifecycle events.

Dedicated history models include:

- `LeaseSubmission`
- `LeaseRejection`
- `LeaseCancellation`
- `LeaseActivation`
- `LeaseTermination`
- `LeaseExpiration`

Important distinctions:

- Submission records an approval request.
- Approval authorizes the lease but does not establish possession.
- Activation records possession and makes the lease active.
- Expiration records the end of an eligible fixed-term lease.
- Termination records an early end to a lease.
- Cancellation records cancellation of an eligible pre-active lease.

Preserve these distinctions when implementing new functionality.

## 10. Financial Architecture

Billing and payments use dedicated models, actions, and services.

The financial architecture includes:

- Organization-specific annual invoice sequences.
- Organization-specific annual payment sequences.
- Invoice line items.
- Invoice voiding history.
- Payment allocations.
- Payment reversals.
- Allocation reversal history.
- Balance calculation services.

### Financial integrity requirements

- Use database transactions for financial mutations.
- Use appropriate row locks for concurrent financial operations.
- Preserve original payment and invoice records.
- Never silently erase financial history.
- Keep reversal history separate from original transactions.
- Use BCMath or the established precise arithmetic approach for monetary calculations.
- Maintain currency consistency when calculating balances.
- Preserve existing invoice and payment allocation constraints.

A financial workflow must not be implemented by directly changing totals without preserving the corresponding transaction history.

## 11. Database Architecture

Database migrations are located under:

```text
database/migrations/
```

The database schema uses foreign keys, unique constraints, indexes, and other integrity mechanisms.

When introducing organization-scoped relationships:

- Verify organization ownership.
- Preserve cross-organization integrity.
- Use composite foreign keys where practical and consistent with the existing schema.
- Back database constraints with application authorization and validation.
- Review deletion behavior carefully.

Do not introduce migrations that weaken existing financial or historical integrity.

Refer to `DATABASE_DESIGN.md` for the detailed database rules.

## 12. Authentication and Application Providers

### Authentication

Laravel Fortify handles authentication-related functionality.

The application includes:

- Registration.
- Login.
- Email verification.
- Password reset.
- Password confirmation.
- Two-factor authentication.
- Passkey support.

`app/Providers/FortifyServiceProvider.php` configures Fortify and the relevant application actions.

### Application provider

`app/Providers/AppServiceProvider.php` contains application-wide configuration, including:

- CarbonImmutable date handling.
- Production database safeguards.
- Password defaults.

It also contains application-level configuration that should not be casually replaced or bypassed.

## 13. Testing Architecture

Tests are organized into:

```text
tests/
├── Concurrency/
├── Feature/
└── Unit/
```

### Feature tests

Feature tests cover application workflows, access control, Livewire interactions, and database behavior.

Tests are grouped by module, including:

- Authentication.
- Billing.
- Leases.
- Organizations.
- Portfolio.
- Properties.
- Settings.
- Tenants.
- Units.

### Unit tests

Unit tests cover isolated calculations and domain logic, including billing schedules and rent proration.

### Concurrency tests

`tests/Concurrency/` contains standalone scripts for PostgreSQL concurrency scenarios.

These scripts are not automatically equivalent to PHPUnit tests. Inspect their instructions and prerequisites before running them.

## 14. Architectural Change Rules

Before introducing a new architectural pattern:

1. Inspect the closest existing implementation.
2. Identify the relevant actions, services, models, routes, and tests.
3. Determine whether an existing pattern already solves the problem.
4. Explain why a change to the established architecture is necessary.
5. Obtain user approval before making a material architectural change.

Do not:

- Move business logic into page components without justification.
- Duplicate existing actions or calculations.
- Bypass organization access controls.
- Replace established financial workflows with direct model updates.
- Remove historical records to simplify implementation.
- Introduce a new package or framework without approval.
- Assume an incomplete module has a complete backend or interface.

## 15. Documentation Maintenance

When a material architectural change is approved and implemented, update the relevant documentation.

At minimum, consider whether the change affects:

- `AGENTS.md`
- `ARCHITECTURE.md`
- `DATABASE_DESIGN.md`
- `BUSINESS_RULES.md`
- `IMPLEMENTATION_STATUS.md`
- `DECISIONS_LOG.md`

Documentation must describe verified implementation rather than intended or assumed functionality.
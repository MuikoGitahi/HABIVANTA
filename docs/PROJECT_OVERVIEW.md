# Habivanta — Project Overview

## 1. Product Overview

Habivanta is a web-based property and rental management application built to help property owners and authorized property managers manage rental portfolios, properties, units, tenants, leases, and rental finances.

The application is being developed as a multi-organization SaaS platform. Each organization manages its own property portfolio and operational records, with access controlled through organization memberships and roles.

The initial product is focused on the Kenyan rental market, with Kenyan Shillings (KES) as the default currency and Africa/Nairobi as the default organizational timezone.

## 2. Product Goals

Habivanta aims to provide:

- Centralized management of rental properties and units.
- Structured tenant records and tenant history.
- Controlled lease creation, review, approval, activation, and termination.
- Reliable rental billing, invoicing, payment allocation, and financial records.
- Accurate portfolio occupancy reporting.
- Organization-level access control and role-based permissions.
- Auditable records for important operational and financial activities.
- Clear dashboards that help property managers understand portfolio performance.

The long-term goal is to provide a dependable property management platform with strong financial integrity, traceable business operations, and a straightforward user experience.

## 3. Target Users

The application supports organizations and their authorized members.

Current organization roles:

- **Owner:** Full organization-management permissions.
- **Admin:** Administrative permissions, including organization and membership management.
- **Manager:** Operational permissions, including lease and tenant management.
- **Member:** Limited access based on explicitly granted capabilities.

Permissions are enforced through organization membership logic and application authorization. A user being authenticated does not automatically grant access to an organization's records.

## 4. Technology Stack

### Backend

- PHP 8.3 or later, as required by Composer constraints.
- Laravel 13.
- Livewire 4.
- Livewire Volt single-file components.
- Laravel Fortify for authentication.
- Eloquent ORM.
- CarbonImmutable for date handling.

### Frontend

- Blade templates.
- Livewire and Volt.
- Tailwind CSS 4.
- Livewire Flux.
- ApexCharts.
- Vite Plus for frontend development and builds.

### Database and Testing

- SQLite for supported local and automated test workflows.
- PostgreSQL for database-specific verification and concurrency testing.
- PHPUnit 12.
- Larastan / PHPStan.
- Laravel Pint.

Refer to `composer.json`, `package.json`, and the PHPUnit configuration files for the repository's actual dependency constraints and test configurations.

## 5. Application Modules

### 5.1 Organizations and Access Control

Organizations provide the ownership boundary for operational data.

The application supports organization membership, membership roles, active/inactive membership states, and organization access middleware.

Organization-specific routes are protected by authentication, email verification, and organization access checks.

### 5.2 Properties

Properties belong to organizations and contain rental units.

Property records include identifying information, property type, location information, and operational status.

The current interface supports property creation and listing.

### 5.3 Units

Units belong to properties and represent rentable spaces within a property.

Unit records include unit number, type, bedrooms, bathrooms, floor, area, market rent, deposit defaults, and operational status.

The current interface supports unit creation, editing, listing, filtering, and occupancy summaries.

Unit operational statuses include:

- Available
- Maintenance
- Inactive

Occupancy is derived from qualifying lease records rather than stored as a unit status.

### 5.4 Tenants

Tenants belong to organizations and may represent individuals or businesses.

The application supports tenant creation, listing, profile viewing, editing, status changes, and tenant status history.

Historical leases and financial records must remain intact when tenant status changes.

### 5.5 Leases

Leases connect tenants to units and organizations.

The application supports lease creation, submission for approval, approval, rejection, possession confirmation, cancellation, termination, and automatic expiration.

Lease history is preserved through dedicated records for important lifecycle events.

A lease being approved does not automatically make it active. Activation requires confirmation of possession.

### 5.6 Billing and Invoicing

The backend includes foundations for:

- Rental billing schedule calculation.
- Rent proration.
- Rent invoice generation.
- Invoice numbering.
- Invoice issuance.
- Invoice voiding.
- Payment recording.
- Payment allocation.
- Payment reversals.
- Payment and invoice balance calculations.

The billing backend is present, but dedicated billing management pages and routes have not yet been implemented.

Do not assume that the presence of backend actions means the corresponding user interface or automated scheduling is complete.

### 5.7 Payments

Payments are recorded manually by authorized organization members.

Supported payment methods are validated by the payment-recording workflow. The design allows payment allocation across invoices and preserves reversal history.

Automated payment-provider integrations, including M-Pesa integration, may be considered later.

### 5.8 Dashboard and Reporting

The organization dashboard currently includes portfolio occupancy metrics and an occupancy chart.

Billing analytics, rental performance reporting, and recent activity sections remain placeholders.

The intended dashboard direction includes customizable widgets, role-specific default layouts, rearrangeable cards, selectable chart views, and personal layout preferences.

The visual direction is a clean SaaS interface using forest green, off-white, and charcoal, with light and dark themes.

## 6. Planned Modules and Capabilities

The following areas are part of the product direction but should not be treated as implemented functionality:

- Expense management.
- Expense approval workflows.
- Expense payment and reimbursement management.
- Supplier directory.
- Expense budgets and budget monitoring.
- Advanced financial reporting.
- Complete billing and payment management interfaces.
- Automated payment-provider integrations.
- Expanded dashboard analytics and customization.

Expense management has an agreed architectural direction, but its database migrations and implementation have not been approved or created.

## 7. Important Product Principles

### Data isolation

Organization-owned records must remain isolated. Access to one organization must never expose another organization's records.

### Financial integrity

Financial records must be accurate, traceable, and auditable. Reversals should preserve original records rather than silently altering historical transactions.

### Historical integrity

Changes to current operational status must not erase historical lease, tenant, payment, or invoice information.

### Occupancy accuracy

Portfolio occupancy must be derived from qualifying lease records. A unit's stored operational status is not an occupancy indicator.

### Explicit lifecycle transitions

Important business transitions must pass through their designated actions, authorization checks, and validation rules.

### Maintainable architecture

Business logic should remain in the established application actions, services, models, and Livewire components rather than being duplicated across interfaces.

## 8. Repository Documentation

The root `AGENTS.md` contains the primary instructions for AI coding agents working in this repository.

Supporting documentation is maintained in `docs/`:

- `PROJECT_OVERVIEW.md` — Product scope and purpose.
- `ARCHITECTURE.md` — Application structure and technical architecture.
- `DEVELOPMENT_RULES.md` — Development standards and safe working practices.
- `DATABASE_DESIGN.md` — Database structure and integrity rules.
- `BUSINESS_RULES.md` — Operational and financial business rules.
- `IMPLEMENTATION_STATUS.md` — Implemented, incomplete, and planned functionality.
- `DECISIONS_LOG.md` — Important architectural and product decisions.

AI coding agents must read the relevant documentation before making changes and must not assume that planned functionality is already implemented.
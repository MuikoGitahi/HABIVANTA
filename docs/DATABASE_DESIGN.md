# Habivanta — Database Design

## 1. Database Design Principles

Habivanta uses a relational database architecture implemented through Laravel migrations and Eloquent models.

The database must protect:

- Organization-level data isolation.
- Referential integrity.
- Historical record preservation.
- Financial accuracy.
- Lease lifecycle consistency.
- Concurrent transaction safety.

Application validation and authorization must be backed by database constraints wherever practical.

Do not weaken existing constraints to make an application workflow easier to implement.

## 2. Organization Ownership

Organizations form the primary ownership boundary for operational data.

The principal relationships are:

```text
User
 └── OrganizationMembership
      └── Organization
           ├── Properties
           │    └── Units
           ├── Tenants
           ├── Leases
           ├── Invoices
           └── Payments
```

Important ownership rules:

- A property belongs directly to an organization.
- A unit belongs to a property.
- A tenant belongs to an organization.
- A lease belongs to an organization and references a tenant and unit.
- An invoice belongs to an organization and references a lease and tenant.
- A payment belongs to an organization and references a tenant.

A unit does not have a redundant `organization_id`. Its organization ownership is determined through its property.

Every new relationship between organization-owned records must prevent cross-organization references.

Use composite foreign keys where practical and consistent with the existing schema. Also enforce ownership through application validation and authorization.

## 3. Users and Organizations

### users

The users table is Laravel's authentication foundation.

It contains user identity and authentication-related information, including:

- Name.
- Email.
- Password.
- Email verification information.
- Two-factor authentication information.
- Remember token.
- Timestamps.

Sensitive authentication fields must remain protected through the model's existing hidden attributes and authentication configuration.

### organizations

Organizations represent independent property management businesses or accounts.

Important fields include:

- `id`
- `name`
- `slug`
- `created_by`
- `status`
- Timestamps

The slug is globally unique.

`created_by` references the user who created the organization.

### organization_memberships

This table connects users to organizations.

Important fields include:

- `organization_id`
- `user_id`
- `role`
- `status`
- `joined_at`
- Timestamps

Constraints include:

- Unique organization and user combination.
- Organization foreign key.
- User foreign key.
- Index for user and membership status.

Current roles:

- owner
- admin
- manager
- member

Only active memberships grant organization access.

## 4. Properties and Units

### properties

Properties belong to organizations.

Important fields include:

- `organization_id`
- `name`
- `property_type`
- `description`
- `address_line`
- `town`
- `county`
- `country`
- `status`
- Timestamps

The country defaults to Kenya.

Indexes support organization-level filtering by status and property type.

### units

Units belong to properties.

Important fields include:

- `property_id`
- `unit_number`
- `unit_type`
- `floor`
- `bedrooms`
- `bathrooms`
- `area_sqm`
- `market_rent`
- `deposit_required`
- `status`
- `description`
- Timestamps

Important constraints:

- Unit numbers are unique within a property.
- Property deletion is restricted by the unit relationship's existing cascade behavior.
- Units cannot be reassigned to another property through the existing update workflow.

Operational statuses currently include:

- available
- maintenance
- inactive

The database includes a status check constraint.

### Unit ownership and occupancy

Unit organization ownership is inherited through the property relationship.

Occupancy is not stored as a unit status.

A unit may have operational status `available` while a qualifying future lease reservation exists. Occupancy and reservation reporting must therefore use lease records rather than interpreting the unit's operational status as occupancy.

## 5. Tenants

### tenants

Tenants belong to organizations.

The table supports individual and business tenant records.

Important fields include:

- `organization_id`
- `tenant_type`
- `first_name`
- `last_name`
- `business_name`
- `contact_person`
- `email`
- `phone`
- `alternate_phone`
- `address`
- `notes`
- `status`
- Timestamps

Some identity fields are nullable because individual and business tenants have different information requirements.

Indexes support organization-scoped searches and filtering by status, tenant type, phone, and email.

### tenant_status_histories

Tenant status changes are preserved separately.

A status change must not erase lease, invoice, payment, or other historical records.

Refer to the existing migration and model before changing the history structure.

## 6. Leases

### leases

Leases connect organizations, tenants, and units.

Important fields include:

- `organization_id`
- `tenant_id`
- `unit_id`
- `lease_reference`
- `lease_type`
- `lease_term`
- `start_date`
- `end_date`
- `actual_end_date`
- `signed_at`
- `rent_amount`
- `currency`
- `billing_frequency`
- `rent_due_day`
- `due_at_month_end`
- `first_recurring_due_date`
- `deposit_required`
- `status`
- Approval, rejection, and termination actor/time/reason fields.
- `renewed_from`
- `notes`
- Timestamps

Important constraints and relationships:

- Lease references are unique within an organization.
- Tenant and unit deletion is restricted.
- The renewal reference is a self-referencing lease relationship.
- Organization-scoped indexes support lease status, tenant, unit, and date queries.
- Unit reservation queries are supported by unit, status, and lease dates.

### Lease lifecycle history

Lease events are represented by dedicated tables:

- `lease_submissions`
- `lease_rejections`
- `lease_cancellations`
- `lease_activations`
- `lease_expirations`
- `lease_terminations`

These records preserve the history of lifecycle transitions.

Do not replace this historical model with a single mutable status field or delete event records when the current lease status changes.

### Lease date rules

The application distinguishes:

- Contractual end date.
- Actual end date.
- Possession date.
- First recurring billing date.

For terminated leases, the actual end date is important when determining the effective lease period.

For fixed-term leases, expiration is based on the contractual end date.

Open-ended leases do not automatically expire through the scheduled expiration command.

## 7. Invoice Schema

### invoice_sequences

Provides organization-specific annual invoice numbering.

Important fields:

- `organization_id`
- `year`
- `last_number`

The organization and year combination is unique.

### invoices

Invoices belong to organizations and reference leases and tenants.

Important fields include:

- `organization_id`
- `lease_id`
- `tenant_id`
- `invoice_number`
- `type`
- `status`
- `currency`
- `issue_date`
- `due_date`
- `period_start`
- `period_end`
- Tenant snapshot fields.
- `subtotal`
- `tax_amount`
- `total`
- `notes`
- Creation, issuance, and voiding actor fields.
- Timestamps

Important constraints:

- Invoice numbers are unique within an organization.
- The lease, period start, period end, and period type combination is unique within an organization.
- Relevant organization, status, tenant, issue date, and due date indexes support queries.
- Financial relationships preserve existing records through restrictive deletion behavior.

The schema supports tenant snapshots so that historical invoices do not depend entirely on current tenant details.

### invoice_items

Invoice items belong to invoices.

Important fields include:

- `invoice_id`
- `item_type`
- `description`
- `quantity`
- `unit_price`
- `amount`
- `calculation_method`
- Period details.
- Chargeable dates.
- `calculated_amount`
- Manual override actor/time/reason fields.
- Timestamps

The schema preserves calculation information and manual override history.

### invoice_voidings

Records invoice voiding events.

Important fields include:

- `organization_id`
- `invoice_id`
- `voided_by`
- `voided_at`
- `reason`

An invoice can have only one voiding record under the current unique invoice constraint.

Issued invoices with payment allocation history cannot be voided, even when previous allocations have been reversed.

## 8. Payment Schema

### payment_sequences

Provides organization-specific annual payment numbering.

Important fields:

- `organization_id`
- `year`
- `last_number`

The organization and year combination is unique.

### payments

Payments belong to organizations and tenants.

Important fields include:

- `organization_id`
- `tenant_id`
- `payment_number`
- `amount`
- `currency`
- `method`
- `transaction_reference`
- `payer_name`
- `payment_date`
- `notes`
- `recorded_by`
- Timestamps

Payment numbers are unique within an organization.

The payment date determines the year used for payment numbering.
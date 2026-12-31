# Habivanta — Business Rules

## 1. Purpose

This document defines the business rules that must be preserved when developing Habivanta.

These rules cover:

- Organizations and permissions.
- Properties and units.
- Tenants.
- Lease lifecycle.
- Occupancy and reservations.
- Rental billing.
- Invoices.
- Payments and reversals.
- Financial history and reporting.
- Future expense management.

These are application requirements, not optional implementation suggestions.

When a proposed change conflicts with an established rule, stop and obtain clarification rather than silently changing the rule.

## 2. Organization and Permissions

Every organization operates within its own data boundary.

A user must have an active membership in an organization to access its protected resources.

Current roles:

| Role | General permissions |
|---|---|
| Owner | Full organization and operational permissions |
| Admin | Administrative and operational permissions |
| Manager | Lease and tenant operational permissions |
| Member | Restricted access |

Important permission distinctions:

- Owners and admins can manage organization settings and memberships.
- Owners, admins, and managers can manage leases.
- Owners, admins, and managers can approve leases.
- Owners, admins, and managers can manage tenants and change tenant status.
- All active organization roles can view tenants.

Use the existing `OrganizationMembership` permission methods.

Never assume that an authenticated user is authorized to access every organization.

## 3. Properties and Units

### Property ownership

- Properties belong to organizations.
- Units belong to properties.
- A unit's organization ownership is inherited through its property.
- Units must not be moved between properties through the existing update workflow.

### Unit operational statuses

The supported unit statuses are:

- `available`
- `maintenance`
- `inactive`

Do not introduce `occupied` or `reserved` as operational unit statuses.

### Unit status restrictions

A unit must not be moved to maintenance or inactive when a qualifying current or future lease reservation exists.

Qualifying lease statuses include:

- Approved
- Active
- Expired
- Terminated

The effective reservation end date is determined using the actual end date where available, otherwise the contractual end date.

An open-ended qualifying lease without an effective end date reserves the unit indefinitely.

### Legacy occupancy data

If legacy records contain a stored unit status of `occupied`, do not blindly update every such record.

First inspect the unit's lease records and identify inconsistencies. Only then normalize the operational status to `available` where appropriate.

### Property occupancy reporting

Only units belonging to active properties count toward portfolio occupancy figures.

Unavailable units are excluded from the rentable-unit denominator.

Occupancy must be derived from qualifying lease records, not the unit's stored operational status.

## 4. Tenant Management

Tenants may represent:

- Individuals.
- Businesses.

Tenant records belong to organizations.

### Tenant status

Tenant status is managed separately from lease status.

Deactivating a tenant requires a reason.

Reactivating a tenant does not require a deactivation reason.

Status changes must preserve tenant status history.

Changing tenant status must not delete or alter historical leases, invoices, payments, or other financial records.

An inactive tenant must not be used to create a new lease or complete a workflow that explicitly requires an active tenant.

## 5. Lease Lifecycle

### Supported statuses

The lease lifecycle includes:

1. `draft`
2. `pending_approval`
3. `rejected`
4. `approved`
5. `active`
6. `expired`
7. `terminated`
8. `cancelled`

### Lifecycle transitions

| Current status | Permitted transition | Business meaning |
|---|---|---|
| Draft | Pending approval | Submitted for review |
| Pending approval | Approved | Authorized by an eligible approver |
| Pending approval | Rejected | Rejected with a reason |
| Rejected | Pending approval | Resubmitted for review |
| Approved | Active | Possession confirmed |
| Draft | Cancelled | Lease cancelled |
| Pending approval | Cancelled | Lease cancelled |
| Rejected | Cancelled | Lease cancelled |
| Approved | Cancelled | Lease cancelled before activation |
| Approved | Terminated | Early termination |
| Active | Terminated | Early termination |
| Active | Expired | Contractual expiration |

Only the existing application actions may perform these transitions.

Do not introduce direct status updates that bypass the relevant lifecycle action.

### Draft creation

A new lease starts as a draft.

Lease creation validates the organization, tenant, unit, lease terms, dates, rent, currency, billing frequency, and deposit.

The tenant must be active.

The unit must belong to the organization and must not be in maintenance or inactive status. Its property must also be active.

A renewal must reference a lease belonging to the same tenant and unit, with an eligible historical or current status.

### Lease submission

Eligible lease managers can submit a draft or rejected lease for approval.

Submission requires:

- An eligible unit.
- An active property.
- An active tenant.
- Correct organization ownership.

Every submission creates a submission history record.

Current rejection fields are cleared when a lease is resubmitted, but previous rejection history remains preserved.

### Lease approval

Only owners, admins, and managers can approve leases.

Approval must verify:

- The lease belongs to the active organization.
- The lease is pending approval.
- The tenant is active.
- The unit is eligible.
- The property is active.
- No conflicting qualifying lease reservation exists.

Overlap validation occurs during approval.

Lease creation itself does not perform the final overlap check.

Approval uses unit-first locking to protect against concurrent approval of overlapping leases.

Qualifying reservations include approved, active, expired, and terminated leases.

For terminated leases, use the actual end date when determining the reservation period.

Open-ended leases reserve the unit indefinitely.

### Lease rejection

Rejection requires a reason.

The reason is mandatory and may not exceed 5,000 characters.

A rejection history record must be created.

The latest rejection details may be stored on the lease, but historical rejection records must remain preserved.

### Possession and activation

Approval does not mean that a tenant has taken possession.

Activation requires a possession date.

The possession date must:

- Be provided.
- Be on or after the lease commencement date.
- Not be later than the organization's local current date.

The organization timezone is used when determining the local current date, falling back to the application timezone where appropriate.

Handover notes are optional and limited to 5,000 characters.

Activation creates a separate lease activation history record.

Only eligible lease managers can perform this operation.

### Lease cancellation

Cancellation is available for:

- Draft leases.
- Pending approval leases.
- Rejected leases.
- Approved leases.

An active lease must use termination instead.

Cancellation requires a reason and creates a cancellation history record.

### Lease termination

Termination applies to approved or active leases.

It requires a reason and an actual termination date.

The termination date must not be before the lease commencement date.

An approved lease cannot be terminated before its commencement date.

For fixed-term leases, the termination date must not exceed the contractual end date.

Termination preserves the original contractual end date and records the actual end date separately.

### Automatic expiration

Fixed-term active leases expire automatically after their contractual end date.

The expiration command:

- Processes organizations using their configured timezone.
- Uses the organization's local current date.
- Does not expire a lease on its contractual end date itself.
- Does not automatically expire open-ended leases.
- Does not expire cancelled or terminated leases.
- Preserves expiration history.
- Prevents duplicate expiration history.

The command is scheduled daily with overlap prevention and single-server coordination.

## 6. Lease Billing Schedules

A lease defines:

- Rent amount.
- Currency.
- Billing frequency.
- Rent due day.
- Month-end billing preference.
- First recurring due date.

### Supported billing frequencies

- Weekly.
- Monthly.
- Quarterly.
- Semi-annually.
- Annually.

### Recurring date anchoring

Quarterly, semi-annual, and annual billing cycles are anchored to the agreed first recurring due date.

Subsequent recurring dates advance by the appropriate three, six, or twelve months.

Monthly cycles advance by one month.

When `due_at_month_end` is true, recurring dates fall on the last calendar day of the relevant billing month.

This must accommodate shorter months and leap years.

When month-end billing is false, the schedule preserves the anchored day where possible, with appropriate handling for shorter months.

The recurrence calculation must remain stable across successive billing periods.

### Weekly billing

Weekly billing is anchored to the lease commencement date.

Weekly periods are seven days inclusive.

### First recurring due date

The first recurring due date is calculated when the lease is created and stored.

It must not be casually recalculated from the current date during later billing operations.

Use `BillingScheduleCalculator` for billing schedule calculations.

## 7. Invoice Generation and Management

### Invoice generation eligibility

Rent invoices may be generated for eligible leases in the following statuses:

- Approved.
- Active.
- Expired.
- Terminated, provided the actual end date is available.

Cancelled leases are not eligible.

For terminated leases, billing must not extend beyond the actual termination date.

### Billing periods

- Billing periods must follow the stored lease billing schedule.
- Fixed-term billing must not extend beyond the contractual end date.
- Terminated billing must respect the actual end date.
- Open-ended leases require an explicit through-date when generating periods.
- Period calculations must use the established billing schedule and proration services.

### Generation horizon

Automated period generation must not create periods beginning earlier than today plus seven days.

An explicit period start can be supplied when generating a specific period.

### Idempotency

Generating an invoice for an already existing billing period must not create a duplicate invoice.

An existing draft or issued invoice for that period is returned by the existing generation workflow.

A voided invoice blocks regeneration for that same period.

### Invoice numbering

Invoice references follow this format:

`INV-YYYY-NNNNNN`

Numbering is:

- Organization-specific.
- Annual.
- Transaction-safe.
- Concurrency-safe.
- Based on the applicable billing date/year.

Invoice numbers must not be duplicated within an organization.

### Invoice issuance

Only draft invoices can be issued.

Issuance validates:

- Invoice number.
- Issue and due dates.
- Billing period.
- Currency.
- Line items.
- Financial reconciliation.

Line-item amounts are authoritative for the invoice subtotal and total calculation.

### Invoice voiding

Voiding requires a reason.

Only issued invoices may be voided.

An invoice with any payment allocation history cannot be voided, even if its allocations have subsequently been reversed.

Voiding must preserve the original invoice and create a separate voiding history record.

## 8. Payment Management

Payments are manually recorded by authorized organization members.

The system supports payment recording, allocation, balance calculations, and reversals.

### Payment recording

A payment must have:

- An organization.
- An active tenant belonging to that organization.
- A valid amount.
- A valid currency.
- A payment method.
- A payment date.
- A recording user.

Payment recording uses transactional numbering.

Payment references follow:

`PAY-YYYY-NNNNNN`

The year is determined by the payment date.

### Supported payment methods

Use the methods accepted by the current payment validation workflow.

The product direction includes:

- Cash.
- Bank transfer.
- M-Pesa.
- Cheque.
- Other payment methods.

Automated M-Pesa integration is not currently part of the implemented payment workflow.

### Payment allocation

Payments can be allocated to issued invoices.

Allocation requires:

- Payment and invoice belonging to the same organization.
- Matching tenant.
- Matching currency.
- An issued, non-voided invoice.
- Sufficient unallocated payment balance.
- Sufficient outstanding invoice balance.

A payment may be allocated across multiple invoices.

An invoice may receive multiple payment allocations.

Allocations must not exceed either available payment funds or the invoice's outstanding balance.

### Payment reversals

Payments support full and partial reversals.

A reversal requires a reason.

Reversals must:

- Preserve the original payment.
- Preserve original allocation records.
- Not exceed the remaining reversible payment amount.
- Record the unallocated portion being reversed.
- Identify the affected allocations when allocated funds are reversed.
- Preserve allocation reversal history.

Unallocated funds may be reversed without changing allocation history.

Allocated funds require corresponding allocation reversal records.

The reversal workflow must use the established payment-first locking order and maintain consistent locking of related allocations and invoices.

### Refund distinction

A payment reversal does not necessarily mean that a physical refund has already been received or processed.

Keep reversal history separate from any future physical refund tracking.

## 9. Financial Balance Calculations

Use `PaymentBalanceCalculator` as the authoritative calculation service.

### Available payment balance

Available payment balance is calculated from:

- Original payment amount.
- Payment reversals.
- Net payment allocations.

### Outstanding invoice balance

Outstanding invoice balance is calculated from:

- Issued invoice total.
- Net payment allocations.

### Tenant credit

Tenant credit must be grouped by currency.

Never combine credit balances denominated in different currencies.

Use precise decimal arithmetic through BCMath.

Do not duplicate these calculations in Livewire pages or unrelated actions.

## 10. Dashboard and Reporting Rules

### Occupancy

The portfolio occupancy dashboard currently reports:

- Total units in active properties.
- Occupied units.
- Vacant units.
- Reserved units.
- Unavailable units.
- Occupancy rate.

Only units in active properties count toward portfolio occupancy.

Unavailable units are excluded from the rentable-unit denominator.

Occupancy is derived from qualifying lease records.

### Financial reporting

Future financial reporting must distinguish:

- Rent billed.
- Rent collected.
- Outstanding rent.
- Tenant credit.
- Cash-basis reporting.
- Accrual-basis reporting.

These figures must reconcile with the underlying invoice, payment, allocation, and reversal records.

Do not present invoice totals as collected cash.

Do not present payment receipts as rent billed.

Financial dashboard placeholders must not be represented as completed analytics.

## 11. Expense Management — Agreed Future Rules

Expense management is planned but not implemented.

The following rules represent the agreed design direction.

### Expense categories

Initial default categories include:

- Repairs and maintenance.
- Utilities.
- Security.
- Cleaning and sanitation.
- Property management.
- Insurance.
- Taxes and statutory costs.
- Landscaping and gardening.
- Salaries and wages.
- Marketing and advertising.
- Office and administration.
- Other.

Organizations may create, rename, and deactivate categories without altering historical expense records.

### Itemized expenses

Expenses must support multiple line items.

Each line may have its own:

- Description.
- Quantity.
- Unit price.
- Tax type.
- Tax rate.
- Tax amount.
- Tax-inclusive or tax-exclusive treatment.

The interface should keep simple expense entry straightforward.

### Expense approval

Approval policies will support thresholds, currency, required approval counts, and eligible roles.

The applicable policy must be snapshotted when an expense is submitted.

Each resubmission creates a new approval round.

Previous decisions remain auditable but cannot satisfy a new round.

Multiple approvals must come from distinct eligible users.

Organizational liability arises only when the current approval round meets its requirements.

### Expense payments and reversals

Expense payments must preserve original records.

Payment reversals may occur before a physical refund is received.

Refund status must remain separate from reversal status.

Only owners and admins may reverse expense payments.

### Expense budgets

Budgets may apply at organization or property level, optionally by category.

Supported periods are monthly, quarterly, and annually.

Budget alerts are planned at 80%, 90%, and above 100%.

Overruns should trigger alerts rather than automatically block legitimate expenses.

Approved expenses and cash actually paid must be reported separately.

These are design requirements, not implemented capabilities.

## 12. Non-Negotiable Business Integrity Rules

Never:

- Treat lease approval as possession confirmation.
- Calculate occupancy from stored unit status.
- Ignore future lease reservations.
- Allow cross-organization record relationships.
- Delete historical lease events.
- Regenerate voided billing periods.
- Void invoices with payment allocation history.
- Allocate more than the available payment balance.
- Reverse more than the remaining reversible payment amount.
- Combine balances across currencies.
- Change financial history without an auditable record.
- Present planned functionality as implemented functionality.

When an existing implementation appears to violate a rule in this document, inspect the relevant code and tests, report the discrepancy, and request direction before changing the underlying business behavior.

## 13. Source of Truth

The current application actions, services, models, migrations, and tests establish the implemented behavior.

This document records the agreed business rules and verified behavior at the time it was prepared.

If code and documentation disagree, do not silently assume which is correct. Identify the discrepancy and ask for clarification before making a consequential change.
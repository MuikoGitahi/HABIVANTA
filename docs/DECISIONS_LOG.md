# Habivanta — Architectural and Product Decisions Log

## 1. Purpose

This document records important architectural, technical, and product decisions made during Habivanta's development.

It exists to:

- Preserve decisions across development sessions.
- Prevent unnecessary redesign of established functionality.
- Explain why particular implementation approaches were selected.
- Distinguish approved decisions from proposals awaiting approval.
- Give AI coding agents reliable context when working on the project.

A recorded decision must not be silently reversed or replaced.

If a decision appears unsuitable for a new requirement, explain the conflict and obtain approval before changing it.

## 2. Decision Status Definitions

| Status | Meaning |
|---|---|
| Accepted | Agreed decision that should be followed. |
| Implemented | Decision has been incorporated into the application. |
| Planned | Agreed future requirement that has not been implemented. |
| Pending approval | Design is still being reviewed and must not be implemented. |
| Superseded | Replaced by a later explicitly approved decision. |

A decision can be both accepted and implemented. The status should make its implementation state clear.

## 3. Multi-Organization Architecture

**Status: Accepted and implemented**

Habivanta is designed as a multi-organization SaaS application.

Decisions:

- Organizations are the primary data ownership boundary.
- Users access organizations through memberships.
- Membership roles determine permissions.
- Active membership is required for organization access.
- Organization isolation must be enforced in application logic and database relationships.
- Cross-organization record relationships must be prevented.
- Composite foreign keys should be used wherever practical.

A user's authentication status alone does not grant access to an organization.

## 4. Organization Membership and Permissions

**Status: Accepted and implemented**

The organization roles are:

- Owner.
- Admin.
- Manager.
- Member.

Permission decisions:

- Owners and admins have organization administration capabilities.
- Owners, admins, and managers can manage and approve leases.
- Owners, admins, and managers can manage tenants.
- All active roles can view tenants.
- Inactive memberships do not grant permissions.

Use the existing `OrganizationMembership` permission methods rather than introducing inconsistent role checks.

## 5. Unit Ownership and Occupancy

**Status: Accepted and implemented**

### Unit ownership

Units belong to properties rather than directly to organizations.

Organization ownership is inherited through the property relationship.

A redundant `organization_id` must not be added to units without an explicitly approved architectural reason.

### Occupancy

Occupancy is derived from qualifying lease records.

It is not stored as a unit operational status.

Supported operational statuses:

- Available.
- Maintenance.
- Inactive.

Do not introduce `occupied` or `reserved` as unit operational statuses.

### Portfolio reporting

Only units belonging to active properties count toward portfolio occupancy.

Unavailable units are excluded from the rentable-unit denominator.

### Reservation protection

Units must not be moved into maintenance or inactive status while qualifying current or future lease reservations exist.

Legacy records containing an `occupied` unit status must be inspected against lease records before normalization. Never perform an indiscriminate mass update.

## 6. Lease Lifecycle

**Status: Accepted and implemented**

Lease lifecycle transitions are explicit and use dedicated application actions.

The lifecycle distinguishes:

- Draft.
- Pending approval.
- Rejected.
- Approved.
- Active.
- Expired.
- Terminated.
- Cancelled.

### Approval versus possession

An approved lease is not automatically active.

Activation requires confirmation of possession.

The possession workflow requires a date and allows optional handover notes.

The existing `ActivateLease` action remains the authority for authorization and business validation.

### Historical records

Important lease events use dedicated history records.

Do not replace historical lifecycle records with a single mutable status field.

### Overlap protection

Final lease overlap validation takes place during approval.

Lease approval uses unit-first locking to protect against concurrent approval of overlapping reservations.

## 7. Lease Billing Schedule

**Status: Accepted and implemented**

Recurring billing schedules must be anchored to the agreed first recurring due date.

Quarterly, semi-annual, and annual cycles recur every three, six, and twelve months respectively from that anchor.

Monthly cycles recur monthly.

When `due_at_month_end` is enabled:

- Recurring due dates fall on the final calendar day of the relevant billing month.
- Shorter months are handled automatically.
- Leap years are handled correctly.

When it is disabled:

- The anchored day is preserved where possible.
- Shorter months are handled appropriately.

Weekly billing is anchored to lease commencement.

Billing schedule calculations must use the existing `BillingScheduleCalculator`.

Do not independently reconstruct billing recurrence logic in invoice actions or user interface components.

## 8. Invoice Numbering and Generation

**Status: Accepted and implemented**

Invoice numbering is organization-specific and annual.

Format:

`INV-YYYY-NNNNNN`

Decisions:

- Invoice sequences are maintained separately for each organization and year.
- Number generation must be transaction-safe and concurrency-safe.
- Invoice numbers must not be duplicated within an organization.
- Billing periods must not produce duplicate invoices.
- A voided invoice blocks regeneration for the same period.
- Historical invoices must be preserved.

The invoice database foundation and backend workflows are implemented.

Dedicated billing management interfaces and automated rent invoice scheduling remain outstanding.

## 9. Payment Recording and Numbering

**Status: Accepted and implemented**

Payments are manually recorded by authorized organization members.

Payment numbering is organization-specific and annual.

Format:

`PAY-YYYY-NNNNNN`

The payment date determines the numbering year.

Supported payment methods include cash, bank transfer, M-Pesa, cheque, and other accepted methods.

Automated M-Pesa integration may be introduced later, but it is not part of the current manual payment workflow.

## 10. Payment Allocation and Reversals

**Status: Accepted and implemented**

Payments may be allocated across invoices.

Invoices may receive multiple allocations.

Allocation must respect:

- Organization ownership.
- Tenant consistency.
- Currency consistency.
- Invoice status.
- Available payment balance.
- Outstanding invoice balance.

### Reversals

Full and partial payment reversals are supported.

Decisions:

- Original payment records must remain preserved.
- Reversals require a reason.
- Reversal amounts cannot exceed the remaining reversible amount.
- Reversing unallocated funds does not require allocation changes.
- Reversing allocated funds requires identifying the affected allocations.
- Allocation reversal history must be preserved.

A payment reversal and a physical refund are separate concepts.

The original payment must not be silently deleted or rewritten to represent a reversal.

## 11. Financial Arithmetic and Reporting

**Status: Accepted and implemented in backend calculations; reporting enhancements planned**

Financial calculations must use precise decimal arithmetic.

Use BCMath and existing calculation services.

Do not use ordinary floating-point arithmetic for monetary calculations.

Balance reporting must distinguish currencies.

Tenant credit denominated in different currencies must never be combined into one balance.

Future dashboard reporting must distinguish:

- Rent billed.
- Rent collected.
- Outstanding rent.
- Tenant credit.
- Cash-basis reporting.
- Accrual-basis reporting.

Financial dashboard totals must reconcile against the underlying invoices, payments, allocations, and reversals.

## 12. Dashboard Architecture and Design

**Status: Accepted; partially implemented**

The dashboard should support:

- Customizable widgets.
- Role-specific default layouts.
- User-specific layout preferences.
- Rearranging widgets.
- Hiding cards.
- Selecting chart views.
- Responsive layouts.
- Light and dark themes.

### Visual direction

The intended visual design uses:

- Forest green.
- Off-white.
- Charcoal.

The interface should be modern, clean, spacious, and appropriate for a professional SaaS property management application.

The current occupancy dashboard is implemented, but the full customization and financial analytics requirements remain outstanding.

## 13. Expense Management

**Status: Accepted design direction; implementation pending approval**

Expense management has been discussed in detail.

The following decisions have been agreed as design requirements.

### Itemized expenses

Each expense can contain multiple lines.

Each line supports its own description, quantity, unit price, tax type, tax rate, tax amount, and tax-inclusive or tax-exclusive treatment.

The interface should make simple expense entry straightforward.

### Supplier directory

Suppliers are maintained separately from expenses.

Supplier records support business or individual identity, contact information, tax identification, notes, and active/inactive status.

Expenses retain supplier snapshots to preserve historical information.

### Approval rounds

Use an `expense_approval_rounds` table.

Each approval round records:

- Expense.
- Round number.
- Policy snapshot.
- Required approvals.
- Status.
- Submission time.
- Completion time.

Approval decisions reference their specific approval round.

Every resubmission creates a new approval round.

Previous decisions remain auditable but cannot satisfy a new round.

Approvals must come from distinct eligible users.

The applicable approval policy is snapshotted at submission. Changes to policies affect future submissions, not already submitted rounds.

### Expense payment reversals

Expense payment reversals may occur before a physical refund is received.

Refund status must be tracked separately from reversal status.

Only owners and admins may reverse expense payments.

### Budgets

Budgets may apply at organization or property level and may optionally be category-specific.

Supported periods:

- Monthly.
- Quarterly.
- Annual.

Planned alerts:

- 80%.
- 90%.
- Above 100%.

Budget overruns trigger alerts rather than automatically blocking legitimate expenses.

Approved expenses and actual cash payments must be reported separately.

### Implementation restriction

Do not create expense migrations, models, actions, services, or interfaces until the database and architecture design has been completed and explicitly approved by the user.

## 14. Expense History and Auditability

**Status: Accepted design direction; implementation pending**

Expense management should use append-only audit history.

Material changes should record:

- Actor.
- Action.
- Previous values.
- New values.
- Reason.
- IP address.
- User agent.
- Timestamp.

Audit records should be created in the same transaction as the corresponding financial mutation.

Historical expense records must not be silently deleted or overwritten.

## 15. Development and Collaboration Decisions

**Status: Accepted**

### Existing file inspection

Before modifying an existing application file, inspect its current complete contents.

Do not rely on outdated copies or partial snippets.

### Complete replacement files

When providing PHP changes for manual editing, provide complete replacement file contents rather than partial patches.

PHP files should be UTF-8 without BOM.

### PowerShell workflow

When working with the user in PowerShell:

- Provide one command at a time.
- Wait for the user's output before giving the next command.
- Use complete paths where needed.
- Prefer `Get-ChildItem ... | ForEach-Object { $_.FullName }` when displaying full paths.

### Approval

Material architectural changes, destructive database operations, and unapproved expense implementation require explicit approval.

### Testing

Do not claim that tests pass unless they were actually executed and the results inspected.

### Git

Preserve user changes.

Do not discard changes, reset hard, force-push, or rewrite history without explicit authorization.

## 16. Documentation and AI Agent Decisions

**Status: Accepted**

The repository's root `AGENTS.md` is the primary instruction file for AI coding agents.

Supporting documentation under `docs/` records product scope, architecture, development rules, database design, business rules, implementation status, and decisions.

Codex and other coding agents must use these documents as project context.

They must not assume that ChatGPT conversation memory is automatically available to them.

When a material decision changes:

1. Explain the proposed change.
2. Obtain approval.
3. Implement the approved change.
4. Update the relevant documentation.
5. Record the new decision and mark the old one superseded where appropriate.

## 17. Decision Change Procedure

No decision in this document should be reversed simply because an alternative implementation appears easier.

When a new requirement conflicts with an existing decision:

1. Identify the affected decision.
2. Explain the conflict.
3. Describe the available alternatives.
4. Explain the technical and business consequences.
5. Obtain explicit approval.
6. Update the application and documentation consistently.

## 18. Source of Truth

The latest explicitly approved decisions and the current repository implementation are the authoritative references.

A proposed idea is not an approved decision.

A documented future feature is not an implemented feature.

When the code, documentation, and prior decisions disagree, identify the discrepancy and ask for clarification before making a consequential change.
<?php

use App\Actions\Leases\ActivateLease;
use App\Actions\Leases\ApproveLease;
use App\Actions\Leases\RejectLease;
use App\Actions\Leases\SubmitLeaseForApproval;
use App\Models\Lease;
use App\Models\Organization;
use App\Models\OrganizationMembership;
use Illuminate\Http\Request;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new
#[Layout('layouts.app')]
#[Title('Lease details')]
class extends Component
{
    protected Organization $organization;

    #[Locked]
    public string $organizationSlug = '';

    #[Locked]
    public int $leaseId = 0;

    public string $rejectionReason = '';

    public string $possessionDate = '';

    public string $activationNotes = '';

    public function mount(
        Request $request,
        string|int|null $lease = null,
        ?string $organizationSlug = null
    ): void {
        $organization = $request->attributes->get('current_organization');

        if ($organization instanceof Organization) {
            $this->organizationSlug = $organization->slug;
        } else {
            abort_unless(
                is_string($organizationSlug) && $organizationSlug !== '',
                404
            );

            $this->organizationSlug = $organizationSlug;
        }

        abort_unless(
            $lease !== null && ctype_digit((string) $lease),
            404
        );

        $this->leaseId = (int) $lease;
    }

    public function booted(): void
    {
        $user = auth()->user();

        abort_unless($user, 401);

        $organization = Organization::query()
            ->where('slug', $this->organizationSlug)
            ->where('status', 'active')
            ->firstOrFail();

        $membership = $organization->memberships()
            ->where('user_id', $user->id)
            ->where('status', OrganizationMembership::STATUS_ACTIVE)
            ->first();

        abort_unless(
            $membership,
            403,
            'You do not have access to this organization.'
        );

        $this->organization = $organization;

        if ($this->possessionDate === '') {
            $this->possessionDate = now(
                $organization->timezone ?: config('app.timezone')
            )->toDateString();
        }
    }

    #[Computed]
    public function lease(): Lease
    {
        return $this->organization
            ->leases()
            ->with([
                'tenant',
                'unit.property',
                'approver',
                'renewedFrom.tenant',
                'renewals.tenant',
                'rejections.rejector',
                'cancellations',
                'terminations',
                'activations.activator',
                'expirations',
                'submissions.submitter',
            ])
            ->withCount('invoices')
            ->whereKey($this->leaseId)
            ->firstOrFail();
    }

    #[Computed]
    public function canSubmitForApproval(): bool
    {
        $user = auth()->user();

        if (! $user) {
            return false;
        }

        $membership = $this->organization->memberships()
            ->where('user_id', $user->id)
            ->where('status', OrganizationMembership::STATUS_ACTIVE)
            ->first();

        if (! $membership?->canManageLeases()) {
            return false;
        }

        return in_array($this->lease->status, [
            Lease::STATUS_DRAFT,
            Lease::STATUS_REJECTED,
        ], true);
    }

    #[Computed]
    public function canApproveOrReject(): bool
    {
        $user = auth()->user();

        if (! $user) {
            return false;
        }

        $membership = $this->organization->memberships()
            ->where('user_id', $user->id)
            ->where('status', OrganizationMembership::STATUS_ACTIVE)
            ->first();

        return $membership?->canApproveLeases() === true
            && $this->lease->status === Lease::STATUS_PENDING_APPROVAL;
    }

    #[Computed]
    public function activationMaxDate(): string
    {
        return now(
            $this->organization->timezone ?: config('app.timezone')
        )->toDateString();
    }

    #[Computed]
    public function canActivateLease(): bool
    {
        $user = auth()->user();

        if (! $user) {
            return false;
        }

        $membership = $this->organization->memberships()
            ->where('user_id', $user->id)
            ->where('status', OrganizationMembership::STATUS_ACTIVE)
            ->first();

        return $membership?->canManageLeases() === true
            && $this->lease->status === Lease::STATUS_APPROVED;
    }

    public function activate(ActivateLease $action): void
    {
        $user = auth()->user();

        abort_unless($user, 401);

        $this->validate([
            'possessionDate' => [
                'required',
                'date_format:Y-m-d',
            ],
            'activationNotes' => [
                'nullable',
                'string',
                'max:5000',
            ],
        ], [
            'possessionDate.required' => 'A possession date is required.',
            'possessionDate.date_format' => 'Enter a valid possession date.',
            'activationNotes.max' => 'Handover notes cannot exceed 5,000 characters.',
        ]);

        $lease = $this->organization
            ->leases()
            ->whereKey($this->leaseId)
            ->firstOrFail();

        $action->handle(
            $this->organization,
            $lease,
            $user,
            $this->possessionDate,
            $this->activationNotes !== ''
                ? $this->activationNotes
                : null
        );

        $this->activationNotes = '';
        $this->resetValidation();
        $this->refreshLease();

        session()->flash(
            'success',
            'Lease activated successfully. Tenant possession has been recorded.'
        );
    }

    public function submitForApproval(
        SubmitLeaseForApproval $action
    ): void {
        $user = auth()->user();

        abort_unless($user, 401);

        $lease = $this->organization
            ->leases()
            ->whereKey($this->leaseId)
            ->firstOrFail();

        $action->handle(
            $this->organization,
            $lease,
            $user
        );

        $this->refreshLease();

        session()->flash(
            'success',
            'Lease submitted for approval successfully.'
        );
    }

    public function approve(ApproveLease $action): void
    {
        $user = auth()->user();

        abort_unless($user, 401);

        $lease = $this->organization
            ->leases()
            ->whereKey($this->leaseId)
            ->firstOrFail();

        $action->handle(
            $this->organization,
            $lease,
            $user
        );

        $this->refreshLease();

        session()->flash(
            'success',
            'Lease approved successfully.'
        );
    }

    public function reject(RejectLease $action): void
    {
        $user = auth()->user();

        abort_unless($user, 401);

        $this->validate([
            'rejectionReason' => [
                'required',
                'string',
                'max:5000',
            ],
        ], [
            'rejectionReason.required' => 'A rejection reason is required.',
            'rejectionReason.max' => 'The rejection reason cannot exceed 5,000 characters.',
        ]);

        $lease = $this->organization
            ->leases()
            ->whereKey($this->leaseId)
            ->firstOrFail();

        $action->handle(
            $this->organization,
            $lease,
            $user,
            $this->rejectionReason
        );

        $this->rejectionReason = '';

        $this->resetValidation();

        $this->refreshLease();

        session()->flash(
            'success',
            'Lease rejected. The reason has been recorded in the activity history.'
        );
    }

    protected function refreshLease(): void
    {
        unset($this->lease);
        unset($this->timeline);
        unset($this->canSubmitForApproval);
        unset($this->canApproveOrReject);
        unset($this->canActivateLease);
    }

    #[Computed]
    public function timeline()
    {
        $lease = $this->lease;
        $events = collect();

        if ($lease->created_at) {
            $events->push([
                'title' => 'Draft created',
                'description' => 'Lease record created.',
                'date' => $lease->created_at,
                'effective_date' => null,
                'type' => 'created',
            ]);
        }

        foreach ($lease->submissions as $submission) {
            $events->push([
                'title' => 'Submitted for approval',
                'description' => $submission->submitter?->name
                    ? 'Submitted by ' . $submission->submitter->name . '.'
                    : 'Lease submitted for approval.',
                'date' => $submission->submitted_at,
                'effective_date' => null,
                'type' => 'submitted',
            ]);
        }

        foreach ($lease->rejections as $rejection) {
            $events->push([
                'title' => 'Lease rejected',
                'description' => trim(
                    ($rejection->rejector?->name
                        ? 'Rejected by ' . $rejection->rejector->name . '. '
                        : '')
                    . $rejection->reason
                ),
                'date' => $rejection->rejected_at,
                'effective_date' => null,
                'type' => 'rejected',
            ]);
        }

        foreach ($lease->cancellations as $cancellation) {
            $events->push([
                'title' => 'Lease cancelled',
                'description' => $cancellation->reason,
                'date' => $cancellation->cancelled_at,
                'effective_date' => null,
                'type' => 'cancelled',
            ]);
        }

        foreach ($lease->terminations as $termination) {
            $events->push([
                'title' => 'Lease terminated',
                'description' => $termination->reason,
                'date' => $termination->terminated_at,
                'effective_date' => $termination->termination_date,
                'type' => 'terminated',
            ]);
        }

        foreach ($lease->activations as $activation) {
            $events->push([
                'title' => 'Lease activated',
                'description' => $activation->activator?->name
                    ? 'Activated by ' . $activation->activator->name . '.'
                    : 'Tenant possession recorded.',
                'notes' => $activation->notes,
                'date' => $activation->activated_at,
                'effective_date' => $activation->possession_date,
                'type' => 'activated',
            ]);
        }

        foreach ($lease->expirations as $expiration) {
            $events->push([
                'title' => 'Lease expired',
                'description' => 'The contractual end date was reached.',
                'date' => $expiration->expired_at,
                'effective_date' => $expiration->contractual_end_date,
                'type' => 'expired',
            ]);
        }

        if ($lease->approved_at) {
            $events->push([
                'title' => 'Lease approved',
                'description' => $lease->approver?->name
                    ? 'Approved by ' . $lease->approver->name . '.'
                    : 'Lease approval recorded.',
                'date' => $lease->approved_at,
                'effective_date' => null,
                'type' => 'approved',
            ]);
        }

        return $events
            ->filter(fn (array $event) => $event['date'] !== null)
            ->sortBy(fn (array $event) => $event['date']->timestamp)
            ->values();
    }

    public function statusClass(): string
    {
        return match ($this->lease->status) {
            Lease::STATUS_DRAFT =>
                'bg-zinc-100 text-zinc-700 dark:bg-zinc-700 dark:text-zinc-300',

            Lease::STATUS_PENDING_APPROVAL =>
                'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-300',

            Lease::STATUS_REJECTED,
            Lease::STATUS_CANCELLED =>
                'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-300',

            Lease::STATUS_APPROVED =>
                'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-300',

            Lease::STATUS_ACTIVE =>
                'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-300',

            Lease::STATUS_TERMINATED =>
                'bg-orange-100 text-orange-700 dark:bg-orange-900/30 dark:text-orange-300',

            default =>
                'bg-zinc-200 text-zinc-700 dark:bg-zinc-700 dark:text-zinc-300',
        };
    }
};
?>
@php
    $lease = $this->lease;
    $tenant = $lease->tenant;
    $unit = $lease->unit;
    $property = $unit?->property;

    $billingLabels = [
        'weekly' => 'Weekly',
        'monthly' => 'Monthly',
        'quarterly' => 'Quarterly',
        'semi_annually' => 'Semi-annually',
        'annually' => 'Annually',
    ];

    $typeLabels = [
        'residential' => 'Residential',
        'commercial' => 'Commercial',
        'other' => 'Other',
    ];

    $termLabel = $lease->lease_term === 'open_ended'
        ? 'Open-ended'
        : 'Fixed term';

    $statusClass = $this->statusClass();
@endphp

<div class="flex flex-col gap-8">

    {{-- Header --}}
    <div>
        <a
            href="{{ route('organizations.leases.index', ['organization' => $organizationSlug]) }}"
            class="inline-flex items-center gap-2 text-sm font-medium text-zinc-500 transition hover:text-green-700 dark:text-zinc-400 dark:hover:text-green-400"
        >
            <svg xmlns="http://www.w3.org/2000/svg" class="size-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                <path stroke-linecap="round" stroke-linejoin="round" d="m15 18-6-6 6-6" />
            </svg>
            Back to leases
        </a>

        <div class="mt-5 flex flex-col justify-between gap-4 sm:flex-row sm:items-start">
            <div>
                <p class="text-sm font-medium text-green-700 dark:text-green-400">
                    LEASE MANAGEMENT
                </p>

                <h1 class="mt-2 text-2xl font-semibold tracking-tight text-zinc-900 dark:text-white">
                    {{ $lease->lease_reference }}
                </h1>

                <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">
                    {{ $tenant?->display_name ?? 'Tenant unavailable' }}
                    <span class="mx-1">&middot;</span>
                    {{ $property?->name ?? 'Property unavailable' }}
                    <span class="mx-1">&middot;</span>
                    Unit {{ $unit?->unit_number ?? 'N/A' }}
                </p>
            </div>

            <div class="flex flex-wrap items-center gap-3">
                <span class="inline-flex w-fit items-center rounded-full px-3 py-1.5 text-sm font-medium {{ $statusClass }}">
                    {{ ucfirst(str_replace('_', ' ', $lease->status)) }}
                </span>

                @if ($this->canSubmitForApproval)
                    <button
                        type="button"
                        wire:click="submitForApproval"
                        wire:confirm="Submit this lease for approval? It will be sent for review and cannot be edited while pending approval."
                        wire:loading.attr="disabled"
                        wire:target="submitForApproval"
                        class="inline-flex items-center justify-center gap-2 rounded-lg bg-green-700 px-4 py-2 text-sm font-semibold text-white shadow-sm transition hover:bg-green-800 disabled:cursor-not-allowed disabled:opacity-60 dark:bg-green-600 dark:hover:bg-green-500"
                    >
                        <span wire:loading.remove wire:target="submitForApproval">
                            Submit for approval
                        </span>
                        <span wire:loading wire:target="submitForApproval">
                            Submitting...
                        </span>
                    </button>
                @endif
            </div>
        </div>
    </div>

    {{-- Success feedback --}}
    @if (session('success'))
        <div
            role="status"
            class="flex items-start gap-3 rounded-xl border border-green-200 bg-green-50 px-5 py-4 dark:border-green-900 dark:bg-green-900/20"
        >
            <svg xmlns="http://www.w3.org/2000/svg" class="mt-0.5 size-5 shrink-0 text-green-700 dark:text-green-400" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                <path stroke-linecap="round" stroke-linejoin="round" d="m5 12 4 4L19 6" />
            </svg>

            <p class="text-sm font-medium text-green-800 dark:text-green-300">
                {{ session('success') }}
            </p>
        </div>
    @endif

    {{-- Validation feedback --}}
    @if ($errors->any())
        <div
            role="alert"
            class="rounded-xl border border-red-200 bg-red-50 px-5 py-4 dark:border-red-900 dark:bg-red-900/20"
        >
            <p class="text-sm font-semibold text-red-800 dark:text-red-300">
                The requested action could not be completed.
            </p>

            <ul class="mt-2 list-inside list-disc space-y-1 text-sm text-red-700 dark:text-red-400">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    {{-- Approval and rejection controls --}}
    @if ($this->canApproveOrReject)
        <section class="rounded-xl border border-amber-200 bg-amber-50 p-5 dark:border-amber-900 dark:bg-amber-900/20">
            <div class="flex flex-col gap-4">
                <div>
                    <h2 class="font-semibold text-amber-950 dark:text-amber-200">
                        Approval required
                    </h2>
                    <p class="mt-1 text-sm text-amber-900 dark:text-amber-300">
                        Review the lease details and terms before recording your decision.
                        Approval does not activate the lease or confirm tenant possession.
                    </p>
                </div>

                <div class="flex flex-col gap-4 sm:flex-row sm:items-start">
                    <button
                        type="button"
                        wire:click="approve"
                        wire:confirm="Approve this lease? This will reserve the unit for the contractual lease dates."
                        wire:loading.attr="disabled"
                        wire:target="approve,reject"
                        class="inline-flex items-center justify-center rounded-lg bg-green-700 px-5 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-green-800 disabled:cursor-not-allowed disabled:opacity-60 dark:bg-green-600 dark:hover:bg-green-500"
                    >
                        <span wire:loading.remove wire:target="approve">
                            Approve lease
                        </span>
                        <span wire:loading wire:target="approve">
                            Approving...
                        </span>
                    </button>

                    <div class="flex-1">
                        <label for="rejectionReason" class="block text-sm font-medium text-zinc-800 dark:text-zinc-200">
                            Rejection reason
                        </label>

                        <textarea
                            id="rejectionReason"
                            wire:model="rejectionReason"
                            rows="3"
                            maxlength="5000"
                            placeholder="Explain why this lease cannot be approved..."
                            class="mt-1.5 block w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm text-zinc-900 shadow-sm outline-none transition placeholder:text-zinc-400 focus:border-red-500 focus:ring-2 focus:ring-red-500/20 dark:border-zinc-600 dark:bg-zinc-950 dark:text-white"
                        ></textarea>

                        <div class="mt-2 flex flex-col justify-between gap-3 sm:flex-row sm:items-center">
                            <p class="text-xs text-zinc-500 dark:text-zinc-400">
                                Required when rejecting. Maximum 5,000 characters.
                            </p>

                            <button
                                type="button"
                                wire:click="reject"
                                wire:confirm="Reject this lease? The rejection reason will be permanently recorded in its activity history."
                                wire:loading.attr="disabled"
                                wire:target="approve,reject"
                                class="inline-flex items-center justify-center rounded-lg border border-red-300 bg-white px-4 py-2 text-sm font-semibold text-red-700 shadow-sm transition hover:bg-red-50 disabled:cursor-not-allowed disabled:opacity-60 dark:border-red-800 dark:bg-zinc-900 dark:text-red-400 dark:hover:bg-red-900/20"
                            >
                                <span wire:loading.remove wire:target="reject">
                                    Reject lease
                                </span>
                                <span wire:loading wire:target="reject">
                                    Rejecting...
                                </span>
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </section>
    @endif

    {{-- Confirm possession and activate --}}
    @if ($this->canActivateLease)
        <section class="rounded-xl border border-green-200 bg-green-50 p-5 dark:border-green-900 dark:bg-green-900/20">
            <div class="flex flex-col gap-5">
                <div>
                    <h2 class="font-semibold text-green-950 dark:text-green-200">
                        Confirm possession
                    </h2>
                    <p class="mt-1 text-sm text-green-900 dark:text-green-300">
                        The lease has been approved. Record the date the tenant took possession to activate the tenancy. Approval alone does not confirm possession.
                    </p>
                </div>

                <div class="grid gap-4 sm:grid-cols-2">
                    <div>
                        <label for="possessionDate" class="block text-sm font-medium text-zinc-800 dark:text-zinc-200">
                            Possession date <span class="text-red-600">*</span>
                        </label>
                        <input
                            id="possessionDate"
                            type="date"
                            wire:model="possessionDate"
                            min="{{ $lease->start_date?->format('Y-m-d') }}"
                            max="{{ $this->activationMaxDate }}"
                            required
                            class="mt-1.5 block w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm text-zinc-900 shadow-sm outline-none transition focus:border-green-600 focus:ring-2 focus:ring-green-600/20 dark:border-zinc-600 dark:bg-zinc-950 dark:text-white"
                        >
                        <p class="mt-1.5 text-xs text-zinc-500 dark:text-zinc-400">
                            Must be on or after the commencement date and cannot be in the future.
                        </p>
                        @error('possessionDate')
                            <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p>
                        @enderror
                    </div>

                    <div>
                        <label for="activationNotes" class="block text-sm font-medium text-zinc-800 dark:text-zinc-200">
                            Handover notes <span class="font-normal text-zinc-500">(optional)</span>
                        </label>
                        <textarea
                            id="activationNotes"
                            wire:model="activationNotes"
                            rows="3"
                            maxlength="5000"
                            placeholder="Record key handover details, condition notes, or items provided..."
                            class="mt-1.5 block w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm text-zinc-900 shadow-sm outline-none transition placeholder:text-zinc-400 focus:border-green-600 focus:ring-2 focus:ring-green-600/20 dark:border-zinc-600 dark:bg-zinc-950 dark:text-white"
                        ></textarea>
                        <p class="mt-1.5 text-xs text-zinc-500 dark:text-zinc-400">
                            Maximum 5,000 characters. These notes will be retained in the lease activity history.
                        </p>
                        @error('activationNotes')
                            <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p>
                        @enderror
                    </div>
                </div>

                <div class="flex flex-col gap-3 border-t border-green-200 pt-4 sm:flex-row sm:items-center sm:justify-between dark:border-green-900">
                    <p class="text-xs text-green-900 dark:text-green-300">
                        Activating records possession and changes the lease status to Active.
                    </p>
                    <button
                        type="button"
                        wire:click="activate"
                        wire:confirm="Confirm that the tenant has taken possession on the selected date and activate this lease?"
                        wire:loading.attr="disabled"
                        wire:target="activate"
                        class="inline-flex items-center justify-center rounded-lg bg-green-700 px-5 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-green-800 disabled:cursor-not-allowed disabled:opacity-60 dark:bg-green-600 dark:hover:bg-green-500"
                    >
                        <span wire:loading.remove wire:target="activate">Confirm possession &amp; activate</span>
                        <span wire:loading wire:target="activate">Activating lease...</span>
                    </button>
                </div>
            </div>
        </section>
    @endif

    {{-- Financial overview --}}
    <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">

        <div class="rounded-xl border border-zinc-200 bg-white p-5 dark:border-zinc-700 dark:bg-zinc-900">
            <p class="text-sm text-zinc-500 dark:text-zinc-400">Agreed rent</p>
            <p class="mt-3 text-2xl font-semibold tracking-tight text-zinc-900 dark:text-white">
                {{ $lease->currency }} {{ number_format((float) $lease->rent_amount, 2) }}
            </p>
            <p class="mt-2 text-xs text-zinc-500 dark:text-zinc-400">
                {{ $billingLabels[$lease->billing_frequency] ?? ucfirst($lease->billing_frequency) }}
            </p>
        </div>

        <div class="rounded-xl border border-zinc-200 bg-white p-5 dark:border-zinc-700 dark:bg-zinc-900">
            <p class="text-sm text-zinc-500 dark:text-zinc-400">Security deposit</p>
            <p class="mt-3 text-2xl font-semibold tracking-tight text-zinc-900 dark:text-white">
                {{ $lease->currency }} {{ number_format((float) $lease->deposit_required, 2) }}
            </p>
            <p class="mt-2 text-xs text-zinc-500 dark:text-zinc-400">
                Deposit agreed for this lease
            </p>
        </div>

        <div class="rounded-xl border border-zinc-200 bg-white p-5 dark:border-zinc-700 dark:bg-zinc-900">
            <p class="text-sm text-zinc-500 dark:text-zinc-400">Lease duration</p>
            <p class="mt-3 text-2xl font-semibold tracking-tight text-zinc-900 dark:text-white">
                {{ $termLabel }}
            </p>
            <p class="mt-2 text-xs text-zinc-500 dark:text-zinc-400">
                @if ($lease->start_date && $lease->end_date)
                    {{ $lease->start_date->diffInMonths($lease->end_date) }} months contractual term
                @else
                    No scheduled end date
                @endif
            </p>
        </div>

    </div>

    {{-- Draft notice --}}
    @if ($lease->status === Lease::STATUS_DRAFT)
        <div class="rounded-xl border border-blue-200 bg-blue-50 px-5 py-4 dark:border-blue-900 dark:bg-blue-900/20">
            <div class="flex items-start gap-3">
                <svg xmlns="http://www.w3.org/2000/svg" class="mt-0.5 size-5 shrink-0 text-blue-700 dark:text-blue-400" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3m0 4h.01M10.3 3.86 1.82 18a2 2 0 0 0 3.4 0Z" />
                </svg>

                <div>
                    <p class="text-sm font-semibold text-blue-900 dark:text-blue-200">
                        This lease is a draft
                    </p>
                    <p class="mt-1 text-sm text-blue-800 dark:text-blue-300">
                        The agreement has been saved but has not yet been submitted for approval. It is not an active tenancy and does not trigger rent invoicing.
                    </p>
                </div>
            </div>
        </div>
    @endif

    {{-- Pending approval notice --}}
    @if ($lease->status === Lease::STATUS_PENDING_APPROVAL)
        <div class="rounded-xl border border-amber-200 bg-amber-50 px-5 py-4 dark:border-amber-900 dark:bg-amber-900/20">
            <p class="text-sm font-semibold text-amber-900 dark:text-amber-200">
                Awaiting approval
            </p>
            <p class="mt-1 text-sm text-amber-800 dark:text-amber-300">
                This lease has been submitted and is awaiting an authorized approval decision.
            </p>
        </div>
    @endif
        {{-- Rejected notice --}}
    @if ($lease->status === Lease::STATUS_REJECTED)
        <div class="rounded-xl border border-red-200 bg-red-50 px-5 py-4 dark:border-red-900 dark:bg-red-900/20">
            <div class="flex items-start gap-3">
                <svg xmlns="http://www.w3.org/2000/svg" class="mt-0.5 size-5 shrink-0 text-red-700 dark:text-red-400" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3m0 4h.01M10.3 3.86 1.82 18a2 2 0 0 0 3.4 0Z" />
                </svg>

                <div>
                    <p class="text-sm font-semibold text-red-900 dark:text-red-200">
                        This lease was rejected
                    </p>
                    <p class="mt-1 text-sm text-red-800 dark:text-red-300">
                        Review the rejection details in the activity history. You can make the necessary corrections and submit the lease again.
                    </p>
                </div>
            </div>
        </div>
    @endif

    <div class="grid gap-6 xl:grid-cols-3">

        {{-- Main details --}}
        <div class="flex flex-col gap-6 xl:col-span-2">

            {{-- Tenant --}}
            <section class="rounded-xl border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900">
                <div class="border-b border-zinc-200 px-5 py-4 dark:border-zinc-700">
                    <h2 class="font-semibold text-zinc-900 dark:text-white">Tenant information</h2>
                </div>

                <div class="grid gap-5 p-5 sm:grid-cols-2">
                    <div>
                        <p class="text-xs text-zinc-500 dark:text-zinc-400">Tenant name</p>
                        <p class="mt-1 font-medium text-zinc-900 dark:text-white">
                            {{ $tenant?->display_name ?? 'Tenant unavailable' }}
                        </p>
                    </div>

                    <div>
                        <p class="text-xs text-zinc-500 dark:text-zinc-400">Tenant type</p>
                        <p class="mt-1 font-medium text-zinc-900 dark:text-white">
                            {{ ucfirst($tenant?->tenant_type ?? 'Unknown') }}
                        </p>
                    </div>

                    <div>
                        <p class="text-xs text-zinc-500 dark:text-zinc-400">Phone number</p>
                        <p class="mt-1 font-medium text-zinc-900 dark:text-white">
                            {{ $tenant?->phone ?: 'Not provided' }}
                        </p>
                    </div>

                    <div>
                        <p class="text-xs text-zinc-500 dark:text-zinc-400">Email address</p>
                        <p class="mt-1 break-all font-medium text-zinc-900 dark:text-white">
                            {{ $tenant?->email ?: 'Not provided' }}
                        </p>
                    </div>

                    @if ($tenant?->tenant_type === 'business' && $tenant->contact_person)
                        <div>
                            <p class="text-xs text-zinc-500 dark:text-zinc-400">Contact person</p>
                            <p class="mt-1 font-medium text-zinc-900 dark:text-white">
                                {{ $tenant->contact_person }}
                            </p>
                        </div>
                    @endif
                </div>
            </section>

            {{-- Property and unit --}}
            <section class="rounded-xl border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900">
                <div class="border-b border-zinc-200 px-5 py-4 dark:border-zinc-700">
                    <h2 class="font-semibold text-zinc-900 dark:text-white">Property and unit</h2>
                </div>

                <div class="grid gap-5 p-5 sm:grid-cols-2">
                    <div>
                        <p class="text-xs text-zinc-500 dark:text-zinc-400">Property</p>
                        <p class="mt-1 font-medium text-zinc-900 dark:text-white">
                            {{ $property?->name ?? 'Property unavailable' }}
                        </p>
                    </div>

                    <div>
                        <p class="text-xs text-zinc-500 dark:text-zinc-400">Unit number</p>
                        <p class="mt-1 font-medium text-zinc-900 dark:text-white">
                            {{ $unit?->unit_number ?? 'Unavailable' }}
                        </p>
                    </div>

                    @if ($property)
                        <div>
                            <p class="text-xs text-zinc-500 dark:text-zinc-400">Location</p>
                            <p class="mt-1 font-medium text-zinc-900 dark:text-white">
                                {{ collect([
                                    $property->address_line,
                                    $property->town,
                                    $property->county,
                                    $property->country,
                                ])->filter()->implode(', ') ?: 'Not provided' }}
                            </p>
                        </div>
                    @endif

                    @if ($unit?->unit_type)
                        <div>
                            <p class="text-xs text-zinc-500 dark:text-zinc-400">Unit type</p>
                            <p class="mt-1 font-medium text-zinc-900 dark:text-white">
                                {{ ucfirst(str_replace('_', ' ', $unit->unit_type)) }}
                            </p>
                        </div>
                    @endif

                    @if ($unit?->bedrooms !== null)
                        <div>
                            <p class="text-xs text-zinc-500 dark:text-zinc-400">Bedrooms</p>
                            <p class="mt-1 font-medium text-zinc-900 dark:text-white">
                                {{ $unit->bedrooms }}
                            </p>
                        </div>
                    @endif

                    @if ($unit?->bathrooms !== null)
                        <div>
                            <p class="text-xs text-zinc-500 dark:text-zinc-400">Bathrooms</p>
                            <p class="mt-1 font-medium text-zinc-900 dark:text-white">
                                {{ $unit->bathrooms }}
                            </p>
                        </div>
                    @endif
                </div>
            </section>

            {{-- Lease terms --}}
            <section class="rounded-xl border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900">
                <div class="border-b border-zinc-200 px-5 py-4 dark:border-zinc-700">
                    <h2 class="font-semibold text-zinc-900 dark:text-white">Lease terms</h2>
                </div>

                <div class="grid gap-5 p-5 sm:grid-cols-2">
                    <div>
                        <p class="text-xs text-zinc-500 dark:text-zinc-400">Lease type</p>
                        <p class="mt-1 font-medium text-zinc-900 dark:text-white">
                            {{ $typeLabels[$lease->lease_type] ?? ucfirst($lease->lease_type) }}
                        </p>
                    </div>

                    <div>
                        <p class="text-xs text-zinc-500 dark:text-zinc-400">Lease term</p>
                        <p class="mt-1 font-medium text-zinc-900 dark:text-white">{{ $termLabel }}</p>
                    </div>

                    <div>
                        <p class="text-xs text-zinc-500 dark:text-zinc-400">Commencement date</p>
                        <p class="mt-1 font-medium text-zinc-900 dark:text-white">
                            {{ $lease->start_date?->format('d M Y') ?? 'Not provided' }}
                        </p>
                    </div>

                    <div>
                        <p class="text-xs text-zinc-500 dark:text-zinc-400">Contractual end date</p>
                        <p class="mt-1 font-medium text-zinc-900 dark:text-white">
                            {{ $lease->end_date?->format('d M Y') ?? 'Open-ended' }}
                        </p>
                    </div>

                    @if ($lease->actual_end_date)
                        <div>
                            <p class="text-xs text-zinc-500 dark:text-zinc-400">Actual end date</p>
                            <p class="mt-1 font-medium text-zinc-900 dark:text-white">
                                {{ $lease->actual_end_date->format('d M Y') }}
                            </p>
                        </div>
                    @endif

                    <div>
                        <p class="text-xs text-zinc-500 dark:text-zinc-400">Billing frequency</p>
                        <p class="mt-1 font-medium text-zinc-900 dark:text-white">
                            {{ $billingLabels[$lease->billing_frequency] ?? ucfirst($lease->billing_frequency) }}
                        </p>
                    </div>

                    @if ($lease->billing_frequency !== 'weekly')
                        <div>
                            <p class="text-xs text-zinc-500 dark:text-zinc-400">Rent due day</p>
                            <p class="mt-1 font-medium text-zinc-900 dark:text-white">
                                {{ $lease->due_at_month_end ? 'Last day of the month' : 'Day ' . $lease->rent_due_day }}
                            </p>
                        </div>
                    @endif

                    @if ($lease->first_recurring_due_date)
                        <div>
                            <p class="text-xs text-zinc-500 dark:text-zinc-400">First recurring due date</p>
                            <p class="mt-1 font-medium text-zinc-900 dark:text-white">
                                {{ $lease->first_recurring_due_date->format('d M Y') }}
                            </p>
                        </div>
                    @endif

                    @if ($lease->signed_at)
                        <div>
                            <p class="text-xs text-zinc-500 dark:text-zinc-400">Signed at</p>
                            <p class="mt-1 font-medium text-zinc-900 dark:text-white">
                                {{ $lease->signed_at->format('d M Y, H:i') }}
                            </p>
                        </div>
                    @endif
                </div>
            </section>

            {{-- Notes --}}
            @if ($lease->notes)
                <section class="rounded-xl border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900">
                    <div class="border-b border-zinc-200 px-5 py-4 dark:border-zinc-700">
                        <h2 class="font-semibold text-zinc-900 dark:text-white">Additional notes</h2>
                    </div>
                    <div class="whitespace-pre-line p-5 text-sm leading-6 text-zinc-700 dark:text-zinc-300">{{ $lease->notes }}</div>
                </section>
            @endif

        </div>

        {{-- Sidebar --}}
        <aside class="flex flex-col gap-6">

            <section class="rounded-xl border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900">
                <div class="border-b border-zinc-200 px-5 py-4 dark:border-zinc-700">
                    <h2 class="font-semibold text-zinc-900 dark:text-white">Record information</h2>
                </div>

                <div class="space-y-4 p-5">
                    <div>
                        <p class="text-xs text-zinc-500 dark:text-zinc-400">Lease reference</p>
                        <p class="mt-1 break-all text-sm font-medium text-zinc-900 dark:text-white">
                            {{ $lease->lease_reference }}
                        </p>
                    </div>

                    <div>
                        <p class="text-xs text-zinc-500 dark:text-zinc-400">Created</p>
                        <p class="mt-1 text-sm font-medium text-zinc-900 dark:text-white">
                            {{ $lease->created_at?->format('d M Y, H:i') }}
                        </p>
                    </div>

                    <div>
                        <p class="text-xs text-zinc-500 dark:text-zinc-400">Last updated</p>
                        <p class="mt-1 text-sm font-medium text-zinc-900 dark:text-white">
                            {{ $lease->updated_at?->format('d M Y, H:i') }}
                        </p>
                    </div>

                    <div>
                        <p class="text-xs text-zinc-500 dark:text-zinc-400">Invoices recorded</p>
                        <p class="mt-1 text-sm font-medium text-zinc-900 dark:text-white">
                            {{ $lease->invoices_count }}
                        </p>
                    </div>
                </div>
            </section>

            {{-- Renewal relationship --}}
            @if ($lease->renewedFrom || $lease->renewals->isNotEmpty())
                <section class="rounded-xl border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900">
                    <div class="border-b border-zinc-200 px-5 py-4 dark:border-zinc-700">
                        <h2 class="font-semibold text-zinc-900 dark:text-white">Renewal history</h2>
                    </div>

                    <div class="space-y-4 p-5">
                        @if ($lease->renewedFrom)
                            <div>
                                <p class="text-xs text-zinc-500 dark:text-zinc-400">Renewed from</p>
                                <p class="mt-1 text-sm font-medium text-zinc-900 dark:text-white">
                                    {{ $lease->renewedFrom->lease_reference }}
                                </p>
                                <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">
                                    {{ $lease->renewedFrom->tenant?->display_name }}
                                </p>
                            </div>
                        @endif

                        @foreach ($lease->renewals as $renewal)
                            <div class="border-t border-zinc-200 pt-4 first:border-0 first:pt-0 dark:border-zinc-700">
                                <p class="text-xs text-zinc-500 dark:text-zinc-400">Renewed as</p>
                                <p class="mt-1 break-all text-sm font-medium text-zinc-900 dark:text-white">
                                    {{ $renewal->lease_reference }}
                                </p>
                                <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">
                                    {{ ucfirst(str_replace('_', ' ', $renewal->status)) }}
                                </p>
                            </div>
                        @endforeach
                    </div>
                </section>
            @endif

        </aside>
    </div>

    {{-- Lifecycle history --}}
    <section class="rounded-xl border border-zinc-200 bg-white dark:border-zinc-700 dark:bg-zinc-900">
        <div class="border-b border-zinc-200 px-5 py-4 dark:border-zinc-700">
            <h2 class="font-semibold text-zinc-900 dark:text-white">Lease activity</h2>
            <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">
                Recorded events in the lifecycle of this agreement.
            </p>
        </div>

        <div class="p-5">
            @if ($this->timeline->isEmpty())
                <p class="text-sm text-zinc-500 dark:text-zinc-400">
                    No lifecycle activity has been recorded yet.
                </p>
            @else
                <ol class="relative space-y-6 border-s border-zinc-200 ps-6 dark:border-zinc-700">
                    @foreach ($this->timeline as $event)
                        <li wire:key="lease-event-{{ $loop->index }}" class="relative">
                            <span class="absolute -start-[31px] top-1 flex size-3 items-center justify-center rounded-full ring-4 ring-white dark:ring-zinc-900
                                {{ match ($event['type']) {
                                    'approved', 'activated' => 'bg-green-600',
                                    'rejected', 'cancelled' => 'bg-red-500',
                                    'terminated' => 'bg-orange-500',
                                    'expired' => 'bg-zinc-500',
                                    'submitted' => 'bg-blue-600',
                                    default => 'bg-blue-500',
                                } }}">
                            </span>

                            <div class="flex flex-col justify-between gap-1 sm:flex-row sm:items-start">
                                <div>
                                    <h3 class="text-sm font-semibold text-zinc-900 dark:text-white">
                                        {{ $event['title'] }}
                                    </h3>

                                    @if (!empty($event['description']))
                                        <p class="mt-1 whitespace-pre-line text-sm text-zinc-600 dark:text-zinc-400">
                                            {{ $event['description'] }}
                                        </p>
                                    @endif

                                    @if (!empty($event['notes']))
                                        <p class="mt-2 text-sm text-zinc-600 dark:text-zinc-400">
                                            <span class="font-medium text-zinc-700 dark:text-zinc-300">Handover notes:</span>
                                            <span class="whitespace-pre-line">{{ $event['notes'] }}</span>
                                        </p>
                                    @endif

                                    @if (!empty($event['effective_date']))
                                        <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">
                                            Effective date:
                                            {{ \Illuminate\Support\Carbon::parse($event['effective_date'])->format('d M Y') }}
                                        </p>
                                    @endif
                                </div>

                                <time class="shrink-0 text-xs text-zinc-500 dark:text-zinc-400">
                                    {{ $event['date']->format('d M Y, H:i') }}
                                </time>
                            </div>
                        </li>
                    @endforeach
                </ol>
            @endif
        </div>
    </section>

</div>
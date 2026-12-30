<?php

namespace App\Services\Organizations;

use App\Models\Organization;
use App\Models\OrganizationMember;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Which school a page shows the bill of and a payment is taken for: the one the page names,
 * or the one the person may pay for. The school a person only works in is never it, and
 * never stands in the way of their own.
 */
class SchoolToBill
{
    public function forPage(Request $request): ?Organization
    {
        return $this->resolve($request, false);
    }

    /**
     * A page that names no school is answered only while there is no doubt which one it was.
     */
    public function forSubmit(Request $request): ?Organization
    {
        return $this->resolve($request, true);
    }

    public function authorize(?Organization $organization): Organization
    {
        abort_unless($organization instanceof Organization, 404);
        abort_unless(Gate::allows('manageBilling', $organization), 403, __('organization.errors.'.match (true) {
            $organization->isClosed() => 'organization_closed',
            $organization->isSuspended() => 'organization_suspended',
            default => 'billing_not_allowed',
        }));

        return $organization;
    }

    private function resolve(Request $request, bool $onlyWithoutDoubt): ?Organization
    {
        if ($request->has('organization')) {
            $uuid = $request->input('organization');

            return $this->authorize(Organization::query()->where('uuid', is_string($uuid) ? $uuid : '')->first());
        }

        $schools = $this->schools($request->user());
        $billable = $schools->filter(fn (Organization $school): bool => Gate::allows('manageBilling', $school))->values();

        if ($onlyWithoutDoubt && $billable->count() > 1) {
            throw ValidationException::withMessages(['seats' => __('organization.errors.page_outdated')]);
        }

        return $billable->first() ?? ($schools->isEmpty() ? null : $this->authorize($this->refused($schools, $request->user())));
    }

    /**
     * @return Collection<int, Organization>
     */
    private function schools(?User $user): Collection
    {
        return OrganizationMember::query()
            ->with('organization')
            ->forConsole($user?->getKey())
            ->get()
            ->toBase()
            ->map(fn (OrganizationMember $member): ?Organization => $member->organization)
            ->filter()
            ->values();
    }

    /**
     * A person's own stopped school gives the reason before a school they only work in.
     *
     * @param  Collection<int, Organization>  $schools
     */
    private function refused(Collection $schools, ?User $user): ?Organization
    {
        return $schools->first(fn (Organization $school): bool => (int) $school->owner_user_id === (int) $user?->getKey())
            ?? $schools->first();
    }
}

<?php

namespace App\Http\Controllers\Legal;

use App\Exceptions\LegalArchiveUnavailableException;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Audit\UserAuditLogService;
use App\Services\Legal\ConsentContext;
use App\Services\Legal\ConsentService;
use App\Support\LegalDocuments;
use App\Support\Localization;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ConsentController extends Controller
{
    public function __construct(
        private readonly ConsentService $consents,
        private readonly UserAuditLogService $audit,
    ) {}

    public function show(Request $request, string $locale): View|RedirectResponse
    {
        $user = $this->user($request);
        $missing = $this->consents->gateState($user);

        if ($missing === []) {
            return redirect()->to(Localization::path('/dashboard', $locale));
        }

        $documents = [];

        foreach (array_keys($missing) as $document) {
            $documents[$document] = LegalDocuments::updatedOn($document);
        }

        return view('pages.legal.consent', [
            'title' => __('legal.consent.title'),
            'documents' => $documents,
        ]);
    }

    public function store(Request $request, string $locale): RedirectResponse
    {
        $request->validate(['consent' => ['accepted']]);

        $user = $this->user($request);

        // The gate redirects every page here, so an unsealed archive would leave the account with
        // no way out of a screen whose submit 500s.
        try {
            $this->consents->recordReacceptance($user, ConsentContext::fromRequest($request, 'reconsent'));
        } catch (LegalArchiveUnavailableException) {
            return back()->with('error', __('legal.consent.unavailable'));
        }

        $this->audit->recordAction($user, 'legal.consent.accepted', $request);

        // The gate stored where the account was going, so acceptance resumes it instead of
        // dropping a teacher who was mid-lesson onto the dashboard.
        return redirect()
            ->intended(Localization::path('/dashboard', $locale))
            ->with('legal_consent_recorded', true);
    }

    private function user(Request $request): User
    {
        $user = $request->user();

        abort_unless($user instanceof User, 403);

        return $user;
    }
}

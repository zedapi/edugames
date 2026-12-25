<?php

namespace App\Filament\Resources\Users\Pages;

use App\Enums\SubscriptionStatus;
use App\Filament\Resources\Users\Schemas\UserSubscriptionForm;
use App\Filament\Resources\Users\UserResource;
use App\Filament\Support\BillingPresentation;
use App\Models\AdminAuditLog;
use App\Models\ContentSet;
use App\Models\DailyUserActivityStat;
use App\Models\EducationTopic;
use App\Models\FreeGameRanking;
use App\Models\LoginEvent;
use App\Models\OnlineQuizQuestion;
use App\Models\OnlineQuizSubject;
use App\Models\Payment;
use App\Models\SocialAccount;
use App\Models\Subscription;
use App\Models\SupportTicket;
use App\Models\User;
use App\Models\UserAuditLog;
use App\Models\UserRecentSearch;
use App\Models\Withdrawal;
use App\Services\Auth\AdminImpersonationService;
use App\Services\Auth\AdminUserManagementService;
use App\Services\Auth\DeviceSessionService;
use App\Services\Billing\AdminSubscriptionManagementService;
use App\Services\Billing\SubscriptionQueue;
use App\Support\Money;
use App\Support\UserProfileData;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class ViewUser extends ViewRecord
{
    protected static string $resource = UserResource::class;

    public function mount(int|string $record): void
    {
        parent::mount($record);

        /** @var User $user */
        $user = $this->getRecord();

        $this->hydrateAdminData($user);
    }

    protected function getHeaderActions(): array
    {
        return [
            ActionGroup::make([
                EditAction::make()
                    ->icon('heroicon-o-pencil-square'),
                Action::make('toggle_verify')
                    ->authorize(fn (): bool => UserResource::canEdit($this->getRecord()))
                    ->label(fn (): HtmlString => $this->switchActionLabel(
                        __('admin.actions.verified_toggle'),
                        $this->getRecord()->isVerified(),
                    ))
                    ->icon('heroicon-o-check-badge')
                    ->color(fn (): string => $this->getRecord()->isVerified() ? 'warning' : 'success')
                    ->requiresConfirmation()
                    ->modalHeading(fn (): string => $this->confirmationHeading('verify'))
                    ->modalDescription(fn (): string => $this->confirmationDescription('verify'))
                    ->modalSubmitActionLabel(fn (): string => $this->confirmationSubmitLabel('verify'))
                    ->modalCancelActionLabel(__('admin.actions.cancel'))
                    ->action(function (): void {
                        $isVerified = app(AdminUserManagementService::class)->toggleVerify(
                            auth()->user(),
                            $this->getRecord(),
                        );

                        Notification::make()
                            ->success()
                            ->title($isVerified ? __('admin.users.verified') : __('admin.users.unverified'))
                            ->send();

                        $this->reloadRecordState();
                    }),
                Action::make('toggle_ban')
                    ->authorize(fn (): bool => UserResource::canEdit($this->getRecord()))
                    ->visible(fn (): bool => auth()->id() !== $this->getRecord()->getKey())
                    ->label(fn (): HtmlString => $this->switchActionLabel(
                        __('admin.actions.ban_toggle'),
                        $this->getRecord()->isBanned(),
                    ))
                    ->icon(fn (): string => $this->getRecord()->isBanned() ? 'heroicon-o-lock-open' : 'heroicon-o-no-symbol')
                    ->color(fn (): string => $this->getRecord()->isBanned() ? 'success' : 'danger')
                    ->requiresConfirmation()
                    ->modalHeading(fn (): string => $this->confirmationHeading('ban'))
                    ->modalDescription(fn (): string => $this->confirmationDescription('ban'))
                    ->modalSubmitActionLabel(fn (): string => $this->confirmationSubmitLabel('ban'))
                    ->modalCancelActionLabel(__('admin.actions.cancel'))
                    ->action(function (): void {
                        $isBanned = app(AdminUserManagementService::class)->toggleBan(
                            auth()->user(),
                            $this->getRecord(),
                        );

                        Notification::make()
                            ->success()
                            ->title($isBanned ? __('admin.users.banned') : __('admin.users.unbanned'))
                            ->send();

                        $this->reloadRecordState();
                    }),
                Action::make('change_role')
                    ->visible(fn (): bool => $this->canManageRoles() && auth()->id() !== $this->getRecord()->getKey())
                    ->label(__('admin.actions.change_role'))
                    ->icon('heroicon-o-shield-check')
                    ->schema([
                        Select::make('role_id')
                            ->label(__('admin.navigation.role'))
                            ->options(app(AdminUserManagementService::class)->roleOptionsFor(auth()->user()))
                            ->required()
                            ->searchable()
                            ->native(false),
                    ])
                    ->modalWidth(Width::Medium)
                    ->modalCancelActionLabel(__('admin.actions.cancel'))
                    ->action(function (array $data): void {
                        app(AdminUserManagementService::class)->syncPrimaryRole(
                            auth()->user(),
                            $this->getRecord(),
                            $data['role_id'] ?? null,
                        );

                        $this->reloadRecordState();
                    }),
                Action::make('grant_subscription')
                    ->authorize(fn (): bool => $this->canManageSubscriptions())
                    ->label(__('admin.actions.grant_subscription'))
                    ->icon('heroicon-o-sparkles')
                    ->schema(UserSubscriptionForm::components())
                    ->modalWidth(Width::FiveExtraLarge)
                    ->modalCancelActionLabel(__('admin.actions.cancel'))
                    ->action(function (array $data): void {
                        try {
                            app(AdminSubscriptionManagementService::class)->createForUser($this->getRecord(), $data);
                        } catch (ValidationException $exception) {
                            Notification::make()
                                ->danger()
                                ->title((string) collect($exception->errors())->flatten()->first())
                                ->send();

                            return;
                        }

                        Notification::make()
                            ->success()
                            ->title(__('admin.audit.summaries.subscription_granted'))
                            ->send();

                        $this->reloadRecordState();
                    }),
                Action::make('change_password')
                    ->authorize(fn (): bool => UserResource::canEdit($this->getRecord()))
                    ->label(__('admin.actions.change_password'))
                    ->icon('heroicon-o-key')
                    ->schema([
                        TextInput::make('password')
                            ->label(__('admin.fields.password'))
                            ->password()
                            ->revealable()
                            ->required()
                            ->minLength(8)
                            ->rules([Password::min(8)->letters()->numbers()]),
                        TextInput::make('password_confirmation')
                            ->label(__('auth.confirm_password'))
                            ->password()
                            ->revealable()
                            ->required()
                            ->same('password'),
                    ])
                    ->modalHeading(__('admin.users.confirmations.password_change.heading'))
                    ->modalDescription(fn (): string => __('admin.users.confirmations.password_change.description', [
                        'user' => $this->recordDisplayName(),
                    ]))
                    ->modalSubmitActionLabel(__('admin.users.confirmations.password_change.submit'))
                    ->modalCancelActionLabel(__('admin.actions.cancel'))
                    ->action(function (array $data): void {
                        app(AdminUserManagementService::class)->changePassword(
                            auth()->user(),
                            $this->getRecord(),
                            (string) ($data['password'] ?? ''),
                        );

                        Notification::make()
                            ->success()
                            ->title(__('admin.users.password_changed'))
                            ->send();

                        if ($this->forceReauthenticationIfCurrentRecord()) {
                            return;
                        }

                        $this->reloadRecordState();
                    }),
                Action::make('request_password_reset')
                    ->authorize(fn (): bool => UserResource::canEdit($this->getRecord()))
                    ->label(__('admin.actions.request_password_reset'))
                    ->icon('heroicon-o-key')
                    ->requiresConfirmation()
                    ->modalHeading(__('admin.users.confirmations.password_reset.heading'))
                    ->modalDescription(fn (): string => __('admin.users.confirmations.password_reset.description', [
                        'user' => $this->recordDisplayName(),
                    ]))
                    ->modalSubmitActionLabel(__('admin.users.confirmations.password_reset.submit'))
                    ->modalCancelActionLabel(__('admin.actions.cancel'))
                    ->action(function (): void {
                        try {
                            app(AdminUserManagementService::class)->requestPasswordReset(auth()->user(), $this->getRecord());
                        } catch (ValidationException $exception) {
                            Notification::make()
                                ->danger()
                                ->title((string) collect($exception->errors())->flatten()->first())
                                ->send();

                            return;
                        }

                        Notification::make()
                            ->success()
                            ->title(__('admin.users.password_reset_sent'))
                            ->send();
                    }),
                UserResource::emailPreferencesAction()
                    ->authorize(fn (): bool => UserResource::canEdit($this->getRecord()))
                    ->after(fn () => $this->reloadRecordState()),
                Action::make('unlink_google')
                    ->authorize(fn (): bool => (bool) auth()->user()?->isSuperAdmin())
                    ->visible(fn (): bool => $this->googleLinkOptions() !== [])
                    ->label(__('admin.actions.unlink_google'))
                    ->icon('heroicon-o-link-slash')
                    ->color('danger')
                    ->modalIcon(Heroicon::OutlinedExclamationTriangle)
                    ->modalHeading(__('admin.users.google_unlink.heading'))
                    ->modalDescription(fn (): string => __('admin.users.google_unlink.description', [
                        'user' => $this->recordDisplayName(),
                    ]))
                    ->schema([
                        Select::make('social_account_id')
                            ->label(__('admin.users.google_unlink.account'))
                            ->options(fn (): array => $this->googleLinkOptions())
                            ->required()
                            ->native(false),
                        Select::make('evidence_type')
                            ->label(__('admin.users.google_unlink.evidence'))
                            ->options(fn (): array => collect(AdminUserManagementService::GOOGLE_UNLINK_EVIDENCE)
                                ->mapWithKeys(fn (string $type): array => [$type => __('admin.users.google_unlink.evidence_types.'.$type)])
                                ->all())
                            ->helperText(__('admin.users.google_unlink.evidence_help'))
                            ->required()
                            ->native(false),
                    ])
                    ->modalSubmitActionLabel(__('admin.users.google_unlink.submit'))
                    ->modalCancelActionLabel(__('admin.actions.cancel'))
                    ->action(function (array $data): void {
                        try {
                            app(AdminUserManagementService::class)->unlinkGoogleAccount(
                                auth()->user(),
                                $this->getRecord(),
                                (int) ($data['social_account_id'] ?? 0),
                                (string) ($data['evidence_type'] ?? ''),
                            );
                        } catch (ValidationException $exception) {
                            Notification::make()
                                ->danger()
                                ->title((string) collect($exception->errors())->flatten()->first())
                                ->send();

                            return;
                        }

                        Notification::make()
                            ->success()
                            ->title(__('admin.users.google_unlink.done'))
                            ->send();

                        if ($this->forceReauthenticationIfCurrentRecord()) {
                            return;
                        }

                        $this->reloadRecordState();
                    }),
                Action::make('login_as_user')
                    ->authorize(fn (): bool => app(AdminImpersonationService::class)
                        ->mayImpersonate(auth()->user(), $this->getRecord()))
                    ->visible(fn (): bool => auth()->id() !== $this->getRecord()->getKey())
                    ->label(__('admin.actions.login_as_user'))
                    ->icon('heroicon-o-arrow-right-circle')
                    ->requiresConfirmation()
                    ->modalCancelActionLabel(__('admin.actions.cancel'))
                    ->action(function (): void {
                        $redirectUrl = app(AdminImpersonationService::class)->start(
                            request(),
                            auth()->user(),
                            $this->getRecord(),
                            UserResource::getUrl('view', ['record' => $this->getRecord()]),
                        );

                        $this->redirect($redirectUrl, navigate: false);
                    }),
            ])
                ->label(__('admin.users.actions_column_title'))
                ->icon('heroicon-o-ellipsis-horizontal')
                ->button(),
        ];
    }

    public function hasCombinedRelationManagerTabsWithContent(): bool
    {
        return true;
    }

    public function getContentTabLabel(): ?string
    {
        return __('admin.users.details_tab');
    }

    private function hydrateAdminData(User $user): void
    {
        $userId = $user->getKey();
        $canViewPayments = $this->canViewPayments();
        $canViewWithdrawals = $this->canViewWithdrawals();
        $canViewContent = $this->canViewContent();
        $canViewAudit = $this->canViewAudit();
        $canViewSupport = $this->canViewSupport();

        $user->loadMissing([
            'roles',
            'profile.avatar',
            'profile.country',
            'activeSubscription.plan' => fn ($query) => $query,
        ]);

        $paymentsQuery = Payment::query()
            ->where('user_id', $userId);

        $withdrawalsQuery = Withdrawal::query()
            ->where('requested_by_id', $userId);

        $quizSubjectsQuery = OnlineQuizSubject::query()
            ->where('user_id', $userId);

        $activityStatsQuery = DailyUserActivityStat::query()
            ->where('user_id', $userId);

        $loginEventsQuery = LoginEvent::query()
            ->where('user_id', $userId);

        $recentSubscriptions = $canViewPayments
            ? $user->subscriptions()
                ->with('plan')
                ->latest('id')
                ->limit(5)
                ->get()
            : collect();

        $recentPayments = $canViewPayments
            ? (clone $paymentsQuery)
                ->with(['plan', 'provider'])
                ->latest('created_at')
                ->limit(5)
                ->get()
            : collect();

        $recentWithdrawals = $canViewWithdrawals
            ? (clone $withdrawalsQuery)
                ->latest('created_at')
                ->limit(5)
                ->get()
            : collect();

        $recentContentSets = $canViewContent
            ? $user->contentSets()
                ->with(['subject', 'grade'])
                ->latest('created_at')
                ->limit(5)
                ->get()
            : collect();

        $recentQuizSubjects = $canViewContent
            ? (clone $quizSubjectsQuery)
                ->with(['subject', 'grade'])
                ->withCount('questions')
                ->latest('id')
                ->limit(5)
                ->get()
            : collect();

        $recentTopics = $canViewContent
            ? EducationTopic::query()
                ->ownedBy($userId)
                ->with(['subject', 'grade'])
                ->latest('id')
                ->limit(5)
                ->get()
            : collect();

        $recentRankings = $canViewContent
            ? FreeGameRanking::query()
                ->where('user_id', $userId)
                ->latest('id')
                ->limit(5)
                ->get()
            : collect();

        $deviceSummary = $canViewAudit
            ? app(DeviceSessionService::class)->listForUser($user)
            : ['current' => null, 'others' => []];

        $recentDevices = $canViewAudit
            ? collect([$deviceSummary['current'] ?? null])
                ->filter()
                ->merge($deviceSummary['others'] ?? [])
                ->take(8)
                ->values()
            : collect();

        $recentSearches = $canViewAudit
            ? $user->recentSearches()
                ->limit(8)
                ->get()
            : collect();

        $recentActivity = $canViewAudit
            ? (clone $activityStatsQuery)
                ->latest('stat_date')
                ->latest('id')
                ->limit(7)
                ->get()
            : collect();

        $recentLoginEvents = $canViewAudit
            ? (clone $loginEventsQuery)
                ->latest('created_at')
                ->limit(8)
                ->get()
            : collect();

        $recentSupportTickets = $canViewSupport
            ? $user->supportTickets()
                ->latest('last_message_at')
                ->latest('id')
                ->limit(5)
                ->get()
            : collect();

        $socialAccounts = $canViewAudit
            ? $user->socialAccounts()
                ->latest('id')
                ->get()
            : collect();

        $recentAdminAuditLogs = $canViewAudit
            ? $user->adminAuditLogs()
                ->with('actor.roles')
                ->latest('created_at')
                ->limit(12)
                ->get()
            : collect();

        $recentUserAuditLogs = $canViewAudit
            ? $user->auditLogs()
                ->with('actor')
                ->latest('created_at')
                ->limit(12)
                ->get()
            : collect();

        $user->setAttribute('admin_overview', [
            'avatar_url' => UserProfileData::adminAvatarUrl($user),
            'active_subscription_plan' => $canViewPayments ? $this->activeSubscriptionLabel($user) : null,
            'active_subscription_until' => $canViewPayments
                ? ($user->activeSubscription?->current_period_ends_at ?? $user->activeSubscription?->ends_at)
                : null,
            'social_accounts_count' => $canViewAudit ? $user->socialAccounts()->count() : null,
            'confirmed_payments_total' => $canViewPayments ? Money::major(max(
                0,
                (int) (clone $paymentsQuery)->capturedForWithdrawalBalance()->sum('amount_minor')
                - (int) (clone $paymentsQuery)->refundedForWithdrawalBalance()->sum('amount_minor')
                - Payment::settledPartialRefundMinor(clone $paymentsQuery)
            )) : null,
            'payments_count' => $canViewPayments ? (int) (clone $paymentsQuery)->count() : null,
            'withdrawn_total' => $canViewWithdrawals
                ? Money::major((int) (clone $withdrawalsQuery)->where('status', Withdrawal::STATUS_PAID)->sum('amount_minor'))
                : null,
            'content_plays_total' => $canViewContent ? (int) $user->contentSets()->sum('plays_count') : null,
            'quiz_questions_total' => $canViewContent
                ? OnlineQuizQuestion::query()->whereIn('subject_id', (clone $quizSubjectsQuery)->select('id'))->count()
                : null,
            'activity_events_total' => $canViewAudit ? (int) (clone $activityStatsQuery)->sum('total_count') : null,
            'user_audit_logs_count' => $canViewAudit ? (int) $user->auditLogs()->count() : null,
            'login_events_count' => $canViewAudit ? (int) (clone $loginEventsQuery)->count() : null,
            'best_ranking_score' => $canViewContent
                ? FreeGameRanking::query()->where('user_id', $userId)->max('score')
                : null,
            'devices_count' => $canViewAudit ? $recentDevices->count() : null,
            'searches_count' => $canViewAudit ? $user->recentSearches()->count() : null,
            'support_tickets_count' => $canViewSupport ? $user->supportTickets()->count() : null,
        ]);

        $user->setAttribute('social_accounts_feed', $this->mapSocialAccounts($socialAccounts));
        $user->setAttribute('recent_subscriptions_feed', $this->mapSubscriptions($recentSubscriptions));
        $user->setAttribute('recent_payments_feed', $this->mapPayments($recentPayments));
        $user->setAttribute('recent_withdrawals_feed', $this->mapWithdrawals($recentWithdrawals));
        $user->setAttribute('recent_content_sets_feed', $this->mapContentSets($recentContentSets));
        $user->setAttribute('recent_quizzes_feed', $this->mapQuizSubjects($recentQuizSubjects));
        $user->setAttribute('recent_topics_feed', $this->mapTopics($recentTopics));
        $user->setAttribute('recent_rankings_feed', $this->mapRankings($recentRankings));
        $user->setAttribute('recent_devices_feed', $this->mapDevices($recentDevices));
        $user->setAttribute('recent_searches_feed', $this->mapSearches($recentSearches));
        $user->setAttribute('recent_activity_feed', $this->mapActivity($recentActivity));
        $user->setAttribute('recent_login_events_feed', $this->mapLoginEvents($recentLoginEvents));
        $user->setAttribute('recent_support_tickets_feed', $this->mapSupportTickets($recentSupportTickets));
        $user->setAttribute('recent_admin_audit_feed', $this->mapAdminAuditLogs($recentAdminAuditLogs));
        $user->setAttribute('recent_user_audit_feed', $this->mapUserAuditLogs($recentUserAuditLogs));
    }

    private function mapSocialAccounts(iterable $accounts): array
    {
        $rows = [];

        foreach ($accounts as $account) {
            if (! $account instanceof SocialAccount) {
                continue;
            }

            $rows[] = [
                'provider' => Str::headline((string) $account->provider),
                'email' => $this->nullableText($account->email),
                'created_at' => $account->created_at,
            ];
        }

        return $rows;
    }

    private function mapSubscriptions(iterable $subscriptions): array
    {
        $rows = [];

        foreach ($subscriptions as $subscription) {
            if (! $subscription instanceof Subscription) {
                continue;
            }

            $rows[] = [
                'plan' => $subscription->plan?->name,
                'status' => __(SubscriptionStatus::labelKey($subscription->status)),
                'source' => $this->translateSubscriptionSource($subscription->source),
                'ends_at' => $subscription->current_period_ends_at ?? $subscription->ends_at,
            ];
        }

        return $rows;
    }

    private function mapPayments(iterable $payments): array
    {
        $rows = [];

        foreach ($payments as $payment) {
            if (! $payment instanceof Payment) {
                continue;
            }

            $rows[] = [
                'code' => $payment->displayReference(),
                'provider' => BillingPresentation::providerLabel(
                    $payment->provider?->code,
                    $payment->provider?->name ?: Str::headline((string) ($payment->provider?->code ?? 'unknown')),
                ),
                'amount' => Money::format((int) $payment->amount_minor, (string) $payment->currency),
                'status' => __('billing.statuses.'.($payment->status?->value ?: 'pending')),
                'created_at' => $payment->created_at,
            ];
        }

        return $rows;
    }

    private function mapWithdrawals(iterable $withdrawals): array
    {
        $rows = [];

        foreach ($withdrawals as $withdrawal) {
            if (! $withdrawal instanceof Withdrawal) {
                continue;
            }

            $rows[] = [
                'code' => $withdrawal->displayReference(),
                'amount' => Money::format((int) $withdrawal->amount_minor, (string) $withdrawal->currency),
                'status' => __('admin.withdrawals.statuses.'.($withdrawal->status ?: Withdrawal::STATUS_PENDING)),
                'destination' => __('admin.withdrawals.destination_types.'.($withdrawal->destination_type ?: Withdrawal::DESTINATION_OTHER)),
                'created_at' => $withdrawal->created_at,
            ];
        }

        return $rows;
    }

    private function mapContentSets(iterable $contentSets): array
    {
        $rows = [];

        foreach ($contentSets as $contentSet) {
            if (! $contentSet instanceof ContentSet) {
                continue;
            }

            $rows[] = [
                'title' => $this->nullableText($contentSet->title),
                'type' => $this->humanize($contentSet->type),
                'description' => collect([
                    $contentSet->subject?->name,
                    $contentSet->grade?->name,
                    __('admin.fields.plays').': '.number_format((int) $contentSet->plays_count, 0, '.', ' '),
                ])->filter()->implode(' | '),
                'created_at' => $contentSet->created_at,
            ];
        }

        return $rows;
    }

    private function mapQuizSubjects(iterable $quizSubjects): array
    {
        $rows = [];

        foreach ($quizSubjects as $quizSubject) {
            if (! $quizSubject instanceof OnlineQuizSubject) {
                continue;
            }

            $rows[] = [
                'name' => $this->nullableText($quizSubject->name),
                'status' => $quizSubject->is_active
                    ? __('admin.users.status_active')
                    : __('admin.users.status_inactive'),
                'description' => collect([
                    $quizSubject->subject?->name,
                    $quizSubject->grade?->name,
                    __('admin.fields.questions').': '.number_format((int) $quizSubject->questions_count, 0, '.', ' '),
                ])->filter()->implode(' | '),
                'created_at' => $quizSubject->created_at,
            ];
        }

        return $rows;
    }

    private function mapTopics(iterable $topics): array
    {
        $rows = [];

        foreach ($topics as $topic) {
            if (! $topic instanceof EducationTopic) {
                continue;
            }

            $rows[] = [
                'name' => $this->nullableText($topic->name),
                'status' => $topic->is_active
                    ? __('admin.users.status_active')
                    : __('admin.users.status_inactive'),
                'description' => collect([
                    $topic->subject?->name,
                    $topic->grade?->name,
                ])->filter()->implode(' | '),
                'created_at' => $topic->created_at,
            ];
        }

        return $rows;
    }

    private function mapRankings(iterable $rankings): array
    {
        $rows = [];

        foreach ($rankings as $ranking) {
            if (! $ranking instanceof FreeGameRanking) {
                continue;
            }

            $rows[] = [
                'type' => $this->humanize($ranking->game_slug),
                'value' => number_format((int) $ranking->score, 0, '.', ' '),
                'description' => $this->formatDuration($ranking->duration_seconds),
                'created_at' => $ranking->created_at,
            ];
        }

        return $rows;
    }

    private function mapDevices(iterable $devices): array
    {
        $rows = [];

        foreach ($devices as $device) {
            if (! is_array($device)) {
                continue;
            }

            $rows[] = [
                'device' => $this->nullableText((string) ($device['name'] ?? '')),
                'browser' => $this->nullableText((string) ($device['browserLabel'] ?? '')),
                'platform' => $this->nullableText((string) ($device['platformLabel'] ?? '')),
                'ip_address' => $this->nullableText((string) ($device['ipAddress'] ?? '')),
                'location' => $this->nullableText((string) ($device['locationLabel'] ?? '')),
                'status' => ! empty($device['isCurrent'])
                    ? __('admin.users.status_current')
                    : __('admin.users.status_active'),
                'last_used_at' => $device['lastUsedAt'] ?? null,
            ];
        }

        return $rows;
    }

    private function mapSearches(iterable $searches): array
    {
        $rows = [];

        foreach ($searches as $search) {
            if (! $search instanceof UserRecentSearch) {
                continue;
            }

            $rows[] = [
                'query' => Str::limit((string) $search->query, 120),
                'locale' => $search->locale,
                'last_used_at' => $search->last_used_at,
            ];
        }

        return $rows;
    }

    private function mapActivity(iterable $activityStats): array
    {
        $rows = [];

        foreach ($activityStats as $activityStat) {
            if (! $activityStat instanceof DailyUserActivityStat) {
                continue;
            }

            $rows[] = [
                'period' => $activityStat->stat_date,
                'description' => collect([
                    $this->humanize($activityStat->event_key),
                    $this->humanize($activityStat->context_key),
                ])->filter()->implode(' | '),
                'value' => number_format((int) $activityStat->total_count, 0, '.', ' '),
            ];
        }

        return $rows;
    }

    private function mapLoginEvents(iterable $loginEvents): array
    {
        $rows = [];

        foreach ($loginEvents as $loginEvent) {
            if (! $loginEvent instanceof LoginEvent) {
                continue;
            }

            $rows[] = [
                'status' => $loginEvent->successful
                    ? __('admin.users.status_successful')
                    : __('admin.users.status_failed'),
                'email' => $this->nullableText($loginEvent->email),
                'description' => $this->nullableText($loginEvent->failure_reason),
                'created_at' => $loginEvent->created_at,
            ];
        }

        return $rows;
    }

    private function mapSupportTickets(iterable $tickets): array
    {
        $rows = [];

        foreach ($tickets as $ticket) {
            if (! $ticket instanceof SupportTicket) {
                continue;
            }

            $rows[] = [
                'number' => $ticket->number,
                'subject' => Str::limit((string) $ticket->subject, 100),
                'status' => $this->translateSupportStatus($ticket->status),
                'last_message_at' => $ticket->last_message_at,
            ];
        }

        return $rows;
    }

    private function mapAdminAuditLogs(iterable $logs): array
    {
        $rows = [];

        foreach ($logs as $log) {
            if (! $log instanceof AdminAuditLog) {
                continue;
            }

            $before = collect((array) $log->before)
                ->map(fn (mixed $value, string|int $key): string => $this->humanize((string) $key).': '.$this->auditValue($value))
                ->implode(' | ');

            $after = collect((array) $log->after)
                ->map(fn (mixed $value, string|int $key): string => $this->humanize((string) $key).': '.$this->auditValue($value))
                ->implode(' | ');

            $rows[] = [
                'actor' => $log->actor?->name ?: __('admin.users.system_actor'),
                'action' => $this->translateAuditAction($log->action),
                'summary' => $log->summary ?: $this->translateAuditAction($log->action),
                'changes' => collect([$before, $after])
                    ->filter()
                    ->implode(' -> '),
                'created_at' => $log->created_at,
            ];
        }

        return $rows;
    }

    private function mapUserAuditLogs(iterable $logs): array
    {
        $rows = [];

        foreach ($logs as $log) {
            if (! $log instanceof UserAuditLog) {
                continue;
            }

            $rows[] = [
                'action' => $this->translateUserAuditAction($log->action),
                'actor' => $this->impersonatingActorName($log),
                'method' => $this->nullableText($log->method),
                'path' => $this->nullableText($log->route_name ?: $log->path),
                'status_code' => $log->status_code ? (string) $log->status_code : null,
                'created_at' => $log->created_at,
            ];
        }

        return $rows;
    }

    private function formatDuration(int|string|null $seconds): ?string
    {
        $value = (int) $seconds;

        if ($value <= 0) {
            return null;
        }

        $hours = intdiv($value, 3600);
        $minutes = intdiv($value % 3600, 60);
        $remainingSeconds = $value % 60;

        if ($hours > 0) {
            return sprintf('%02d:%02d:%02d', $hours, $minutes, $remainingSeconds);
        }

        return sprintf('%02d:%02d', $minutes, $remainingSeconds);
    }

    private function humanize(?string $value): ?string
    {
        $normalized = trim((string) $value);

        if ($normalized === '') {
            return null;
        }

        return Str::of($normalized)
            ->replace(['-', '_'], ' ')
            ->headline()
            ->value();
    }

    private function nullableText(?string $value): ?string
    {
        $normalized = trim((string) $value);

        return $normalized !== '' ? $normalized : null;
    }

    private function auditValue(mixed $value): string
    {
        if ($value === null || $value === []) {
            return __('admin.audit.value_cleared');
        }

        if (is_array($value)) {
            return implode(', ', array_map(fn (mixed $item): string => (string) $item, $value));
        }

        if (is_bool($value)) {
            return $value ? __('admin.users.status_active') : __('admin.users.status_inactive');
        }

        return (string) $value;
    }

    private function translateSupportStatus(?string $status): ?string
    {
        $normalized = strtolower(trim((string) $status));

        if ($normalized === '') {
            return null;
        }

        $key = 'support.statuses.'.$normalized;

        return Lang::has($key)
            ? __($key)
            : Str::headline(str_replace(['-', '_'], ' ', $normalized));
    }

    private function translateSubscriptionSource(?string $source): ?string
    {
        $normalized = strtolower(trim((string) $source));

        if ($normalized === '') {
            return null;
        }

        $key = 'admin.subscriptions.sources.'.$normalized;

        return Lang::has($key)
            ? __($key)
            : Str::headline(str_replace(['-', '_'], ' ', $normalized));
    }

    /**
     * Only an impersonated action has an actor worth naming; on every other row the
     * actor is the account itself, and repeating the subject's name in each line is noise.
     */
    private function impersonatingActorName(UserAuditLog $log): ?string
    {
        $actorId = (int) $log->getAttribute('actor_user_id');

        if ($actorId <= 0 || $actorId === (int) $log->getAttribute('user_id')) {
            return null;
        }

        return $this->nullableText($log->actor?->name) ?? (string) $actorId;
    }

    private function translateUserAuditAction(?string $action): ?string
    {
        $normalized = trim((string) $action);
        $key = 'admin.audit.user_actions.'.$normalized;

        return $normalized !== '' && Lang::has($key)
            ? __($key)
            : $this->translateAuditAction($action);
    }

    private function translateAuditAction(?string $action): ?string
    {
        $normalized = trim((string) $action);

        if ($normalized === '') {
            return null;
        }

        $key = 'admin.audit.actions.'.$normalized;

        return Lang::has($key)
            ? __($key)
            : Str::of($normalized)
                ->replace(['.', '-', '_'], ' ')
                ->headline()
                ->value();
    }

    private function activeSubscriptionLabel(User $user): ?string
    {
        $subscription = $user->activeSubscription;
        $label = $this->currentSubscriptionLabel($subscription);
        $queued = $label !== null && $subscription ? SubscriptionQueue::shownBehind($subscription) : collect();
        $next = $queued->first();

        if (! $next instanceof Subscription) {
            return $label;
        }

        return __($queued->count() > 1 ? 'admin.users.subscription_next_period_chain' : 'admin.users.subscription_next_period', [
            'label' => $label,
            'plan' => trim((string) ($next->plan?->name ?: $next->plan?->code)),
            'date' => $next->current_period_starts_at?->format('d.m.Y'),
            'until' => $queued->last()?->effectivePeriodEndsAt()?->format('d.m.Y'),
        ]);
    }

    private function currentSubscriptionLabel(?Subscription $subscription): ?string
    {
        $plan = $subscription?->plan;

        if (! $subscription || ! $plan) {
            return null;
        }

        $planName = trim((string) ($plan->name ?: $plan->code));
        $endsAt = $subscription->current_period_ends_at ?? $subscription->ends_at;

        if (! $endsAt) {
            return __('admin.users.subscription_no_expiry', ['plan' => $planName]);
        }

        $days = max(0, (int) now()->startOfDay()->diffInDays($endsAt->copy()->startOfDay(), false));

        if ($days === 0) {
            return __('admin.users.subscription_ends_today', ['plan' => $planName]);
        }

        return __('admin.users.subscription_days_left', [
            'plan' => $planName,
            'days' => $days,
        ]);
    }

    private function canViewPayments(): bool
    {
        $user = auth()->user();

        return $user?->isSuperAdmin()
            || ($user?->hasAdminPermission(config('admin.permissions.payments_view')) ?? false)
            || ($user?->hasAdminPermission(config('admin.permissions.payments_manage')) ?? false);
    }

    private function canViewWithdrawals(): bool
    {
        $user = auth()->user();

        return $user?->isSuperAdmin()
            || ($user?->hasAdminPermission(config('admin.permissions.withdrawals_view')) ?? false)
            || ($user?->hasAdminPermission(config('admin.permissions.withdrawals_manage')) ?? false);
    }

    private function canViewContent(): bool
    {
        $user = auth()->user();

        return $user?->isSuperAdmin()
            || ($user?->hasAdminPermission(config('admin.permissions.content_moderate')) ?? false)
            || ($user?->hasAdminPermission(config('admin.permissions.content_manage')) ?? false)
            || ($user?->hasAdminPermission(config('admin.permissions.games_manage')) ?? false)
            || ($user?->hasAdminPermission(config('admin.permissions.library_manage')) ?? false);
    }

    private function canViewAudit(): bool
    {
        $user = auth()->user();

        return $user?->isSuperAdmin()
            || ($user?->hasAdminPermission(config('admin.permissions.audit_view')) ?? false);
    }

    private function canViewSupport(): bool
    {
        $user = auth()->user();

        return $user?->isSuperAdmin()
            || ($user?->hasAdminPermission(config('admin.permissions.support_view')) ?? false)
            || ($user?->hasAdminPermission(config('admin.permissions.support_reply')) ?? false)
            || ($user?->hasAdminPermission(config('admin.permissions.support_assign')) ?? false);
    }

    private function canManageSubscriptions(): bool
    {
        return Gate::allows('createForUser', [Subscription::class, $this->getRecord()]);
    }

    private function canManageRoles(): bool
    {
        return app(AdminUserManagementService::class)->canManageRoles(auth()->user());
    }

    private function switchActionLabel(string $label, bool $active): HtmlString
    {
        return new HtmlString(
            '<span class="admin-action-switch'.($active ? ' is-active' : '').'">'
            .'<span class="admin-action-switch__text">'.e($label).'</span>'
            .'<span class="admin-action-switch__track" aria-hidden="true"><span></span></span>'
            .'</span>',
        );
    }

    private function confirmationHeading(string $type): string
    {
        return __('admin.users.confirmations.'.$this->confirmationKey($type).'.heading');
    }

    private function confirmationDescription(string $type): string
    {
        return __('admin.users.confirmations.'.$this->confirmationKey($type).'.description', [
            'user' => $this->recordDisplayName(),
        ]);
    }

    private function confirmationSubmitLabel(string $type): string
    {
        return __('admin.users.confirmations.'.$this->confirmationKey($type).'.submit');
    }

    private function confirmationKey(string $type): string
    {
        $record = $this->getRecord();

        return match ($type) {
            'ban' => $record->isBanned() ? 'unban' : 'ban',
            default => $record->isVerified() ? 'unverify' : 'verify',
        };
    }

    /**
     * @return array<int, string>
     */
    private function googleLinkOptions(): array
    {
        return $this->getRecord()->socialAccounts()
            ->where('provider', 'google')
            ->latest('id')
            ->get()
            ->mapWithKeys(fn (SocialAccount $account): array => [
                (int) $account->getKey() => collect([
                    $account->email,
                    $account->created_at?->format('d.m.Y H:i'),
                ])->filter()->implode(' · '),
            ])
            ->all();
    }

    private function recordDisplayName(): string
    {
        $record = $this->getRecord();

        return collect([
            filled($record->username) ? '@'.$record->username : null,
            $record->name,
            $record->email,
        ])
            ->filter()
            ->first() ?: '#'.$record->getKey();
    }

    public function reloadRecordState(): void
    {
        /** @var User $user */
        $user = $this->getRecord()->fresh();

        $this->record = $user;
        $this->hydrateAdminData($user);
    }

    private function forceReauthenticationIfCurrentRecord(): bool
    {
        if (Auth::id() !== $this->getRecord()->getKey()) {
            return false;
        }

        Auth::logout();
        request()->session()->invalidate();
        request()->session()->regenerateToken();
        $this->redirect($this->loginUrl(), navigate: false);

        return true;
    }

    private function loginUrl(): string
    {
        return Filament::getPanel(config('admin.panel.id'))?->getLoginUrl()
            ?? \App\Support\AdminSupport::panelUrl('login');
    }
}

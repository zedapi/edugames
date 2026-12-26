{{-- The panel's behaviour, pushed by the page that carries the dialog rather than by the panel
     itself: the panel's markup arrives through a fetch, and a script inserted as HTML never
     runs. --}}
@once
    @push('scripts')
        <script nonce="{{ $cspNonce }}">
            function billingCheckout(config) {
                return {
                    plans: config.plans,
                    providers: config.providers,
                    providerSubscriptionRenewing: Boolean(config.providerSubscriptionRenewing),
                    offerBound: Boolean(config.offerBound),
                    selectedPlan: config.initialPlan,
                    selectedProvider: config.initialProvider,
                    promoEnabled: false,
                    promoCode: '',
                    promoOk: false,
                    promoError: false,
                    promoMessage: '',
                    checkedPromoKey: '',
                    quote: null,
                    submitting: false,
                    checkingPromo: false,
                    formMessage: '',
                    formError: false,
                    cardStep: 'idle',
                    cardNumber: '',
                    cardExpiry: '',
                    smsCode: '',
                    acceptRenewalTerms: false,
                    submitAttempted: false,
                    cardMethodId: null,
                    cardMasked: '',
                    cardLoading: false,
                    cardError: '',
                    cardErrorField: '',
                    campaign: config.serverQuote || null,
                    campaignEnd: '',
                    campaignEndAsks: 0,
                    campaignAskAfter: 0,
                    campaignErrorKey: '',
                    campaignSecondsLeft: 0,
                    campaignTimer: null,
                    campaignRequestId: 0,
                    restartingCampaign: false,
                    campaignRestoredKey: '',
                    codeResent: false,
                    notice: '',
                    leaving: false,
                    leftAt: 0,
                    leaveTimer: null,
                    seenTotal: '',
                    paymentHeld: true,
                    holdTimer: null,
                    holdTurn: 0,
                    drawn: false,
                    drawnObserver: null,
                    press: null,
                    openedAt: { server: Number(config.serverTime) || Date.now(), device: Date.now(), page: performance.now() },
                    codeWaitUntil: 0,
                    codeWaitSeconds: 0,
                    codeWaitTimer: null,
                    onPageShow: null,
                    onVisible: null,
                    get accountChanged() {
                        return this.notice === 'account_changed';
                    },
                    get busy() {
                        return this.leaving || this.accountChanged || this.submitting || this.cardLoading || this.resuming;
                    },
                    get noticeLeads() {
                        return Boolean(config.openCharge) || ['signed_out', 'charge_unknown'].includes(this.notice);
                    },
                    get shownTotal() {
                        return this.totalKnown ? `${this.currentCurrency}|${this.totalAmount}` : '';
                    },
                    get codeWaitLabel() {
                        return `${Math.floor(this.codeWaitSeconds / 60)}:${String(this.codeWaitSeconds % 60).padStart(2, '0')}`;
                    },
                    get promoNeedsCheck() {
                        return this.promoEnabled
                            && !this.selectedProviderRenews
                            && this.normalizePromoCode(this.promoCode) !== ''
                            && (!this.promoOk || this.checkedPromoKey !== this.promoKey());
                    },
                    get signInHref() {
                        return `${config.signInUrl}?plan=${encodeURIComponent(this.selectedPlan || '')}`;
                    },
                    get renewalTermsBlocksSubmit() {
                        return this.selectedProviderRenews && !this.acceptRenewalTerms;
                    },
                    get renewalTermsRefused() {
                        return this.submitAttempted && this.renewalTermsBlocksSubmit;
                    },
                    get formErrorLinksToPayments() {
                        return this.formError && this.formMessage === config.texts.providerSubscriptionActive;
                    },
                    get canSubmit() {
                        return Boolean(this.selectedPlan && this.selectedProvider)
                            && this.totalKnown
                            && !this.busy
                            && !this.checkingPromo
                            && !this.restartingCampaign
                            && !this.renewalTermsBlocksSubmit;
                    },
                    get showCardForm() {
                        return Boolean(config.recurringEnabled) && this.selectedProvider === 'click_card';
                    },
                    get currentPlan() {
                        return this.plans.find((plan) => plan.code === this.selectedPlan) || this.plans[0] || null;
                    },
                    get currentProvider() {
                        return this.providers.find((provider) => provider.code === this.selectedProvider) || this.providers[0] || null;
                    },
                    get currentPlanFeatures() {
                        return this.currentPlan?.features || [];
                    },
                    get selectedProviderRenews() {
                        return Boolean(this.currentProvider?.renews);
                    },
                    get railPrice() {
                        const prices = this.currentPlan?.rail_prices || {};

                        return prices[this.currentProvider?.code] || null;
                    },
                    get railIsAbsolute() {
                        return Boolean(this.railPrice?.absolute);
                    },
                    get currentCurrency() {
                        return String(
                            this.quote?.currency || this.railPrice?.currency || this.currentPlan?.currency || 'UZS',
                        ).toUpperCase();
                    },
                    get currencyLabel() {
                        return config.currencyLabels?.[this.currentCurrency] || this.currentCurrency;
                    },
                    // An absolute price replaces the plan's base and the rail's delta, so the
                    // breakdown states that amount rather than a soum base under a dollar label.
                    // Every term of the breakdown comes from the quote the total comes from, in
                    // the order `totalAmount` reads them: a base or a markup taken from the
                    // catalog beside a server-quoted total makes the stated lines add up to a
                    // different amount than the one being charged.
                    get activeQuote() {
                        return this.quote || this.campaignQuote;
                    },
                    get planBaseAmount() {
                        if (this.railIsAbsolute) return Number(this.railPrice?.amount_minor || 0);

                        const quoted = Number(this.activeQuote?.base_amount_minor || 0);

                        return quoted > 0 ? quoted : Number(this.currentPlan?.price_minor || 0);
                    },
                    get providerMarkupAmount() {
                        if (this.railIsAbsolute) return 0;
                        if (this.activeQuote) return Number(this.activeQuote.provider_markup_amount_minor || 0);

                        return Number(this.currentPlan?.provider_markup_minor?.[this.currentProvider?.code] || 0);
                    },
                    get discountAmount() {
                        return Number(this.activeQuote?.discount_amount_minor || 0);
                    },
                    get prorationCreditAmount() {
                        if (this.selectedProviderRenews) return 0;
                        if (this.activeQuote) return Number(this.activeQuote.proration_credit_minor || 0);

                        return Number(this.currentPlan?.proration_credit_minor || 0);
                    },
                    get quoteKey() {
                        return `${this.selectedPlan}|${this.selectedProvider}`;
                    },
                    // The server quote for the selection the buyer currently has. Anything else is
                    // stale, and a stale quote would put one plan's amount over another's order.
                    get campaignQuote() {
                        return this.campaign && this.campaign.key === this.quoteKey ? this.campaign : null;
                    },
                    get campaignOffered() {
                        return Number(this.campaignQuote?.campaign_discount_minor || 0) > 0;
                    },
                    // The server decides whether the campaign applies; the countdown only renders
                    // the window it reported. A browser clock running ahead would otherwise send
                    // the list price back against a hold the server still honours, and every
                    // submit would be refused with 422.
                    get campaignActive() {
                        return this.campaignOffered;
                    },
                    // The server says whether this buyer's window closed, because the page cannot
                    // tell that apart from a rail the campaign never applied to. Without it the
                    // block would simply vanish and the total would rise unexplained.
                    get campaignLapsedVisible() {
                        return Boolean(this.campaignQuote?.campaign_lapsed);
                    },
                    get campaignDiscountAmount() {
                        return this.campaignActive ? Number(this.campaignQuote.campaign_discount_minor || 0) : 0;
                    },
                    get campaignBadgeLabel() {
                        return String(config.texts.campaignBadge || '')
                            .replace(':percent', String(Number(this.campaignQuote?.campaign_percent || 0)));
                    },
                    get campaignCountdown() {
                        const total = Math.max(0, this.campaignSecondsLeft);
                        const minutes = Math.floor(total / 60);
                        const seconds = total % 60;

                        return `${minutes}:${String(seconds).padStart(2, '0')}`;
                    },
                    // The words stay in the accessible tree and only the ticking digits leave it,
                    // which is what the pending block does: the whole sentence inside `aria-hidden`
                    // left a screen-reader buyer never told that the price expires.
                    get campaignCountdownParts() {
                        const raw = String(config.texts.campaignCountdown || '');
                        const at = raw.indexOf(':time');

                        return at === -1 ? [raw, ''] : [raw.slice(0, at), raw.slice(at + ':time'.length)];
                    },
                    // One live region, always in the document, whose text is swapped. A region
                    // revealed from `display: none` with static text announces nothing at all,
                    // which is why the closing window was silent for assistive technology.
                    get campaignAnnouncement() {
                        if (this.campaignRetryVisible) return String(config.texts.campaignUnavailable || '');
                        if (this.campaignLapsedVisible) return String(config.texts.campaignLapsed || '');

                        return this.campaignActive && this.campaignRestoredKey === this.quoteKey
                            ? String(config.texts.campaignRestored || '')
                            : '';
                    },
                    // The hold endpoint did not answer for this selection. The quote the page was
                    // rendered with carries no campaign, because rendering never opens a window,
                    // so requiring that quote to be absent hid the failure on the entry path and
                    // the reduction vanished with nothing said.
                    get campaignRetryVisible() {
                        if (this.notice === 'signed_out' || this.accountChanged) return false;

                        return this.campaignErrorKey === this.quoteKey;
                    },
                    // Whether any server quote stands for the selection the buyer has. R-C.1
                    // forbids the fallback below reaching the screen: a dropped hold request used
                    // to raise the rendered total from the campaign price to the list price with
                    // nothing said, which is the shape QA-01 closed on the other path.
                    get totalKnown() {
                        return Boolean(this.quote) || Boolean(this.campaignQuote);
                    },
                    // One server quote decides the amount whenever a campaign is in play, and the
                    // submit carries it back so a window that lapsed in between is refused rather
                    // than charged at the list price.
                    get totalAmount() {
                        if (this.quote) return Number(this.quote.amount_after_minor || 0);
                        if (this.campaignQuote) return Number(this.campaignQuote.amount_after_minor || 0);

                        return Math.max(0, this.planBaseAmount + this.providerMarkupAmount - this.prorationCreditAmount);
                    },
                    // Soum keeps whole-unit rounding, which is what it has always shown; a
                    // currency that prints cents is rounded on minor units, because a $39.99
                    // annual plan is 3.33 a month and whole-unit rounding printed it as 3.
                    get effectiveMonthly() {
                        const months = Number(this.currentPlan?.duration_months || 1);

                        if (months <= 0) return this.totalAmount;

                        const monthly = this.totalAmount / months;
                        const scale = window.edugamesMoney.minorScale;

                        return this.currentCurrency === 'UZS'
                            ? Math.round(monthly / scale) * scale
                            : Math.round(monthly);
                    },
                    get billingNotice() {
                        const months = Number(this.currentPlan?.duration_months || 1);

                        // A renewing rail may never fall back to the one-time denial.
                        if (this.selectedProviderRenews) {
                            // No quote, no figure: the renewal sentence is a commitment, and the
                            // amount-free notice says the same thing without naming a price the
                            // server has not quoted.
                            if (!this.totalKnown) {
                                return String(config.texts.autoRenewNotice || '').replace(':months', String(months));
                            }

                            return String(config.texts.recurringNotice || '')
                                .replace(':amount', this.priceText(this.totalAmount))
                                .replace(':months', String(months));
                        }

                        if (this.showCardForm) {
                            return String(config.texts.autoRenewNotice || '').replace(':months', String(months));
                        }

                        return String(config.texts.oneTimeShort || '');
                    },
                    get promoLabel() {
                        const code = this.quote?.promo_code || this.normalizePromoCode(this.promoCode);

                        return code ? `${config.texts.discount} · ${code}` : config.texts.discount;
                    },
                    get payButtonLabel() {
                        if (!this.selectedProvider || !this.currentProvider) return config.texts.payButton;
                        // The action carried the catalog fallback while the order beside it showed
                        // no amount at all: one payment, two figures, the unquoted one on the
                        // button the buyer presses.
                        if (!this.totalKnown) return config.texts.payButton;

                        return String(config.texts.payButtonAmount || '').replace(':amount', this.priceText(this.totalAmount));
                    },
                    init() {
                        this.syncPendingCountdown();
                        if (this.pending && this.pendingSecondsLeft > 0) {
                            this.pendingTimer = window.setInterval(() => this.syncPendingCountdown(), 1000);
                        }

                        this.startCampaignCountdown();
                        this.onPageShow = (event) => {
                            if (!event.persisted) return;

                            this.holdPayment();
                            this.unlockAfterLeaving();
                        };
                        this.onVisible = () => document.visibilityState === 'visible' && this.unlockWhenOverdue();
                        window.addEventListener('pageshow', this.onPageShow);
                        document.addEventListener('visibilitychange', this.onVisible);

                        this.drawnObserver = new ResizeObserver(() => {
                            const drawn = this.$root.getClientRects().length > 0;
                            if (drawn === this.drawn) return;

                            this.drawn = drawn;
                            this.holdPayment();
                        });
                        this.drawnObserver.observe(this.$root);

                        if (config.startsHoldOnLoad) {
                            this.refreshCampaign();
                        }

                        this.seenTotal = this.shownTotal;
                        this.$watch('shownTotal', (shown) => {
                            if (!shown || shown === this.seenTotal) return;

                            this.seenTotal = shown;
                            this.holdPayment();
                        });
                        this.$watch('renewalTermsRefused', (refused) => {
                            if (!refused) this.holdPayment();
                        });
                        this.$watch('cardNumber', () => { this.cardMethodId = null; });
                        this.$watch('cardExpiry', () => { this.cardMethodId = null; });
                        this.$watch('busy', (busy) => {
                            if (busy) return;

                            if (!this.totalKnown) this.refreshCampaign();
                            window.dispatchEvent(new CustomEvent('checkout:free'));
                        });
                        this.$watch('selectedPlan', () => {
                            this.resetPromoForSelection();
                            if (!this.busy) this.refreshCampaign();
                        });
                        this.$watch('selectedProvider', () => {
                            this.acceptRenewalTerms = false;
                            this.submitAttempted = false;
                            if (!this.busy) this.refreshCampaign();
                            // A self-renewing rail charges the disclosed price on every cycle, so the
                            // field is closed rather than left holding a code that changes nothing.
                            if (this.selectedProviderRenews) {
                                this.handlePromoToggle(false);

                                return;
                            }

                            this.resetPromoForSelection();
                        });
                    },
                    startCampaignCountdown() {
                        this.syncCampaignCountdown();
                        this.stopCampaignTimer();
                        this.campaignTimer = window.setInterval(() => this.syncCampaignCountdown(), 1000);
                    },
                    stopCampaignTimer() {
                        if (this.campaignTimer === null) return;

                        window.clearInterval(this.campaignTimer);
                        this.campaignTimer = null;
                    },
                    syncCampaignCountdown() {
                        const expiresAt = Date.parse(String(this.campaignQuote?.campaign_hold_expires_at || ''));

                        if (Number.isNaN(expiresAt)) {
                            this.campaignSecondsLeft = 0;
                            return;
                        }

                        const left = expiresAt - this.serverNow();
                        this.campaignSecondsLeft = Math.max(0, Math.floor(left / 1000));

                        // The countdown is a rendering of the server's `expires_at`, never the
                        // authority: at zero the order is re-priced by the server.
                        if (left > 0 || !this.campaignOffered) return;

                        const end = `${this.campaignQuote.key}|${expiresAt}`;
                        if (end !== this.campaignEnd) {
                            this.campaignEnd = end;
                            this.campaignEndAsks = 0;
                        }
                        if (this.campaignEndAsks >= 3 || performance.now() < this.campaignAskAfter) return;

                        this.campaignEndAsks += 1;
                        this.campaignAskAfter = performance.now() + 15000;
                        this.refreshCampaign();
                    },
                    // Always the hold endpoint: it is idempotent for the local day, so it opens
                    // the window of the plan the buyer switched to and otherwise answers with the
                    // one they already hold. The request id makes the newest answer win instead of
                    // dropping a selection change made while one was in flight.
                    async refreshCampaign(url = config.holdUrl) {
                        if (!this.selectedPlan || !this.selectedProvider || this.leaving || this.accountChanged) return;

                        const requestedKey = this.quoteKey;
                        const requestId = ++this.campaignRequestId;
                        const retried = this.campaignRetryVisible;
                        try {
                            const payload = await this.postJson(url, {
                                plan_code: this.selectedPlan,
                                payment_method: this.selectedProvider,
                            }, 15000);

                            if (requestId !== this.campaignRequestId) return;
                            if (payload?.key !== requestedKey) {
                                this.campaignErrorKey = requestedKey;
                                return;
                            }

                            // A promo-checked quote taken before the campaign term moved would
                            // keep answering for the total, so it is dropped and asked again.
                            if (this.quote && Number(this.quote.campaign_discount_minor || 0) !== Number(payload.campaign_discount_minor || 0)) {
                                this.quote = null;
                                this.promoOk = false;
                                this.checkedPromoKey = '';
                                this.promoMessage = this.promoEnabled && this.promoCode.trim() ? config.texts.promoRequired : '';
                            }

                            this.campaign = payload;
                            this.campaignErrorKey = '';
                        } catch (error) {
                            // The answer this selection already has is kept, because dropping it
                            // put the catalog arithmetic on the screen. With no answer at all the
                            // amount stays unknown and the buyer is offered the request again.
                            if (requestId === this.campaignRequestId) {
                                this.campaignErrorKey = requestedKey;
                            }
                        } finally {
                            if (requestId === this.campaignRequestId) {
                                this.syncCampaignCountdown();
                                if (retried && !this.campaignRetryVisible) {
                                    this.holdPayment();
                                    this.focusMethod();
                                }
                            }
                        }
                    },
                    async refreshPrice() {
                        const repriced = Boolean(this.quote);

                        if (repriced || this.promoNeedsCheck) {
                            if (await this.checkPromo() || repriced) return;
                        }

                        await this.refreshCampaign();
                    },
                    forgetPromoQuote() {
                        if (!this.quote) return;

                        this.quote = null;
                        this.campaign = null;
                        this.refreshCampaign();
                    },
                    // The buyer asking for the window back (O-14). The restart endpoint re-dates
                    // the row the hold endpoint would have left closed for the rest of the day,
                    // and the same answer re-prices the order.
                    async restartCampaign() {
                        if (this.restartingCampaign || this.busy) return;

                        const requestedKey = this.quoteKey;
                        this.restartingCampaign = true;
                        try {
                            await this.refreshCampaign(config.holdRestartUrl);
                            this.campaignRestoredKey = this.campaignOffered && this.quoteKey === requestedKey ? requestedKey : '';
                        } finally {
                            this.restartingCampaign = false;
                            this.focusMethod();
                        }
                    },
                    viewRecorded: false,
                    pending: config.pending || null,
                    pendingDismissed: false,
                    pendingSecondsLeft: 0,
                    pendingTimer: null,
                    resuming: false,
                    get pendingVisible() {
                        return Boolean(this.pending) && !this.pendingDismissed;
                    },
                    get pendingExpired() {
                        return this.pendingSecondsLeft <= 0;
                    },
                    get pendingSummary() {
                        if (!this.pending) return '';

                        return `${this.pending.plan_name} · ${this.priceText(this.pending.amount_minor, this.pending.currency)} · ${this.pending.provider_title}`;
                    },
                    get pendingCountdown() {
                        const total = Math.max(0, this.pendingSecondsLeft);
                        const minutes = Math.floor(total / 60);
                        const seconds = total % 60;

                        return `${minutes}:${String(seconds).padStart(2, '0')}`;
                    },
                    syncPendingCountdown() {
                        if (!this.pending?.expires_at) {
                            this.pendingSecondsLeft = 0;
                            return;
                        }

                        const expiresAt = Date.parse(this.pending.expires_at);
                        this.pendingSecondsLeft = Number.isNaN(expiresAt)
                            ? 0
                            : Math.max(0, Math.floor((expiresAt - this.serverNow()) / 1000));

                        if (this.pendingSecondsLeft === 0) {
                            this.stopPendingTimer();
                        }
                    },
                    stopPendingTimer() {
                        if (this.pendingTimer === null) return;

                        window.clearInterval(this.pendingTimer);
                        this.pendingTimer = null;
                    },
                    destroy() {
                        this.stopPendingTimer();
                        this.stopCampaignTimer();
                        this.stopCodeWait();
                        window.clearTimeout(this.leaveTimer);
                        this.holdTurn += 1;
                        window.clearTimeout(this.holdTimer);
                        this.drawnObserver?.disconnect();
                        window.removeEventListener('pageshow', this.onPageShow);
                        document.removeEventListener('visibilitychange', this.onVisible);
                    },
                    startLeaving() {
                        this.leaving = true;
                        this.leftAt = this.serverNow();
                        this.submitting = true;
                        this.cardLoading = true;
                        this.resuming = true;
                        this.forgetCard();
                    },
                    leaveTo(url) {
                        this.startLeaving();
                        window.location.assign(url);
                    },
                    unlockWhenOverdue() {
                        if (!this.leaving) return;

                        window.clearTimeout(this.leaveTimer);
                        const wait = this.leftAt + 10000 - this.serverNow();

                        if (wait > 0) {
                            this.leaveTimer = window.setTimeout(this.onVisible, wait);
                            return;
                        }

                        this.unlockAfterLeaving();
                    },
                    unlockAfterLeaving() {
                        if (!this.leaving) return;

                        window.clearTimeout(this.leaveTimer);
                        this.holdPayment();
                        this.leaving = false;
                        this.submitting = false;
                        this.cardLoading = false;
                        this.resuming = false;
                    },
                    serverNow() {
                        const { server, device, page } = this.openedAt;

                        return server + Math.max(Date.now() - device, performance.now() - page);
                    },
                    placeOf(control) {
                        const { left, top, width, height } = control.getBoundingClientRect();

                        return [left, top, width, height].map(Math.round).join();
                    },
                    notePress(event) {
                        if (!event.isPrimary) return;

                        const before = this.press;
                        const control = event.target.closest('button, label');
                        const doubled = before !== null
                            && event.timeStamp - before.at < 700
                            && Math.hypot(event.clientX - before.x, event.clientY - before.y) < 60;
                        const stray = doubled && control !== null && control !== before.control
                            && (before.outside || before.places.get(control) !== this.placeOf(control));

                        this.press = stray || (doubled && control === null) ? { ...before, stray } : {
                            at: event.timeStamp,
                            x: event.clientX,
                            y: event.clientY,
                            control,
                            outside: !this.$root.contains(event.target),
                            places: new Map([...this.$root.querySelectorAll('button, label')].map((element) => [element, this.placeOf(element)])),
                            stray,
                        };
                    },
                    dropStrayPress(event) {
                        if (event.detail === 0 || !this.press?.stray || !event.target.closest('button, label')) return;

                        event.preventDefault();
                        event.stopPropagation();
                    },
                    holdPayment() {
                        const turn = ++this.holdTurn;

                        window.clearTimeout(this.holdTimer);
                        this.paymentHeld = true;
                        this.$nextTick(() => requestAnimationFrame(() => {
                            if (turn !== this.holdTurn || !this.drawn) return;

                            this.holdTimer = window.setTimeout(() => { this.paymentHeld = false; }, 1000);
                        }));
                    },
                    focusOn(selector) {
                        this.$nextTick(() => requestAnimationFrame(() => {
                            const target = [...this.$root.querySelectorAll(selector)].find((element) => element.offsetParent !== null);

                            target?.focus();
                        }));
                    },
                    restoreFocus(...selectors) {
                        this.$nextTick(() => requestAnimationFrame(() => {
                            const held = document.activeElement;
                            if (held && held !== document.body && held.getClientRects().length > 0 && !held.disabled) return;

                            selectors.flatMap((selector) => [...this.$root.querySelectorAll(selector)])
                                .find((element) => element.offsetParent !== null && !element.disabled)?.focus();
                        }));
                    },
                    focusPay() {
                        this.restoreFocus('.checkout-primary-button--pay', '[x-ref=codeButton]', '[x-ref=cardButton]', '#card-otp', '.checkout-campaign__actions button');
                    },
                    focusMethod() {
                        this.restoreFocus('input[name=payment_method]:checked');
                    },
                    focusPromo() {
                        if (document.activeElement === this.$refs.promoButton) this.focusOn('#checkout-promo');
                        else this.restoreFocus('#checkout-promo');
                    },
                    focusNotice() {
                        this.focusOn('[data-checkout-notice] a, [data-checkout-notice] button');
                    },
                    focusCardError() {
                        const field = { card_number: '#card-number', expire_date: '#card-expiry', sms_code: '#card-otp' }[this.cardErrorField];

                        if (field) this.focusOn(field);
                        this.$nextTick(() => requestAnimationFrame(() => {
                            this.$root.querySelector('#checkout-card-error')?.scrollIntoView({ block: field ? 'nearest' : 'center' });
                        }));
                    },
                    async resumePending() {
                        if (!this.pending || this.busy || this.paymentHeld) return;

                        this.resuming = true;
                        try {
                            const payload = await this.postJson(config.resumeUrl, { intent: this.pending.public_id });
                            const checkout = payload.checkout || {};

                            if (checkout.url) {
                                this.leaveTo(checkout.url);
                                return;
                            }

                            this.pendingDismissed = true;
                        } catch (error) {
                            this.pendingDismissed = !error.unanswered && !error.signedOut;
                            if (error.signedOut) this.focusNotice();
                            this.notify('danger', error.message || config.texts.genericError);
                        } finally {
                            this.resuming = this.leaving;
                            if (!this.leaving) this.restoreFocus('.checkout-pending__continue', 'input[name=payment_method]:checked');
                        }
                    },
                    reloadPanel(plan = this.selectedPlan, page = false) {
                        window.dispatchEvent(new CustomEvent('checkout:reload', { detail: { plan, page } }));
                    },
                    openedFor(code) {
                        if (this.accountChanged) {
                            this.reloadPanel(code || this.selectedPlan);
                            return;
                        }

                        const wanted = String(code || '');
                        const plan = wanted === '' ? null : this.plans.find((item) => item.code === wanted);

                        // A plan this body does not carry is never charged as the bound one and
                        // never refused either: the dialog fetches a panel for it and replaces
                        // this one, so the pricing decision stays with the server.
                        if (wanted !== '' && !plan) {
                            return;
                        }

                        if (plan && !this.busy) {
                            this.selectedPlan = plan.code;
                        }

                        this.recordView();
                        if (!this.busy) this.refreshCampaign();
                    },
                    recordView() {
                        if (this.viewRecorded || !config.viewedUrl) return;

                        this.viewRecorded = true;
                        this.postJson(config.viewedUrl, {}).catch(() => {});
                    },
                    notify(type, message, title = '') {
                        const text = String(message || '').trim();
                        if (!text) return;

                        window.dispatchEvent(new CustomEvent('toast', {
                            detail: { type, title, message: text, duration: 8000 },
                        }));
                    },
                    formatMoney(minor, currency = null) {
                        return window.edugamesMoney.format(minor, currency || this.currentCurrency);
                    },
                    priceText(minor, currency = this.currentCurrency) {
                        return `${this.formatMoney(minor, currency)} ${config.currencyLabels?.[currency] || currency}`.replace(/ /g, '\u00A0');
                    },
                    normalizePromoCode(value) {
                        return String(value || '')
                            .replace(/\s+/g, '')
                            .replace(/[^0-9A-Za-z_-]/g, '')
                            .slice(0, 15)
                            .toUpperCase();
                    },
                    promoKey() {
                        return [this.selectedPlan, this.selectedProvider, this.normalizePromoCode(this.promoCode)].join('|');
                    },
                    handlePromoToggle(enabled) {
                        this.promoEnabled = Boolean(enabled);
                        if (!this.promoEnabled) {
                            this.forgetPromoQuote();
                            this.promoCode = '';
                            this.resetPromoState();
                            return;
                        }

                        this.promoMessage = '';
                    },
                    togglePromo() {
                        this.handlePromoToggle(!this.promoEnabled);
                    },
                    markPromoDirty() {
                        this.promoCode = this.normalizePromoCode(this.promoCode);
                        if (this.checkedPromoKey !== this.promoKey()) {
                            this.forgetPromoQuote();
                            this.resetPromoState();
                        }
                    },
                    resetPromoForSelection() {
                        this.resetPromoState();
                        if (this.promoEnabled && this.promoCode.trim()) {
                            this.promoMessage = config.texts.promoRequired;
                        }
                    },
                    resetPromoState() {
                        this.quote = null;
                        this.promoOk = false;
                        this.promoError = false;
                        this.checkedPromoKey = '';
                        this.promoMessage = '';
                        this.formMessage = '';
                        this.formError = false;
                    },
                    async checkPromo() {
                        if (this.leaving || this.accountChanged) return false;

                        this.promoCode = this.normalizePromoCode(this.promoCode);

                        if (!this.promoEnabled || !this.promoCode) {
                            this.promoMessage = '';
                            return false;
                        }

                        if (this.promoCode.length < 5 || this.promoCode.length > 15) {
                            this.promoOk = false;
                            this.promoError = true;
                            this.promoMessage = config.texts.promoLength;
                            this.focusPromo();
                            return false;
                        }

                        const requestedKey = this.promoKey();
                        this.checkingPromo = true;
                        this.promoError = false;
                        this.notice = '';
                        try {
                            const payload = await this.postJson(config.quoteUrl, {
                                plan_code: this.selectedPlan,
                                payment_method: this.selectedProvider,
                                promo_code: this.promoCode,
                            }, 15000);
                            if (requestedKey !== this.promoKey()) return false;

                            if (payload?.key !== this.quoteKey) {
                                this.quote = null;
                                this.campaign = null;
                                this.promoOk = false;
                                this.promoError = true;
                                this.checkedPromoKey = '';
                                this.promoMessage = config.texts.promoRequired;
                                this.focusPromo();
                                await this.refreshCampaign();
                                return false;
                            }

                            this.quote = payload;
                            this.campaign = payload;
                            this.promoOk = true;
                            this.checkedPromoKey = this.promoKey();
                            // A campaign that beat the code applies no code discount, so the field
                            // may not report a reduction of zero as a code that worked.
                            this.promoMessage = payload.promo_code === null && Number(payload.campaign_discount_minor || 0) > 0
                                ? config.texts.campaignPromoSuperseded
                                : config.texts.promoSuccess.replace(':amount', this.priceText(this.discountAmount));
                            return true;
                        } catch (error) {
                            this.forgetPromoQuote();
                            this.promoOk = false;
                            this.promoError = true;
                            this.checkedPromoKey = '';
                            this.promoMessage = error.signedOut ? '' : error.message || config.texts.genericError;
                            error.signedOut ? this.focusNotice() : this.focusPromo();
                            return false;
                        } finally {
                            this.checkingPromo = false;
                            if (!this.busy) this.restoreFocus('.checkout-promo__apply');
                        }
                    },
                    async submit(event) {
                        if (this.busy || this.showCardForm || this.paymentHeld) return;

                        this.submitAttempted = true;
                        this.formMessage = '';
                        this.formError = false;
                        this.notice = '';

                        if (!this.canSubmit) {
                            this.formError = true;

                            if (this.renewalTermsBlocksSubmit) {
                                this.formMessage = config.texts.renewalTermsRequired;
                                this.focusRenewalTerms();
                            } else {
                                this.formMessage = config.texts.genericError;
                            }

                            this.notify('danger', this.formMessage);
                            return;
                        }

                        this.promoCode = this.normalizePromoCode(this.promoCode);

                        this.submitting = true;
                        try {
                            if (this.promoNeedsCheck) {
                                const shownAmount = this.totalAmount;
                                if (!await this.checkPromo() || this.leaving) return;

                                if (this.totalAmount > shownAmount) {
                                    this.formError = true;
                                    this.formMessage = this.amountChangedMessage();
                                    this.notify('danger', this.formMessage);
                                    return;
                                }
                            }

                            const payload = await this.postJson(config.checkoutUrl, {
                                plan_code: this.selectedPlan,
                                payment_method: this.selectedProvider,
                                promo_code: this.promoEnabled ? this.promoCode : '',
                                accept_renewal_terms: this.acceptRenewalTerms,
                                expected_amount_minor: this.totalAmount,
                            });
                            const checkout = payload.checkout || {};

                            if (payload.redirect_url) {
                                this.leaveTo(payload.redirect_url);
                                return;
                            }

                            if (checkout.type === 'widget') {
                                await this.openClickWidget(checkout);
                                return;
                            }

                            this.leaveTo(checkout.url || config.paymentsUrl);
                        } catch (error) {
                            if (error.signedOut) {
                                this.focusNotice();
                                return;
                            }

                            this.formError = true;
                            this.formMessage = error.message || config.texts.genericError;

                            if (this.formMessage === config.texts.renewalTermsRequired) {
                                this.focusRenewalTerms();
                            }

                            this.notify('danger', this.formMessage);
                            // The server refused the amount the screen showed, so the screen is
                            // what has to change before the buyer presses pay again.
                            if (!error.unanswered) await this.refreshPrice();
                        } finally {
                            this.submitting = this.leaving;
                            if (!this.leaving) this.focusPay();
                        }
                    },
                    amountChangedMessage() {
                        return String(config.texts.amountChanged || '')
                            .replace(':amount', this.priceText(this.totalAmount));
                    },
                    markSubmitAttempt() {
                        if (this.paymentHeld) return;

                        this.submitAttempted = true;

                        if (this.renewalTermsBlocksSubmit) {
                            this.focusRenewalTerms();
                        }
                    },
                    focusRenewalTerms() {
                        const input = this.$refs.renewalTerms;
                        if (!input) return;

                        input.scrollIntoView({ block: 'center' });
                        input.focus();
                    },
                    formatCardNumber(value) {
                        return String(value || '').replace(/\D/g, '').slice(0, 16).replace(/(.{4})/g, '$1 ').trim();
                    },
                    formatExpiry(value) {
                        const digits = String(value || '').replace(/\D/g, '');
                        const typed = digits.slice(2, 4) === '20' ? digits.slice(2, 6) : digits.slice(2, 4);
                        const year = typed.length === 4 ? typed.slice(2) : typed;

                        return year === '' ? digits.slice(0, 2) : digits.slice(0, 2) + '/' + year;
                    },
                    clearCodeStep() {
                        this.smsCode = '';
                        this.codeResent = false;
                        this.cardError = '';
                        this.cardErrorField = '';
                        if (!this.accountChanged) this.notice = '';
                    },
                    forgetCard() {
                        this.leaveCodeStep();
                        this.cardNumber = '';
                        this.cardExpiry = '';
                        this.cardMasked = '';
                        this.cardMethodId = null;
                    },
                    startCodeWait() {
                        this.stopCodeWait();
                        this.codeWaitUntil = this.serverNow() + 60000;
                        this.syncCodeWait();
                        this.codeWaitTimer = window.setInterval(() => this.syncCodeWait(), 1000);
                    },
                    syncCodeWait() {
                        this.codeWaitSeconds = Math.max(0, Math.ceil((this.codeWaitUntil - this.serverNow()) / 1000));

                        if (this.codeWaitSeconds === 0) this.stopCodeWait();
                    },
                    stopCodeWait() {
                        window.clearInterval(this.codeWaitTimer);
                        this.codeWaitTimer = null;
                    },
                    leaveCodeStep() {
                        this.cardStep = 'idle';
                        this.clearCodeStep();
                        this.holdPayment();
                    },
                    async requestCard() {
                        if (this.busy || this.paymentHeld) return;

                        if (this.codeWaitSeconds > 0 && this.cardMethodId) {
                            this.cardStep = 'otp';
                            this.focusOn('#card-otp');
                            return;
                        }

                        this.clearCodeStep();
                        // The card rail charges on confirmation, so it answers to the same gate as
                        // every other submit: with no server quote there is no amount to charge.
                        if (!this.totalKnown) {
                            this.cardError = config.texts.campaignUnavailable;

                            return;
                        }

                        const number = this.cardNumber.replace(/\D/g, '');
                        const expiry = this.cardExpiry.replace(/\D/g, '');

                        if (number.length !== 16) {
                            this.cardError = config.texts.cardInvalidNumber;
                            this.cardErrorField = 'card_number';
                            this.focusCardError();
                            return;
                        }
                        if (expiry.length !== 4) {
                            this.cardError = config.texts.cardInvalidExpiry;
                            this.cardErrorField = 'expire_date';
                            this.focusCardError();
                            return;
                        }

                        this.cardLoading = true;
                        try {
                            if (this.promoNeedsCheck && !await this.checkPromo()) return;

                            const payload = await this.postJson(config.cardRequestUrl, {
                                card_number: this.cardNumber,
                                expire_date: this.cardExpiry,
                            });
                            this.cardMethodId = payload.method_id;
                            this.cardMasked = payload.card_masked || '';
                            this.codeResent = this.cardStep === 'otp';
                            this.cardStep = 'otp';
                            this.startCodeWait();
                            this.focusOn('#card-otp');
                        } catch (error) {
                            this.showCardFailure(error);
                        } finally {
                            this.cardLoading = this.leaving;
                            if (!this.leaving) this.focusPay();
                        }
                    },
                    showCardFailure(error) {
                        if (error.signedOut) {
                            this.focusNotice();
                            return;
                        }

                        this.cardError = error.message || config.texts.genericError;
                        this.cardErrorField = error.field || '';
                        this.focusCardError();
                    },
                    async verifyCard() {
                        if (this.busy || this.paymentHeld) return;

                        this.cardError = '';
                        this.cardErrorField = '';
                        this.notice = '';
                        if (this.smsCode.length < 4) return;

                        // Never post the catalog fallback as the amount the buyer was shown: the
                        // server would refuse it and the buyer would sit in front of a dead form.
                        if (!this.totalKnown) {
                            this.cardError = config.texts.campaignUnavailable;

                            return;
                        }

                        this.cardLoading = true;
                        try {
                            if (this.promoNeedsCheck) {
                                const shownAmount = this.totalAmount;
                                if (!await this.checkPromo()) return;

                                if (this.totalAmount !== shownAmount) {
                                    this.cardError = this.amountChangedMessage();
                                    this.focusCardError();
                                    return;
                                }
                            }

                            const payload = await this.postJson(config.cardVerifyUrl, {
                                method_id: this.cardMethodId,
                                sms_code: this.smsCode,
                                plan_code: this.selectedPlan,
                                promo_code: this.promoEnabled ? this.promoCode : '',
                                expected_amount_minor: this.totalAmount,
                            });
                            this.notify('success', config.texts.processing);
                            this.leaveTo(payload.redirect_url || config.paymentsUrl);
                        } catch (error) {
                            if (error.unanswered || error.status >= 500) {
                                this.forgetCard();
                                this.notice = 'charge_unknown';
                                this.focusNotice();
                                return;
                            }

                            this.showCardFailure(error);
                            if (['amount', 'promo_code'].includes(error.field)) {
                                await this.refreshPrice();
                                this.focusCardError();
                            }
                        } finally {
                            this.cardLoading = this.leaving;
                            if (!this.leaving) this.focusPay();
                        }
                    },
                    async openClickWidget(checkout) {
                        this.formMessage = config.texts.clickOpening;
                        this.formError = false;
                        this.notify('primary', this.formMessage);
                        await this.loadScript(checkout.script_url);

                        if (typeof window.createPaymentRequest !== 'function') {
                            window.open(checkout.url, '_blank', 'noopener,noreferrer');
                            throw new Error(config.texts.clickScriptMissing);
                        }

                        window.createPaymentRequest(checkout.payload || {}, (response) => {
                            const status = Number(response?.status);
                            if (status === 2) {
                                this.formError = false;
                                this.formMessage = config.texts.processing;
                                this.notify('success', this.formMessage);
                                this.startLeaving();
                                window.setTimeout(() => this.leaveTo(config.paymentsUrl), 900);
                                return;
                            }

                            this.holdPayment();

                            if (status < 0) {
                                this.formError = true;
                                this.formMessage = config.texts.clickCancelled;
                                this.notify('danger', this.formMessage);
                                return;
                            }

                            this.formError = false;
                            this.formMessage = config.texts.processing;
                            this.notify('primary', this.formMessage);
                        });
                    },
                    loadScript(src) {
                        return new Promise((resolve) => {
                            if (!src || typeof window.createPaymentRequest === 'function') {
                                resolve();
                                return;
                            }

                            const existing = document.getElementById('clickCheckoutJs');
                            if (existing) {
                                existing.addEventListener('load', () => resolve(), { once: true });
                                resolve();
                                return;
                            }

                            const script = document.createElement('script');
                            script.id = 'clickCheckoutJs';
                            script.src = src;
                            script.onload = () => resolve();
                            script.onerror = () => resolve();
                            document.head.appendChild(script);
                        });
                    },
                    async postJson(url, payload, timeoutMs = 0) {
                        const options = {
                            method: 'POST',
                            headers: {
                                Accept: 'application/json',
                                'Content-Type': 'application/json',
                                'X-CSRF-TOKEN': this.$root.querySelector('input[name="_token"]')?.value || config.csrfToken,
                                'X-Requested-With': 'XMLHttpRequest',
                            },
                            body: JSON.stringify({ ...payload, account_marker: config.accountMarker }),
                        };
                        if (timeoutMs > 0) options.signal = AbortSignal.timeout?.(timeoutMs);

                        const { response, payload: data } = await (window.edugamesRequestJson
                            ? window.edugamesRequestJson(url, options, { onCsrfMismatch: 'refresh' })
                            : fetch(url, { credentials: 'same-origin', ...options }).then(async (answer) => ({
                                response: answer,
                                payload: await answer.json().catch(() => ({})),
                            }))).catch(() => {
                            throw Object.assign(new Error(config.texts.noAnswer), { unanswered: true });
                        });

                        if (response.status === 401 || response.status === 419) {
                            this.notice = 'signed_out';

                            throw Object.assign(new Error(config.texts.signedOut), { signedOut: true });
                        }

                        if (data?.code === 'checkout_account_changed') {
                            this.quote = null;
                            this.campaign = null;
                            this.forgetCard();
                            this.notice = 'account_changed';

                            throw Object.assign(new Error(config.texts.accountChanged), { signedOut: true });
                        }

                        if (!response.ok) {
                            const firstError = window.edugamesFirstPayloadError
                                ? window.edugamesFirstPayloadError(data)
                                : (data.errors ? Object.values(data.errors).flat()[0] : null);
                            const firstErrorMessage = firstError && typeof firstError === 'object'
                                ? firstError.message
                                : firstError;
                            const failure = new Error(firstErrorMessage || data.message || config.texts.genericError);
                            failure.field = Object.keys(data.errors || {})[0] || '';
                            failure.status = response.status;

                            throw failure;
                        }

                        if (this.notice === 'signed_out') this.notice = '';

                        return data;
                    },
                };
            }
        </script>
    @endpush
@endonce

<?php

return [
    'back_home' => 'Back to home',
    'contact_email' => 'support@edugames.uz',
    'updated_label' => 'Last updated',
    'updated_format' => 'MMMM D, Y',
    'version_label' => 'Version',
    'contact_title' => 'Contact',
    'contact_text' => 'For legal, subscription, refund, or account-review questions, use the verified support address below.',
    'default_description' => 'Review the current platform rules, data handling terms, and payment-related conditions that apply to this page.',
    'need_help_title' => 'Need help?',
    'need_help_text' => 'When contacting support about an account or payment, include the related email address, payment date, and enough context for review.',
    'consent' => [
        'title' => 'Legal documents',
        'description' => 'Your account has no recorded acceptance of the current documents, so confirm them once before continuing.',
        'required' => 'Accept the current legal documents to continue.',
        'checkbox' => 'I accept the :offer and the :terms, and I consent to the processing of my personal data described in the :privacy.',
        'submit' => 'Accept',
        'unavailable' => 'The documents cannot be accepted right now. Please try again shortly.',
        'changed_intro' => 'The following documents need to be accepted in their current version:',
        'exit_intro' => 'If you would rather not accept:',
        'exit_logout' => 'Sign out',
        'exit_delete' => 'Delete account',
    ],
    'changes' => [
        'privacy_2026_12_17' => 'The privacy policy now describes chess: the public ratings page, how a report about another player is stored, and that an open chess connection can stay open for up to 300 seconds after a sign-out, a ban or an account deletion.',
        'offer_2026_12_05' => 'The offer now states that a personal offer the platform grants is kept on renewals: a subscription opened on such an offer is charged the same reduced amount on every later period. A discount code the user enters still applies to the first payment only.',
        'offer_2026_09_18' => 'The offer now describes automatic renewal with a local card (Uzcard or Humo): saving the card is optional, the amount stays the amount the subscription opened at, and a discount code applies to the first payment only.',
        'privacy_2026_09_19' => 'The privacy policy now lists exactly what is kept when a local card is saved: the encrypted token, the last four digits of the card number, the card type and its expiry date, and a masked telephone number. The card number and the CVV code are not stored.',
        'privacy_2026_09_18' => 'The privacy policy no longer describes a separate withdrawal of consent or a paused-account state. Accepting the documents is part of registering, and an account holder who no longer agrees deletes the account.',
    ],
    'archive' => [
        'title' => 'Previous versions',
        'description' => 'Every published version of :document, with the date it took effect. The text in force today stays on the document page.',
        'title_for' => 'Previous versions of :document',
        'version_title' => ':document, version :version',
        'link' => 'Previous versions',
        'current_document' => 'Current document',
        'effective_label' => 'In effect from',
        'current_badge' => 'In force now',
        'open' => 'Read this version',
        'no_summary' => 'No change summary was published for this version.',
        'empty_title' => 'No archived versions yet',
        'empty_text' => 'This document has no archived version yet, so only the text in force today is available.',
        'only_current' => 'Only the version in force has been archived so far, so there is no earlier version to read yet.',
        'past_notice' => 'This is an archived version, in effect from :date. It is not the text in force today.',
        'current_notice' => 'This is the archived text of the version in force today, effective from :date.',
        'missing_locale_title' => 'This version is not available in your language',
        'missing_locale_text' => 'This version was not published in the language you are reading the site in. Open the current document or switch the interface language.',
        'changes' => [
            'title' => 'What changed',
            'description' => 'The latest changes to the platform documents, newest first.',
            'empty_title' => 'No changes published yet',
            'empty_text' => 'When a document is republished, what changed appears here with its date.',
        ],
    ],
    'pages' => [
        'offer' => [
            'title' => 'Public Offer',
            'icon' => 'article',
            'description' => 'The core service terms for EduGames.uz, including platform scope, paid access activation, and how users accept the offer.',
            'sections' => [
                [
                    'title' => '1. Scope of the offer',
                    'body' => 'This public offer defines the general terms for using EduGames.uz. By registering, purchasing a plan, or continuing to use the platform, the user confirms acceptance of these conditions.',
                ],
                [
                    'title' => '2. Platform services',
                    'body' => "EduGames.uz provides educational games, interactive tests, materials, profile tools, blog content, video lessons, and related support services. Some features are available publicly, while others require an account or an active paid plan. EduGames.uz is the only seller on this platform: what is sold here is access to an EduGames.uz plan, offered by EduGames.uz in its own name, and apart from the payment provider that acts as the seller of record for a payment method, as section 6 describes, nobody else sells on the platform. The platform is not a marketplace. Users cannot offer, sell or resell anything through it, neither to each other nor to visitors, and the platform never collects a payment on behalf of a user or of a third-party seller. A game set, a question set or any other material a user creates is a tool for that user's own teaching and not a product the platform puts up for sale; the user is paid nothing for it.",
                ],
                [
                    'title' => '3. Account and access',
                    'body' => 'Users are responsible for the accuracy of the data they provide during registration and for keeping account credentials secure. The platform may limit, suspend, or terminate access when abuse, fraud, or rule violations are detected.',
                ],
                [
                    'title' => '4. Paid plans, activation and automatic renewal',
                    'body' => 'The price, duration and contents of a plan are shown on the pricing and checkout pages. The number of new game sets is limited per month by plan: :plus_game_sets per month on Plus, :premium_game_sets per month on Premium and :team_game_sets per month on Team; the allowance renews every month counted from the day the paid period started, and deleting a set does not return it. On VIP, game sets are unlimited for normal teaching use; to prevent abuse, up to :fair_use_sets new game sets can be created in any :fair_use_days-day period, and deleted sets count toward this number. If you need more, you can request it through support. The price for paying by international card may be higher than for the other payment methods; the difference is shown as its own line on the checkout page before the payment is confirmed. Once the provider confirms the payment, the selected plan activates on the account under the current plan rules. A plan bought by international card is set up as a subscription: when the plan period ends, the same card is charged the same amount again automatically. The amount and the renewal period — one, three or twelve months — are shown before payment and the user confirms them before the payment begins. If a renewal charge does not go through, the payment provider retries it for a set period; if it still does not go through within that period, the plan ends. The amount charged for an existing subscription stays the amount it was opened at; a later change to the plan price does not by itself affect it. Prices are shown in Uzbek soum, and that is the figure on the checkout page. On an international card payment the seller of the transaction processes the payment in its own settlement currency at its own exchange rate, so the soum amount that reaches the card can differ slightly from the figure shown and can differ from one renewal to the next; the amount that stays fixed for an existing subscription is the one in the seller settlement currency. The card issuer may apply a conversion of its own on top of that. You cancel the subscription from the payments page in your account. After cancellation no further charge is made and the plan keeps working until the end of the period already paid for. When paying with a local card (Uzcard or Humo) the card is saved with Click and that payment switches automatic renewal on: the saved card is charged for the next period one day before the current one ends. If automatic renewal is switched off, the plan stops when the period ends and nothing more is charged. The amount stays the amount the subscription opened at: a later change to the plan price does not affect it. A discount code the user enters applies to the first payment only, and renewals are charged at the full price. A personal offer the platform itself grants is the exception: a subscription opened on such an offer keeps its reduced amount on every renewal, and that amount stays the amount the subscription opened at. If a charge fails it is retried up to three times; if none succeeds, the plan ends. Automatic renewal can be switched off at any time on the payments page in the account, and the saved card can be removed there entirely.',
                ],
                [
                    'title' => '5. Plan expiry and access to your materials',
                    'body' => 'The following applies once a paid plan period ends:',
                    'items' => [
                        'Materials the user created are not deleted automatically. They stay open to read and to play within the platform features.',
                        'The account falls back to the allowance set for the free plan. The free allowance is granted once per account and is not renewed periodically.',
                        'Editing materials above the free allowance is restricted until an active paid plan is restored. Everything else stays open: reading, playing, making a set public or private, and deleting it.',
                        'The user keeps the right to delete their own materials at any time. Deleting a material does not restore an allowance already used under the free plan and does not grant a new one.',
                        'When a paid plan is activated again, editing is restored within the terms of that plan.',
                    ],
                ],
                [
                    'title' => '6. Seller of the transaction and payment documents',
                    'body' => 'Who the seller is depends on the payment method. With the local payment methods the seller is EduGames.uz. With an international card payment the payment provider Lemon Squeezy acts as the seller: the payment passes through it and the charge appears on the card statement as «LEMSQZY* EDUGAMESUZ». The seller of record is Link, LLC (formerly Lemon Squeezy LLC), a company registered in the United States and trading as Lemon Squeezy; its full particulars appear on the invoice it issues for that payment. Such a payment has two documents — the receipt EduGames.uz issues on the payments page in the account, and the invoice Lemon Squeezy issues in its own name. Both are downloaded from that payments page, the provider invoice when the provider issues one. Questions about the charge itself — the line on the card statement, the provider invoice, or a dispute about the payment — are answered by the payment provider and are reached through the invoice it issues; questions about the plan, the account and access are answered by EduGames.uz at the address in section 8. Whichever payment method is used, the only thing paid for is access to an EduGames.uz plan, and the supplier behind it is always EduGames.uz: apart from the payment provider named above, no part of a charged amount is collected for a user or for another seller. Apart from a refund under the refund policy, the platform pays users nothing — no fee, royalty, revenue share or other remuneration is paid to a user for content or for using the platform.',
                ],
                [
                    'title' => '7. Service availability',
                    'body' => 'The platform is maintained continuously, but temporary interruptions may occur because of maintenance, provider downtime, security checks, or technical faults. EduGames.uz may update, improve, or discontinue features when necessary.',
                ],
                [
                    'title' => '8. Communication',
                    'body' => 'Questions about this offer, service use, plan activation, or account-related issues can be sent to :email.',
                ],
            ],
        ],
        'refund' => [
            'title' => 'Refund Policy',
            'icon' => 'credit-card',
            'description' => 'Explains who may request a refund, the request window, the review target, and what happens after a decision.',
            'sections' => [
                [
                    'title' => '1. Eligible payments',
                    'body' => 'A refund request is available only to the authenticated account holder for a paid personal plan, whichever payment method was used. Organization licences are not refundable through this request process. For payments the user initiated, each account receives one refund in total for the entire lifetime of the account, across all such payments and all payment methods. An automatic renewal charge — one the user did not initiate at that moment, made by the subscription itself — does not count against it: at most two such charges may be refunded within any rolling 12 months, and that limit is counted separately from the one-off allowance above. The time limit in section 2 applies in both cases. Refunding one renewal charge does not cancel the subscription: it continues and the next renewal charge is made as scheduled. Only one request can be open at a time, and each payment can be the subject of one request only: once a decision has been recorded for a payment, it cannot be submitted again. A payment that was fully covered by a discount, and a payment whose confirmation time was never recorded, cannot be submitted. When the unused part of a payment has been credited towards the price of a higher plan, that payment cannot be refunded on its own while the payment for the higher plan stands. A refund of the payment for the higher plan can be requested under this policy.',
                ],
                [
                    'title' => '2. Request window',
                    'body' => 'Submit the request no later than seven calendar days after the payment confirmation time, calculated in Asia/Tashkent time. The seventh calendar day is included, and the window closes at the end of that day.',
                ],
                [
                    'title' => '3. How to submit',
                    'body' => 'Sign in, open the payments page of your account, and use the refund request control on the payment concerned, stating the reason. Submitting opens a support ticket automatically, and the review is handled inside that ticket. A refund request cannot be registered any other way.',
                ],
                [
                    'title' => '4. Review target',
                    'body' => 'Support aims to record a decision within three business days. Saturdays and Sundays are not business days, and a deadline that falls on an official public holiday moves to the next working day. A rejected request is answered in the same support ticket with the written reason for the decision.',
                ],
                [
                    'title' => '5. Approval and settlement',
                    'body' => 'An approved refund returns the full amount of that payment; it is never partial and never prorated. How the money comes back depends on how it was paid. For a payment made by international card the seller of the transaction returns it to the same card the payment was made with, so no bank details are asked for; the provider states that a refund can take up to ten days to appear on the card statement. For the local payment methods there is no automatic reversal: after approval, support asks in the same support ticket for the bank details needed to return the money, and staff make the transfer manually. The time such a transfer takes to arrive depends on the banking channel, which EduGames.uz does not control.',
                ],
                [
                    'title' => '6. Security notice',
                    'body' => 'For the local payment methods support may ask for the card or account number that should receive the transfer, and only inside the official support ticket; a refund of an international card payment needs no such details and support does not ask for them. Never send a password, a one-time SMS code, a CVV/CVC security code, a card PIN, or the card expiry date together with the security code; staff never ask for any of them.',
                ],
                [
                    'title' => '7. Contact',
                    'body' => 'Questions about this policy, or about a request already submitted, can be sent to :email. The request itself is registered only through the control described in section 3.',
                ],
            ],
        ],
        'privacy' => [
            'title' => 'Privacy Policy',
            'icon' => 'shield-check',
            'description' => 'What user data is collected, why it is processed, how account deletion works, and when limited sharing with third parties can occur.',
            'sections' => [
                [
                    'title' => '1. General principles',
                    'body' => 'EduGames.uz processes user data to operate the platform, maintain security, deliver paid and free features, improve service quality, and support account management. This page explains what data may be stored and how that data is used.',
                ],
                [
                    'title' => '2. Data that may be collected',
                    'items' => [
                        'Profile data such as name, username, email address, country, avatar, and account preferences.',
                        'Authentication and security data such as password hash, session records, login history, device-related information, verification attempts, and account-protection logs.',
                        'User-created content such as games, tests, materials, topics, support messages, attachments, and other educational content created inside the platform.',
                        'Operational data such as IP address, browser and device details, notification history, and activity records required for security, moderation, and troubleshooting.',
                        'Billing and plan data such as selected plan, payment references, provider response records, promo usage, and subscription status history.',
                        'Refund-request data such as the reason you write when submitting a request, which is stored encrypted, and, after an approval of a refund of a payment made by a local payment method, the bank or card details support asks for inside the support ticket so that staff can make the transfer by hand. A refund of an international card payment returns to the same card through the payment provider, so no such details are collected.',
                        'Library reading data such as which titles an account opened, counted once per book per day, the last page reached, and the titles it bookmarked; the opening records are removed :library_event_days days later.',
                        "Data from visitors who are not signed in, tied to a long-lived identifier kept in the browser rather than to an account. It covers free-game entries, such as the player name typed before a round and the score achieved, which are used only for that game's leaderboard and are removed :guest_days days after the round; and library preview openings, which record which titles that browser opened, counted once per book per day, alongside a hashed form of the address and browser signature the opening came from. The library records exist to count the openings and to apply the daily limit on how many titles a visitor may preview, and they are removed :library_event_days days later; a visitor's reading position is kept in the browser itself and not on our servers.",
                        "Chess ratings: a player's handle (the username), chess rating, league and number of games appear on the chess ratings page, which anyone can open without signing in and which search engines may index.",
                        'Chess reports: when one player reports another, the report stores the game, the identifiers of both accounts, the reason chosen from a fixed list, and the time it was sent; an administrator reads it. A report is deleted when either account is deleted.',
                    ],
                ],
                [
                    'title' => '3. Why the data is used',
                    'items' => [
                        'To register accounts, authenticate users, and protect access to the platform.',
                        'To deliver educational games, materials, video lessons, blog access, and other user-facing features.',
                        'To process subscriptions, verify payments, detect abuse, and handle billing or refund support requests.',
                        'To review technical issues, investigate suspicious activity, and improve platform stability and service quality.',
                        'To suggest regional defaults from connection data when needed, while keeping profile changes under user control.',
                        'To send account, security and billing messages to the address on the account, and to send product updates about features and releases, offers and promotions, and community messages, each of which the account holder can switch off at any time.',
                    ],
                ],
                [
                    'title' => '4. Cookies, sessions, and analytics',
                    'body' => 'The platform uses required cookies and session technologies for sign-in state, account security, rate limiting, and core functionality. Analytics or traffic-measurement tools may also be used to understand usage trends and improve performance. Disabling required cookies may cause parts of the platform to stop working correctly.',
                ],
                [
                    'title' => '5. Account deletion',
                    'body' => 'Users can request account deletion from account settings. Email/password accounts require current-password confirmation, and Google-linked accounts require the appropriate Google confirmation flow.',
                    'items' => [
                        'After deletion, the account profile, user-created content, support history, and attached files that belong to the account may be removed from the platform.',
                        'Support tickets, the messages inside them, and refund-request records are an exception: they are kept as billing and dispute evidence, are not removed when the account is deleted, and no automatic process prunes them; the files attached to those messages are removed with the account.',
                        'Related activity, login, notification, referral, and billing-side platform records may also be cleaned where removal is supported by the relevant system flow.',
                        'Deletion is treated as irreversible at the application level. After completion, the user is signed out and can no longer access the deleted account.',
                        'Some records retained by payment providers, infrastructure services, or analytics vendors may remain subject to their own legal, operational, or retention requirements.',
                        'The record that the legal documents were accepted is kept after deletion as evidence of that acceptance; the IP address and browser identifier stored with it are cleared. On live accounts those identifiers are cleared automatically :days days after acceptance.',
                        'There is no separate withdrawal of consent on this platform, and no paused-account state. Accepting the documents is part of registering, so an account either holds that acceptance or is deleted: an account holder who no longer agrees deletes the account from the profile, as set out above.',
                        'After a sign-out, a ban or an account deletion, a chess connection that is already open can stay open for up to 300 seconds before it ends.',
                    ],
                ],
                [
                    'title' => '6. Storage and limited sharing',
                    'body' => 'EduGames.uz uses technical and organizational safeguards to reduce unauthorized access. When required to operate the service, limited data may be shared with hosting, email, payment, analytics, and related infrastructure providers strictly within the scope needed to deliver the platform.',
                    'items' => [
                        'EduGames.uz does not store the card number or the CVV code. On an international card payment the card details never reach EduGames.uz at all: the card number and the e-mail address are entered on the page the payment provider serves itself, and only a reference to the purchase and the customer identifier the provider returns pass between the two.',
                        'When a local card is saved for automatic renewal, the card number is entered on a page EduGames.uz serves and passed on to the payment system but is not stored; what is stored is the encrypted token the payment system returns, the last four digits of the card number, the card type and its expiry date, and a masked telephone number. A saved card can be removed at any time on the payments page.',
                        'E-mail is sent from a mail server operated by EduGames.uz. If that server cannot deliver a message, an external e-mail delivery provider may be used instead, and the recipient address and the message content are passed to it.',
                        'Where an account holds a place under an organization licence, the administrators of that organization see the account name, e-mail address, and per-feature usage of the places they pay for.',
                        'When an account holder connects Telegram notifications, the title, text and link of each notification sent to Telegram are passed to Telegram Messenger, which delivers them to the linked Telegram account; this applies only to accounts that have linked Telegram.',
                        'When a teacher generates crossword or topic tasks with artificial intelligence, the words entered, the topic text and the subject and grade names given are sent to OpenAI (USA) to create the task; do not enter personal data in these texts.',
                    ],
                ],
                [
                    'title' => '7. Service e-mail',
                    'body' => 'The e-mail address on the account is used to send messages about the service. Those messages fall into four kinds, and the account holder decides which of them arrive.',
                    'items' => [
                        'Account and security messages, such as sign-in alerts, verification, receipts and account changes, are part of the service, are always delivered, and cannot be switched off while the account exists.',
                        'Product updates about features and releases, offers and promotions, and community messages are sent to the address on the account without a separate request. The three kinds are independent: switching one off leaves the other two running.',
                        'Once the account holder has switched one of those three kinds off, it is switched back on only at their own request. The operator may record that request when it holds evidence of it, and the source and that evidence are stored in the log below; a refusal the account holder made themselves can never be overturned by the operator.',
                        'Product updates, offers and community messages can be stopped in two ways: the unsubscribe link carried by every such message, which works without signing in, and the e-mail settings in the profile under Security. Account and security messages carry no such link.',
                        'Each choice is stored twice: as the current setting on the account, and as an entry in a log that is never overwritten. The entry records the category, the choice, where it came from, any evidence note and the administrator who recorded it, the interface language, a one-way hash of the IP address, and the time. The current setting is kept while the account exists and is deleted with it. The log entry is not deleted: it stays as the record of how that address came to be mailed, and when the account is deleted the interface language and the IP hash are cleared from it.',
                        'An address that a mailbox provider rejects permanently, or that is reported as unwanted, is added to a block list, and no further product update, offer or community message is sent to it. Account, security and billing messages — sign-in alerts, password resets, receipts and other service notices — continue to be delivered as described above. That list stores a one-way hash of the address rather than the address itself, keeps the hash for :suppression_days days from the day it was recorded, and keeps it after the account is deleted; while the account exists the entry is linked to it so that bulk mail can exclude it, and that link is removed when the account is deleted.',
                        'When a payment is made by international card, the payment provider may send the user messages in its own name — a payment receipt, or a notice that a card charge did not go through. Such messages are not sent on behalf of EduGames.uz and are not among the kinds listed above: they cannot be controlled through EduGames.uz profile settings or the unsubscribe link.',
                    ],
                ],
                [
                    'title' => '8. Contact',
                    'body' => 'Questions about privacy, data handling, or account-related data review can be sent to :email.',
                ],
            ],
        ],
        'terms' => [
            'title' => 'Terms of Use',
            'icon' => 'lock',
            'description' => 'Rules for account use, acceptable behavior, content ownership, paid access, and the limits of platform responsibility.',
            'sections' => [
                [
                    'title' => '1. Acceptance of terms',
                    'body' => 'By using EduGames.uz, the user agrees to these terms. If the user does not accept them, the platform should not be used.',
                ],
                [
                    'title' => '2. Account responsibility',
                    'body' => 'Users are responsible for maintaining the confidentiality of their credentials and for activity performed through their account. The platform may restrict access where security abuse, impersonation, or repeated rule violations are detected.',
                ],
                [
                    'title' => '3. Acceptable use',
                    'body' => 'The platform must not be used for unlawful activity, fraud, credential abuse, harmful automation, spam, or misuse of educational or billing features. Users must not attempt to bypass technical, security, or plan-related restrictions.',
                ],
                [
                    'title' => '4. Content and intellectual property',
                    'body' => 'Platform-owned branding, interface assets, and protected service content remain the property of EduGames.uz or its licensors. Users remain responsible for the content they create or upload and must ensure they have the rights to use it.',
                    'items' => [
                        'Users keep ownership of the content they create or upload to the platform.',
                        'Users grant the platform a non-exclusive, royalty-free licence without territorial limitation, to the extent needed to provide the service: to store, technically process and display that content and to let other users work with it within the platform features. The licence is limited to those purposes.',
                        'The licence above is granted so the service can be provided and for nothing else: it is not a sale, a distribution deal or an agency arrangement. EduGames.uz does not offer user content for sale, does not license it to anyone outside the platform features described above, and pays no fee, royalty, revenue share or other remuneration for it. Users likewise cannot use the platform to sell content, an account, or access to it, neither to other users nor to visitors.',
                        'When an account is deleted, the data identifying its holder is removed from the content. Content that was already published may be retained for technical and service purposes.',
                    ],
                ],
                [
                    'title' => '5. Paid services',
                    'body' => 'The following principles apply to subscriptions and other paid features:',
                    'items' => [
                        'The price, duration and contents are shown in the current plan information.',
                        'Plan features activate once the payment is confirmed. With a one-time payment the plan ends when the purchased period ends; with a subscription the period end triggers an automatic charge and the plan continues; if that charge does not go through the payment provider retries it for a set period, and the plan ends only if it still does not go through within that period.',
                        'Refund decisions follow the refund policy, provider limitations and the facts of each case.',
                        'When a plan period ends the materials are not deleted: they stay open to read and to play, while editing the materials above the free allowance is restricted until an active plan is restored. The free allowance is granted once per account, and deleting a material does not restore an allowance already used.',
                    ],
                ],
                [
                    'title' => '6. Service changes and interruptions',
                    'body' => 'EduGames.uz may modify features, pricing, interfaces, or technical flows when necessary. The platform may also experience downtime or degraded performance due to maintenance, provider outages, or security-related actions.',
                ],
                [
                    'title' => '7. Limitation of liability',
                    'body' => 'EduGames.uz works to provide a reliable service but does not guarantee uninterrupted availability in all circumstances. To the maximum extent permitted by applicable rules, liability for indirect loss, downtime effects, or third-party provider failures is limited.',
                ],
                [
                    'title' => '8. Service e-mail',
                    'body' => 'The account holder receives service e-mail at the address on the account. Account, security and billing messages are part of the service and are always delivered. Product updates, offers and promotions, and community messages are sent to the address on the account without a separate request. Those three kinds can be stopped at any time through the unsubscribe link in the message or the e-mail settings in the profile, and stopping them does not affect account, security or billing messages. The privacy policy describes what is recorded when such a choice is made. When a payment is made by international card, the payment provider may send the user messages in its own name — a payment receipt, or a notice that a card charge did not go through. Such messages are not sent on behalf of EduGames.uz and are not among the kinds listed above: they cannot be controlled through EduGames.uz profile settings or the unsubscribe link.',
                ],
                [
                    'title' => '9. Contact',
                    'body' => 'Questions about the terms of use can be sent to :email.',
                ],
            ],
        ],
        'cookies' => [
            'title' => 'Cookie Policy',
            'icon' => 'authentication',
            'description' => 'Which cookies are required for the platform, how analytics-related tools may be used, and what changes if cookies are disabled.',
            'sections' => [
                [
                    'title' => '1. Required cookies',
                    'body' => "EduGames.uz uses required cookies and session storage for login state, fraud protection, CSRF/session integrity, language or region continuity, and other essential platform functions. A separate long-lived cookie is set for visitors who are not signed in: it holds a random identifier that keeps that visitor's own score on a free game's leaderboard between rounds and that also identifies the library titles the browser opens, so those openings can be counted and the daily limit on previewing titles applied. It carries no profile data; the ranking rows it points at are removed :guest_days days after the round, and the library opening records :library_event_days days after the opening.",
                ],
                [
                    'title' => '2. Performance and analytics',
                    'body' => 'Analytics or measurement technologies may be used to understand traffic patterns, feature usage, and service quality. This data helps diagnose issues and improve the platform experience over time. If you arrive through a marketing link, one cookie records which campaign it was, for :attribution_days days, so the campaign can be credited with your registration; it is not used to profile you or shared with the owner of the campaign.',
                ],
                [
                    'title' => '3. Browser controls',
                    'body' => 'Users can manage cookies through browser settings. However, disabling required cookies may prevent authentication, payment-related flows, or other core parts of the platform from working correctly.',
                ],
            ],
        ],
    ],
];

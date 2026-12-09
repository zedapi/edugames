<?php

return [
    'title' => 'Notifications',
    'common' => [
        'thanks_service' => 'Thank you for using EduGames.uz.',
        'thanks_choice' => 'Thank you for choosing EduGames.uz.',
        'thanks_support' => 'Thank you for supporting us.',
    ],
    'page_title' => 'Notifications',
    'page_subtitle' => 'Your latest alerts and updates appear here.',
    'view_all' => 'View all',
    'mark_all_read' => 'Mark all as read',
    'all_marked_read' => 'All notifications were marked as read.',
    'delete' => 'Delete',
    'deleted' => 'Notification deleted.',
    'delete_confirm_title' => 'Delete notification?',
    'delete_confirm_text' => 'This notification will be permanently deleted.',
    'delete_confirm_yes' => 'Delete',
    'delete_confirm_no' => 'Cancel',
    'summary' => ':total notifications, :unread unread',
    'summary_no_unread' => ':total notifications',
    'empty_title' => 'Nothing here yet',
    'empty_text' => 'New messages will appear here.',
    'empty_message' => 'No message content is available.',
    'back_to_notifications' => 'Back to notifications',
    'read' => 'Read',
    'unread' => 'Unread',
    'open_link' => 'Open link',
    'browser_push' => [
        'title' => 'Browser push',
        'description' => 'Receive important notifications even when this tab is closed.',
        'enable' => 'Enable',
        'disable' => 'Disable',
        'enabled' => 'Browser push is enabled for this device.',
        'disabled' => 'Browser push is currently off for this device.',
        'unsupported' => 'This browser does not support push notifications.',
        'blocked' => 'Notification permission is blocked. Enable it in your browser settings.',
        'syncing' => 'Checking status...',
        'prompt' => 'Turn it on to receive instant alerts in your browser.',
        'subscribed' => 'Browser push enabled.',
        'unsubscribed' => 'Browser push disabled.',
        'enable_failed' => 'Browser push could not be enabled.',
        'disable_failed' => 'Browser push could not be disabled.',
    ],
    'untitled' => 'Untitled notification',
    'permission_request' => 'requests permission to change',
    'project' => 'Project',
    'minutes_ago' => ':count min ago',
    'types' => [
        'info' => 'Info',
        'success' => 'Success',
        'warning' => 'Warning',
        'error' => 'Error',
    ],
    'billing' => [
        'payment_success_title' => 'Payment completed successfully',
        'payment_success_started_title' => ':tarifname is now active',
        'payment_success_extended_title' => ':tarifname has been extended',
        'premium_eyebrow' => 'Your plan',
        'premium_valid_until' => 'Until :date',
        'premium_cta' => 'Explore your features',
        'payment_receipt_cta' => 'Payment history',
        'renew_cta' => 'Renew plan',
        'payment_success_message' => 'Congratulations — the <b>:plan</b> plan is now active on your account. Your :amount :currency payment was confirmed.',
        'payment_success_started_message' => 'Congratulations, <b>:name</b> — the <b>":tarifname"</b> plan is now active on your account.
Every <b>:tarifname</b> feature is open to you from this moment.
<b>Valid until:</b> :expire_date
<b>Amount paid:</b> :amount :currency
<a href=":support_url">If you did not make this payment, contact us right away</a>
<b>Payment ID:</b> <code>:payment_id</code>
<b>Payment method:</b> :provider · :platform
<b>:thanks</b>',
        'payment_success_extended_message' => 'Congratulations, <b>:name</b> — your <b>":tarifname"</b> subscription has been extended, with no interruption.
Every <b>:tarifname</b> feature stays open to you.
<b>New end date:</b> :expire_date
<b>Previous end date:</b> :previous_expire_date
<b>Amount paid:</b> :amount :currency
<a href=":support_url">If you did not make this payment, contact us right away</a>
<b>Payment ID:</b> <code>:payment_id</code>
<b>Payment method:</b> :provider · :platform
<b>:thanks</b>',
        'payment_failed_title' => 'Payment not completed',
        'subscription_renewal_held_title' => 'Payment not confirmed',
        'subscription_renewal_held_message' => 'We could not confirm your card renewal, so access has paused. You can pay again now. If the earlier charge still goes through, it is added to your plan as an extra period — nothing is lost.',
        'payment_success_queued_title' => ':tarifname renews on :start_date',
        'payment_success_queued_message' => 'Your <b>":tarifname"</b> renewal is paid. It starts on :start_date and runs until :expire_date; your current plan stays in force until then. Amount paid: :amount :currency. Payment ID: <code>:payment_id</code>.',
        'payment_failed_message' => 'We could not complete your :amount :currency payment for the :plan plan. Payment ID: :payment_id. Please try again or contact support.',
        'subscription_granted_title' => 'The :plan plan was assigned to you',
        'subscription_granted_message' => 'Congratulations, <b>:name</b> — the <b>":plan"</b> plan is now active on your account.
Everything the plan includes is open from this moment.
<b>Valid until:</b> :date
<b>Activation method:</b> assigned by :actor
<a href=":support_url">If you were not expecting this activation, contact us right away</a>
<b>:thanks</b>',
        'subscription_granted_payment_message' => 'Congratulations, <b>:name</b> — the <b>":plan"</b> plan is now active on your account.
Everything the plan includes is open from this moment.
<b>Valid until:</b> :date
<b>Amount:</b> :amount :currency
<b>Payment ID:</b> <code>:payment_id</code>
<b>Activated by:</b> :actor
<a href=":support_url">If you did not make this payment, contact us right away</a>
<b>:thanks</b>',
        'subscription_revoked_title' => 'Administrator revoked a subscription',
        'subscription_granted_queued_message' => 'Congratulations, <b>:name</b> — the <b>":plan"</b> plan starts on :start and runs until :date. Your current plan stays in force until then. Assigned by :actor. <a href=":support_url">If you were not expecting this, contact us right away</a>
<b>:thanks</b>',
        'subscription_granted_payment_queued_message' => 'Congratulations, <b>:name</b> — the <b>":plan"</b> plan starts on :start and runs until :date. Your current plan stays in force until then. Amount: :amount :currency. Payment ID: <code>:payment_id</code>. Assigned by :actor. <a href=":support_url">If you did not make this payment, contact us right away</a>
<b>:thanks</b>',
        'subscription_revoked_message' => ':actor revoked the :plan subscription on your account. Payment history was preserved. Contact support if you have questions.',
        'subscription_auto_renew_stopped_title' => 'Auto-renew was switched off',
        'subscription_auto_renew_stopped_message' => ':actor moved your account to the :plan plan. Auto-renew was switched off, because the price you agreed to no longer applies — pay for the next period to turn it back on.',
        'subscription_expiring_freeze_message' => 'Your :plan plan ends on :date. Remaining time: :days day(s). After that :sets of your sets stay open to read and play, but can no longer be edited. Renew early to keep editing them.',
        'subscription_ends_today_freeze_message' => 'Your :plan plan ends today, on :date. After that :sets of your sets stay open to read and play, but can no longer be edited. Renew now to keep editing them.',
        'subscription_lapsed_title' => 'Your plan has ended',
        'subscription_lapsed_message' => 'Your :plan plan ended on :date. Your sets are still here and can be played — renew to edit them again.',
        'subscription_lapsed_freeze_message' => 'Your :plan plan ended on :date, and :sets of your sets are now read-only. Nothing was deleted and they can still be played — renew to edit them again.',
        'subscription_plan_change_title' => 'Your plan changes soon',
        'subscription_plan_change_message' => 'Your :current plan ends on :date; then :next continues until :end.',
        'subscription_plan_change_charge_message' => 'Your :current plan ends on :date; around that date your saved card is charged for :next.',
        'subscription_plan_change_today_message' => 'Your :current plan ends today; then :next continues until :end.',
        'subscription_plan_change_today_charge_message' => 'Your :current plan ends today; the charge for :next on your saved card is still pending.',
        'subscription_plan_change_today_charge_title' => 'Your plan change is pending',
        'subscription_plan_change_today_title' => 'Your plan changes today',
        'subscription_expiring_title' => 'Your subscription is ending soon',
        'subscription_expiring_message' => 'Your :plan plan ends on :date. Remaining time: :days day(s). Renew early to keep uninterrupted access.',
        'subscription_ends_today_title' => 'Your subscription ends today',
        'subscription_ends_today_message' => 'Your :plan plan ends today, on :date. Renew now to keep access without interruption.',
        'free_expiring_title' => 'Your free period is ending soon',
        'free_expiring_message' => 'Your free period ends on :date. Remaining time: :days day(s). Choose a plan to keep creating and editing your games and materials.',
        'free_ends_today_title' => 'Your free period ends today',
        'free_ends_today_message' => 'Your free period ends today, on :date. Choose a plan to keep creating and editing; everything you have already made stays available.',
        'subscription_ended_title' => 'Your subscription has ended',
        'subscription_ended_message' => 'Your :plan subscription has ended and the paid features are no longer available. You can restore access at any time by choosing a plan.',
        'renewal_failed_title' => 'Automatic renewal failed',
        'renewal_failed_without_period_title' => 'Automatic renewal failed',
        'renewal_failed_message' => 'The automatic charge for :plan through :provider did not go through. The card will be retried automatically, and your access continues until :expire_date. Contact support if the card needs to be replaced.',
        'renewal_failed_without_period_message' => 'The automatic charge for :plan through :provider did not go through. The card will be retried automatically. Contact support if the card needs to be replaced.',
    ],
    'account' => [
        'new_device_title' => 'New device sign-in',
        'new_device_message' => "Your account was signed in from a browser we have not seen before.\n<b>Browser:</b> :device\n<b>Location:</b> :location\n<b>Time:</b> :time\nIf this was not you, change your password and end that active session in your profile.",
        'known_device_title' => 'Sign-in from a new location',
        'known_device_message' => "Your account was signed in from a known browser, but on a network we have not seen before.\n<b>Browser:</b> :device\n<b>Location:</b> :location\n<b>Time:</b> :time\nIf this was not you, change your password and end that active session in your profile.",
        'verified_title' => 'Account verified',
        'verified_message' => 'An administrator verified your account. Verification-gated features are now available.',
        'unverified_title' => 'Verification status updated',
        'unverified_message' => 'An administrator removed your verified status. Contact support if you need help.',
        'banned_title' => 'Account access restricted',
        'banned_message' => 'An administrator temporarily restricted access to your account. Contact support if you believe this is a mistake.',
        'unbanned_title' => 'Account access restored',
        'unbanned_message' => 'An administrator restored access to your account. You can sign in again.',
        'role_changed_title' => 'Account role updated',
        'role_changed_message' => 'An administrator changed your account role to :role.',
        'password_changed_title' => 'Account password changed',
        'password_changed_message' => ':actor changed your account password from the admin panel. Existing sessions were revoked.',
        'email_preferences_title' => 'E-mail preferences changed',
        'email_preferences_message' => 'An administrator changed which e-mail categories your account receives. You can review and change them yourself in your profile.',
        'password_reset_requested_title' => 'Password reset requested',
        'password_reset_requested_message' => ':actor requested a password reset from the admin panel. Reset instructions were sent to your email address.',
        'email_changed_title' => 'Account email address changed',
        'email_changed_message' => 'The email address for your account was changed to :email. If this was not you, contact support immediately.',
        'placeholder_email_title' => 'Add your email address',
        'placeholder_email_message' => 'Your account was moved from the old site without an email address. Add your real email in your profile so you can reset your password and receive important messages.',
    ],
    'senders' => [
        'system' => 'System',
        'admin' => 'Administrator',
        'operator' => 'Operator',
        'user' => 'User',
    ],
    'relative' => [
        'second' => '{1} :count second|[2,*] :count seconds',
        'minute' => '{1} :count minute|[2,*] :count minutes',
        'hour' => '{1} :count hour|[2,*] :count hours',
        'day' => '{1} :count day|[2,*] :count days',
        'month' => '{1} :count month|[2,*] :count months',
        'year' => '{1} :count year|[2,*] :count years',
        'ago' => 'ago',
        'from_now' => 'from now',
    ],
    'email_categories' => [
        'transactional' => 'Account and security',
        'transactional_help' => 'Sign-in alerts, receipts and account changes.',
        'updates' => 'Product updates',
        'updates_help' => 'News about features, releases and service changes.',
        'promotions' => 'Offers and promotions',
        'promotions_help' => 'Discounts, campaigns and seasonal offers.',
        'social' => 'Community',
        'social_help' => 'Activity from teachers and groups you follow.',
    ],
    'email' => [
        'greeting' => 'Hello, :name',
        'open' => 'Open',
        'unsubscribe' => 'Unsubscribe',
        'category_note_opt_out' => 'You are receiving this as an :category message for your account. You can turn these off at any time.',
        'sender_note' => 'Sent by :app.',
        'unsubscribe_confirm_title' => 'Unsubscribe from :category?',
        'unsubscribe_confirm_description' => 'You will stop receiving these messages: :category',
        'unsubscribe_action' => 'Unsubscribe',
        'unsubscribed_title' => 'You are unsubscribed',
        'unsubscribed_description' => 'We will no longer send you :category messages.',
        'resubscribe_action' => 'Subscribe again',
        'back_home' => 'Home',
        'unsubscribed_status' => 'Your choice is saved.',
        'resubscribed_status' => 'Your choice is saved.',
        'acting_on_address' => 'This applies to :email',
        'all_preferences' => 'All preferences',
        'link_expired_title' => 'This link no longer works',
        'link_expired_description' => 'Unsubscribe links expire and open only from the message they arrived in. Open your preferences to change what you receive.',
        'transactional_note' => 'Account and security messages are always delivered and cannot be turned off.',
    ],
];

<?php

return [
    'eyebrow' => 'Questions and answers',
    'title' => 'Frequently asked questions',
    'subtitle' => 'Answers to the questions we are asked most about using the platform, the account, materials and payments.',
    'contact_title' => 'Did not find your answer?',
    'contact_text' => 'Write to support: the answer arrives inside your own ticket.',
    'contact_action' => 'Contact support',
    'sections' => [
        'platform' => [
            'title' => 'About the platform',
        ],
        'games' => [
            'title' => 'Games and sets',
        ],
        'account' => [
            'title' => 'Account and signing in',
            'items' => [
                'password' => [
                    'question' => 'How do I change my password?',
                    'answer' => 'On the profile page, open the security tab, press the change-password button and enter your current password and the new one. The new password needs at least 8 characters with at least one letter and one digit, and it has to differ from the old one. Once it is saved, the sessions on your other devices end. An account created through Google that never set a password is not asked for a current one and confirms through Google instead. If the sign-in happened a while ago, your identity is confirmed once more before the dialog opens.',
                ],
                'password_forgot' => [
                    'question' => 'What do I do if I forgot my password?',
                    'answer' => 'Use the "forgot password" link on the sign-in page: a confirmation code is sent to the e-mail address of the account and you set a new password with it. A code is valid for 15 minutes.',
                ],
                'email' => [
                    'question' => 'Can I change my e-mail address?',
                    'answer' => 'Yes. On the profile page open the edit-details dialog and enter the new address in its e-mail block; the confirmation code is sent to the new address and is valid for 15 minutes. The address can be changed once in 14 days, counted from the day the current address was last confirmed - on a new account that is the day it was registered. The profile page shows how many days are left.',
                ],
                'language' => [
                    'question' => 'How do I switch the site language?',
                    'answer' => 'The language menu is in the top bar. When you are signed in, the chosen language is kept on your account. The site works in Uzbek, Russian, English, German and Spanish.',
                ],
                'sessions' => [
                    'question' => 'Can I see which devices signed in to my account?',
                    'answer' => 'The sessions tab of the profile page lists the devices; you can sign out one device or all the others. The history tab shows the recent sign-ins and the failed attempts.',
                ],
                'delete' => [
                    'question' => 'How is an account deleted?',
                    'answer' => 'The security tab of the profile page has the delete-account action. An account registered with an e-mail address confirms it with its current password; an account created through Google confirms it through Google. The profile and everything you had not published are removed and the account cannot be signed into again; the sets you had already published stay on the site (section 4 of the terms). An account with staff rights cannot delete itself.',
                ],
            ],
        ],
        'content' => [
            'title' => 'Materials, library and video',
            'title_without_videos' => 'Materials and library',
            'items' => [
                'materials' => [
                    'question' => 'What materials can I create?',
                    'answer' => 'The materials section creates crosswords, math crosswords, worksheets and topic assignments, and they can be downloaded for printing. Each creation counts against your plan limit for that material.',
                ],
                'saved' => [
                    'question' => 'Where are the materials I created kept?',
                    'answer' => 'In the saved materials section: they can be reopened, renamed, exported for printing, shared with a link or deleted.',
                ],
                'library' => [
                    'question' => 'How does the library work?',
                    'answer' => 'Library books are read in the browser itself, with nothing to install. Which books are open depends on the plan.',
                ],
                'videos' => [
                    'question' => 'Who publishes the video lessons?',
                    'answer' => 'Video lessons are watched in the video lessons section. Only accounts an administrator gave the right to can publish a lesson.',
                ],
            ],
        ],
        'billing' => [
            'title' => 'Plans and payments',
            'items' => [
                'payment_methods' => [
                    'question' => 'How do I pay for a plan?',
                    'answer' => 'You choose the plan on the pricing page and finish the payment on the checkout page. The available payment methods (Click, Paynet, Uzcard, Humo and others) are shown on the checkout page itself.',
                ],
                'receipt' => [
                    'question' => 'What if I need a payment receipt?',
                    'answer' => 'The payments page keeps a record of every payment, and the receipt can be downloaded from there.',
                ],
                'period' => [
                    'question' => 'When does my plan end and how much of my limits is left?',
                    'answer' => 'The current plan, the remaining period and the plan limits are shown in the dashboard.',
                ],
                'refund' => [
                    'question' => 'Can a payment be refunded?',
                    'answer' => 'The refund conditions are written on the refund policy page. A refund is requested by opening a support ticket.',
                ],
                'team' => [
                    'question' => 'Is there a licence for several teachers of a school or a centre?',
                    'answer' => 'Yes, a licence for several seats is bought from the team section of the pricing page, and larger organizations leave a separate enquiry. The licence is managed in the organization panel, where members, usage and billing are shown.',
                ],
            ],
        ],
        'support' => [
            'title' => 'Help',
            'items' => [
                'contact' => [
                    'question' => 'How do I reach support?',
                    'answer' => 'When you are signed in, a new ticket is opened in the support section. Without signing in you can write through the form on the contact page.',
                ],
                'reply' => [
                    'question' => 'Where do I see the answer?',
                    'answer' => 'The answer is written in the ticket itself and appears in the notifications on the site.',
                ],
            ],
        ],
    ],
];

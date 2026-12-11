<?php

namespace App\Mail\Search;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class SearchRebuildFailedMail extends Mailable
{
    public function envelope(): Envelope
    {
        return new Envelope(subject: __('search.rebuild_alert_subject'));
    }

    public function content(): Content
    {
        return new Content(text: 'emails.search.rebuild-failed');
    }
}

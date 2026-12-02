<?php

namespace App\Http\Controllers;

use App\Jobs\SendContactMessageAlertJob;
use App\Mail\ContactMessageMail;
use App\Models\ContactMessage;
use App\Support\SafeExternalFailure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Throwable;

class ContactController extends Controller
{
    public function show(): View
    {
        return view('pages.contact.show', [
            'title' => __('contact.title'),
        ]);
    }

    public function submit(Request $request): RedirectResponse
    {
        // Simple honeypot: bots fill hidden fields, humans leave them empty.
        if (filled($request->input('website'))) {
            return back()->with('status', __('contact.form.success'));
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email:rfc', 'max:150'],
            'message' => ['required', 'string', 'min:5', 'max:2000'],
        ], [], [
            'name' => __('contact.form.name'),
            'email' => __('contact.form.email'),
            'message' => __('contact.form.message'),
        ]);

        $recipient = trim((string) (config('edugames.contact.inbox') ?: config('mail.from.address')));

        // No inbox means nobody would ever read the message, so the visitor is told it
        // failed rather than shown a success the delivery never backed.
        if ($recipient === '') {
            Log::error('Contact message has no configured inbox');

            return back()
                ->withInput()
                ->with('error', __('contact.form.failed'));
        }

        // Stored before the send, so a message the mail server accepts but the mailbox
        // never shows still has one copy the operator can read.
        $record = ContactMessage::create([
            'uuid' => (string) Str::uuid(),
            'name' => $validated['name'],
            'email' => $validated['email'],
            'message' => $validated['message'],
            'locale' => app()->getLocale(),
        ]);

        $this->alertOperators($record);

        try {
            // sendNow: ContactMessageMail is ShouldQueue, so send() would only enqueue and
            // the catch below could never see a delivery failure the visitor is told about.
            Mail::to($recipient)->sendNow(new ContactMessageMail(
                senderName: $validated['name'],
                senderEmail: $validated['email'],
                body: $validated['message'],
                contentLocale: app()->getLocale(),
                clientIp: (string) $request->ip(),
            ));
        } catch (Throwable $e) {
            Log::warning('Contact message delivery failed', [
                'contact_message_id' => $record->id,
                ...SafeExternalFailure::context($e),
            ]);

            return back()
                ->withInput()
                ->with('error', __('contact.form.failed'));
        }

        $record->update(['mail_delivered_at' => now()]);

        return redirect()
            ->route('contact.show', ['locale' => app()->getLocale()])
            ->with('status', __('contact.form.success'));
    }

    /**
     * An absent chat id is the off switch, and it is read before the dispatch so a
     * disabled alert costs no queue push.
     */
    private function alertOperators(ContactMessage $record): void
    {
        if (trim((string) config('edugames.contact.telegram_chat_id')) === '') {
            return;
        }

        SendContactMessageAlertJob::dispatch($record->id);
    }
}

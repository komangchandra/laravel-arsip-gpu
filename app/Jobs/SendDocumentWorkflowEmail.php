<?php

namespace App\Jobs;

use App\Enums\DocumentStatus;
use App\Enums\SignRouteStatus;
use App\Models\Document;
use App\Models\DocumentEmailEvent;
use App\Models\User;
use App\Notifications\DocumentWorkflowNotification;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use RuntimeException;
use Throwable;

class SendDocumentWorkflowEmail implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 60;

    public int $uniqueFor = 3600;

    public function __construct(public int $eventId)
    {
        $this->onQueue(config('document_notifications.queue'));
        $this->afterCommit();
    }

    public function uniqueId(): string
    {
        return 'document-email-'.$this->eventId;
    }

    public function backoff(): array
    {
        return [60, 300];
    }

    public function handle(): void
    {
        DB::transaction(function (): void {
            $event = DocumentEmailEvent::query()->lockForUpdate()->find($this->eventId);
            if (! $event || $event->status !== 'pending') {
                return;
            }

            $recipient = User::find($event->recipient_id);
            // Serialize turn checks with workflow transitions until delivery finishes.
            $document = Document::query()->lockForUpdate()->find($event->document_id);
            $signingTurn = $event->type === 'signature_requested';
            $reason = null;
            if (! config('document_notifications.enabled')) {
                $reason = 'disabled';
            } elseif ($signingTurn && ! config('document_notifications.signing_turn_enabled')) {
                $reason = 'signing_turn_disabled';
            } elseif (! $recipient || ! filter_var($event->snapshot['email'], FILTER_VALIDATE_EMAIL)
                || $recipient->email !== $event->snapshot['email']) {
                $reason = 'recipient_unavailable_or_changed';
            } elseif ($signingTurn) {
                $route = $document?->signRoutes()->whereKey($event->sign_route_id)->first();
                if (! $document || $document->status !== DocumentStatus::WaitingForSignatures
                    || ! $route || $document->current_sign_route_id !== $route->id
                    || $route->status !== SignRouteStatus::Active || $route->user_id !== $recipient->id) {
                    $reason = 'signing_turn_expired';
                } elseif (Gate::forUser($recipient)->denies('sign', $document)) {
                    $reason = 'document_unavailable_or_forbidden';
                }
            } elseif (! $document || $document->created_by !== $recipient->id
                || Gate::forUser($recipient)->denies('view', $document)) {
                $reason = 'document_unavailable_or_forbidden';
            }

            if ($reason) {
                $event->update(['status' => 'skipped', 'reason' => $reason]);
                Log::info('Document email skipped.', ['event_id' => $event->id, 'reason' => $reason]);

                return;
            }

            try {
                Notification::route('mail', [$event->snapshot['email'] => $event->snapshot['recipient_name']])
                    ->notify(new DocumentWorkflowNotification($event));
            } catch (Throwable) {
                // Do not store SMTP exceptions that may contain credentials or message contents.
                Log::warning('Document email delivery failed.', ['event_id' => $event->id]);
                throw new RuntimeException('Document email delivery failed; check SMTP configuration and provider logs.');
            }

            $event->update(['status' => 'sent', 'sent_at' => now(), 'reason' => null]);
        });
    }

    public function failed(?Throwable $exception): void
    {
        DocumentEmailEvent::whereKey($this->eventId)->where('status', 'pending')
            ->update(['status' => 'failed', 'reason' => 'delivery_failed']);
        Log::error('Document email retries exhausted.', ['event_id' => $this->eventId]);
    }
}

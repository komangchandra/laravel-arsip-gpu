<?php

namespace App\Services;

use App\Jobs\SendDocumentWorkflowEmail;
use App\Models\Document;
use App\Models\DocumentEmailEvent;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class DocumentEmailService
{
    /** Called inside the workflow transaction while the document row is locked. */
    public function record(Document $document, string $type, ?User $actor = null, ?string $notes = null): void
    {
        $recipient = $document->creator()->first();
        $reason = ! config('document_notifications.enabled') ? 'disabled' : null;
        if (! $recipient || ! filter_var($recipient->email, FILTER_VALIDATE_EMAIL)) {
            $reason = 'recipient_unavailable';
        }

        $event = DocumentEmailEvent::create([
            'document_id' => $document->id,
            'recipient_id' => $recipient?->id,
            'sequence' => ((int) DocumentEmailEvent::where('document_id', $document->id)->max('sequence')) + 1,
            'type' => $type,
            'snapshot' => [
                'title' => $document->title,
                'recipient_name' => $recipient?->name,
                'email' => $recipient?->email,
                'occurred_at' => now()->toIso8601String(),
                'actor_name' => $actor?->name,
                'notes' => $notes,
            ],
            'status' => $reason ? 'skipped' : 'pending',
            'reason' => $reason,
        ]);

        if ($reason) {
            Log::info('Document email skipped.', ['event_id' => $event->id, 'reason' => $reason]);

            return;
        }

        DB::afterCommit(function () use ($event): void {
            try {
                SendDocumentWorkflowEmail::dispatch($event->id);
            } catch (Throwable) {
                // The scheduler recovers this persisted pending event if enqueueing fails.
                Log::warning('Document email enqueue failed; pending event retained.', ['event_id' => $event->id]);
            }
        });
    }
}

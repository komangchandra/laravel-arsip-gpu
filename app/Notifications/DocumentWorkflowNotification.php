<?php

namespace App\Notifications;

use App\Models\DocumentEmailEvent;
use Carbon\CarbonImmutable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Delivery is queued by SendDocumentWorkflowEmail, using one persisted event. */
class DocumentWorkflowNotification extends Notification
{
    public function __construct(public DocumentEmailEvent $event) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $fullSign = $this->event->type === 'full_sign';
        $signingTurn = $this->event->type === 'signature_requested';
        $url = rtrim(config('app.url'), '/').route(
            $signingTurn ? 'dashboard.documents.sign' : 'dashboard.documents.preview',
            $this->event->document_id, false
        );

        return (new MailMessage)
            ->subject($signingTurn ? 'Dokumen menunggu tanda tangan Anda' : ($fullSign ? 'Dokumen Anda telah Full Sign' : 'Dokumen Anda perlu revisi'))
            ->view('mail.document-workflow', [
                'snapshot' => $this->event->snapshot,
                'fullSign' => $fullSign,
                'signingTurn' => $signingTurn,
                'occurredAt' => CarbonImmutable::parse($this->event->snapshot['occurred_at'])
                    ->timezone(config('app.timezone'))->format('d-m-Y H:i:s T'),
                'url' => $url,
            ]);
    }
}

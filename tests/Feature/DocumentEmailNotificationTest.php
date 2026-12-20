<?php

use App\Enums\DocumentStatus;
use App\Jobs\SendDocumentWorkflowEmail;
use App\Models\Category;
use App\Models\Document;
use App\Models\DocumentEmailEvent;
use App\Models\User;
use App\Notifications\DocumentWorkflowNotification;
use App\Services\DocumentSigningService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function () {
    Queue::fake();
    Storage::fake('documents');
    Storage::fake('public');
    // This suite isolates uploader notifications; turn notifications have their own suite.
    config(['document_notifications.enabled' => true, 'document_notifications.signing_turn_enabled' => false]);
});

function emailRouting(int $signers = 1): array
{
    $uploader = User::factory()->create();
    $users = User::factory()->count($signers)->create();
    $document = Document::factory()->for($uploader, 'creator')->create();
    $service = app(DocumentSigningService::class);
    $service->updateRouting($document, $uploader, $users->modelKeys());
    $service->start($document);

    return [$document, $uploader, $users, $service];
}

it('queues full sign only after the final signer and delivers only to the uploader', function (int $count) {
    Notification::fake();
    [$document, $uploader, $signers, $service] = emailRouting($count);
    foreach ($signers as $index => $signer) {
        $service->recordSignature($document, $signer, 'documents/signed.pdf');
        expect(DocumentEmailEvent::count())->toBe($index === $count - 1 ? 1 : 0);
    }
    $event = DocumentEmailEvent::sole();
    expect($event->recipient_id)->toBe($uploader->id)->and($event->type)->toBe('full_sign');
    Queue::assertPushed(SendDocumentWorkflowEmail::class, 1);
    $job = new SendDocumentWorkflowEmail($event->id);
    $job->handle();
    $job->handle();
    Notification::assertSentOnDemand(DocumentWorkflowNotification::class, function ($notification, $channels, $notifiable) use ($uploader) {
        return $channels === ['mail'] && $notifiable->routes['mail'] === [$uploader->email => $uploader->name];
    });
    Notification::assertCount(1);
    expect($event->fresh()->status)->toBe('sent');
    expect(fn () => $service->recordSignature($document, $signers->last(), 'again.pdf'))->toThrow(HttpException::class);
    expect(DocumentEmailEvent::count())->toBe(1);
})->with([1, 2]);

it('does not treat a legacy signed status or incomplete route evidence as full sign', function () {
    Document::factory()->create(['status' => DocumentStatus::Signed]);
    [$document, , $signers, $service] = emailRouting();
    $document->update(['routing_started_at' => null]);
    $service->recordSignature($document, $signers->first(), 'signed.pdf');
    expect(DocumentEmailEvent::count())->toBe(0);
    Queue::assertNothingPushed();
});

it('preserves the exact revision event and escapes mail contents', function () {
    [$document, $uploader, $signers, $service] = emailRouting(2);
    $document->update(['title' => '<script>title</script>']);
    $service->requestRevision($document, $signers->first(), '<b>Perbaiki nominal</b>');
    $event = DocumentEmailEvent::sole();
    $document->refresh()->update(['title' => 'Changed title', 'status' => DocumentStatus::Cancelled]);
    $mail = (new DocumentWorkflowNotification($event))->toMail($uploader);
    $html = view($mail->view, $mail->viewData)->render();
    expect($event->snapshot['actor_name'])->toBe($signers->first()->name)
        ->and($mail->subject)->toBe('Dokumen Anda perlu revisi')
        ->and($html)->toContain('&lt;script&gt;title&lt;/script&gt;', '&lt;b&gt;Perbaiki nominal&lt;/b&gt;', 'kondisi terbaru dokumen dapat berubah')
        ->not->toContain('<script>', '<b>Perbaiki nominal</b>', 'Changed title');
});

it('records revision from both permitted edit paths without repeating an existing transition', function (bool $started) {
    $uploader = User::factory()->create();
    $category = Category::create(['name' => 'Email revisions', 'description' => '-']);
    $document = Document::factory()->for($uploader, 'creator')->create(['category_id' => $category->id]);
    if ($started) {
        $service = app(DocumentSigningService::class);
        $service->updateRouting($document, $uploader, [User::factory()->create()->id]);
        $service->start($document);
    }
    $input = ['title' => $document->title, 'category_id' => $category->id];
    $input += $started ? ['action' => 'request_revision'] : ['status' => 'needs_revision'];
    $this->actingAs($uploader)->put(route('dashboard.documents.update', $document), $input)->assertSessionHasNoErrors()->assertRedirect();
    $event = DocumentEmailEvent::sole();
    expect($event->snapshot['actor_name'])->toBe($uploader->name)
        ->and($event->snapshot['notes'])->toBeNull();
    app(DocumentSigningService::class)->updateRevisionDocument($document);
    expect(DocumentEmailEvent::count())->toBe(1);
})->with([false, true]);

it('queues only after commit and removes the event on rollback', function () {
    [$document, , $signers, $service] = emailRouting();
    DB::beginTransaction();
    $service->recordSignature($document, $signers->first(), 'signed.pdf');
    expect(DocumentEmailEvent::count())->toBe(1);
    Queue::assertNothingPushed();
    DB::rollBack();
    expect(DocumentEmailEvent::count())->toBe(0);
    Queue::assertNothingPushed();
    $service->recordSignature($document, $signers->first(), 'signed.pdf');
    Queue::assertPushed(SendDocumentWorkflowEmail::class, 1);
});

it('does not enqueue unauthorized revision requests', function () {
    [$document] = emailRouting();
    $this->actingAs(User::factory()->create())
        ->post(route('dashboard.documents.sign.request-revision', $document), ['notes' => 'Wrong signer'])
        ->assertForbidden();
    expect(DocumentEmailEvent::count())->toBe(0);
});

it('sends to the uploader even when the uploader requests revision', function () {
    [$document, $uploader, , $service] = emailRouting();
    $service->markNeedsRevision($document, $uploader);
    expect(DocumentEmailEvent::sole()->recipient_id)->toBe($uploader->id);
});

it('uses the new revision record uploader', function () {
    $original = Document::factory()->create();
    [$revision, $uploader, $signers, $service] = emailRouting();
    $revision->update(['revision_of_document_id' => $original->id]);
    $service->requestRevision($revision, $signers->first(), 'Perbaiki');
    expect(DocumentEmailEvent::sole()->recipient_id)->toBe($uploader->id)->not->toBe($original->created_by);
});

it('skips unusable recipients while preserving the workflow', function () {
    [$document, $uploader, $signers, $service] = emailRouting();
    $uploader->update(['email' => 'invalid']);
    $service->recordSignature($document, $signers->first(), 'signed.pdf');
    expect($document->fresh()->status)->toBe(DocumentStatus::Signed)
        ->and(DocumentEmailEvent::sole()->reason)->toBe('recipient_unavailable');
    Queue::assertNothingPushed();
});

it('permanently skips events created or processed while disabled', function () {
    Notification::fake();
    [$document, , $signers, $service] = emailRouting();
    $service->requestRevision($document, $signers->first(), 'Perbaiki');
    config(['document_notifications.enabled' => false]);
    (new SendDocumentWorkflowEmail(DocumentEmailEvent::sole()->id))->handle();
    [$second, , $otherSigners, $service] = emailRouting();
    $service->recordSignature($second, $otherSigners->first(), 'signed.pdf');
    config(['document_notifications.enabled' => true]);
    foreach (DocumentEmailEvent::all() as $event) {
        (new SendDocumentWorkflowEmail($event->id))->handle();
        expect($event->fresh()->status)->toBe('skipped');
    }
    Notification::assertNothingSent();
});

it('skips delivery when the recipient address changes or the document disappears', function (string $change) {
    Notification::fake();
    [$document, $uploader, $signers, $service] = emailRouting();
    $service->recordSignature($document, $signers->first(), 'signed.pdf');
    $change === 'email' ? $uploader->update(['email' => 'changed@example.com']) : $document->delete();
    $event = DocumentEmailEvent::sole();
    (new SendDocumentWorkflowEmail($event->id))->handle();
    expect($event->fresh()->status)->toBe('skipped');
    Notification::assertNothingSent();
})->with(['email', 'document']);

it('keeps a failed delivery retryable without changing the signed workflow or leaking SMTP errors', function () {
    [$document, , $signers, $service] = emailRouting();
    $service->recordSignature($document, $signers->first(), 'signed.pdf');
    $event = DocumentEmailEvent::sole();
    Notification::shouldReceive('send')->once()->andThrow(new RuntimeException('secret-smtp-password'));
    $job = new SendDocumentWorkflowEmail($event->id);
    expect(fn () => $job->handle())->toThrow(RuntimeException::class, 'Document email delivery failed; check SMTP configuration and provider logs.');
    expect($event->fresh()->status)->toBe('pending')->and($document->fresh()->status)->toBe(DocumentStatus::Signed);
    $job->failed(new RuntimeException('secret-smtp-password'));
    expect($event->fresh()->status)->toBe('failed');
    $this->artisan('documents:dispatch-emails', ['--retry' => $event->id])->assertSuccessful();
    expect($event->fresh()->status)->toBe('pending')->and(DocumentEmailEvent::count())->toBe(1);
});

it('recovers pending events without producing events for historical documents', function () {
    Document::factory()->create(['status' => DocumentStatus::Signed]);
    $this->artisan('documents:dispatch-emails')->assertSuccessful();
    expect(DocumentEmailEvent::count())->toBe(0);
    Queue::assertNothingPushed();
    [$document, , $signers, $service] = emailRouting();
    $service->recordSignature($document, $signers->first(), 'signed.pdf');
    $this->artisan('documents:dispatch-emails')->assertSuccessful();
    Queue::assertPushed(SendDocumentWorkflowEmail::class, 1);
});

it('protects the email destination with login and document policy on both statuses', function (bool $revision) {
    [$document, $uploader, $signers, $service] = emailRouting();
    if ($revision) {
        $service->requestRevision($document, $signers->first(), 'Perbaiki');
    } else {
        $service->recordSignature($document, $signers->first(), 'documents/signed.pdf');
    }
    Storage::disk('documents')->put($document->fresh()->file_path, '%PDF-1.4 test');
    config(['app.url' => 'https://arsip.example.com']);
    $mail = (new DocumentWorkflowNotification(DocumentEmailEvent::sole()))->toMail($uploader);
    expect($mail->viewData['url'])->toStartWith('https://arsip.example.com/');
    $path = route('dashboard.documents.preview', $document, false);
    $this->get($path)->assertRedirect(route('login'));
    $this->actingAs($uploader)->get($path)->assertOk();
    $this->actingAs(User::factory()->create())->get($path)->assertForbidden();
})->with([false, true]);

it('writes the complete email through the local log mailer', function () {
    $path = storage_path('framework/testing/document-email-'.uniqid().'.log');
    config([
        'mail.default' => 'log',
        'mail.mailers.log.channel' => 'document-email-test',
        'logging.channels.document-email-test' => ['driver' => 'single', 'path' => $path],
    ]);
    try {
        [$document, $uploader, $signers, $service] = emailRouting();
        $service->recordSignature($document, $signers->first(), 'signed.pdf');
        $event = DocumentEmailEvent::sole();
        (new SendDocumentWorkflowEmail($event->id))->handle();
        $logged = file_get_contents($path);
        expect($logged)->toContain($uploader->email, 'Buka dokumen', 'Proses tanda tangan dokumen Anda telah selesai')
            ->and($event->fresh()->status)->toBe('sent');
    } finally {
        app('log')->forgetChannel('document-email-test');
        if (is_file($path)) {
            unlink($path);
        }
    }
});

it('discards pending events when the dispatcher runs with notifications disabled', function () {
    [$document, , $signers, $service] = emailRouting();
    $service->recordSignature($document, $signers->first(), 'signed.pdf');
    config(['document_notifications.enabled' => false]);
    $this->artisan('documents:dispatch-emails')->assertSuccessful();
    expect(DocumentEmailEvent::sole()->status)->toBe('skipped');
    config(['document_notifications.enabled' => true]);
    $this->artisan('documents:dispatch-emails')->assertSuccessful();
    expect(DocumentEmailEvent::sole()->status)->toBe('skipped');
});

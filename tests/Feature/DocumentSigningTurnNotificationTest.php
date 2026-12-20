<?php

use App\Enums\DocumentStatus;
use App\Jobs\SendDocumentWorkflowEmail;
use App\Models\Document;
use App\Models\DocumentEmailEvent;
use App\Models\User;
use App\Notifications\DocumentWorkflowNotification;
use App\Services\DocumentEmailService;
use App\Services\DocumentSigningService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function () {
    Queue::fake();
    Notification::fake();
    Storage::fake('documents');
    Storage::fake('public');
    config(['document_notifications.enabled' => true, 'document_notifications.signing_turn_enabled' => true]);
});

function signingTurnWorkflow(int $count = 2): array
{
    $uploader = User::factory()->create();
    $signers = User::factory()->count($count)->create();
    $document = Document::factory()->for($uploader, 'creator')->create();
    $service = app(DocumentSigningService::class);
    $service->updateRouting($document, $uploader, $signers->modelKeys());

    return [$document, $uploader, $signers, $service];
}

it('notifies only the active signer on start and advances sequentially until the uploader gets full sign', function () {
    [$document, $uploader, $signers, $service] = signingTurnWorkflow();
    expect(DocumentEmailEvent::count())->toBe(0);
    $service->start($document);
    $first = DocumentEmailEvent::sole();
    expect($first->type)->toBe('signature_requested')
        ->and($first->recipient_id)->toBe($signers[0]->id)
        ->and($first->sign_route_id)->toBe($document->fresh()->current_sign_route_id);
    (new SendDocumentWorkflowEmail($first->id))->handle();
    Notification::assertSentOnDemand(DocumentWorkflowNotification::class, fn ($notification, $channels, $notifiable) => $channels === ['mail'] && $notifiable->routes['mail'] === [$signers[0]->email => $signers[0]->name]);
    Notification::assertCount(1);

    $service->recordSignature($document, $signers[0], 'documents/first.pdf');
    $second = DocumentEmailEvent::latest('id')->first();
    expect($second->type)->toBe('signature_requested')->and($second->recipient_id)->toBe($signers[1]->id);
    (new SendDocumentWorkflowEmail($second->id))->handle();
    Notification::assertSentOnDemand(DocumentWorkflowNotification::class, fn ($notification, $channels, $notifiable) => $notifiable->routes['mail'] === [$signers[1]->email => $signers[1]->name]);
    $service->recordSignature($document, $signers[1], 'documents/final.pdf');
    $complete = DocumentEmailEvent::latest('id')->first();
    expect($complete->type)->toBe('full_sign')->and($complete->recipient_id)->toBe($uploader->id);
    (new SendDocumentWorkflowEmail($complete->id))->handle();
    Notification::assertCount(3);
    Queue::assertPushed(SendDocumentWorkflowEmail::class, 3);
    expect(DocumentEmailEvent::where('type', 'signature_requested')->count())->toBe(2);
});

it('prevents repeated starts, signatures and activation records from duplicating mail', function () {
    [$document, , $signers, $service] = signingTurnWorkflow();
    $service->start($document);
    expect(fn () => $service->start($document))->toThrow(ValidationException::class);
    DB::transaction(function () use ($document) {
        $locked = Document::query()->lockForUpdate()->findOrFail($document->id);
        app(DocumentEmailService::class)->recordSigningTurn($locked, $locked->currentSignRoute);
    });
    expect(DocumentEmailEvent::count())->toBe(1);
    $first = DocumentEmailEvent::sole();
    (new SendDocumentWorkflowEmail($first->id))->handle();
    (new SendDocumentWorkflowEmail($first->id))->handle();
    Notification::assertCount(1);
    $service->recordSignature($document, $signers[0], 'first.pdf');
    expect(fn () => $service->recordSignature($document, $signers[0], 'repeat.pdf'))->toThrow(HttpException::class);
    expect(DocumentEmailEvent::count())->toBe(2);
    expect(fn () => DocumentEmailEvent::create(array_merge($first->getAttributes(), ['id' => 999, 'sequence' => 999])))
        ->toThrow(QueryException::class);
});

it('queues turn emails after commit and rolls back both start and next-signer events', function (string $transition) {
    [$document, , $signers, $service] = signingTurnWorkflow();
    if ($transition === 'advance') {
        $service->start($document);
    }
    $before = DocumentEmailEvent::count();
    DB::beginTransaction();
    $transition === 'start' ? $service->start($document) : $service->recordSignature($document, $signers[0], 'first.pdf');
    expect(DocumentEmailEvent::count())->toBe($before + 1);
    Queue::assertPushed(SendDocumentWorkflowEmail::class, $before);
    DB::rollBack();
    expect(DocumentEmailEvent::count())->toBe($before);
    Queue::assertPushed(SendDocumentWorkflowEmail::class, $before);
    $transition === 'start' ? $service->start($document) : $service->recordSignature($document, $signers[0], 'first.pdf');
    Queue::assertPushed(SendDocumentWorkflowEmail::class, $before + 1);
})->with(['start', 'advance']);

it('skips stale turn emails after the document workflow changes', function (string $action) {
    [$document, $uploader, $signers, $service] = signingTurnWorkflow($action === 'completed' ? 1 : 2);
    $service->start($document);
    $event = DocumentEmailEvent::sole();
    match ($action) {
        'cancelled' => $service->cancel($document),
        'revision' => $service->requestRevision($document, $signers[0], 'Perbaiki'),
        'edit_revision' => $service->markNeedsRevision($document, $uploader),
        default => $service->recordSignature($document, $signers[0], 'signed.pdf'),
    };
    (new SendDocumentWorkflowEmail($event->id))->handle();
    expect($event->fresh()->status)->toBe('skipped')->and($event->fresh()->reason)->toBe('signing_turn_expired');
    Notification::assertNothingSent();
})->with(['cancelled', 'revision', 'edit_revision', 'advanced', 'completed']);

it('does not enqueue for an unauthorized signer and preserves the active turn', function () {
    [$document, , $signers, $service] = signingTurnWorkflow();
    $service->start($document);
    $this->actingAs($signers[1])->post(route('dashboard.documents.sign.store', $document))->assertForbidden();
    expect(DocumentEmailEvent::count())->toBe(1)
        ->and(DocumentEmailEvent::sole()->recipient_id)->toBe($signers[0]->id);
});

it('uses the sign page with login and current-signer access and renders a primary email', function () {
    [$document, $uploader, $signers, $service] = signingTurnWorkflow();
    $document->update(['title' => '<script>Title</script>']);
    $uploader->update(['name' => '<b>Uploader</b>']);
    $service->start($document);
    config(['app.url' => 'https://doc-v2.example.com']);
    $mail = (new DocumentWorkflowNotification(DocumentEmailEvent::sole()))->toMail($signers[0]);
    $html = view($mail->view, $mail->viewData)->render();
    expect($mail->subject)->toBe('Dokumen menunggu tanda tangan Anda')
        ->and($mail->viewData['url'])->toBe('https://doc-v2.example.com'.route('dashboard.documents.sign', $document, false))
        ->and($html)->toContain('Tinjau dan tanda tangani', '#0d6efd', '&lt;script&gt;Title&lt;/script&gt;', '&lt;b&gt;Uploader&lt;/b&gt;')
        ->not->toContain('Peminta revisi:', '#dc3545');
    $path = route('dashboard.documents.sign', $document, false);
    $this->get($path)->assertRedirect(route('login'));
    $this->actingAs($signers[0])->get($path)->assertOk();
    $this->actingAs($signers[1])->get($path)->assertForbidden();
    $this->actingAs($uploader)->get($path)->assertForbidden();
    $service->recordSignature($document, $signers[0], 'signed.pdf');
    $this->actingAs($signers[0])->get($path)->assertForbidden();
    $this->actingAs($signers[1])->get($path)->assertOk();
});

it('skips invalid or changed signer addresses without stopping routing', function (bool $changed) {
    [$document, , $signers, $service] = signingTurnWorkflow();
    if (! $changed) {
        $signers[0]->update(['email' => 'invalid']);
    }
    $service->start($document);
    $event = DocumentEmailEvent::sole();
    if ($changed) {
        $signers[0]->update(['email' => 'changed@example.com']);
        (new SendDocumentWorkflowEmail($event->id))->handle();
    }
    expect($event->fresh()->status)->toBe('skipped')
        ->and($document->fresh()->status)->toBe(DocumentStatus::WaitingForSignatures);
    Notification::assertNothingSent();
})->with([false, true]);

it('allows the uploader to also be the current signer', function () {
    [$document, $uploader, , $service] = signingTurnWorkflow();
    $service->updateRouting($document, $uploader, [$uploader->id]);
    $service->start($document);
    $event = DocumentEmailEvent::sole();
    (new SendDocumentWorkflowEmail($event->id))->handle();
    expect($event->recipient_id)->toBe($uploader->id)->and($event->fresh()->status)->toBe('sent');
    Notification::assertCount(1);
});

it('can disable only turn emails while uploader emails continue', function () {
    config(['document_notifications.signing_turn_enabled' => false]);
    [$document, $uploader, $signers, $service] = signingTurnWorkflow(1);
    $service->start($document);
    expect(DocumentEmailEvent::count())->toBe(0);
    $service->recordSignature($document, $signers[0], 'signed.pdf');
    expect(DocumentEmailEvent::sole()->type)->toBe('full_sign')
        ->and(DocumentEmailEvent::sole()->recipient_id)->toBe($uploader->id);
});

it('skips pending turn emails when either notification switch is disabled', function (string $flag) {
    [$document, , , $service] = signingTurnWorkflow();
    $service->start($document);
    config(['document_notifications.'.$flag => false]);
    $event = DocumentEmailEvent::sole();
    (new SendDocumentWorkflowEmail($event->id))->handle();
    expect($event->fresh()->status)->toBe('skipped');
    Notification::assertNothingSent();
})->with(['enabled', 'signing_turn_enabled']);

it('does not backfill existing active routes when dispatching pending emails', function () {
    config(['document_notifications.signing_turn_enabled' => false]);
    [$document, , , $service] = signingTurnWorkflow();
    $service->start($document);
    config(['document_notifications.signing_turn_enabled' => true]);
    $this->artisan('documents:dispatch-emails')->assertSuccessful();
    expect(DocumentEmailEvent::count())->toBe(0);
    Queue::assertNothingPushed();
});

it('rechecks the turn when a failed event is retried after the next signer is active', function () {
    [$document, , $signers, $service] = signingTurnWorkflow();
    $service->start($document);
    $event = DocumentEmailEvent::sole();
    (new SendDocumentWorkflowEmail($event->id))->failed(new RuntimeException('delivery failed'));
    $service->recordSignature($document, $signers[0], 'first.pdf');
    $this->artisan('documents:dispatch-emails', ['--retry' => $event->id])->assertSuccessful();
    (new SendDocumentWorkflowEmail($event->id))->handle();
    expect($event->fresh()->status)->toBe('skipped')->and(DocumentEmailEvent::where('sign_route_id', $event->sign_route_id)->count())->toBe(1);
    Notification::assertNothingSent();
});

it('discards pending turn emails when their switch is disabled without discarding uploader emails', function () {
    [$document, , $signers, $service] = signingTurnWorkflow(1);
    $service->start($document);
    $turn = DocumentEmailEvent::sole();
    $service->recordSignature($document, $signers[0], 'signed.pdf');
    config(['document_notifications.signing_turn_enabled' => false]);
    $this->artisan('documents:dispatch-emails')->assertSuccessful();
    expect($turn->fresh()->status)->toBe('skipped')
        ->and(DocumentEmailEvent::where('type', 'full_sign')->sole()->status)->toBe('pending');
});

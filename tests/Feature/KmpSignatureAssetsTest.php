<?php

use App\Enums\DocumentStatus;
use App\Models\Category;
use App\Models\Document;
use App\Models\User;
use App\Services\DocumentSigningService;
use App\Support\PersonalSignatureAssets;
use Illuminate\Support\Facades\Storage;
use setasign\Fpdi\Fpdi;
use Spatie\Permission\Models\Role;

it('lets each active KMP sr staff signer apply only their own real signature', function (string $email, string $owner, string $asset) {
    $image = file_get_contents(storage_path('app/private/signature-assets/'.$asset));
    expect(getimagesizefromstring($image)['mime'])->toBe('image/png');
    Storage::fake('documents');
    Storage::fake('signature-assets');
    Storage::disk('signature-assets')->put($asset, $image);
    Role::findOrCreate('sr-staff', 'web');
    $uploader = User::factory()->create();
    $signer = User::factory()->create(['email' => $email, 'jabatan' => 'KMP']);
    $signer->assignRole('sr-staff');
    $category = Category::create(['name' => 'BA Rental KMP', 'description' => '-']);
    $document = Document::factory()->for($uploader, 'creator')->create([
        'category_id' => $category->id, 'file_path' => 'documents/kmp-original.pdf',
    ]);
    Storage::disk('documents')->makeDirectory('documents');
    $pdf = new FPDF;
    $pdf->AddPage();
    $pdf->Output('F', Storage::disk('documents')->path($document->file_path));
    $workflow = app(DocumentSigningService::class);
    $workflow->updateRouting($document, $uploader, [$signer->id]);
    $workflow->start($document);

    $this->actingAs($signer)->get(route('dashboard.signing-inbox.index'))->assertOk()
        ->assertSee(route('dashboard.documents.tempel', $document), false);
    $this->get(route('dashboard.documents.tempel', $document))->assertOk()
        ->assertSee('Tanda Tangan '.$owner)->assertSee($asset)
        ->assertDontSee('id="addParaf"', false);
    $this->get(route('dashboard.documents.signature-assets.show', [$document, $asset]))
        ->assertOk()->assertHeader('content-type', 'image/png');

    foreach (['sign-ahjab.png', 'sign-agus.png', 'sign-alex.png', 'sign-syaroni.png', 'sign-wahyu.png'] as $foreignAsset) {
        if ($foreignAsset !== $asset) {
            Storage::disk('signature-assets')->put($foreignAsset, $image);
            $this->get(route('dashboard.documents.signature-assets.show', [$document, $foreignAsset]))->assertNotFound();
        }
    }

    $placement = ['type' => 'paraf', 'x_ratio' => 0.1, 'y_ratio' => 0.1,
        'width_ratio' => 0.2, 'height_ratio' => 0.1, 'rotation' => 0];
    $this->post(route('dashboard.documents.tempel.store', $document), [
        'stamps' => json_encode([1 => [$placement]]),
    ])->assertSessionHasErrors('stamps.1.0.type');

    $placement['type'] = 'sign';
    $this->post(route('dashboard.documents.tempel.store', $document), [
        'stamps' => json_encode([1 => [$placement]]),
    ])->assertSessionHasNoErrors()->assertRedirect(route('dashboard.signing-inbox.index'));
    $document->refresh();
    expect($document->status)->toBe(DocumentStatus::Signed)
        ->and($document->signRoutes()->first()->status->value)->toBe('signed')
        ->and($document->signedBy()->first()->id)->toBe($signer->id);
    Storage::disk('documents')->assertExists($document->file_path);
    Storage::disk('documents')->assertMissing('documents/kmp-original.pdf');
    $signedPdf = new Fpdi;
    expect($signedPdf->setSourceFile(Storage::disk('documents')->path($document->file_path)))->toBe(1);
    $this->get(route('dashboard.documents.signature-assets.show', [$document, $asset]))->assertForbidden();
})->with([
    ['ahjab.amarullah@karimatamultiprima.com', 'Ahjab', 'sign-ahjab.png'],
    ['mine.manager@karimatamultiprima.com', 'Agus', 'sign-agus.png'],
    ['alexander.batubara@karimatamultiprima.com', 'Alex', 'sign-alex.png'],
    ['hra.manager@karimatamultiprima.com', 'Syaroni', 'sign-syaroni.png'],
]);

it('keeps role active turn and KMP category restrictions for mapped signers', function () {
    Role::findOrCreate('sr-staff', 'web');
    $uploader = User::factory()->create();
    $signer = User::factory()->create(['email' => 'ahjab.amarullah@karimatamultiprima.com', 'jabatan' => 'KMP']);
    $otherSigner = User::factory()->create();
    $category = Category::create(['name' => 'MR/PR KMP', 'description' => '-']);
    $document = Document::factory()->for($uploader, 'creator')->create(['category_id' => $category->id]);
    $workflow = app(DocumentSigningService::class);
    $workflow->updateRouting($document, $uploader, [$otherSigner->id, $signer->id]);
    $workflow->start($document);

    expect(PersonalSignatureAssets::forUser($signer)['assets']['sign'])->toBe('sign-ahjab.png');
    $this->actingAs($signer)->get(route('dashboard.documents.tempel', $document))->assertForbidden();
    $signer->assignRole('sr-staff');
    $this->get(route('dashboard.documents.tempel', $document))->assertForbidden();
    $workflow->recordSignature($document, $otherSigner, 'documents/first-signed.pdf');
    $this->get(route('dashboard.documents.tempel', $document))->assertOk();
    $signer->removeRole('sr-staff');
    $this->get(route('dashboard.documents.tempel', $document))->assertForbidden();
    $signer->assignRole('sr-staff');
    $otherCategory = Category::create(['name' => 'BA Rental Tambang', 'description' => '-']);
    $document->update(['category_id' => $otherCategory->id]);
    $this->get(route('dashboard.documents.tempel', $document))->assertForbidden();
});

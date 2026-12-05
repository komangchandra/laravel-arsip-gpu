<?php

use App\Enums\DocumentStatus;
use App\Models\Category;
use App\Models\Document;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use setasign\Fpdi\Fpdi;
use Spatie\Permission\Models\Role;

it('offers and applies the original KMP stamp to an authorized document', function () {
    $image = file_get_contents(storage_path('app/private/signature-assets/stampel-kmp.png'));
    Storage::fake('documents');
    Storage::fake('signature-assets');
    Storage::disk('signature-assets')->put('stampel-kmp.png', $image);
    Role::findOrCreate('staff', 'web');
    $owner = User::factory()->create(['jabatan' => 'KMP']);
    $owner->assignRole('staff');
    $category = Category::create(['name' => 'BA Rental KMP', 'description' => '-']);
    $document = Document::factory()->for($owner, 'creator')->create([
        'category_id' => $category->id, 'status' => DocumentStatus::Signed,
        'file_path' => 'documents/kmp-stamp.pdf',
    ]);
    Storage::disk('documents')->makeDirectory('documents');
    $pdf = new FPDF;
    $pdf->AddPage();
    $pdf->Output('F', Storage::disk('documents')->path($document->file_path));
    $original = Storage::disk('documents')->get($document->file_path);

    $this->actingAs($owner)->get(route('dashboard.documents.stamp', $document))->assertOk()
        ->assertSee('Stampel KMP')->assertSee('stampel-kmp.png');
    $this->get(route('dashboard.documents.signature-assets.show', [$document, 'stampel-kmp.png']))
        ->assertOk()->assertHeader('content-type', 'image/png')
        ->assertHeader('cache-control', 'max-age=0, no-cache, no-store, private');
    $this->post(route('dashboard.documents.stamp.store', $document), [
        'stamps' => json_encode([1 => [[
            'type' => 'kmp', 'x_ratio' => 0.1, 'y_ratio' => 0.2,
            'width_ratio' => 0.25, 'height_ratio' => 0.1, 'rotation' => 15,
        ]]]),
    ])->assertSessionHasNoErrors()->assertRedirect(route('dashboard.full-sign.index'));

    expect($document->fresh()->status)->toBe(DocumentStatus::Stamped)
        ->and(Storage::disk('documents')->get($document->file_path))->not->toBe($original);
    $stampedPdf = new Fpdi;
    expect($stampedPdf->setSourceFile(Storage::disk('documents')->path($document->file_path)))->toBe(1);

    $unrelated = User::factory()->create();
    $this->actingAs($unrelated)
        ->get(route('dashboard.documents.signature-assets.show', [$document, 'stampel-kmp.png']))->assertForbidden();
    $this->post(route('dashboard.documents.stamp.store', $document), [
        'stamps' => json_encode([1 => [['type' => 'kmp']]]),
    ])->assertForbidden();
});

it('rejects unsupported stamp types before changing the PDF', function () {
    Role::findOrCreate('staff', 'web');
    $owner = User::factory()->create();
    $owner->assignRole('staff');
    $document = Document::factory()->for($owner, 'creator')->create(['status' => DocumentStatus::Signed]);

    $this->actingAs($owner)->post(route('dashboard.documents.stamp.store', $document), [
        'stamps' => json_encode([1 => [['type' => 'unknown']]]),
    ])->assertSessionHasErrors('stamps.1.0.type');
    expect($document->fresh()->status)->toBe(DocumentStatus::Signed);
});

<?php

use App\Models\Category;
use App\Models\Document;
use App\Models\DocumentSignRoute;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    Role::findOrCreate('staff', 'web');
    Role::findOrCreate('super-admin', 'web');
    $this->kmp = User::factory()->create(['jabatan' => ' kmp ']);
    $this->kmp->assignRole('staff');
    $this->rental = Category::create(['name' => 'BA Rental KMP', 'description' => '-']);
    $this->mr = Category::create(['name' => 'MR/PR KMP', 'description' => '-']);
    $this->other = Category::create(['name' => 'BA Rental Tambang', 'description' => '-']);
});

it('limits category choices on upload and edit and in category management', function () {
    $document = Document::factory()->for($this->kmp, 'creator')->create(['category_id' => $this->rental->id]);
    $this->kmp->assignRole('super-admin');

    foreach (['dashboard.documents.create', 'dashboard.documents.edit', 'dashboard.categories.index'] as $route) {
        $this->actingAs($this->kmp)->get(route($route, $document))->assertOk()
            ->assertViewHas('categories', fn ($categories) => $categories->modelKeys() === [$this->rental->id, $this->mr->id]);
    }

    $this->get(route('dashboard.categories.edit', $this->other))->assertForbidden();
});

it('filters document listings and api metadata by category', function (string $status, string $route) {
    $visible = Document::factory()->create(['category_id' => $this->rental->id, 'status' => $status]);
    $second = Document::factory()->create(['category_id' => $this->mr->id, 'status' => $status]);
    $hidden = Document::factory()->create(['category_id' => $this->other->id, 'status' => $status]);
    $uncategorized = Document::factory()->create(['category_id' => null, 'status' => $status]);

    $this->actingAs($this->kmp)->get(route($route))->assertOk()
        ->assertViewHas('documents', fn ($documents) => $documents->contains('id', $visible->id)
            && $documents->contains('id', $second->id)
            && ! $documents->contains('id', $hidden->id)
            && ! $documents->contains('id', $uncategorized->id));
    $this->getJson('/api/documents')->assertOk()
        ->assertJsonFragment(['id' => $visible->id])
        ->assertJsonFragment(['id' => $second->id])
        ->assertJsonMissing(['id' => $hidden->id])
        ->assertJsonMissing(['id' => $uncategorized->id]);
})->with([
    ['uploaded', 'dashboard.recently-uploaded.index'],
    ['routing', 'dashboard.documents.index'],
    ['needs_revision', 'dashboard.revisions.index'],
    ['stamped', 'dashboard.stamped.index'],
    ['archived', 'dashboard.archiveds.index'],
]);

it('denies direct access to non kmp documents even for their uploader and super admin', function () {
    $this->kmp->assignRole('super-admin');
    $hidden = Document::factory()->for($this->kmp, 'creator')->create(['category_id' => $this->other->id, 'status' => 'archived']);
    $visible = Document::factory()->for($this->kmp, 'creator')->create(['category_id' => $this->rental->id, 'status' => 'archived']);
    Storage::fake('documents');
    Storage::disk('documents')->put($visible->file_path, 'KMP file');

    $this->actingAs($this->kmp);
    foreach (['dashboard.documents.edit', 'dashboard.documents.preview', 'dashboard.documents.download', 'dashboard.documents.sign-routing.edit'] as $route) {
        $this->get(route($route, $hidden))->assertForbidden();
    }
    $this->getJson('/api/documents/'.$hidden->id.'/show')->assertForbidden();
    $this->get(route('dashboard.documents.preview', $visible))->assertOk();
    expect(Gate::forUser($this->kmp)->allows('delete', $hidden))->toBeFalse();
});

it('rejects non kmp and missing categories in uploads and edits', function () {
    Storage::fake('documents');
    $document = Document::factory()->for($this->kmp, 'creator')->create(['category_id' => $this->rental->id]);
    $this->actingAs($this->kmp);

    foreach ([$this->other->id, null] as $categoryId) {
        $this->post(route('dashboard.documents.store'), [
            'title' => 'Restricted upload',
            'category_id' => $categoryId,
            'file_path' => UploadedFile::fake()->create('document.doc', 10, 'application/msword'),
        ])->assertSessionHasErrors('category_id');
        $this->put(route('dashboard.documents.update', $document), [
            'title' => 'Restricted edit', 'category_id' => $categoryId, 'status' => 'uploaded',
        ])->assertSessionHasErrors('category_id');
    }

    $this->put(route('dashboard.documents.update', $document), [
        'title' => 'Allowed edit', 'category_id' => $this->mr->id, 'status' => 'uploaded',
    ])->assertSessionHasNoErrors()->assertRedirect();
    expect($document->fresh()->category_id)->toBe($this->mr->id);
    $this->assertDatabaseMissing('documents', ['title' => 'Restricted upload']);
});

it('filters dashboard totals activities and signing inbox', function () {
    foreach ([$this->rental, $this->other] as $category) {
        Document::factory()->for($this->kmp, 'creator')->create(['category_id' => $category->id, 'status' => 'archived']);
        Document::factory()->for($this->kmp, 'creator')->create(['category_id' => $category->id, 'status' => 'uploaded']);
        $document = Document::factory()->create(['category_id' => $category->id, 'status' => 'waiting_for_signatures']);
        DocumentSignRoute::create([
            'document_id' => $document->id, 'user_id' => $this->kmp->id,
            'created_by' => $document->created_by, 'sequence' => 1, 'status' => 'active',
        ]);
    }

    $this->actingAs($this->kmp)->get(route('dashboard'))->assertOk()
        ->assertViewHas('documents', 1)->assertViewHas('myDocuments', 2)
        ->assertViewHas('recentActivities', fn ($documents) => $documents->count() === 1
            && $documents->first()->category_id === $this->rental->id);
    $this->get(route('dashboard.signing-inbox.index'))->assertOk()
        ->assertViewHas('routes', fn ($routes) => $routes->count() === 1
            && $routes->first()->document->category_id === $this->rental->id);
});

it('keeps all categories and document metadata available to other positions', function () {
    $staff = User::factory()->create(['jabatan' => 'Staff Engineering']);
    $staff->assignRole('staff');
    foreach ([$this->rental, $this->mr, $this->other, null] as $category) {
        Document::factory()->create(['category_id' => $category?->id]);
    }

    $this->actingAs($staff)->get(route('dashboard.documents.create'))->assertOk()
        ->assertViewHas('categories', fn ($categories) => $categories->count() === 3);
    $this->getJson('/api/documents')->assertOk()->assertJsonCount(4);
});

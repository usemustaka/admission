<?php

use App\Enums\Ability;
use App\Enums\DefaultRole;
use App\Enums\RegistrantStatus;
use App\Models\Note;
use App\Models\RegistrantDocument;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake(RegistrantDocument::DISK);
    $this->admin = userWithRole(DefaultRole::Admin);
    $this->registrant = admissionRegistrant(RegistrantStatus::Review);
    $this->registrant->update(['ruleset_snapshot' => [...$this->registrant->ruleset_snapshot, 'documents' => [['type' => 'family-card', 'required' => true]], 'documents_configured' => true]]);
});

function staffFile(string $name = 'kk-baru.pdf'): UploadedFile
{
    return UploadedFile::fake()->create($name, 100, 'application/pdf');
}

test('staff overwrite a file after it was sent for review, and the old file is removed', function () {
    $old = RegistrantDocument::factory()->create(['registrant_id' => $this->registrant->id, 'path' => 'registrant-documents/old.pdf', 'original_name' => 'kk-lama.pdf']);
    Storage::disk(RegistrantDocument::DISK)->put($old->path, 'lama');

    $this->actingAs($this->admin)
        ->post(route('admin.registrants.documents.store', $this->registrant), ['type' => 'family-card', 'slot' => 1, 'file' => staffFile()])
        ->assertSessionHasNoErrors();

    $document = $this->registrant->documents()->sole();

    expect($document->id)->toBe($old->id)
        ->and($document->original_name)->toBe('kk-baru.pdf')
        ->and($document->uploaded_by_user_id)->toBe($this->admin->id)
        ->and($this->registrant->fresh()->status)->toBe(RegistrantStatus::Review)
        ->and(Note::where('person_id', $this->registrant->person_id)->where('body', 'like', '%kk-lama.pdf%kk-baru.pdf%')->exists())->toBeTrue();

    Storage::disk(RegistrantDocument::DISK)->assertMissing($old->path);
    Storage::disk(RegistrantDocument::DISK)->assertExists($document->path);
});

test('staff can also add a file the parent never sent', function () {
    $this->actingAs($this->admin)
        ->post(route('admin.registrants.documents.store', $this->registrant), ['type' => 'family-card', 'file' => staffFile()])
        ->assertSessionHasNoErrors();

    expect($this->registrant->documents()->count())->toBe(1);
});

test('the same file rules as the parent apply, and a file the ruleset does not ask for is refused', function () {
    $this->actingAs($this->admin);

    $this->post(route('admin.registrants.documents.store', $this->registrant), ['type' => 'family-card', 'file' => UploadedFile::fake()->create('besar.pdf', 2048, 'application/pdf')])->assertSessionHasErrors('file');
    $this->post(route('admin.registrants.documents.store', $this->registrant), ['type' => 'diploma', 'file' => staffFile()])->assertSessionHasErrors('type');

    expect($this->registrant->documents()->count())->toBe(0);
});

test('staff need the document ability and the NIK check must be settled', function () {
    $operator = userWithRole(DefaultRole::Operator);

    $this->actingAs($operator)->post(route('admin.registrants.documents.store', $this->registrant), ['type' => 'family-card', 'file' => staffFile()])->assertForbidden();
    $this->get(route('admin.registrants.show', $this->registrant))->assertInertia(fn ($page) => $page->where('can.replace_document', false));

    $operator->givePermissionTo(Ability::RegistrantDocumentReplace->value);
    $this->get(route('admin.registrants.show', $this->registrant))->assertInertia(fn ($page) => $page->where('can.replace_document', true));
    $this->post(route('admin.registrants.documents.store', $this->registrant), ['type' => 'family-card', 'file' => staffFile()])->assertSessionHasNoErrors();

    $this->registrant->update(['needs_identity_review' => true]);
    $this->post(route('admin.registrants.documents.store', $this->registrant), ['type' => 'family-card', 'slot' => 1, 'file' => staffFile('lagi.pdf')])->assertForbidden();

    expect($this->registrant->documents()->sole()->original_name)->toBe('kk-baru.pdf');
});

test('a parent still cannot change the file while the data is in review', function () {
    $parent = userWithRole(DefaultRole::User);
    $this->registrant->update(['registered_by_person_id' => $parent->person_id]);

    $this->actingAs($parent)
        ->post(route('portal.children.documents.store', $this->registrant), ['type' => 'family-card', 'file' => staffFile()])
        ->assertForbidden();
});

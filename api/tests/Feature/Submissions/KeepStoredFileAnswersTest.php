<?php

use App\Models\Forms\FormSubmission;
use App\Service\Storage\FileUploadPathService;
use App\Service\Storage\StorageFileNameParser;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

function storedFileAnswersForm($test): array
{
    Storage::fake();
    $user = $test->actingAsUser();
    $workspace = $test->createUserWorkspace($user);
    $form = $test->createForm($user, $workspace, [
        'properties' => [
            ['id' => 'notes', 'name' => 'Notes', 'type' => 'text', 'hidden' => false, 'required' => false],
            ['id' => 'documents', 'name' => 'Documents', 'type' => 'files', 'hidden' => false, 'required' => false],
        ],
    ]);

    return [$form];
}

it('keeps stored files when an update sends their names back', function (string $uploadedName) {
    [$form] = storedFileAnswersForm($this);
    // The name the file was stored under when it was uploaded.
    $storedName = StorageFileNameParser::parse($uploadedName . '_' . Str::uuid() . '.pdf')->getMovedFileName();
    Storage::put(FileUploadPathService::getFileUploadPath($form->id, $storedName), 'contents');
    $submission = $form->submissions()->create([
        'data' => ['notes' => 'First', 'documents' => [$storedName]],
        'status' => FormSubmission::STATUS_COMPLETED,
    ]);

    $this->putJson(route('open.forms.submissions.update', [
        'form' => $form,
        'submission_id' => $submission->id,
    ]), ['notes' => 'Second', 'documents' => [$storedName]])->assertSuccessful();

    expect($submission->fresh()->data['documents'])->toBe([$storedName]);
})->with([
    'a Latin name' => ['passport'],
    'a name with no Latin letters' => ['护照'],
    'a long name with letters that become two' => [str_repeat('ß', 30) . '-registration-documents'],
]);

it('does not take a file of the form by a name that is not a stored file name', function () {
    [$form] = storedFileAnswersForm($this);
    Storage::put(FileUploadPathService::getFileUploadPath($form->id, 'notes.pdf'), 'contents');
    $submission = $form->submissions()->create([
        'data' => ['notes' => 'First'],
        'status' => FormSubmission::STATUS_COMPLETED,
    ]);

    $this->putJson(route('open.forms.submissions.update', [
        'form' => $form,
        'submission_id' => $submission->id,
    ]), ['notes' => 'Second', 'documents' => ['notes.pdf', '../1/submissions/x_' . Str::uuid() . '.pdf']]);

    expect($submission->fresh()->data['documents'] ?? [])->toBe([]);
});

it('takes a new upload whose name has characters a stored name never has', function () {
    [$form] = storedFileAnswersForm($this);
    $uuid = (string) Str::uuid();
    Storage::put(FileUploadPathService::getTmpFileUploadPath($uuid), 'contents');
    // A Persian name with a zero-width non-joiner, then a right-to-left mark.
    $value = "پاسپورت\u{200C}من\u{200F}_{$uuid}.pdf";

    $this->postJson(route('forms.answer', $form->slug), ['notes' => 'x', 'documents' => [$value]])
        ->assertSuccessful();

    $stored = $form->submissions()->first()->data['documents'];
    expect($stored)->toHaveCount(1);
    Storage::assertExists(FileUploadPathService::getFileUploadPath($form->id, $stored[0]));
});

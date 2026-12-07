<?php

use App\Jobs\Form\DeletePendingSubmissionFile;
use App\Models\Forms\FormSubmission;
use App\Models\Forms\FormSubmissionFileDeletion;
use App\Service\Storage\FileUploadPathService;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

function removedFilesSetup($test): array
{
    Queue::fake();
    Storage::fake();

    $user = $test->actingAsUser();
    $workspace = $test->createUserWorkspace($user);
    $form = $test->createForm($user, $workspace);
    $fileFieldId = collect($form->properties)->firstWhere('type', 'files')['id'];

    $paths = [];
    foreach (['first.pdf', 'second.pdf'] as $fileName) {
        $paths[$fileName] = FileUploadPathService::getFileUploadPath($form->id, $fileName);
        Storage::put($paths[$fileName], "contents of {$fileName}");
    }

    $submission = $form->submissions()->create([
        'data' => [$fileFieldId => ['first.pdf', 'second.pdf']],
        'status' => FormSubmission::STATUS_COMPLETED,
    ]);

    return [$form, $submission, $fileFieldId, $paths];
}

function runStagedDeletions(): void
{
    FormSubmissionFileDeletion::query()->get()->each(
        fn (FormSubmissionFileDeletion $deletion) => (new DeletePendingSubmissionFile($deletion->id))->handle()
    );
}

it('deletes a file taken out of a submission and keeps the others', function () {
    [, $submission, $fileFieldId, $paths] = removedFilesSetup($this);

    expect(FormSubmissionFileDeletion::count())->toBe(0);

    $submission->update(['data' => [$fileFieldId => ['second.pdf']]]);

    expect(FormSubmissionFileDeletion::pluck('path')->all())->toBe([$paths['first.pdf']]);

    runStagedDeletions();

    Storage::assertMissing($paths['first.pdf']);
    Storage::assertExists($paths['second.pdf']);
});

it('deletes every file when the upload question is cleared', function () {
    [, $submission, $fileFieldId, $paths] = removedFilesSetup($this);

    $submission->update(['data' => [$fileFieldId => null]]);
    runStagedDeletions();

    Storage::assertMissing($paths['first.pdf']);
    Storage::assertMissing($paths['second.pdf']);
});

it('keeps the files when an update leaves them in the answers', function () {
    [, $submission, $fileFieldId, $paths] = removedFilesSetup($this);

    $submission->update(['data' => [$fileFieldId => ['second.pdf', 'first.pdf'], 'note' => 'edited']]);
    $submission->update(['status' => FormSubmission::STATUS_PARTIAL]);

    expect(FormSubmissionFileDeletion::count())->toBe(0);
    Storage::assertExists($paths['first.pdf']);
    Storage::assertExists($paths['second.pdf']);
});

it('deletes a removed file only once the update is committed', function () {
    [, $submission, $fileFieldId, $paths] = removedFilesSetup($this);

    try {
        \DB::transaction(function () use ($submission, $fileFieldId) {
            $submission->update(['data' => [$fileFieldId => ['second.pdf']]]);

            throw new RuntimeException('roll back');
        });
    } catch (RuntimeException) {
    }

    expect(FormSubmissionFileDeletion::count())->toBe(0);
    Queue::assertNotPushed(DeletePendingSubmissionFile::class);
    Storage::assertExists($paths['first.pdf']);
    expect($submission->fresh()->storedFiles()->count())->toBe(2);
});

it('deletes the scan when the team clears its question through the API and keeps the other files', function () {
    Queue::fake();
    Storage::fake();
    $user = $this->actingAsUser();
    $workspace = $this->createUserWorkspace($user);
    $form = $this->createForm($user, $workspace, [
        'properties' => [
            ['id' => 'notes', 'name' => 'Notes', 'type' => 'text', 'hidden' => false, 'required' => false],
            ['id' => 'passport', 'name' => 'Passport', 'type' => 'files', 'hidden' => false, 'required' => false],
            ['id' => 'scan', 'name' => 'Scan', 'type' => 'files', 'hidden' => false, 'required' => false],
        ],
    ]);
    $passport = 'passport_' . \Illuminate\Support\Str::uuid() . '.pdf';
    $scan = 'scan_' . \Illuminate\Support\Str::uuid() . '.pdf';
    foreach ([$passport, $scan] as $name) {
        Storage::put(FileUploadPathService::getFileUploadPath($form->id, $name), 'contents');
    }
    $submission = $form->submissions()->create([
        'data' => ['notes' => 'a', 'passport' => [$passport], 'scan' => [$scan]],
        'status' => FormSubmission::STATUS_COMPLETED,
    ]);

    $this->putJson(route('open.forms.submissions.update', ['form' => $form, 'submission_id' => $submission->id]), [
        'notes' => 'a',
        'passport' => [$passport],
        'scan' => null,
    ])->assertSuccessful();
    runStagedDeletions();

    Storage::assertMissing(FileUploadPathService::getFileUploadPath($form->id, $scan));
    Storage::assertExists(FileUploadPathService::getFileUploadPath($form->id, $passport));
    expect($submission->fresh()->data['passport'])->toBe([$passport]);
});

it('keeps the files of a question the save leaves out', function () {
    [, $submission, , $paths] = removedFilesSetup($this);

    $submission->update(['data' => ['note' => 'no answer to the upload question']]);
    runStagedDeletions();

    Storage::assertExists($paths['first.pdf']);
    Storage::assertExists($paths['second.pdf']);
});

it('keeps the files of a question taken off the form', function () {
    [$form, $submission, $fileFieldId, $paths] = removedFilesSetup($this);
    $property = collect($form->properties)->firstWhere('id', $fileFieldId);
    $form->update([
        'properties' => collect($form->properties)->reject(fn ($p) => $p['id'] === $fileFieldId)->values()->all(),
        'removed_properties' => [$property],
    ]);

    $submission->refresh()->update(['data' => [$fileFieldId => null]]);
    runStagedDeletions();

    Storage::assertExists($paths['first.pdf']);
    Storage::assertExists($paths['second.pdf']);
});

it('keeps a file another submission also lists', function () {
    [$form, $submission, $fileFieldId, $paths] = removedFilesSetup($this);
    $form->submissions()->create([
        'data' => [$fileFieldId => ['first.pdf']],
        'status' => FormSubmission::STATUS_COMPLETED,
    ]);

    $submission->update(['data' => [$fileFieldId => null]]);
    runStagedDeletions();

    Storage::assertExists($paths['first.pdf']);
    Storage::assertMissing($paths['second.pdf']);
});

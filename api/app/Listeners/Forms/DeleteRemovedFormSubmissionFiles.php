<?php

namespace App\Listeners\Forms;

use App\Events\Models\FormSubmissionSaved;
use App\Models\Forms\FormSubmissionFile;
use App\Service\Forms\StageFormSubmissionFileDeletions;
use App\Service\Forms\SubmissionFilePathService;

/**
 * Deletes the files an update took out of a submission's answers, such as a cleared upload
 * question or a replaced file. Earlier versions of the submission that list them no longer
 * offer them for download. Files of questions taken off the form, and files another submission
 * also lists, stay until their submissions are deleted.
 */
class DeleteRemovedFormSubmissionFiles
{
    public function __construct(
        private SubmissionFilePathService $filePathService,
        private StageFormSubmissionFileDeletions $stageFileDeletions
    ) {
    }

    public function handle(FormSubmissionSaved $event): void
    {
        $submission = $event->submission;

        // A new submission has no previous answers. The original values are still the previous
        // ones while "saved" runs.
        if (!$submission->wasChanged('data')) {
            return;
        }

        $previousData = $submission->getRawOriginal('data');

        if (is_string($previousData)) {
            $previousData = json_decode($previousData, true);
        }

        if (!is_array($previousData)) {
            return;
        }

        // Only questions still on the form whose answer this save holds: saving drops the answers
        // to questions taken off the form, and some saves leave unchanged answers out.
        $newData = $submission->data ?? [];
        $answeredFieldIds = array_intersect(
            collect($submission->form->properties)->pluck('id')->map(fn ($id) => (string) $id)->all(),
            array_map('strval', array_keys($newData))
        );
        $previousAnswers = array_intersect_key($previousData, array_flip($answeredFieldIds));

        $removedPaths = array_diff(
            $this->filePathService->fromData($submission->form, $previousAnswers),
            $this->filePathService->fromData($submission->form, $newData)
        );

        // A file another submission also lists stays.
        $sharedPaths = FormSubmissionFile::query()
            ->whereIn('path', $removedPaths)
            ->where('form_submission_id', '!=', $submission->id)
            ->pluck('path')
            ->all();
        $removedPaths = array_values(array_diff($removedPaths, $sharedPaths));

        if ($removedPaths === []) {
            return;
        }

        // They stay in the submission's stored files, so deleting the submission deletes them again
        // should this deletion fail.
        $this->stageFileDeletions->stagePaths($removedPaths);
    }
}

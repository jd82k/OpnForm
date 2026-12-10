<?php

namespace App\Listeners\Forms;

use App\Events\Models\FormSubmissionSaved;
use App\Models\Forms\FormSubmission;
use App\Service\Forms\FormOptionCapacity;
use Illuminate\Support\Facades\DB;

/** Forgets the option counts served with a form when one of its submissions is saved or deleted. */
class ForgetOptionCapacityCounts
{
    public function handle(FormSubmissionSaved $event): void
    {
        self::forget($event->submission);
    }

    /** Once the change is committed: before, a form served meanwhile would count without it again. */
    public static function forget(FormSubmission $submission): void
    {
        $form = $submission->form;
        if ($form === null || !FormOptionCapacity::formHasCapacity($form)) {
            return;
        }
        DB::afterCommit(fn () => FormOptionCapacity::forgetCounts($form));
    }
}

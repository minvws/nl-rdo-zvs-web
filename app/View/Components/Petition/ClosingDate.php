<?php

declare(strict_types=1);

namespace App\View\Components\Petition;

use App\Facades\DisplayDate;
use App\Models\Petition;
use App\Models\PetitionEvent;
use Illuminate\Contracts\View\View;
use Illuminate\View\Component;

use function __;

/**
 * Shows in the petition header when a term engine petition was closed: the date of its outcome event.
 */
class ClosingDate extends Component
{
    public function __construct(
        public Petition $petition,
    ) {
    }

    public function render(): ?View
    {
        if (!$this->petition->isTermEngineConverted()) {
            return null;
        }

        $finalResult = $this->petition->petitionEvents->finalResult();

        return $this->view('components.petition.closing-date', [
            'value' => $finalResult instanceof PetitionEvent
                ? DisplayDate::date($finalResult->date)
                : __('petition.closing_date_not_taken'),
        ]);
    }
}

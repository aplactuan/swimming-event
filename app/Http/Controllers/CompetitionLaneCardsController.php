<?php

namespace App\Http\Controllers;

use App\Models\Competition;
use App\Services\CompetitionLaneCardsPdf;
use App\Support\Pdf\LaneCardsPdf;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CompetitionLaneCardsController extends Controller
{
    /**
     * Download timer lane cards for all events or one classification.
     */
    public function pdf(
        Request $request,
        Competition $competition,
        CompetitionLaneCardsPdf $laneCardsPdf,
    ): Response {
        $classification = null;

        if ($request->filled('classification_id')) {
            $classification = $competition->classifications()
                ->whereKey($request->string('classification_id')->toString())
                ->firstOrFail();
        }

        return $laneCardsPdf->download($competition, $classification);
    }

    /**
     * Download blank lane cards to fill in by hand.
     */
    public function blank(
        Request $request,
        Competition $competition,
        CompetitionLaneCardsPdf $laneCardsPdf,
    ): Response {
        $validated = $request->validate([
            'count' => ['nullable', 'integer', 'min:1', 'max:500'],
        ]);

        return $laneCardsPdf->downloadBlank(
            $competition,
            (int) ($validated['count'] ?? LaneCardsPdf::CARDS_PER_PAGE),
        );
    }
}

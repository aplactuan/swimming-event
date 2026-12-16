<?php

namespace App\Http\Controllers;

use App\Models\Competition;
use App\Services\CompetitionParticipantRosterPdf;
use Symfony\Component\HttpFoundation\Response;

class CompetitionParticipantRosterController extends Controller
{
    /**
     * Download an alphabetical roster of every competition participant.
     */
    public function pdf(Competition $competition, CompetitionParticipantRosterPdf $rosterPdf): Response
    {
        return $rosterPdf->download($competition);
    }
}

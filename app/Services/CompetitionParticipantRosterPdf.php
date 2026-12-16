<?php

namespace App\Services;

use App\Enums\ParticipantGender;
use App\Models\Competition;
use App\Models\Participant;
use App\Support\Pdf\ParticipantRosterPdf;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class CompetitionParticipantRosterPdf
{
    /**
     * Stream every participant of the competition, alphabetised by last then first name.
     */
    public function download(Competition $competition): Response
    {
        $rows = $competition->participants()
            ->with('team')
            ->get()
            ->sort(fn (Participant $left, Participant $right): int => strcmp($this->sortKey($left), $this->sortKey($right)))
            ->map(fn (Participant $participant): array => [
                'name' => $participant->last_name.', '.$participant->first_name,
                'team' => $participant->team?->name ?? '',
                'gender' => match ($participant->gender) {
                    ParticipantGender::Male => 'M',
                    ParticipantGender::Female => 'F',
                    default => '',
                },
                'age' => (string) $participant->age,
            ])
            ->values()
            ->all();

        $pdf = new ParticipantRosterPdf(
            competitionName: $competition->name,
            competitionDate: $competition->competition_date->format('m/d/Y'),
            generatedAt: now()->format('g:i A  m/d/Y'),
        );
        $pdf->build($rows);

        $filename = str($competition->name)->slug().'-participant-roster.pdf';

        return response($pdf->Output('S'), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }

    private function sortKey(Participant $participant): string
    {
        return Str::lower(Str::squish($participant->last_name))."\0".Str::lower(Str::squish($participant->first_name));
    }
}

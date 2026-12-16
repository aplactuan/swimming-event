<?php

namespace App\Http\Controllers;

use App\Http\Requests\MergeTeamsRequest;
use App\Models\Competition;
use App\Models\Team;
use App\Services\MergeTeams;
use Illuminate\Http\RedirectResponse;

class TeamMergeController extends Controller
{
    /**
     * Merge the selected teams into one team.
     */
    public function store(
        MergeTeamsRequest $request,
        Competition $competition,
        MergeTeams $mergeTeams,
    ): RedirectResponse {
        /** @var array{team_ids: list<string>, target_team_id?: ?string, name?: ?string} $validated */
        $validated = $request->validated();

        /** @var Team|null $target */
        $target = isset($validated['target_team_id'])
            ? $competition->teams()->findOrFail($validated['target_team_id'])
            : null;

        $mergeTeams->handle($competition, $validated['team_ids'], $target, $validated['name'] ?? null);

        return redirect()
            ->route('competitions.show', $competition)
            ->with('status', 'teams-merged');
    }
}

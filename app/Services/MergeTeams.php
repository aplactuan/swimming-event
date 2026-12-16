<?php

namespace App\Services;

use App\Models\Competition;
use App\Models\HeatLane;
use App\Models\Participant;
use App\Models\Team;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class MergeTeams
{
    /**
     * Merge several teams into one, moving their participants, relay entries and heat lanes.
     *
     * Pass a target team to keep one of the selected teams, or a new name to merge into a
     * fresh team. When the new name matches a selected team (ignoring case and spacing),
     * that team is kept and renamed so the teams' unique names never collide.
     *
     * @param  list<string>  $teamIds
     */
    public function handle(Competition $competition, array $teamIds, ?Team $target = null, ?string $newName = null): Team
    {
        return DB::transaction(function () use ($competition, $teamIds, $target, $newName): Team {
            $teams = $competition->teams()->whereIn('id', $teamIds)->get();

            if ($target === null) {
                $newName = Str::squish((string) $newName);

                $target = $teams->first(
                    fn (Team $team): bool => Str::lower(Str::squish($team->name)) === Str::lower($newName),
                );

                if ($target !== null) {
                    $target->update(['name' => $newName]);
                } else {
                    $target = $competition->teams()->create(['name' => $newName]);
                }
            }

            $sourceIds = $teams->pluck('id')->reject(fn (string $id): bool => $id === $target->id)->values()->all();

            Participant::query()->whereIn('team_id', $sourceIds)->update(['team_id' => $target->id]);
            HeatLane::query()->whereIn('team_id', $sourceIds)->update(['team_id' => $target->id]);

            $relayEventIds = DB::table('event_team')
                ->whereIn('team_id', $sourceIds)
                ->pluck('event_id')
                ->unique()
                ->all();

            $target->events()->syncWithoutDetaching($relayEventIds);

            Team::query()->whereIn('id', $sourceIds)->delete();

            return $target;
        });
    }
}

<?php

namespace App\Actions\Jetstream;

use App\Models\Team;
use App\Services\Press\Privacy\PurgedFiles;
use Laravel\Jetstream\Contracts\DeletesTeams;

class DeleteTeam implements DeletesTeams
{
    /**
     * Delete the given team. Its projects, decks and assets go by database cascade; their files on disk (asset
     * directories, export files) are deleted after the transaction commits (EA-2, D-02).
     */
    public function delete(Team $team): void
    {
        $files = PurgedFiles::forTeams([$team->id]);
        $team->purge();
        $files->deleteAfterCommit();
    }
}

<?php

namespace App\Providers;

use App\Actions\Jetstream\AddTeamMember;
use App\Actions\Jetstream\CreateTeam;
use App\Actions\Jetstream\DeleteTeam;
use App\Actions\Jetstream\DeleteUser;
use App\Actions\Jetstream\InviteTeamMember;
use App\Actions\Jetstream\RemoveTeamMember;
use App\Actions\Jetstream\UpdateTeamName;
use App\Http\Controllers\TeamInvitationController;
use App\Support\CentralSignIn;
use Illuminate\Http\Request;
use Illuminate\Support\ServiceProvider;
use Laravel\Jetstream\Http\Controllers\TeamInvitationController as JetstreamTeamInvitationController;
use Laravel\Jetstream\Jetstream;

class JetstreamServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Accepting an invitation adds the signed-in person, and only when it was sent to their address (EA-1 S-01).
        $this->app->bind(JetstreamTeamInvitationController::class, TeamInvitationController::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configurePermissions();

        Jetstream::createTeamsUsing(CreateTeam::class);
        Jetstream::updateTeamNamesUsing(UpdateTeamName::class);
        Jetstream::addTeamMembersUsing(AddTeamMember::class);
        Jetstream::inviteTeamMembersUsing(InviteTeamMember::class);
        Jetstream::removeTeamMembersUsing(RemoveTeamMember::class);
        Jetstream::deleteTeamsUsing(DeleteTeam::class);
        Jetstream::deleteUsersUsing(DeleteUser::class);

        // The profile form shows the email address read-only when InfoDot owns it (EA-1 S-01).
        Jetstream::inertia()->whenRendering('Profile/Show', fn (Request $request, array $data) => [
            ...$data,
            'emailManagedByInfoDot' => $request->user() !== null && CentralSignIn::managesEmail($request->user()),
        ]);
    }

    /**
     * Configure the roles and permissions that are available within the application.
     */
    protected function configurePermissions(): void
    {
        Jetstream::defaultApiTokenPermissions(['read']);

        Jetstream::role('admin', 'Administrator', [
            'create',
            'read',
            'update',
            'delete',
        ])->description('Administrator users can perform any action.');

        Jetstream::role('editor', 'Editor', [
            'read',
            'create',
            'update',
        ])->description('Editor users have the ability to read, create, and update.');

        // Read-only: may open, present and export what the team has made, and nothing else.
        // Nothing here lists 'create' or 'update', which every write in the app is gated on
        // (see App\Policies\Concerns\ChecksTeamPermissions).
        Jetstream::role('viewer', 'Viewer', [
            'read',
        ])->description('Viewer users can open, present and export what the team has made, but cannot change anything.');
    }
}

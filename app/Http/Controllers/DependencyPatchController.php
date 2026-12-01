<?php

namespace App\Http\Controllers;

use App\Models\DependencyPatchProposal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Operators review the weekly dependency-advisory proposals here.
 *
 * Approving records the decision and nothing else. It never runs Composer or
 * npm on this host: an update made in the live folder would skip CI, the
 * tests, the dependency audit and the deploy's rollback copy, and the next
 * deploy's `git reset --hard` would silently undo the lock change anyway
 * (EA-3, finding Q-01). The page tells the operator the next step instead:
 * run the proposed command on a branch, open a PR, and let CI and the deploy
 * pipeline ship it.
 */
class DependencyPatchController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('DependencyPatches/Index', [
            'pending' => DependencyPatchProposal::where('status', 'pending_approval')->with('reviewer')->latest()->get(),
            'reviewed' => DependencyPatchProposal::whereIn('status', ['approved', 'rejected', 'applied', 'failed'])
                ->with('reviewer')->latest()->limit(20)->get(),
        ]);
    }

    public function approve(DependencyPatchProposal $proposal): RedirectResponse
    {
        if ($proposal->status !== 'pending_approval') {
            return back()->withErrors(['status' => 'Only a pending proposal can be approved.']);
        }

        $proposal->update([
            'status' => 'approved',
            'reviewed_by' => auth()->id(),
            'reviewed_at' => now(),
        ]);

        return back()->with('status', 'Approved. Nothing runs on this server: apply the update on a branch with '
            .$proposal->proposed_command.', open a pull request, and CI and the deploy pipeline ship it.');
    }

    public function reject(DependencyPatchProposal $proposal, Request $request): RedirectResponse
    {
        if ($proposal->status !== 'pending_approval') {
            return back()->withErrors(['status' => 'Only a pending proposal can be rejected.']);
        }

        $validated = $request->validate(['reason' => 'required|string']);

        $proposal->update([
            'status' => 'rejected',
            'rejected_reason' => $validated['reason'],
            'reviewed_by' => auth()->id(),
            'reviewed_at' => now(),
        ]);

        return back()->with('status', 'Proposal rejected.');
    }
}

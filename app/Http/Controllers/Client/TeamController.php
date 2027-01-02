<?php

namespace App\Http\Controllers\Client;

use App\Http\Controllers\Controller;
use App\Mail\TeamInviteMail;
use App\Models\Client;
use App\Models\Role;
use App\Models\Team;
use App\Models\TeamMember;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\View\View;

class TeamController extends Controller
{
    public function index(Request $request): View
    {
        $client = $request->user();

        if (Role::query()->count() === 0) {
            foreach (['Admin', 'Billing Manager', 'Developer', 'Viewer'] as $roleName) {
                Role::query()->firstOrCreate(['role_name' => $roleName]);
            }
        }

        $team = Team::query()->where('client_id', $client->id)->first();
        $members = $team
            ? TeamMember::query()->with(['client', 'role'])->where('team_id', $team->id)->get()
            : collect();

        $memberships = TeamMember::query()
            ->with(['team.owner', 'role'])
            ->where('client_id', $client->id)
            ->where('status', 'active')
            ->get();

        $activeTeamId = (int) session('workspace_team_id', 0);

        $roles = Role::query()->orderBy('id')->get();

        return view('client.team', compact('client', 'team', 'members', 'roles', 'memberships', 'activeTeamId'));
    }

    public function invite(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'role_id' => ['required', 'integer', 'exists:roles,id'],
            'team_name' => ['nullable', 'string', 'max:255'],
            'grant_admin_access' => ['nullable', 'boolean'],
        ]);

        $owner = $request->user();
        $inviteEmail = strtolower(trim($data['email']));

        if ($inviteEmail === strtolower((string) $owner->email)) {
            return back()->withErrors(['email' => 'You cannot invite your own account.']);
        }

        $grantAdmin = $owner->isAdmin() && (bool) ($data['grant_admin_access'] ?? false);
        $teamNameInput = trim((string) ($data['team_name'] ?? ''));
        $tempPassword = null;

        $team = DB::transaction(function () use ($owner, $data, $inviteEmail, $teamNameInput, $grantAdmin, &$tempPassword): Team {
            $team = Team::firstOrCreate(
                ['client_id' => $owner->id],
                ['team_name' => $teamNameInput !== '' ? $teamNameInput : "{$owner->name} Team", 'created_at' => now()]
            );

            $invitedClient = Client::query()->whereRaw('LOWER(email) = ?', [$inviteEmail])->first();

            if (! $invitedClient) {
                $tempPassword = Str::random(12);
                $invitedClient = Client::create([
                    'name' => trim($data['name']),
                    'email' => $inviteEmail,
                    'password' => Hash::make($tempPassword),
                    'token_balance' => 0,
                    'is_admin' => $grantAdmin,
                    'account_type' => $grantAdmin ? 'admin' : 'team_member',
                    'maintenance_enabled' => false,
                    'monthly_maintenance_fee' => 0,
                    'kyc_status' => 'approved',
                    'status' => 'active',
                ]);
            } elseif ($grantAdmin && ! $invitedClient->isAdmin()) {
                $invitedClient->update([
                    'is_admin' => true,
                    'account_type' => 'admin',
                    'maintenance_enabled' => false,
                    'monthly_maintenance_fee' => 0,
                ]);
            }

            $exists = TeamMember::query()
                ->where('team_id', $team->id)
                ->where('client_id', $invitedClient->id)
                ->exists();

            if (! $exists) {
                TeamMember::create([
                    'team_id' => $team->id,
                    'client_id' => $invitedClient->id,
                    'role_id' => (int) $data['role_id'],
                    'status' => 'active',
                    'invitation_token' => Str::random(32),
                ]);
            }

            return $team;
        });

        return redirect()->route('team.index')->with('status', $this->deliverInviteEmail($team, $inviteEmail, $tempPassword));
    }

    public function resendInvite(Request $request, TeamMember $member): RedirectResponse
    {
        $team = Team::query()->where('client_id', $request->user()->id)->first();
        if (! $team || (int) $member->team_id !== (int) $team->id) {
            abort(403);
        }

        $memberClient = $member->client;
        if (! $memberClient || ! $memberClient->email) {
            return back()->withErrors(['email' => 'No email address found for this team member.']);
        }

        $tempPassword = Str::random(12);
        $memberClient->update([
            'password' => Hash::make($tempPassword),
        ]);

        return redirect()->route('team.index')->with(
            'status',
            $this->deliverInviteEmail($team, $memberClient->email, $tempPassword, 'Fresh invitation & temporary password sent to')
        );
    }

    protected function deliverInviteEmail(
        Team $team,
        string $email,
        ?string $tempPassword,
        string $successPrefix = 'Team invitation email sent to'
    ): string {
        try {
            Mail::to($email)->send(
                new TeamInviteMail($team->team_name, $email, $tempPassword, route('login'))
            );

            return "{$successPrefix} {$email}.";
        } catch (\Throwable $e) {
            Log::warning('Team invite email delivery failed', [
                'team_id' => $team->id,
                'email' => $email,
                'error' => $e->getMessage(),
            ]);

            return $tempPassword
                ? "Team member {$email} was updated, but the email could not be sent ({$e->getMessage()}). Temporary password: {$tempPassword}"
                : "Team member {$email} was added, but the email could not be sent ({$e->getMessage()}). They can sign in with their existing password.";
        }
    }

    public function updateRole(Request $request, TeamMember $member): RedirectResponse
    {
        $team = Team::query()->where('client_id', $request->user()->id)->first();
        if (! $team || (int) $member->team_id !== (int) $team->id) {
            abort(403);
        }

        $data = $request->validate([
            'role_id' => ['required', 'integer', 'exists:roles,id'],
        ]);

        $member->update(['role_id' => (int) $data['role_id']]);

        return back()->with('status', 'Team member role updated.');
    }

    public function switchWorkspace(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'team_id' => ['required', 'integer', 'min:0'],
        ]);

        $teamId = (int) $data['team_id'];
        if ($teamId === 0) {
            session()->forget('workspace_team_id');

            return redirect()->route('dashboard')->with('status', 'Switched back to your personal workspace.');
        }

        $membership = TeamMember::query()
            ->with(['team.owner', 'role'])
            ->where('team_id', $teamId)
            ->where('client_id', $request->user()->id)
            ->where('status', 'active')
            ->first();

        if (! $membership || ! $membership->team) {
            abort(403, 'You do not have access to that workspace.');
        }

        session(['workspace_team_id' => $teamId]);

        $workspaceName = $membership->team->owner?->business_name ?: $membership->team->team_name;
        $roleName = $membership->role?->role_name ?: 'Member';

        return redirect()->route('dashboard')->with('status', "Switched workspace to {$workspaceName} ({$roleName}).");
    }

    public function remove(Request $request, TeamMember $member): RedirectResponse
    {
        $team = Team::query()->where('client_id', $request->user()->id)->first();
        if (! $team || (int) $member->team_id !== (int) $team->id) {
            abort(403);
        }

        $member->delete();

        return back()->with('status', 'Team member removed.');
    }
}

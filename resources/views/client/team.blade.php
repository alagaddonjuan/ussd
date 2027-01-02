@extends('layout.main')
@section('title', 'Team Members — ' . config('app.name'))

@section('content')
<div class="main-inner">
    <div class="mb-6 flex flex-wrap items-center justify-between gap-4 lg:mb-8">
        <div>
            <h2 class="h2">Team Management</h2>
            <p class="text-sm text-n100 mt-1">{{ $team ? "Team: {$team->team_name}" : 'Invite colleagues to collaborate on your workspace.' }}</p>
        </div>
    </div>

    @php
        $workspaceMemberships = $memberships ?? collect();
        $currentTeamId = (int) ($activeTeamId ?? 0);
    @endphp
    @if ($workspaceMemberships->isNotEmpty() || $currentTeamId > 0)
        <div class="box border border-n30 mb-6">
            <div class="flex flex-wrap items-center justify-between gap-3 bb-dashed pb-3 mb-4">
                <div>
                    <h4 class="h4">Shared Workspaces (Switch Account Context)</h4>
                    <p class="text-xs text-n100 mt-1">
                        Active context: <span class="font-semibold text-n700">{{ $client->workspaceOwner()->business_name ?: $client->workspaceOwner()->name }}</span>
                        ({{ $client->workspaceRoleName() }})
                    </p>
                </div>
                @if ($currentTeamId > 0)
                    <form method="POST" action="{{ route('team.switch') }}">
                        @csrf
                        <input type="hidden" name="team_id" value="0" />
                        <button type="submit" class="btn-outline py-1.5 px-3 text-xs">Return to My Account</button>
                    </form>
                @endif
            </div>
            <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-3">
                @foreach ($workspaceMemberships as $membership)
                    @php
                        $isCurrentWorkspace = $currentTeamId === (int) $membership->team_id;
                        $workspaceTitle = $membership->team?->owner?->business_name ?: ($membership->team?->team_name ?? 'Workspace #' . $membership->team_id);
                    @endphp
                    <div class="flex items-center justify-between gap-3 rounded-2xl border border-n30 bg-primary/5 p-3">
                        <div class="min-w-0">
                            <p class="font-semibold text-sm truncate">{{ $workspaceTitle }}</p>
                            <p class="text-xs text-n100 mt-0.5">Role: {{ $membership->role?->role_name ?? 'Member' }}</p>
                        </div>
                        @if ($isCurrentWorkspace)
                            <span class="rounded-full bg-[#10B981]/10 px-3 py-1 text-xs font-medium text-[#10B981]">Active</span>
                        @else
                            <form method="POST" action="{{ route('team.switch') }}">
                                @csrf
                                <input type="hidden" name="team_id" value="{{ $membership->team_id }}" />
                                <button type="submit" class="btn-primary py-1.5 px-3 text-xs">Switch Workspace</button>
                            </form>
                        @endif
                    </div>
                @endforeach
            </div>
        </div>
    @endif

    <div class="grid grid-cols-12 gap-6">
        <div class="box col-span-12 lg:col-span-4 border border-n30">
            <h4 class="h4 bb-dashed pb-4 mb-4">Invite Team Member</h4>
            <form method="POST" action="{{ route('team.invite') }}" class="space-y-4">
                @csrf
                @if (! $team)
                    <div>
                        <label for="team_name" class="block font-medium mb-2">Team Name</label>
                        <input type="text" name="team_name" id="team_name" value="{{ $client->name }} Team"
                            class="w-full rounded-3xl border border-n30 bg-primary/5 px-4 py-3 text-sm" />
                    </div>
                @endif
                <div>
                    <label for="name" class="block font-medium mb-2">Full Name</label>
                    <input type="text" name="name" id="name" required
                        class="w-full rounded-3xl border border-n30 bg-primary/5 px-4 py-3 text-sm"
                        placeholder="Jane Doe" />
                </div>
                <div>
                    <label for="email" class="block font-medium mb-2">Email Address</label>
                    <input type="email" name="email" id="email" required
                        class="w-full rounded-3xl border border-n30 bg-primary/5 px-4 py-3 text-sm"
                        placeholder="colleague@company.com" />
                </div>
                <div>
                    <label for="role_id" class="block font-medium mb-2">Role</label>
                    <select name="role_id" id="role_id" class="w-full rounded-3xl border border-n30 bg-primary/5 px-4 py-3 text-sm">
                        @foreach ($roles as $role)
                            <option value="{{ $role->id }}">{{ $role->role_name }}</option>
                        @endforeach
                    </select>
                </div>
                @if ($client->isAdmin())
                    <div class="rounded-2xl border border-[#6D5EF7]/30 bg-[#6D5EF7]/5 p-3">
                        <label class="flex items-start gap-2.5 text-xs cursor-pointer">
                            <input type="checkbox" name="grant_admin_access" value="1" class="mt-0.5 shrink-0" />
                            <span>
                                <strong class="block text-[#6D5EF7]">Grant USSD Admin Portal Access (Manager)</strong>
                                <span class="text-n100">Allows this manager to oversee USSD menus, clients, and logs under Admin Portal, while staying excluded from customer billing.</span>
                            </span>
                        </label>
                    </div>
                @endif
                <button type="submit" class="btn-primary w-full justify-center">Send Invitation</button>
            </form>
        </div>

        <div class="box col-span-12 lg:col-span-8 border border-n30">
            <h4 class="h4 bb-dashed pb-4 mb-4">Members</h4>
            <div class="overflow-x-auto">
                <table class="w-full whitespace-nowrap text-sm">
                    <thead>
                        <tr class="bg-secondary/5">
                            <th class="px-4 py-3 text-start">Name</th>
                            <th class="px-4 py-3 text-start">Email</th>
                            <th class="px-4 py-3 text-start">Role</th>
                            <th class="px-4 py-3 text-start">Status</th>
                            <th class="px-4 py-3 text-end">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($members as $member)
                            <tr class="even:bg-secondary/5">
                                <td class="px-4 py-2.5 font-medium">{{ $member->client?->name }}</td>
                                <td class="px-4 py-2.5">{{ $member->client?->email }}</td>
                                <td class="px-4 py-2.5">
                                    <form method="POST" action="{{ route('team.role', $member) }}" class="flex items-center gap-2">
                                        @csrf
                                        @method('PATCH')
                                        <select name="role_id" aria-label="Role for {{ $member->client?->name ?? $member->client?->email }}"
                                            class="rounded-xl border border-n30 bg-primary/5 px-2.5 py-1 text-xs">
                                            @foreach ($roles as $role)
                                                <option value="{{ $role->id }}" @selected((int) $member->role_id === (int) $role->id)>{{ $role->role_name }}</option>
                                            @endforeach
                                        </select>
                                        <button type="submit" class="btn-outline py-1 px-2.5 text-xs">Save</button>
                                    </form>
                                </td>
                                <td class="px-4 py-2.5"><span class="rounded-full bg-primary/10 px-3 py-1 text-xs text-primary">{{ ucfirst($member->status) }}</span></td>
                                <td class="px-4 py-2.5 text-end">
                                    <div class="inline-flex items-center justify-end gap-2">
                                        <form method="POST" action="{{ route('team.resend', $member) }}"
                                            data-confirm="Reset temporary password and resend login invitation email to {{ $member->client?->email }}?"
                                            data-confirm-title="Resend Team Invitation"
                                            data-confirm-label="Resend Email"
                                            data-confirm-tone="primary">
                                            @csrf
                                            <button type="submit" class="btn-secondary py-1 px-3 text-xs">Resend Invite</button>
                                        </form>
                                        <form method="POST" action="{{ route('team.remove', $member) }}"
                                            data-confirm="Remove team member {{ $member->client?->name ?? $member->client?->email }}?"
                                            data-confirm-title="Remove Team Member"
                                            data-confirm-label="Remove Member">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="btn-error py-1 px-3 text-xs">Remove</button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="px-4 py-6 text-center text-n100">No team members added yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>
@endsection

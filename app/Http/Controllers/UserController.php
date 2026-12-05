<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Resources\AdminUserListResource;
use App\Http\Resources\TripResource;
use App\Http\Resources\UserDetailEmailResource;
use App\Http\Resources\UserDetailResource;
use App\Http\Resources\UserResource;
use App\Models\Booking;
use App\Models\Role;
use App\Models\Trip;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\ResourceCollection;
use Illuminate\Support\Facades\DB;

class UserController extends Controller
{
    /**
     * Roles that bulkRole() may change: per-user feature opt-ins, not authority.
     */
    private const BULK_ROLES = ['callout_access', 'pip_access'];

    public function index(Request $request): ResourceCollection
    {
        $currentUser = auth()->user();
        $search = $request->input('search');

        // Get IDs of users in the same clubs. Both sides must be *approved*
        // memberships — a pending join request must not expose a club's roster
        // (nor expose pending applicants to the club's members).
        $clubUserIds = collect();
        if ($currentUser) {
            $clubUserIds = $currentUser->clubs()
            ->wherePivot('status', 'approved')
            ->with(['users' => fn ($query) => $query->select('users.id')->wherePivot('status', 'approved')])
            ->get()
            ->pluck('users')
            ->flatten()
            ->pluck('id')
            ->unique()
            ->filter(fn ($id) => $id !== $currentUser->id);
        }

        // Count how many trips each user has shared with the current user
        // Uses a single SQL query instead of loading all trips into memory
        $tripUserCounts = collect();
        if ($currentUser) {
            $tripUserCounts = DB::table('trip_user')
                ->select('trip_user.user_id', DB::raw('COUNT(*) as trip_count'))
                ->join('trip_user as tu2', 'trip_user.trip_id', '=', 'tu2.trip_id')
                ->where('tu2.user_id', $currentUser->id)
                ->where('trip_user.user_id', '!=', $currentUser->id)
                ->groupBy('trip_user.user_id')
                ->pluck('trip_count', 'user_id');
        }

        $query = User::with('clubs');

        if ($search) {
            // If searching, filter by name or email
            $query->where(function ($q) use ($search) {
                if (config('database.default') === 'pgsql') {
                    $q->whereRaw('unaccent(name) ILIKE unaccent(?)', ['%'.$search.'%'])
                          ->orWhereRaw('LOWER(email) = ?', [strtolower($search)]);
                } else {
                    $q->where('name', 'LIKE', '%'.$search.'%')
                          ->orWhereRaw('LOWER(email) = ?', [strtolower($search)]);
                }
            });
        } else {
            // If no search, only show club/trip contacts as suggestions
            // If user isn't logged in, they get nothing (no search & no contacts)
            if (!$currentUser) {
                return UserResource::collection(collect());
            }

            $query->whereIn('id', $clubUserIds->merge($tripUserCounts->keys()));
        }

        $users = $query->get()
        ->filter(function ($user) use ($currentUser, $clubUserIds, $tripUserCounts, $search) {
            // Suggestions should include self, search should not necessarily unless they match
            if (!$search && $user->id === $currentUser->id) {
                return true;
            }

            // This list feeds the trip/callout participant pickers, so never
            // offer someone who limits tagging to their clubs (under-18s by
            // default) to a non-member — not via trip history, not by email.
            if ($user->visibility_addable === 'club'
                && $user->id !== $currentUser?->id
                && !$clubUserIds->contains($user->id)) {
                return false;
            }

            // Users in shared clubs are visible
            if ($clubUserIds->contains($user->id)) {
                return true;
            }

            // Users with shared trip history are visible
            if (isset($tripUserCounts[$user->id])) {
                return true;
            }

            // Allow exact email match regardless of other rules
            if ($search && strcasecmp($user->email, $search) === 0) {
                return true;
            }

            // Public users are visible but only for active searches
            if ($search && $user->visibility_addable === 'public') {
                return true;
            }

            // If none of the above, hide them
            return false;
        })
->map(function ($user) use ($clubUserIds, $tripUserCounts, $currentUser) {
    $score = 0;

    // Current user gets a small score to be visible in suggestions but not top
    if ($currentUser && $user->id === $currentUser->id) {
        $score = 0;
    }

    // Priority 1 (High): Previous Trips
    if (isset($tripUserCounts[$user->id])) {
        // Give a high score for trips, potentially weighted by count
        $score += 10 + ($tripUserCounts[$user->id]);
    }

    // Priority 2: Clubs in common
    if ($clubUserIds->contains($user->id)) {
        $score += 5;
    }

    // Priority 3: Public (Base visibility)
    if ($user->visibility_addable === 'public') {
        $score += 1;
    }

    $user->proximity_score = $score;

    return $user;
})
        ->sortByDesc('proximity_score')
        ->take(20) // Limit results
        ->values();

        return UserResource::collection($users);
    }

    /**
     * Admin endpoint to get all users with detailed info.
     */
    /**
     * Admin user table. Returns every active user as a slim row (no trips,
     * medals or callouts) — the client filters and sorts the list itself.
     */
    public function adminIndex(): ResourceCollection
    {
        return AdminUserListResource::collection(
            User::withoutGlobalScopes()
                ->where('is_active', true)
                ->with(['roles', 'clubs'])
                ->get()
        );
    }

    public function officerList(Request $request): JsonResponse
    {
        $search = $request->query('search');

        $query = User::withoutGlobalScopes()
            ->where('is_active', true)
            ->orderBy('name');

        if ($search) {
            $query->where('name', 'like', '%'.$search.'%')
                ->with(['clubs' => function ($q) {
                    $q->wherePivot('status', 'approved');
                }])
                ->limit(30);

            $users = $query->get(['id', 'name', 'photo']);

            return response()->json($users->map(function ($user) {
                return [
                    'id' => $user->id,
                    'name' => $user->name,
                    'photo' => $user->photo
                        ? (str_starts_with($user->photo, 'http') ? $user->photo : \Illuminate\Support\Facades\Storage::disk('media')->url($user->photo))
                        : null,
                    'clubs' => $user->clubs->map(fn ($c) => ['name' => $c->name, 'slug' => $c->slug])->values(),
                ];
            })->values());
        }

        return response()->json(
            $query->get(['id', 'name'])
        );
    }

    /**
     * Toggle the admin status of a user.
     */
    public function toggleAdmin(User $user): UserDetailEmailResource
    {
        if ($user->hasRole('platform_admin')) {
            $user->removeRole('platform_admin');
        } else {
            $user->assignRole('platform_admin');
        }

        return new UserDetailEmailResource($user);
    }

    /**
     * Toggle a specific role for a user.
     */
    public function toggleRole(User $user, string $role): UserDetailEmailResource
    {
        // Whitelist of roles that can be assigned via the admin panel
        $allowedRoles = ['platform_admin', 'data_admin', 'duty_officer', 'pip_access', 'callout_access', 'access_officer'];
        if (!in_array($role, $allowedRoles, true)) {
            abort(422, 'Invalid role.');
        }

        // Prevent users from editing their own roles
        if ($user->id === auth()->id()) {
            abort(403, 'You cannot modify your own roles.');
        }

        $roleModel = Role::where('slug', $role)->firstOrFail();

        if ($role === 'duty_officer' && !$user->hasRole('duty_officer')) {
            if (empty($user->phone)) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'phone' => ['User must have a phone number to be a Duty Officer.'],
                ]);
            }
            // A duty officer is alerted by SMS and voice, so their number must be verified.
            if ($user->phone_verified_at === null) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'phone' => ['User must verify their phone number before they can be a Duty Officer.'],
                ]);
            }
        }

        if ($user->hasRole($role)) {
            $user->removeRole($role);
        } else {
            $user->assignRole($role);
        }

        $user->load('roles');

        return new UserDetailEmailResource($user);
    }

    /**
     * Grant or revoke a feature-access role for many users at once — e.g. turn
     * callout access on for every member of a club. The admin UI sends the ids
     * of whichever users its filters (club, current access) have narrowed to.
     *
     * Only the opt-in feature roles can be changed in bulk. Admin and officer
     * roles carry real authority (and duty officers need a verified phone), so
     * those stay a deliberate one-at-a-time decision via toggleRole().
     */
    public function bulkRole(Request $request, string $role): JsonResponse
    {
        if (!in_array($role, self::BULK_ROLES, true)) {
            abort(422, 'This role cannot be changed in bulk.');
        }

        $validated = $request->validate([
            'user_ids' => 'required|array|min:1|max:5000',
            'user_ids.*' => 'required|string|distinct',
            'grant' => 'required|boolean',
        ]);

        $roleModel = Role::where('slug', $role)->firstOrFail();
        $grant = (bool) $validated['grant'];

        // Admins can't edit their own roles one at a time, so they can't in bulk
        // either. Unknown ids are dropped rather than failing the whole batch.
        $userIds = User::withoutGlobalScopes()
            ->whereIn('id', array_map('strval', $validated['user_ids']))
            ->where('id', '!=', (string) auth()->id())
            ->pluck('id');

        $changed = 0;
        DB::transaction(function () use ($roleModel, $userIds, $grant, &$changed) {
            // Chunked to stay well under SQLite's bound-parameter limit.
            foreach ($userIds->chunk(500) as $chunk) {
                $ids = $chunk->values()->all();
                if ($grant) {
                    $changed += count($roleModel->users()->syncWithoutDetaching($ids)['attached']);
                } else {
                    $changed += $roleModel->users()->detach($ids);
                }
            }
        });

        $users = User::withoutGlobalScopes()
            ->whereIn('id', $userIds)
            ->with(['roles', 'clubs'])
            ->get();

        return response()->json([
            'changed' => $changed,
            'skipped' => count($validated['user_ids']) - $userIds->count(),
            'data' => AdminUserListResource::collection($users)->resolve(),
        ]);
    }

    /**
     * Preview what will happen when merging a source user into this one.
     * Used by the admin UI to show counts before confirming a destructive merge.
     */
    public function mergePreview(Request $request, User $user_without_scopes): JsonResponse
    {
        $target = $user_without_scopes;

        $request->validate([
            'source_id' => 'required|string|exists:users,id',
        ]);

        $sourceId = $request->input('source_id');

        if ($sourceId === $target->id) {
            return response()->json(['error' => 'Cannot merge a user into themselves.'], 422);
        }

        $source = User::withoutGlobalScopes()->findOrFail($sourceId);

        $counts = fn (User $user) => [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'trips_count' => $user->trips()->count(),
            'clubs_count' => $user->clubs()->count(),
            'medals_count' => $user->medals()->count(),
            'roles_count' => $user->roles()->count(),
            'bookings_count' => Booking::where('user_id', $user->id)->count(),
            'callouts_count' => DB::table('callouts')->where('user_id', $user->id)->count(),
            'collections_count' => $user->collections()->count(),
        ];

        $targetCounts = $counts($target);
        $sourceCounts = $counts($source);

        $sharedClubIds = $target->clubs()->pluck('clubs.id')->intersect($source->clubs()->pluck('clubs.id'));
        $sharedTripIds = $target->trips()->pluck('trips.id')->intersect($source->trips()->pluck('trips.id'));

        return response()->json([
            'target' => $targetCounts,
            'source' => $sourceCounts,
            'result' => [
                'trips_count' => $targetCounts['trips_count'] + $sourceCounts['trips_count'] - $sharedTripIds->count(),
                'clubs_count' => $targetCounts['clubs_count'] + $sourceCounts['clubs_count'] - $sharedClubIds->count(),
                'medals_count' => $targetCounts['medals_count'] + $sourceCounts['medals_count'],
                'roles_count' => $targetCounts['roles_count'] + $sourceCounts['roles_count'],
                'bookings_count' => $targetCounts['bookings_count'] + $sourceCounts['bookings_count'],
                'callouts_count' => $targetCounts['callouts_count'] + $sourceCounts['callouts_count'],
                'collections_count' => $targetCounts['collections_count'] + $sourceCounts['collections_count'],
                'shared_trips_count' => $sharedTripIds->count(),
                'shared_clubs_count' => $sharedClubIds->count(),
                'source_will_be_deleted' => true,
            ],
        ]);
    }

    /**
     * Merge another user's account into this one.
     *
     * Reassigns trips, club/medal/role/permit memberships, bookings, callouts,
     * incidents, on-call shifts, collections, pages, and more from the source
     * account to the target, then deletes the source. Used to consolidate two
     * profiles belonging to the same person (e.g. after they lost access to an
     * old account and signed up again).
     */
    public function merge(Request $request, User $user_without_scopes): JsonResponse
    {
        $target = $user_without_scopes;

        $request->validate([
            'source_id' => 'required|string|exists:users,id',
        ]);

        $sourceId = $request->input('source_id');

        if ($sourceId === $target->id) {
            return response()->json(['error' => 'Cannot merge a user into themselves.'], 422);
        }

        $source = User::withoutGlobalScopes()->findOrFail($sourceId);

        try {
            app(\App\Services\UserMergeService::class)->merge($target, $source);

            $target->load(['roles', 'clubs', 'medals']);

            return response()->json([
                'message' => "\"{$source->name}\" has been merged into \"{$target->name}\".",
                'data' => new UserDetailEmailResource($target),
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'error' => 'Merge failed: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * Create a new user (potentially needs more robust implementation).
     */
    public function create(Request $request): UserDetailEmailResource
    {
        $validatedData = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|string|email|max:255|unique:users,email',
            // Add other fields as necessary
        ]);

        $user = User::create([
            'name' => $validatedData['name'],
            'email' => $validatedData['email'],
            'photo' => null,
        ]);

        $user->is_active = false;
        $user->save();

        event(new \App\Events\UserCreated($user));

        // The record describes someone who has not signed up and did not give us
        // their details, so Article 14 requires telling them. Fired here rather
        // than on trip save because the placeholder is created the moment a member
        // adds a participant — abandon the trip form and the record still exists.
        event(new \App\Events\PlaceholderUserCreated($user, $request->user()));

        return new UserDetailEmailResource($user);
    }

    public function show($id): UserDetailResource
    {
        $user = $this->profileQuery($id)
            ->with(['trips' => function ($query) {
                // Only the columns the profile stats need; see UserDetailResource.
                $query->visibleTo(auth()->user())
                    ->select('trips.id', 'trips.cave_system_id', 'trips.start_time', 'trips.end_time');
            }, 'clubs', 'medals'])
            ->findOrFail($id);

        return new UserDetailResource($user);
    }

    /**
     * Update user profile information (bio, name, club).
     */
    public function store(User $user, Request $request): UserDetailEmailResource
    {
        // Normalise UK numbers to canonical E.164 (+44...) before validation,
        // so 07... and +44... forms of the same number can't both pass the
        // uniqueness check, and outbound SMS/voice (Twilio) always gets E.164.
        if (is_string($request->input('phone'))) {
            $phone = preg_replace('/\s+/', '', $request->input('phone'));
            if (preg_match('/^07[0-9]{9}$/', $phone)) {
                $phone = '+44'.substr($phone, 1);
            }
            $request->merge(['phone' => $phone]);
        }

        $validatedData = $request->validate([
            'bio' => ['nullable', 'string'],
            // Self-declared, and only ever narrowed by the account owner. `before:today`
            // rejects future dates; the 120-year floor rejects typos like 1066.
            'date_of_birth' => ['nullable', 'date', 'before:today', 'after:'.now()->subYears(120)->toDateString()],
            'name' => [
                'sometimes',
                'required',
                'string',
                'max:255',
                function ($attribute, $value, $fail) {
                    $parts = array_filter(explode(' ', trim((string) $value)));
                    if (count($parts) < 2) {
                        return $fail('The name must contain at least a first and last name.');
                    }
                    foreach ($parts as $part) {
                        if (mb_strlen($part, 'UTF-8') < 2) {
                            return $fail('Each part of the name must be at least 2 characters.');
                        }
                    }
                },
            ],
            'phone' => ['nullable', 'string', 'regex:/^(07[0-9]{9}|\+44[0-9]{10})$/', 'unique:users,phone,'.$user->id],
            'email_trophies' => ['nullable', 'boolean'],
            'email_tagged' => ['nullable', 'boolean'],
            'email_platform_news' => ['nullable', 'boolean'],
            'visibility_addable' => ['nullable', 'string', 'in:public,club'],
            'onboarding_completed_at' => ['nullable', 'date'],
            'photo' => ['nullable', 'file', 'image', 'max:5120'],
        ]);

        // If user is a Duty Officer, they cannot remove their phone number
        if ($user->hasRole('duty_officer') && array_key_exists('phone', $validatedData) && empty($validatedData['phone'])) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'phone' => ['Duty Officers must have a phone number.'],
            ]);
        }

        // Handle photo upload
        if ($request->hasFile('photo')) {
            // Delete old photo if it's not the default
            if ($user->photo &&
                !str_contains($user->photo, 'default.webp') &&
                !str_contains($user->photo, 'default.png') &&
                !str_starts_with($user->photo, 'http')
            ) {
                \Illuminate\Support\Facades\Storage::disk('media')->delete($user->photo);
            }
            // Store on the durable 'media' disk (S3 in production) rather than the
            // ephemeral local 'public' disk, so avatars survive server restarts/redeploys.
            $validatedData['photo'] = $request->file('photo')->store('avatars', 'media');
        }

        // Changing the phone number invalidates any prior verification — the new number
        // must be verified afresh. (phone_verified_at is not mass-assignable, so reset it
        // explicitly rather than through update().)
        $phoneChanged = array_key_exists('phone', $validatedData) && $validatedData['phone'] !== $user->phone;

        // Captured before the update so the date-of-birth transition can be detected
        // below. The profile form always submits visibility_addable, so "was it in the
        // request" cannot distinguish a deliberate choice from the form echoing back
        // the value it loaded — comparing against the stored value can.
        $dobBefore = $user->date_of_birth?->toDateString();
        $addableBefore = $user->visibility_addable;

        $user->update($validatedData);

        $dobChanged = array_key_exists('date_of_birth', $validatedData)
            && $user->date_of_birth?->toDateString() !== $dobBefore;
        $addableChosen = array_key_exists('visibility_addable', $validatedData)
            && $validatedData['visibility_addable'] !== null
            && $validatedData['visibility_addable'] !== $addableBefore;

        // When an account first declares (or corrects) a date of birth that makes it an
        // under-18, narrow who can find them and add them to trips. The column default
        // is 'public' and is applied at insert, long before any date of birth is known,
        // so the narrowing has to happen here. A deliberate change to the setting in the
        // same request wins — a 17-year-old may legitimately want to stay findable.
        if ($dobChanged && !$addableChosen) {
            $default = $user->defaultVisibilityAddable();
            if ($user->isMinor() && $user->visibility_addable !== $default) {
                $user->update(['visibility_addable' => $default]);
            }
        }

        if ($phoneChanged) {
            $user->forceFill([
                'phone_verified_at' => null,
                'phone_verification_code' => null,
                'phone_verification_sent_at' => null,
                'phone_verification_attempts' => 0,
            ])->save();
        }

        return new UserDetailEmailResource($user->fresh());
    }

    /**
     * Profile lookups. Inactive users — unclaimed placeholders, and people who
     * objected to being listed precisely so they stop being findable — are
     * hidden by the IsActiveScope; only a platform admin (moderation, merges)
     * or the user themselves may bypass it.
     *
     * @return \Illuminate\Database\Eloquent\Builder<User>
     */
    private function profileQuery(mixed $id): \Illuminate\Database\Eloquent\Builder
    {
        $viewer = auth()->user();
        $bypass = $viewer !== null
            && ((string) $viewer->getKey() === (string) $id || $viewer->hasRole('platform_admin'));

        return $bypass ? User::withoutGlobalScopes() : User::query();
    }

    /**
     * Get the 10 most recent trips for a user.
     */
    public function recentTrips($id): ResourceCollection
    {
        $user = $this->profileQuery($id)->findOrFail($id);

        $trips = Trip::visibleTo(auth()->user())
            ->whereHas('participants', function ($query) use ($user) {
                $query->where('user_id', $user->id);
            })
            ->where('start_time', '>=', Carbon::now()->subYear())
            ->with(['system', 'entrance.heroImage', 'entrance.entranceImage', 'exit', 'participants.clubs', 'media'])
            ->orderBy('start_time', 'desc')
            ->limit(10)
            ->get();

        return TripResource::collection($trips);
    }

    /**
     * Get activity heatmap data for a user (hours per day in the last year).
     */
    public function activityHeatmap($id): JsonResponse
    {
        $user = $this->profileQuery($id)->findOrFail($id);

        $oneYearAgo = Carbon::now()->subYear();

        // Match recentTrips above: only aggregate trips the viewer may see,
        // so private trip dates aren't leaked via the heatmap.
        $activity = Trip::visibleTo(auth()->user())
            ->whereHas('participants', function ($query) use ($user) {
                $query->where('user_id', $user->id);
            })
            ->where('start_time', '>=', $oneYearAgo)
            ->whereNotNull('end_time') // Ensure we have an end time
            ->get()
            ->groupBy(function ($trip) {
                return $trip->start_time->format('Y-m-d');
            })
            ->map(function ($tripsOnDate, $date) {
                $totalMinutes = $tripsOnDate->sum(function ($trip) {
                    return $trip->start_time->diffInMinutes($trip->end_time);
                });

                return [
                    'date' => $date,
                    'count' => round($totalMinutes / 60, 1),
                ];
            })
            ->sortBy('date')
            ->values();

        return response()->json($activity);
    }

    /**
     * List all medals accomplished by the user.
     */
    public function medals(User $user): JsonResponse
    {
        $medals = $user->medals()->get();

        return response()->json([
            'user_id' => $user->id,
            'medals' => $medals,
        ]);
    }

    public function export(Request $request, \App\Services\UserDataExportService $exporter): JsonResponse
    {
        $data = $exporter->export($request->user());

        $filename = 'subterra_data_export_'.now()->format('Y-m-d').'.json';

        return response()->json($data, 200, [
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }

    /**
     * Delete a user account. Deletes any trips where the user was the only participant.
     * Keeps all other trips (removes user from them).
     */
    public function destroy(Request $request, User $user_without_scopes): JsonResponse
    {
        $user = $user_without_scopes;
        // Only allow the user themselves or an admin to delete
        if ($request->user()->id !== $user->id && !$request->user()->hasRole('platform_admin')) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        // Deleting the user cascades to their callouts and incidents. Mid-trip that
        // would silently remove the primary safety net (and any live incident record),
        // so refuse until the callout is finished and any incident resolved.
        $hasLiveCallout = $user->callouts()
            ->where(function ($q) {
                $q->whereIn('status', ['active', 'triggered'])
                    ->orWhereHas('incident', fn ($i) => $i->where('status', '!=', 'resolved'));
            })
            ->exists();

        if ($hasLiveCallout) {
            return response()->json([
                'message' => 'This account has an active callout or an unresolved incident. Cancel the callout (or wait for the incident to be resolved) before deleting the account.',
            ], 409);
        }

        // 1. Delete user photo if it's not the default
        if ($user->photo &&
            !str_contains($user->photo, 'default.webp') &&
            !str_contains($user->photo, 'default.png') &&
            !str_starts_with($user->photo, 'http')
        ) {
            \Illuminate\Support\Facades\Storage::disk('media')->delete($user->photo);
        }

        // 2. Clear trips
        // Find all trips where this user is a participant
        $trips = $user->trips()->get();
        foreach ($trips as $trip) {
            $participantCount = $trip->participants()->count();
            if ($participantCount === 1) {
                // User is the only participant, delete the trip
                $trip->delete();
            } else {
                // Remove user from trip participants
                $trip->participants()->detach($user->id);
            }
        }

        // 3. Detach from clubs and medals
        $user->clubs()->detach();
        $user->medals()->detach();

        // 4. Delete the user
        // related callouts, incidents, onto_call_shifts, and collections
        // will be deleted via database cascades.
        // incident_notes will be set to null via database cascade (set null).
        $user->delete();

        return response()->json(['message' => 'Account deleted.'], 200);
    }

    public function updateMe(Request $request): UserDetailEmailResource
    {
        $user = $request->user();

        return $this->store($user, $request);
    }

    public function destroyMe(Request $request): JsonResponse
    {
        $user = $request->user();

        return $this->destroy($request, $user);
    }
}

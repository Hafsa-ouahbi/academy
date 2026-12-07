<?php

namespace App\Http\Controllers;

use App\Models\Central\Formation;
use App\Models\ClassroomParticipant;
use App\Models\ClassroomSession;
use App\Models\User;
use App\Services\ClassroomRecordingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;

class ClassController extends Controller
{
    private const ONLINE_STALE_AFTER_SECONDS = 90;

    /**
     * Display a listing of the resource.
     */

    private function getLastCoach(Formation $class): ?User
    {
        return $class->coach;
    }

    private function getStudents(Formation $class)
    {
        try {
            return $class->students()->get();
        } catch (\Throwable $exception) {
            report($exception);

            return collect();
        }
    }

    private function getGithub(User $user): ?string
    {
        try {
            return $user->socialLinks()->whereRaw('lower(title) = ?', ['github'])->value('url');
        } catch (\Throwable $exception) {
            report($exception);

            return null;
        }
    }

    private function getWakatimeKey(User $user): ?string
    {
        $key = $user->getAttribute('wakatime_api_key');

        return is_string($key) && $key !== '' ? $key : null;
    }

    private function userHasAnyRole(User $user, array $allowedRoles): bool
    {
        return $user->hasAnyRole($allowedRoles);
    }

    private function isAdminUser(User $user): bool
    {
        return $this->userHasAnyRole($user, ['admin', 'super_admin']);
    }

    private function isAssignedToClass(User $user, Formation $class): bool
    {
        return (int) $user->formation_id === (int) $class->id
            || (string) $class->user_id === (string) $user->id;
    }

    private function findFormation(int|string $id): ?Formation
    {
        if (! is_numeric($id)) {
            return null;
        }

        try {
            return Formation::query()->find($id);
        } catch (\Throwable $exception) {
            report($exception);

            return null;
        }
    }

    private function canAccessClass(User $user, Formation $class): bool
    {
        return $this->isAdminUser($user) || $this->isAssignedToClass($user, $class);
    }

    private function canStartClassroom(User $user, Formation $class, ?User $coach): bool
    {
        $isHost = $coach && (int) $coach->id === (int) $user->id;
        $isAssignedCoach = $this->userHasAnyRole($user, ['coach'])
            && $this->isAssignedToClass($user, $class);

        return $this->isAdminUser($user) || $isAssignedCoach || $isHost;
    }

    private function classroomLiveCacheKey(Formation $class): string
    {
        return 'classroom_session_live_'.$class->id;
    }

    private function classroomRoomName(Formation $class): string
    {
        return 'academy-class-'.$class->id;
    }

    private function classTitle(Formation $class): string
    {
        return trim(implode(' ', array_filter([
            $class->type,
            $class->class,
            $class->promo ? 'Promo '.$class->promo : null,
        ])));
    }

    private function avatarUrl(?string $avatar): ?string
    {
        $avatar = trim((string) $avatar);

        if ($avatar === '') {
            return null;
        }

        if (str_starts_with($avatar, 'http://') || str_starts_with($avatar, 'https://')) {
            return $avatar;
        }

        $avatar = str_replace('\\', '/', $avatar);
        $path = ltrim($avatar, '/');
        $filename = basename($path);

        if ($filename === '' || $filename === '.' || $filename === '..') {
            return null;
        }

        $localPath = 'img/avatars/'.$filename;
        if (Storage::disk('public')->exists($localPath)) {
            return '/storage/'.$localPath;
        }

        return null;
    }

    private function getOrCreateClassroomSession(Formation $class, ?User $coach): ClassroomSession
    {
        $roomName = $this->classroomRoomName($class);

        $session = ClassroomSession::where('external_group_id', $roomName)
            ->orWhere('jitsi_room_name', $roomName)
            ->first();

        if (! $session) {
            $session = new ClassroomSession();
            $session->jitsi_room_name = $roomName;
        }

        $session->fill([
            'host_id' => $coach?->id,
            'external_group_id' => $roomName,
            'title' => $this->classTitle($class) ?: 'Classroom session',
            'description' => 'Academy classroom session',
            'status' => $session->status ?: 'scheduled',
            'metadata' => [
                'academy_class_id' => $class->id,
            ],
        ]);
        $session->save();

        return $session;
    }

    private function syncClassroomParticipants(ClassroomSession $session, Formation $class, ?User $coach, User $currentUser): void
    {
        $students = $this->getStudents($class);
        $participants = collect();

        if ($coach) {
            $participants->push([$coach, 'host']);
        }

        foreach ($students as $student) {
            $participants->push([$student, 'student']);
        }

        if (! $participants->contains(fn ($item) => (int) $item[0]->id === (int) $currentUser->id)) {
            $participants->push([
                $currentUser,
                $this->canStartClassroom($currentUser, $class, $coach) ? 'host' : 'student',
            ]);
        }

        foreach ($participants as [$participantUser, $role]) {
            $participant = ClassroomParticipant::firstOrNew([
                'classroom_session_id' => $session->id,
                'user_id' => $participantUser->id,
            ]);

            $participant->role = $role;
            $participant->is_muted ??= true;
            $participant->is_camera_on ??= false;
            $participant->is_screen_sharing ??= false;
            $participant->hand_raised ??= false;
            $participant->can_share_screen = $role === 'host'
                ? true
                : (bool) $participant->can_share_screen;
            $participant->save();
        }
    }

    private function markStaleClassroomParticipantsOffline(ClassroomSession $session): void
    {
        $now = now();

        ClassroomParticipant::where('classroom_session_id', $session->id)
            ->where('is_online', true)
            ->where(function ($query) use ($now): void {
                $query
                    ->whereNull('last_seen_at')
                    ->orWhere('last_seen_at', '<', $now->copy()->subSeconds(self::ONLINE_STALE_AFTER_SECONDS));
            })
            ->update([
                'is_online' => false,
                'is_screen_sharing' => false,
                'hand_raised' => false,
                'left_at' => $now,
                'updated_at' => $now,
            ]);
    }

    private function participantPayload(ClassroomParticipant $participant, ?User $currentUser = null): array
    {
        $participant->loadMissing('user');

        return [
            'id' => $participant->id,
            'user_id' => $participant->user_id,
            'role' => $participant->role,
            'is_online' => (bool) $participant->is_online,
            'is_muted' => (bool) $participant->is_muted,
            'is_camera_on' => (bool) $participant->is_camera_on,
            'is_screen_sharing' => (bool) $participant->is_screen_sharing,
            'can_share_screen' => (bool) $participant->can_share_screen,
            'hand_raised' => (bool) $participant->hand_raised,
            'joined_at' => $participant->joined_at?->toISOString(),
            'left_at' => $participant->left_at?->toISOString(),
            'last_seen_at' => $participant->last_seen_at?->toISOString(),
            'is_current_user' => $currentUser ? (int) $participant->user_id === (int) $currentUser->id : false,
            'user' => [
                'id' => $participant->user?->id,
                'name' => $participant->user?->name,
                'avatar' => $this->avatarUrl($participant->user?->avatar),
                'email' => $participant->user?->email,
                'role' => $participant->role,
            ],
        ];
    }

    private function classroomParticipantsPayload(ClassroomSession $session, User $currentUser)
    {
        $this->markStaleClassroomParticipantsOffline($session);

        return $session->participants()
            ->with('user')
            ->orderByRaw("case when role = 'host' then 0 else 1 end")
            ->orderBy('id')
            ->get()
            ->map(fn (ClassroomParticipant $participant): array => $this->participantPayload($participant, $currentUser))
            ->values();
    }

    public function index()
    {
        $user = Auth::user();
        $classes = Formation::cachedList();

        if (! $user instanceof User) {
            $classes = collect();
        } elseif (! $this->isAdminUser($user)) {
            $classes = $classes->filter(fn (Formation $class): bool => $this->isAssignedToClass($user, $class))->values();
        }
        $info = [];
        $coaches = [];
        foreach ($classes as $class) {
            $tmp = [];

            $lastCoach = $this->getLastCoach($class);
            if ($lastCoach) {
                $tmp["coach"] = $lastCoach["name"];
                // check if the coach is already in coaches list to avoid dupplicates 
                if (!in_array($lastCoach["name"], $coaches)) {
                    $coaches[] = $lastCoach["name"];
                }
            }
            $studentNum = $this->getStudents($class)->count();
            $tmp["id"] = $class->id;
            $tmp["student_num"] = $studentNum;
            $tmp["class"] = $class->class;
            $tmp["promo"] = $class->promo;
            $tmp["type"] = $class->type;
            $info[] = $tmp;
        }
        return Inertia::render('classes/index', [
            "items" => array_values($info),
            "coaches" => $coaches,
        ]);
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        //
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        //
    }

    /**
     * Display the specified resource.
     */
    public function show($id, ClassroomRecordingService $recordingService)
    {

        $class = $this->findFormation($id);
        if (!$class) {
            return abort(404);
        }

        $user = Auth::user();
        abort_unless($this->canAccessClass($user, $class), 403);

        $students = $this->getStudents($class);
        $coach = $this->getLastCoach($class);
        // dd($coach);
        $data = [];
        $data["id"] = $class->id;
        $data["class"] = $class->class;
        $data["promo"] = $class->promo;
        $data["type"] = $class->type;
        if ($coach) {
            $data["coach"] = $coach->name;
        }
        if ($students) {
            foreach ($students as $key => $student) {
                $data["students"][$key]["id"] = $student->id;
                $data["students"][$key]["name"] = $student->name ?: 'Unknown';
                $data["students"][$key]["avatar"] = $student->avatar;
                $data["students"][$key]["field"] = $student->field;
                $data["students"][$key]["status"] = $student->status;
                $data["students"][$key]["promo"] = $class->promo;
                $data["students"][$key]["type"] = $class->type;
                $data["students"][$key]["class"] = $class->class;
                $data["students"][$key]["avatar"] = $this->avatarUrl($student->avatar);
                $data["students"][$key]["email"] = $student->email;
                $data["students"][$key]["gh_url"] = $this->getGithub($student);
                $data["students"][$key]["wakaKey"] = $this->getWakatimeKey($student);
            }
        }
        $data["recordings"] = $recordingService->forClass($class, $user);
        $data["permissions"] = [
            "can_upload_recordings" => $recordingService->canUploadForClass($class, $user),
        ];

        return Inertia::render("classes/[id]", ["data" => $data]);
    }

    public function classroomSession($id)
    {
        $class = $this->findFormation($id);
        if (!$class) {
            return abort(404);
        }

        $user = Auth::user();
        abort_unless($this->canAccessClass($user, $class), 403);

        $students = $this->getStudents($class);
        $coach = $this->getLastCoach($class);
        $data = [];
        $data["id"] = $class->id;
        $data["class"] = $class->class;
        $data["promo"] = $class->promo;
        $data["type"] = $class->type;
        if ($coach) {
            $data["coach"] = $coach->name;
        }
        if ($students) {
            foreach ($students as $key => $student) {
                $data["students"][$key]["id"] = $student->id;
                $data["students"][$key]["name"] = $student->name ?: 'Unknown';
                $data["students"][$key]["avatar"] = $student->avatar;
                $data["students"][$key]["field"] = $student->field;
                $data["students"][$key]["status"] = $student->status;
                $data["students"][$key]["promo"] = $class->promo;
                $data["students"][$key]["type"] = $class->type;
                $data["students"][$key]["class"] = $class->class;
                $data["students"][$key]["avatar"] = $this->avatarUrl($student->avatar);
                $data["students"][$key]["email"] = $student->email;
                $data["students"][$key]["gh_url"] = $this->getGithub($student);
                $data["students"][$key]["wakaKey"] = $this->getWakatimeKey($student);
            }
        }

        $classTitle = $this->classTitle($class);
        $isHost = $coach && (int) $coach->id === (int) $user->id;
        $canStartRoom = $this->canStartClassroom($user, $class, $coach);
        $canRecord = $canStartRoom;
        $canShareScreen = $canStartRoom;
        $roomIsLive = (bool) Cache::get($this->classroomLiveCacheKey($class), false);
        $session = $this->getOrCreateClassroomSession($class, $coach);
        $this->syncClassroomParticipants($session, $class, $coach, $user);
        $this->markStaleClassroomParticipantsOffline($session);
        $session->load('participants.user');
        $participants = $this->classroomParticipantsPayload($session, $user);
        $currentParticipant = $participants->firstWhere('user_id', $user->id);
        $roomName = $this->classroomRoomName($class);

        return Inertia::render('classroom/sessions/[id]', [
            'data' => $data,
            'classroom' => [
                'status' => 'pending',
                'message' => 'Jitsi video ready',
                'session_id' => $session->id,
                'participants' => $participants,
                'current_participant' => $currentParticipant,
                'current_user' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'avatar' => $this->avatarUrl($user->avatar),
                    'email' => $user->email,
                    'role' => $currentParticipant['role'] ?? 'student',
                ],
                'permissions' => [
                    'can_join' => true,
                    'can_send_message' => false,
                    'can_upload_resource' => false,
                    'can_moderate_participants' => $canStartRoom,
                    'can_share_screen' => $canShareScreen || (bool) ($currentParticipant['can_share_screen'] ?? false),
                    'can_manage_recordings' => false,
                ],
            ],
            'jitsiAccess' => [
                'provider' => config('services.jitsi.provider'),
                'domain' => config('services.jitsi.domain'),
                'script_url' => config('services.jitsi.script_url'),
                'room_name' => $roomName,
                'display_name' => $user->name,
                'is_host' => $isHost,
                'can_start_room' => $canStartRoom,
                'can_share_screen' => $canShareScreen,
                'can_record' => $canRecord,
                'room_is_live' => $roomIsLive,
                'host_is_online' => $roomIsLive,
                'subject' => $classTitle ?: 'Classroom session',
                'user_id' => $user->id,
                'auth_enabled' => false,
                'jwt' => null,
                'expires_at' => null,
            ],
        ]);
    }

    public function startClassroomSession($id): JsonResponse
    {
        $class = $this->findFormation($id);
        if (!$class) {
            return abort(404);
        }

        $user = Auth::user();
        abort_unless($this->canAccessClass($user, $class), 403);

        $coach = $this->getLastCoach($class);
        abort_unless($this->canStartClassroom($user, $class, $coach), 403);

        $session = $this->getOrCreateClassroomSession($class, $coach);
        $this->syncClassroomParticipants($session, $class, $coach, $user);
        $participant = ClassroomParticipant::where('classroom_session_id', $session->id)
            ->where('user_id', $user->id)
            ->first();

        if ($participant) {
            $participant->fill([
                'is_online' => true,
                'left_at' => null,
                'last_seen_at' => now(),
                'joined_at' => now(),
            ])->save();
        }

        $liveStatus = Cache::get($this->classroomLiveCacheKey($class));
        $startedAt = is_array($liveStatus) && ! empty($liveStatus['started_at'])
            ? $liveStatus['started_at']
            : now()->toIso8601String();

        Cache::put($this->classroomLiveCacheKey($class), [
            'is_live' => true,
            'started_at' => $startedAt,
            'started_by' => $user->id,
        ], now()->addHours(2));

        return response()->json([
            'room_is_live' => true,
            'participant' => $participant ? $this->participantPayload($participant, $user) : null,
            'participants' => $this->classroomParticipantsPayload($session->fresh(), $user),
        ]);
    }

    public function classroomSessionStatus($id): JsonResponse
    {
        $class = $this->findFormation($id);
        if (!$class) {
            return abort(404);
        }

        $user = Auth::user();
        abort_unless($this->canAccessClass($user, $class), 403);

        $coach = $this->getLastCoach($class);
        $roomIsLive = (bool) Cache::get($this->classroomLiveCacheKey($class), false);
        $session = $this->getOrCreateClassroomSession($class, $coach);
        $this->syncClassroomParticipants($session, $class, $coach, $user);
        $session->load('participants.user');
        $participants = $this->classroomParticipantsPayload($session, $user);

        return response()->json([
            'room_is_live' => $roomIsLive,
            'can_start_room' => $this->canStartClassroom($user, $class, $coach),
            'participant' => $participants->firstWhere('user_id', $user->id),
            'participants' => $participants,
        ]);
    }

    public function stopClassroomSession($id): JsonResponse
    {
        $class = $this->findFormation($id);
        if (!$class) {
            return abort(404);
        }

        $user = Auth::user();
        abort_unless($this->canAccessClass($user, $class), 403);

        $coach = $this->getLastCoach($class);
        abort_unless($this->canStartClassroom($user, $class, $coach), 403);

        $session = $this->getOrCreateClassroomSession($class, $coach);
        $participant = ClassroomParticipant::where('classroom_session_id', $session->id)
            ->where('user_id', $user->id)
            ->first();

        if ($participant) {
            $participant->fill([
                'is_online' => false,
                'is_screen_sharing' => false,
                'hand_raised' => false,
                'left_at' => now(),
                'last_seen_at' => now(),
            ])->save();
        }

        Cache::forget($this->classroomLiveCacheKey($class));

        return response()->json([
            'room_is_live' => false,
            'participant' => $participant ? $this->participantPayload($participant, $user) : null,
            'participants' => $this->classroomParticipantsPayload($session->fresh(), $user),
        ]);
    }

    public function joinClassroomParticipant($id): JsonResponse
    {
        $class = $this->findFormation($id);
        if (!$class) {
            return abort(404);
        }

        $user = Auth::user();
        abort_unless($this->canAccessClass($user, $class), 403);

        $coach = $this->getLastCoach($class);
        $session = $this->getOrCreateClassroomSession($class, $coach);
        $this->syncClassroomParticipants($session, $class, $coach, $user);

        $participant = ClassroomParticipant::where('classroom_session_id', $session->id)
            ->where('user_id', $user->id)
            ->firstOrFail();

        $participant->fill([
            'is_online' => true,
            'left_at' => null,
            'last_seen_at' => now(),
            'joined_at' => now(),
        ])->save();

        return response()->json([
            'participant' => $this->participantPayload($participant, $user),
            'participants' => $this->classroomParticipantsPayload($session->fresh(), $user),
        ]);
    }

    public function leaveClassroomParticipant($id): JsonResponse
    {
        $class = $this->findFormation($id);
        if (!$class) {
            return abort(404);
        }

        $user = Auth::user();
        abort_unless($this->canAccessClass($user, $class), 403);

        $coach = $this->getLastCoach($class);
        $session = $this->getOrCreateClassroomSession($class, $coach);
        $this->syncClassroomParticipants($session, $class, $coach, $user);

        $participant = ClassroomParticipant::where('classroom_session_id', $session->id)
            ->where('user_id', $user->id)
            ->firstOrFail();

        $participant->fill([
            'is_online' => false,
            'is_screen_sharing' => false,
            'hand_raised' => false,
            'left_at' => now(),
            'last_seen_at' => now(),
        ])->save();

        return response()->json([
            'participant' => $this->participantPayload($participant, $user),
            'participants' => $this->classroomParticipantsPayload($session->fresh(), $user),
        ]);
    }

    public function heartbeatClassroomParticipant($id): JsonResponse
    {
        $class = $this->findFormation($id);
        if (!$class) {
            return abort(404);
        }

        $user = Auth::user();
        abort_unless($this->canAccessClass($user, $class), 403);

        $coach = $this->getLastCoach($class);
        $session = $this->getOrCreateClassroomSession($class, $coach);
        $this->syncClassroomParticipants($session, $class, $coach, $user);

        $participant = ClassroomParticipant::where('classroom_session_id', $session->id)
            ->where('user_id', $user->id)
            ->firstOrFail();

        $participant->fill([
            'is_online' => true,
            'left_at' => null,
            'last_seen_at' => now(),
        ])->save();

        return response()->json([
            'participant' => $this->participantPayload($participant, $user),
        ]);
    }

    public function updateClassroomParticipantScreenShare(Request $request, $id, $participant): JsonResponse
    {
        $class = $this->findFormation($id);
        if (!$class) {
            return abort(404);
        }

        $user = Auth::user();
        abort_unless($this->canAccessClass($user, $class), 403);

        $coach = $this->getLastCoach($class);
        abort_unless($this->canStartClassroom($user, $class, $coach), 403);

        $validated = $request->validate([
            'allowed' => ['required', 'boolean'],
        ]);

        $session = $this->getOrCreateClassroomSession($class, $coach);
        $this->syncClassroomParticipants($session, $class, $coach, $user);

        $targetParticipant = ClassroomParticipant::where('classroom_session_id', $session->id)
            ->whereKey($participant)
            ->firstOrFail();

        abort_if((int) $targetParticipant->user_id === (int) $user->id, 403);
        abort_if($targetParticipant->role === 'host', 403);

        $allowed = (bool) $validated['allowed'];
        $targetParticipant->can_share_screen = $allowed;

        if (! $allowed) {
            $targetParticipant->is_screen_sharing = false;
        }

        $targetParticipant->save();

        return response()->json([
            'participant' => $this->participantPayload($targetParticipant, $user),
            'participants' => $this->classroomParticipantsPayload($session->fresh(), $user),
        ]);
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(Formation $classes)
    {
        //
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, Formation $classes)
    {
        //
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Formation $classes)
    {
        //
    }
}

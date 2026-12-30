<?php

namespace App\Http\Controllers;

use App\Models\Central\Formation;
use App\Models\ClassroomParticipant;
use App\Models\ClassroomSession;
use App\Models\User;
use App\Services\ClassroomRecordingService;
use App\Services\JitsiTokenService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Inertia;

class ClassController extends Controller
{
    private const ONLINE_STALE_AFTER_SECONDS = 90;

    public function __construct(private JitsiTokenService $jitsiTokens) {}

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

    private function roomIsLive(Formation $class): bool
    {
        return $this->isLiveCacheValue(Cache::get($this->classroomLiveCacheKey($class)));
    }

    private function isLiveCacheValue(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        return is_array($value) && (bool) ($value['is_live'] ?? false);
    }

    private function putLiveRoom(Formation $class, User $user): void
    {
        $liveStatus = Cache::get($this->classroomLiveCacheKey($class));
        $startedAt = is_array($liveStatus) && ! empty($liveStatus['started_at'])
            ? $liveStatus['started_at']
            : now()->toIso8601String();
        $startedBy = is_array($liveStatus) && ! empty($liveStatus['started_by'])
            ? $liveStatus['started_by']
            : $user->id;

        Cache::put($this->classroomLiveCacheKey($class), [
            'is_live' => true,
            'started_at' => $startedAt,
            'started_by' => $startedBy,
        ], now()->addSeconds(self::ONLINE_STALE_AFTER_SECONDS));
    }

    private function renewLiveRoom(Formation $class): void
    {
        $key = $this->classroomLiveCacheKey($class);
        $liveStatus = Cache::get($key);

        if (! is_array($liveStatus) || ! $this->isLiveCacheValue($liveStatus)) {
            return;
        }

        Cache::put($key, [
            'is_live' => true,
            'started_at' => $liveStatus['started_at'] ?? now()->toIso8601String(),
            'started_by' => $liveStatus['started_by'] ?? null,
        ], now()->addSeconds(self::ONLINE_STALE_AFTER_SECONDS));
    }

    private function findClassroomSession(Formation $class): ?ClassroomSession
    {
        $roomName = $this->classroomRoomName($class);

        return ClassroomSession::query()
            ->where('external_group_id', $roomName)
            ->orWhere('jitsi_room_name', $roomName)
            ->first();
    }

    private function classroomRoomName(Formation $class): string
    {
        return 'academy-class-'.$class->id;
    }

    /**
     * Mark the class live. Each new live session gets its own unguessable video
     * room; joining a session that is already live keeps the current one.
     */
    private function openLiveRoom(Formation $class, ClassroomSession $session, User $user): void
    {
        Cache::lock($this->classroomLiveCacheKey($class).'_start', 10)
            ->block(5, function () use ($class, $session, $user): void {
                if (! $this->roomIsLive($class)) {
                    $session->jitsi_room_name = 'lionsgeek-'.Str::lower(Str::random(40));
                    $session->save();
                }

                $this->putLiveRoom($class, $user);
            });
    }

    private function connectionCacheKey(Formation $class, User $user): string
    {
        return 'classroom_connection_'.$class->id.'_'.$user->id;
    }

    /**
     * Remember which page the user joined from. The newest one wins, so the same
     * person is never in the call twice.
     */
    private function claimConnection(Request $request, Formation $class, User $user): void
    {
        $validated = $request->validate([
            'connection_id' => ['nullable', 'string', 'max:64'],
        ]);

        if (! empty($validated['connection_id'])) {
            Cache::put($this->connectionCacheKey($class, $user), $validated['connection_id'], now()->addHours(12));
        }
    }

    private function wasReplacedByNewerConnection(Request $request, Formation $class, User $user): bool
    {
        $connectionId = $request->input('connection_id');
        $activeConnectionId = Cache::get($this->connectionCacheKey($class, $user));

        return $connectionId && $activeConnectionId && $connectionId !== $activeConnectionId;
    }

    /**
     * The room name works as a key to the call, so it is only sent while the
     * class is live.
     *
     * @return array{room_name: ?string, auth_enabled: bool, jwt: ?string, expires_at: ?string}
     */
    private function liveRoomAccess(?ClassroomSession $session, User $user, bool $roomIsLive, bool $moderator): array
    {
        if (! $roomIsLive || ! $session) {
            return [
                'room_name' => null,
                'auth_enabled' => filter_var(config('services.jitsi.auth_enabled'), FILTER_VALIDATE_BOOLEAN),
                'jwt' => null,
                'expires_at' => null,
            ];
        }

        $session->refresh();

        return [
            'room_name' => $session->jitsi_room_name,
            ...$this->jitsiTokens->forRoom($user, $session->jitsi_room_name, $moderator),
        ];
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
        $session = $this->findClassroomSession($class);

        if (! $session) {
            $session = new ClassroomSession;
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
            if ($coach && (int) $student->id === (int) $coach->id) {
                continue;
            }

            $participants->push([$student, 'student']);
        }

        if (! $participants->contains(fn ($item) => (int) $item[0]->id === (int) $currentUser->id)) {
            $participants->push([
                $currentUser,
                $this->canStartClassroom($currentUser, $class, $coach) ? 'host' : 'student',
            ]);
        }

        $keepIds = [];

        foreach ($participants as [$participantUser, $role]) {
            $userId = (int) $participantUser->id;

            if (isset($keepIds[$userId])) {
                continue;
            }

            $keepIds[$userId] = true;
            $participant = ClassroomParticipant::firstOrNew([
                'classroom_session_id' => $session->id,
                'user_id' => $userId,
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

        // An admin can run the class without belonging to it. Keep staff who are
        // connected when somebody else's request refreshes the list.
        ClassroomParticipant::query()
            ->with('user')
            ->where('classroom_session_id', $session->id)
            ->whereNotIn('user_id', array_keys($keepIds))
            ->where('is_online', true)
            ->where('last_seen_at', '>=', now()->subSeconds(self::ONLINE_STALE_AFTER_SECONDS))
            ->get()
            ->filter(fn (ClassroomParticipant $participant): bool => $participant->user
                && $this->canStartClassroom($participant->user, $class, $coach))
            ->each(function (ClassroomParticipant $participant) use (&$keepIds): void {
                $keepIds[(int) $participant->user_id] = true;
            });

        ClassroomParticipant::query()
            ->where('classroom_session_id', $session->id)
            ->whereNotIn('user_id', array_keys($keepIds))
            ->delete();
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
                $tmp['coach'] = $lastCoach['name'];
                // check if the coach is already in coaches list to avoid dupplicates
                if (! in_array($lastCoach['name'], $coaches)) {
                    $coaches[] = $lastCoach['name'];
                }
            }
            $studentNum = $this->getStudents($class)->count();
            $tmp['id'] = $class->id;
            $tmp['student_num'] = $studentNum;
            $tmp['promo'] = $class->promo;
            $tmp['name'] = $class->name;
            $tmp['type'] = $class->type;
            $info[] = $tmp;
        }

        return Inertia::render('classes/index', [
            'items' => array_values($info),
            'coaches' => $coaches,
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
        if (! $class) {
            return abort(404);
        }

        $user = Auth::user();
        abort_unless($this->canAccessClass($user, $class), 403);

        $students = $this->getStudents($class);
        $coach = $this->getLastCoach($class);
        // dd($coach);
        $data = [];
        $data['id'] = $class->id;
        $data['class'] = $class->class;
        $data['promo'] = $class->promo;
        $data['type'] = $class->type;
        if ($coach) {
            $data['coach'] = $coach->name;
        }
        if ($students) {
            foreach ($students as $key => $student) {
                $data['students'][$key]['id'] = $student->id;
                $data['students'][$key]['name'] = $student->name ?: 'Unknown';
                $data['students'][$key]['avatar'] = $student->avatar;
                $data['students'][$key]['field'] = $student->field;
                $data['students'][$key]['status'] = $student->status;
                $data['students'][$key]['promo'] = $class->promo;
                $data['students'][$key]['type'] = $class->type;
                $data['students'][$key]['class'] = $class->class;
                $data['students'][$key]['avatar'] = $this->avatarUrl($student->avatar);
                $data['students'][$key]['email'] = $student->email;
                $data['students'][$key]['gh_url'] = $this->getGithub($student);
            }
        }
        $data['recordings'] = $recordingService->forClass($class, $user);
        $data['is_live'] = $this->roomIsLive($class);
        $data['permissions'] = [
            'can_upload_recordings' => $recordingService->canUploadForClass($class, $user),
            'can_start_classroom' => $this->canStartClassroom($user, $class, $coach),
        ];

        return Inertia::render('classes/[id]', ['data' => $data]);
    }

    public function classroomSession($id)
    {
        $class = $this->findFormation($id);
        if (! $class) {
            return abort(404);
        }

        $user = Auth::user();
        abort_unless($this->canAccessClass($user, $class), 403);

        $students = $this->getStudents($class);
        $coach = $this->getLastCoach($class);
        $data = [];
        $data['id'] = $class->id;
        $data['class'] = $class->class;
        $data['promo'] = $class->promo;
        $data['type'] = $class->type;
        if ($coach) {
            $data['coach'] = $coach->name;
        }
        if ($students) {
            foreach ($students as $key => $student) {
                $data['students'][$key]['id'] = $student->id;
                $data['students'][$key]['name'] = $student->name ?: 'Unknown';
                $data['students'][$key]['avatar'] = $student->avatar;
                $data['students'][$key]['field'] = $student->field;
                $data['students'][$key]['status'] = $student->status;
                $data['students'][$key]['promo'] = $class->promo;
                $data['students'][$key]['type'] = $class->type;
                $data['students'][$key]['class'] = $class->class;
                $data['students'][$key]['avatar'] = $this->avatarUrl($student->avatar);
                $data['students'][$key]['email'] = $student->email;
                $data['students'][$key]['gh_url'] = $this->getGithub($student);
            }
        }

        $classTitle = $this->classTitle($class);
        $isHost = $coach && (int) $coach->id === (int) $user->id;
        $canStartRoom = $this->canStartClassroom($user, $class, $coach);
        $canRecord = $canStartRoom;
        $canShareScreen = $canStartRoom;
        $roomIsLive = $this->roomIsLive($class);
        $session = $this->getOrCreateClassroomSession($class, $coach);
        $this->syncClassroomParticipants($session, $class, $coach, $user);
        $this->markStaleClassroomParticipantsOffline($session);
        $session->load('participants.user');
        $participants = $this->classroomParticipantsPayload($session, $user);
        $currentParticipant = $participants->firstWhere('user_id', $user->id);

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
                'display_name' => $user->name,
                'is_host' => $isHost,
                'can_start_room' => $canStartRoom,
                'can_share_screen' => $canShareScreen,
                'can_record' => $canRecord,
                'room_is_live' => $roomIsLive,
                'host_is_online' => $roomIsLive,
                'subject' => $classTitle ?: 'Classroom session',
                'user_id' => $user->id,
                ...$this->liveRoomAccess($session, $user, $roomIsLive, $canStartRoom),
            ],
        ]);
    }

    public function startClassroomSession(Request $request, $id): JsonResponse
    {
        $class = $this->findFormation($id);
        if (! $class) {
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

        $this->claimConnection($request, $class, $user);
        $this->openLiveRoom($class, $session, $user);

        return response()->json([
            'room_is_live' => true,
            'room_access' => $this->liveRoomAccess($session, $user, true, true),
            'participant' => $participant ? $this->participantPayload($participant, $user) : null,
            'participants' => $this->classroomParticipantsPayload($session->fresh(), $user),
        ]);
    }

    public function classroomSessionStatus($id): JsonResponse
    {
        $class = $this->findFormation($id);
        if (! $class) {
            return abort(404);
        }

        $user = Auth::user();
        abort_unless($this->canAccessClass($user, $class), 403);

        $coach = $this->getLastCoach($class);
        $canStartRoom = $this->canStartClassroom($user, $class, $coach);
        $roomIsLive = $this->roomIsLive($class);
        $session = $this->findClassroomSession($class);
        $participants = $session
            ? $this->classroomParticipantsPayload($session, $user)
            : collect();

        return response()->json([
            'room_is_live' => $roomIsLive,
            'room_access' => $this->liveRoomAccess($session, $user, $roomIsLive, $canStartRoom),
            'can_start_room' => $canStartRoom,
            'active_connection_id' => Cache::get($this->connectionCacheKey($class, $user)),
            'participant' => $participants->firstWhere('user_id', $user->id),
            'participants' => $participants,
        ]);
    }

    public function stopClassroomSession($id): JsonResponse
    {
        $class = $this->findFormation($id);
        if (! $class) {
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

    public function joinClassroomParticipant(Request $request, $id): JsonResponse
    {
        $class = $this->findFormation($id);
        if (! $class) {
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

        $this->claimConnection($request, $class, $user);
        $roomIsLive = $this->roomIsLive($class);

        return response()->json([
            'room_is_live' => $roomIsLive,
            'room_access' => $this->liveRoomAccess(
                $session,
                $user,
                $roomIsLive,
                $this->canStartClassroom($user, $class, $coach),
            ),
            'participant' => $this->participantPayload($participant, $user),
            'participants' => $this->classroomParticipantsPayload($session->fresh(), $user),
        ]);
    }

    public function leaveClassroomParticipant(Request $request, $id): JsonResponse
    {
        $class = $this->findFormation($id);
        if (! $class) {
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

        // A page that was already replaced must not mark the newer one offline.
        if (! $this->wasReplacedByNewerConnection($request, $class, $user)) {
            $participant->fill([
                'is_online' => false,
                'is_screen_sharing' => false,
                'hand_raised' => false,
                'left_at' => now(),
                'last_seen_at' => now(),
            ])->save();
        }

        return response()->json([
            'participant' => $this->participantPayload($participant, $user),
            'participants' => $this->classroomParticipantsPayload($session->fresh(), $user),
        ]);
    }

    public function heartbeatClassroomParticipant($id): JsonResponse
    {
        $class = $this->findFormation($id);
        if (! $class) {
            return abort(404);
        }

        $user = Auth::user();
        abort_unless($this->canAccessClass($user, $class), 403);

        $coach = $this->getLastCoach($class);
        $session = $this->findClassroomSession($class);

        if (! $session) {
            abort(404);
        }

        // The class stays live as long as staff are connected, whatever happens
        // to their row in the participant list.
        if ($this->canStartClassroom($user, $class, $coach)) {
            $this->renewLiveRoom($class);
        }

        $findParticipant = fn () => ClassroomParticipant::where('classroom_session_id', $session->id)
            ->where('user_id', $user->id);
        $participant = $findParticipant()->first();

        if (! $participant) {
            $this->syncClassroomParticipants($session, $class, $coach, $user);
            $participant = $findParticipant()->firstOrFail();
        }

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
        if (! $class) {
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

<?php

namespace App\Models;

use App\Models\Central\User as CentralUser;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Notifications\Notifiable;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\PasskeyAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Passkeys\Passkeys;

class User extends CentralUser implements PasskeyUser
{
    public const SUSPENDED_MESSAGE = 'Your account is suspended.';

    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, PasskeyAuthenticatable, TwoFactorAuthenticatable;

    public function passkeys(): HasMany
    {
        return $this->academyHasMany(Passkeys::passkeyModel(), 'user_id');
    }

    public function createdCourses(): HasMany
    {
        return $this->academyHasMany(Course::class, 'created_by');
    }

    public function hostedClassroomSessions(): HasMany
    {
        return $this->academyHasMany(ClassroomSession::class, 'host_id');
    }

    public function classroomParticipations(): HasMany
    {
        return $this->academyHasMany(ClassroomParticipant::class, 'user_id');
    }

    public function classroomSessions(): BelongsToMany
    {
        return $this->academyBelongsToMany(
            ClassroomSession::class,
            'classroom_participants',
            'user_id',
            'classroom_session_id',
            'classroomSessions',
        )->withPivot(['role', 'is_online', 'is_muted', 'is_camera_on', 'is_screen_sharing', 'can_share_screen', 'hand_raised', 'joined_at', 'left_at', 'last_seen_at'])
            ->withTimestamps();
    }

    public function classroomMessages(): HasMany
    {
        return $this->academyHasMany(ClassroomMessage::class, 'sender_id');
    }

    public function classroomResources(): HasMany
    {
        return $this->academyHasMany(ClassroomResource::class, 'uploaded_by');
    }

    public function classroomAttendanceRecords(): HasMany
    {
        return $this->academyHasMany(ClassroomAttendance::class, 'user_id');
    }

    public function exerciseAttempts(): HasMany
    {
        return $this->academyHasMany(ExerciseAttempt::class, 'user_id');
    }

    public function badges(): BelongsToMany
    {
        return $this->academyBelongsToMany(Badge::class, 'user_badges', 'user_id', 'badge_id', 'badges')
            ->withPivot(['earned_at'])
            ->withTimestamps();
    }

    public function userBadges(): HasMany
    {
        return $this->academyHasMany(UserBadge::class, 'user_id');
    }

    private function academyHasMany(string $related, string $foreignKey): HasMany
    {
        $instance = $this->academyInstance($related);

        return $this->newHasMany(
            $instance->newQuery(),
            $this,
            $instance->qualifyColumn($foreignKey),
            $this->getKeyName(),
        );
    }

    private function academyBelongsToMany(
        string $related,
        string $table,
        string $foreignPivotKey,
        string $relatedPivotKey,
        string $relationName,
    ): BelongsToMany {
        $instance = $this->academyInstance($related);

        return $this->newBelongsToMany(
            $instance->newQuery(),
            $this,
            $table,
            $foreignPivotKey,
            $relatedPivotKey,
            $this->getKeyName(),
            $instance->getKeyName(),
            $relationName,
        );
    }

    private function academyInstance(string $related): Model
    {
        /** @var Model $instance */
        $instance = new $related;
        $instance->setConnection(config('database.default'));

        return $instance;
    }
}

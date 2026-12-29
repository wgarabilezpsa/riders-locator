<?php

namespace App\Services;

use App\Models\User;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use SensitiveParameter;
use stdClass;

class PrivateRides
{
    private const REPLAY_MS = 900_000;

    public function __construct(private readonly RideAccess $access) {}

    public function create(User $owner, array $data): array
    {
        return DB::transaction(function () use ($owner, $data): array {
            $this->access->recheckLeader($owner);
            $id = $this->id();
            $now = $this->now();
            $expiresAt = $now + config('rides.lifetime_minutes') * 60_000;
            $capacity = config('rides.capacity');
            $stops = $this->normalizeStops($data['stops'] ?? [$data['checkpoint']]);
            DB::table('rides')->insert([
                'id' => $id, 'owner_id' => $owner->id, 'title' => $data['title'], 'mode' => $data['mode'],
                'status' => 'lobby', 'capacity' => $capacity, 'created_at' => $now, 'expires_at' => $expiresAt,
                'stops' => json_encode($stops, JSON_THROW_ON_ERROR),
            ] + $this->checkpointColumns($stops[0]));
            DB::table('ride_members')->insert([
                'id' => $this->id(), 'ride_id' => $id, 'user_id' => $owner->id,
                'display_name' => $data['display_name'], 'joined_at' => $now,
            ]);

            return [
                'ride_id' => $id, 'expires_at' => $expiresAt, 'code' => $this->issueCode($id, $expiresAt),
                'capacity' => $capacity, 'remaining_places' => $capacity - 1,
            ];
        }, 3);
    }

    public function list(User $owner): array
    {
        return DB::table('rides')->where('owner_id', $owner->id)
            ->whereIn('status', ['lobby', 'active'])->where('expires_at', '>', $this->now())
            ->orderByDesc('id')->get(['id', 'title', 'status', 'expires_at'])->all();
    }

    public function join(#[SensitiveParameter] string $code, string $name, #[SensitiveParameter] string $key): array
    {
        $hint = DB::table('ride_invites')->where('code_hash', $this->codeHash($code))->where('code_digits', 8)->first(['id', 'ride_id']);
        if ($hint === null) {
            RideAccess::fail('invalid_invite', 404);
        }

        return DB::transaction(function () use ($hint, $name, $key): array {
            $ride = $this->lockedRide($hint->ride_id);
            $now = $this->now();
            $this->requireOpen($ride, $now);
            $invite = DB::table('ride_invites')->where('id', $hint->id)->first();
            $keyHash = hash('sha256', $key);
            $fingerprint = hash('sha256', $name);
            $replay = DB::table('ride_join_replays')
                ->where('invite_id', $hint->id)->where('key_hash', $keyHash)->first();
            if ($replay !== null) {
                if (! hash_equals($replay->fingerprint, $fingerprint)) {
                    RideAccess::fail('idempotency_conflict', 409);
                }
                $active = DB::table('ride_credentials')->where('member_id', $replay->member_id)
                    ->whereNull('revoked_at')->where('expires_at', '>', $now)->exists();
                if (! $active) {
                    RideAccess::fail('replay_unavailable', 409);
                }
                if ($replay->encrypted_token === null || $replay->replay_until <= $now) {
                    RideAccess::fail('replay_expired', 409);
                }

                return [
                    'ride_id' => $ride->id, 'member_id' => $replay->member_id,
                    'member_token' => Crypt::decryptString($replay->encrypted_token),
                ];
            }

            if ($invite === null || $invite->revoked_at !== null || $invite->expires_at <= $now) {
                RideAccess::fail('invalid_invite', 404);
            }
            if ($this->currentMembers($ride->id)->count() >= $ride->capacity) {
                RideAccess::fail('room_full', 409);
            }

            $member = $this->id();
            $token = bin2hex(random_bytes(32));
            DB::table('ride_members')->insert([
                'id' => $member, 'ride_id' => $ride->id, 'display_name' => $name, 'joined_at' => $now,
            ]);
            DB::table('ride_credentials')->insert([
                'member_id' => $member, 'token_hash' => hash('sha256', $token), 'expires_at' => $ride->expires_at,
            ]);
            DB::table('ride_join_replays')->insert([
                'invite_id' => $invite->id, 'member_id' => $member, 'key_hash' => $keyHash,
                'fingerprint' => $fingerprint, 'encrypted_token' => Crypt::encryptString($token),
                'replay_until' => min($now + self::REPLAY_MS, $ride->expires_at),
            ]);

            return ['ride_id' => $ride->id, 'member_id' => $member, 'member_token' => $token];
        }, 3);
    }

    public function snapshot(Request $request, string $id): array
    {
        return DB::transaction(function () use ($request, $id): array {
            $ride = DB::table('rides')->where('id', $id)->sharedLock()->first();
            if ($ride === null) {
                RideAccess::fail('ride_not_found', 404);
            }

            $now = $this->now();
            $viewer = $this->viewer($request, $ride, $now, writing: false);
            $isLeader = $viewer->leader_token_id !== null;
            $members = $this->currentMembers($ride->id)->orderBy('id')->get();
            $sharing = DB::table('ride_sharing_sessions')->whereIn('member_id', $members->pluck('id'))
                ->where('expires_at', '>', $now)->pluck('generation', 'member_id');
            $locations = DB::table('latest_locations')->whereIn('member_id', $sharing->keys())
                ->where('expires_at', '>', $now)->get()->keyBy('member_id');

            $authors = $members->pluck('display_name', 'id');
            $members = $members->map(static fn (stdClass $member): array => [
                'id' => $member->id,
                'display_name' => $member->display_name,
                'role' => $member->user_id !== null ? 'leader' : ($ride->sweep_member_id === $member->id ? 'sweep' : 'rider'),
                'sharing' => $sharing->has($member->id),
                'location' => $locations->has($member->id) ? [
                    'latitude' => (float) $locations[$member->id]->latitude,
                    'longitude' => (float) $locations[$member->id]->longitude,
                    'accuracy' => (float) $locations[$member->id]->accuracy,
                    'captured_at' => (int) $locations[$member->id]->captured_at,
                    'received_at' => (int) $locations[$member->id]->received_at,
                    'expires_at' => (int) $locations[$member->id]->expires_at,
                ] : null,
            ])->all();

            return [
                'server_time' => $now,
                'ride' => [
                    'id' => $ride->id, 'title' => $ride->title, 'status' => $ride->status,
                    'mode' => $ride->mode, 'expires_at' => (int) $ride->expires_at,
                    'capacity' => (int) $ride->capacity, 'remaining_places' => $ride->capacity - count($members),
                ],
                'viewer' => [
                    'role' => $isLeader ? 'leader' : 'rider', 'member_id' => $viewer->id,
                    'generation' => $sharing->get($viewer->id),
                ],
                'invite_active' => $isLeader && DB::table('ride_invites')->where('ride_id', $ride->id)->where('code_digits', 8)
                    ->whereNull('revoked_at')->where('expires_at', '>', $now)->exists(),
                'members' => $members,
                'pins' => $this->pins($ride->id)->orderBy('id')->get()->map(static fn (stdClass $pin): array => [
                    'id' => $pin->id, 'member_id' => $pin->member_id, 'author' => $authors[$pin->member_id],
                    'label' => $pin->label, 'latitude' => (float) $pin->latitude, 'longitude' => (float) $pin->longitude,
                    'revision' => (int) $pin->revision,
                ])->all(),
                'stops' => $this->stops($ride),
                'current_stop' => $ride->current_stop === null ? null : (int) $ride->current_stop,
                'checkpoint' => $ride->checkpoint_label === null ? null : [
                    'label' => $ride->checkpoint_label, 'address' => $ride->checkpoint_address,
                    'latitude' => (float) $ride->checkpoint_latitude, 'longitude' => (float) $ride->checkpoint_longitude,
                    'revision' => (int) $ride->checkpoint_revision,
                ],
            ];
        }, 3);
    }

    public function startSharing(Request $request, string $id, #[SensitiveParameter] string $key): array
    {
        return DB::transaction(function () use ($request, $id, $key): array {
            $ride = $this->lockedRide($id);
            $now = $this->now();
            $viewer = $this->viewer($request, $ride, $now);
            if ($ride->status !== 'active') {
                RideAccess::fail('ride_not_active', 409);
            }

            $keyHash = hash('sha256', $key);
            $replay = DB::table('ride_sharing_replays')->where('member_id', $viewer->id)->where('key_hash', $keyHash)->first();
            $sessions = DB::table('ride_sharing_sessions')->where('member_id', $viewer->id);
            if ($replay !== null) {
                $session = $sessions->first();
                if ($session === null || $session->generation !== $replay->generation || $session->expires_at <= $now
                    || $session->leader_token_id !== $viewer->leader_token_id) {
                    RideAccess::fail('replay_unavailable', 409);
                }
                if ($replay->encrypted_token === null || $replay->replay_until <= $now) {
                    RideAccess::fail('replay_expired', 409);
                }
                $generation = $session->generation;
                $expiresAt = (int) $session->expires_at;
                $token = Crypt::decryptString($replay->encrypted_token);
            } else {
                $this->clearSharing([$viewer->id]);
                $generation = $this->id();
                $expiresAt = min($viewer->expires_at, $ride->expires_at);
                $token = bin2hex(random_bytes(32));
                DB::table('ride_sharing_sessions')->insert([
                    'member_id' => $viewer->id, 'leader_token_id' => $viewer->leader_token_id,
                    'generation' => $generation, 'upload_token_hash' => hash('sha256', $token),
                    'sharing_started_at' => $now, 'expires_at' => $expiresAt,
                ]);
                DB::table('ride_sharing_replays')->insert([
                    'member_id' => $viewer->id, 'leader_token_id' => $viewer->leader_token_id,
                    'generation' => $generation, 'key_hash' => $keyHash,
                    'encrypted_token' => Crypt::encryptString($token),
                    'replay_until' => min($now + self::REPLAY_MS, $expiresAt),
                ]);
            }

            return [
                'generation' => $generation, 'upload_token' => $token,
                'upload_endpoint' => route('private-rides.beacon', ['ride' => $id], absolute: false),
                'server_time' => $now, 'expires_at' => $expiresAt,
            ];
        }, 3);
    }

    public function stopSharing(Request $request, string $id, string $generation): void
    {
        DB::transaction(function () use ($request, $id, $generation): void {
            $viewer = $this->viewer($request, $this->lockedRide($id), $this->now());
            if (DB::table('ride_sharing_sessions')->where('member_id', $viewer->id)->where('generation', $generation)->exists()) {
                $this->clearSharing([$viewer->id]);
            }
        }, 3);
    }

    public function beacon(Request $request, string $id): void
    {
        $token = $request->bearerToken();
        if (! is_string($token) || ! preg_match('/\A[a-f0-9]{64}\z/', $token)) {
            RideAccess::fail('invalid_credential', 401);
        }

        DB::transaction(function () use ($request, $id, $token): void {
            $ride = $this->lockedRide($id);
            $now = $this->now();
            $this->requireOpen($ride, $now);
            $session = DB::table('ride_sharing_sessions')->where('upload_token_hash', hash('sha256', $token))
                ->whereIn('member_id', $this->currentMembers($id)->select('id'))
                ->where('expires_at', '>', $now)->lockForUpdate()->first();
            if ($session === null || $ride->status !== 'active') {
                RideAccess::fail('invalid_credential', 401);
            }

            if ($session->leader_token_id !== null && ! DB::table('personal_access_tokens')
                ->where('id', $session->leader_token_id)->where('expires_at', '>', now())
                ->lockForUpdate()->first()) {
                RideAccess::fail('invalid_credential', 401);
            }

            $fix = LocationFix::newerThan($request, $now, $session->sharing_started_at, $session->expires_at, $session->last_capture_at);
            if ($fix !== null) {
                DB::table('ride_sharing_sessions')->where('member_id', $session->member_id)->update(['last_capture_at' => $fix['captured_at']]);
                DB::table('latest_locations')->updateOrInsert(['member_id' => $session->member_id], $fix);
            }
        }, 3);
    }

    public function replaceInvite(User $owner, string $id): array
    {
        return $this->manage($owner, $id, function (stdClass $ride, int $now): array {
            $this->revokeInvites($ride->id, $now);

            return ['code' => $this->issueCode($ride->id, $ride->expires_at), 'expires_at' => (int) $ride->expires_at];
        });
    }

    public function revokeInvite(User $owner, string $id): void
    {
        $this->manage($owner, $id, fn (stdClass $ride, int $now) => $this->revokeInvites($ride->id, $now));
    }

    public function remove(User $owner, string $id, string $memberId): void
    {
        $this->manage($owner, $id, function (stdClass $ride, int $now) use ($memberId): void {
            $member = $this->currentMembers($ride->id)->where('id', $memberId)->whereNull('user_id')->first();
            if ($member === null) {
                RideAccess::fail('member_not_found', 404);
            }

            $this->revokeMember($ride, $memberId, $now);
            $this->revokeInvites($ride->id, $now);
        });
    }

    public function leave(Request $request, string $id): void
    {
        DB::transaction(function () use ($request, $id): void {
            $ride = $this->lockedRide($id);
            $now = $this->now();
            $member = $this->requireMember($request, $ride, $now);
            $this->revokeMember($ride, $member->id, $now);
        }, 3);
    }

    public function setSweep(User $owner, string $id, ?string $memberId): void
    {
        $this->manage($owner, $id, function (stdClass $ride) use ($memberId): void {
            if ($memberId !== null && ! $this->currentMembers($ride->id)->where('id', $memberId)->whereNull('user_id')->exists()) {
                RideAccess::fail('member_not_found', 404);
            }
            DB::table('rides')->where('id', $ride->id)->update(['sweep_member_id' => $memberId]);
        });
    }

    private function pins(string $ride): Builder
    {
        return DB::table('ride_pins')->whereIn('member_id', $this->currentMembers($ride)->select('id'));
    }

    private function requireActive(stdClass $ride): void
    {
        if ($ride->status !== 'active') {
            RideAccess::fail('ride_not_active', 409);
        }
    }

    public function savePin(Request $request, string $id, array $point): void
    {
        DB::transaction(function () use ($request, $id, $point): void {
            $ride = $this->lockedRide($id);
            $now = $this->now();
            $viewer = $this->viewer($request, $ride, $now);
            $this->requireActive($ride);
            $pins = DB::table('ride_pins')->where('member_id', $viewer->id);
            $existing = $pins->first();
            $data = [
                'label' => $point['label'],
                'latitude' => round((float) $point['latitude'], 6),
                'longitude' => round((float) $point['longitude'], 6),
                'updated_at' => $now,
            ];
            if ($existing === null) {
                $pins->insert($data + ['id' => $this->id(), 'member_id' => $viewer->id, 'revision' => 1]);
            } else {
                $pins->update($data + ['revision' => $existing->revision + 1]);
            }
        }, 3);
    }

    public function deletePin(Request $request, string $id): void
    {
        DB::transaction(function () use ($request, $id): void {
            $ride = $this->lockedRide($id);
            $viewer = $this->viewer($request, $ride, $this->now());
            $this->requireActive($ride);
            $this->pins($id)->where('member_id', $viewer->id)->delete();
        }, 3);
    }

    public function removePin(User $owner, string $id, string $member): void
    {
        $this->manage($owner, $id, function (stdClass $ride) use ($member): void {
            $this->requireActive($ride);
            if (! $this->pins($ride->id)->where('member_id', $member)->delete()) {
                RideAccess::fail('pin_not_found', 404);
            }
        });
    }

    public function promotePin(User $owner, string $id, string $pinId, int $pinRevision, int $revision): void
    {
        $this->manage($owner, $id, function (stdClass $ride) use ($pinId, $pinRevision, $revision): void {
            $this->requireActive($ride);
            $this->requireRevision($ride, $revision);
            $pin = $this->pins($ride->id)->where('id', $pinId)->first() ?? RideAccess::fail('pin_not_found', 404);
            if ((int) $pin->revision !== $pinRevision) {
                RideAccess::fail('pin_changed', 409);
            }
            DB::table('rides')->where('id', $ride->id)->update([
                'current_stop' => null, 'checkpoint_revision' => $revision + 1,
            ] + $this->checkpointColumns((array) $pin));
        });
    }

    public function setItinerary(User $owner, string $id, array $stops, int $revision): void
    {
        $this->manage($owner, $id, function (stdClass $ride) use ($stops, $revision): void {
            if ($ride->status !== 'lobby') {
                RideAccess::fail('ride_already_started', 409);
            }
            $this->requireRevision($ride, $revision);
            $stops = $this->normalizeStops($stops);
            DB::table('rides')->where('id', $ride->id)->update([
                'stops' => json_encode($stops, JSON_THROW_ON_ERROR),
                'current_stop' => 0, 'checkpoint_revision' => $revision + 1,
            ] + $this->checkpointColumns($stops[0]));
        });
    }

    public function selectStop(User $owner, string $id, int $index, int $revision): void
    {
        $this->manage($owner, $id, function (stdClass $ride) use ($index, $revision): void {
            if ($ride->status !== 'active') {
                RideAccess::fail('ride_not_active', 409);
            }
            $this->requireRevision($ride, $revision);
            $stop = $this->stops($ride)[$index] ?? RideAccess::fail('stop_not_found', 404);
            if ($ride->current_stop === null || $index !== (int) $ride->current_stop) {
                DB::table('rides')->where('id', $ride->id)->update([
                    'current_stop' => $index, 'checkpoint_revision' => $revision + 1,
                ] + $this->checkpointColumns($stop));
            }
        });
    }

    private function requireRevision(stdClass $ride, int $revision): void
    {
        if ((int) $ride->checkpoint_revision !== $revision) {
            RideAccess::fail('itinerary_changed', 409);
        }
    }

    public function start(User $owner, string $id): void
    {
        $this->manage($owner, $id, function (stdClass $ride): void {
            if ($ride->checkpoint_label === null) {
                RideAccess::fail('checkpoint_required', 409);
            }
            DB::table('rides')->where('id', $ride->id)->update(['status' => 'active']);
        });
    }

    public function end(User $owner, string $id): void
    {
        $this->manage($owner, $id, fn (stdClass $ride, int $now) => $this->close($ride, 'ended', $now));
    }

    public function prune(): void
    {
        $cutoff = $this->now();
        $expiredMembers = DB::table('latest_locations')->select('member_id')->where('expires_at', '<=', $cutoff)
            ->unionAll(DB::table('ride_sharing_sessions')->select('member_id')->where('expires_at', '<=', $cutoff));
        foreach (['ride_join_replays', 'ride_sharing_replays'] as $table) {
            $expiredMembers->unionAll(DB::table($table)->select('member_id')
                ->whereNotNull('encrypted_token')->where('replay_until', '<=', $cutoff));
        }
        $affectedRides = DB::table('ride_members')->select('ride_id')->whereIn('id', $expiredMembers);
        DB::table('rides')->whereNull('closed_at')
            ->where(fn (Builder $query) => $query->where('expires_at', '<=', $cutoff)->orWhereIn('id', $affectedRides))
            ->chunkById(100, function ($rides): void {
                foreach ($rides as $candidate) {
                    DB::transaction(function () use ($candidate): void {
                        $ride = DB::table('rides')->where('id', $candidate->id)->lockForUpdate()->first();
                        if ($ride === null || $ride->closed_at !== null) {
                            return;
                        }
                        $now = $this->now();
                        if ($ride->expires_at <= $now) {
                            $this->close($ride, 'expired', $now);

                            return;
                        }

                        $members = DB::table('ride_members')->where('ride_id', $ride->id)->select('id');
                        foreach (['ride_join_replays', 'ride_sharing_replays'] as $table) {
                            DB::table($table)->whereIn('member_id', $members)
                                ->whereNotNull('encrypted_token')->where('replay_until', '<=', $now)
                                ->update(['encrypted_token' => null]);
                        }
                        DB::table('latest_locations')->whereIn('member_id', $members)->where('expires_at', '<=', $now)->delete();
                        DB::table('ride_sharing_sessions')->whereIn('member_id', $members)->where('expires_at', '<=', $now)->delete();
                    }, 3);
                }
            });

        // Keep closed-room recognition and retry outcomes only through the original deadline.
        DB::table('rides')->whereNotNull('closed_at')->where('expires_at', '<=', $cutoff)
            ->whereIn('id', DB::table('ride_invites')->select('ride_id'))
            ->chunkById(100, function ($rides) use ($cutoff): void {
                foreach ($rides as $candidate) {
                    DB::transaction(function () use ($candidate, $cutoff): void {
                        $ride = $this->lockedRide($candidate->id);
                        if ($ride->closed_at === null || $ride->expires_at > $cutoff) {
                            return;
                        }
                        $members = DB::table('ride_members')->where('ride_id', $ride->id)->select('id');
                        DB::table('ride_sharing_replays')->whereIn('member_id', $members)->delete();
                        DB::table('ride_credentials')->whereIn('member_id', $members)->delete();
                        // Cascades to join replays.
                        DB::table('ride_invites')->where('ride_id', $ride->id)->delete();
                    }, 3);
                }
            });
    }

    private function manage(User $owner, string $id, Closure $change): mixed
    {
        return DB::transaction(function () use ($owner, $id, $change): mixed {
            $ride = $this->lockedRide($id);
            $this->access->recheckLeader($owner);
            $this->requireOwner($owner, $ride);
            $now = $this->now();
            $this->requireOpen($ride, $now);

            return $change($ride, $now);
        }, 3);
    }

    private function requireOwner(User $owner, stdClass $ride): void
    {
        if ((int) $ride->owner_id !== $owner->id) {
            RideAccess::fail('ride_not_found', 404);
        }
    }

    private function requireMember(Request $request, stdClass $ride, int $now): stdClass
    {
        $member = $this->access->member($request, $ride->id);
        $this->requireOpen($ride, $now);
        if ($member->credential_revoked_at !== null || $member->expires_at <= $now) {
            RideAccess::fail('invalid_credential', 401);
        }

        return $member;
    }

    private function requireOpen(stdClass $ride, int $now): void
    {
        if ($ride->closed_at !== null || $ride->expires_at <= $now) {
            RideAccess::fail('ride_closed', 410);
        }
    }

    private function lockedRide(string $id): stdClass
    {
        return DB::table('rides')->where('id', $id)->lockForUpdate()->first()
            ?? RideAccess::fail('ride_not_found', 404);
    }

    private function issueCode(string $ride, int $expiresAt): string
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $code = sprintf('%08d', random_int(0, 99_999_999));
            try {
                DB::table('ride_invites')->insert([
                    'id' => $this->id(), 'ride_id' => $ride, 'code_hash' => $this->codeHash($code),
                    'code_digits' => 8, 'expires_at' => $expiresAt,
                ]);

                return $code;
            } catch (UniqueConstraintViolationException) {
                // An existing invite already owns this code. Generate a different one.
            }
        }

        RideAccess::fail('invite_unavailable', 503);
    }

    private function codeHash(#[SensitiveParameter] string $code): string
    {
        return hash_hmac('sha256', $code, (string) config('app.key'));
    }

    private function revokeInvites(string $ride, int $now): void
    {
        DB::table('ride_invites')->where('ride_id', $ride)->whereNull('revoked_at')->update(['revoked_at' => $now]);
    }

    private function viewer(Request $request, stdClass $ride, int $now, bool $writing = true): stdClass
    {
        if (! str_contains($request->bearerToken() ?? '', '|')) {
            $member = $this->requireMember($request, $ride, $now);
            $member->leader_token_id = null;

            return $member;
        }

        $owner = $this->access->leader($request);
        if ($writing) {
            $this->access->recheckLeader($owner);
        }
        $this->requireOwner($owner, $ride);
        $this->requireOpen($ride, $now);
        $token = $owner->currentAccessToken();

        return (object) [
            'id' => $this->currentMembers($ride->id)->where('user_id', $owner->id)->value('id')
                ?? RideAccess::fail('ride_not_found', 404),
            'leader_token_id' => $token->id,
            'expires_at' => $token->expires_at->getTimestampMs(),
        ];
    }

    private function clearSharing(array $members): void
    {
        // Deleting the session cascades to its sole location. Keep the key to reject late start retries.
        DB::table('ride_sharing_sessions')->whereIn('member_id', $members)->delete();
        DB::table('ride_sharing_replays')->whereIn('member_id', $members)->update(['encrypted_token' => null]);
    }

    private function revokeMember(stdClass $ride, string $member, int $now): void
    {
        $this->clearSharing([$member]);
        DB::table('ride_pins')->where('member_id', $member)->delete();
        DB::table('ride_members')->where('id', $member)->update(['revoked_at' => $now]);
        DB::table('ride_credentials')->where('member_id', $member)->update(['revoked_at' => $now]);
        DB::table('ride_join_replays')->where('member_id', $member)->update(['encrypted_token' => null]);
        if ($ride->sweep_member_id === $member) {
            DB::table('rides')->where('id', $ride->id)->update(['sweep_member_id' => null]);
        }
    }

    private function close(stdClass $ride, string $status, int $now): void
    {
        DB::table('rides')->where('id', $ride->id)->update([
            'status' => $status, 'closed_at' => $now, 'sweep_member_id' => null,
            'stops' => null, 'current_stop' => 0,
            'checkpoint_label' => null, 'checkpoint_address' => null, 'checkpoint_latitude' => null, 'checkpoint_longitude' => null,
        ]);
        $members = DB::table('ride_members')->where('ride_id', $ride->id)->select('id');
        $this->clearSharing($members->pluck('id')->all());
        DB::table('ride_pins')->whereIn('member_id', $members)->delete();
        DB::table('ride_credentials')->whereIn('member_id', $members)->whereNull('revoked_at')->update(['revoked_at' => $now]);
        DB::table('ride_join_replays')->whereIn('member_id', $members)->update(['encrypted_token' => null]);
        $this->revokeInvites($ride->id, $now);
    }

    private function normalizeStops(array $stops): array
    {
        return array_map(static fn (array $stop): array => [
            'label' => $stop['label'], 'address' => $stop['address'] ?? null,
            'latitude' => round((float) $stop['latitude'], 6), 'longitude' => round((float) $stop['longitude'], 6),
        ], $stops);
    }

    private function stops(stdClass $ride): array
    {
        if ($ride->stops !== null) {
            return json_decode($ride->stops, true, flags: JSON_THROW_ON_ERROR);
        }

        return $ride->checkpoint_label === null ? [] : [[
            'label' => $ride->checkpoint_label, 'address' => $ride->checkpoint_address,
            'latitude' => (float) $ride->checkpoint_latitude, 'longitude' => (float) $ride->checkpoint_longitude,
        ]];
    }

    private function checkpointColumns(array $checkpoint): array
    {
        return [
            'checkpoint_label' => $checkpoint['label'], 'checkpoint_address' => $checkpoint['address'] ?? null,
            'checkpoint_latitude' => $checkpoint['latitude'], 'checkpoint_longitude' => $checkpoint['longitude'],
        ];
    }

    private function currentMembers(string $ride): Builder
    {
        return DB::table('ride_members')->where('ride_id', $ride)->whereNull('revoked_at');
    }

    private function id(): string
    {
        return strtoupper((string) Str::ulid());
    }

    private function now(): int
    {
        return now()->getTimestampMs();
    }
}

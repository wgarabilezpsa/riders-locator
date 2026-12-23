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
    private const CAPACITY = 20;

    private const LIFETIME_MS = 43_200_000;

    private const REPLAY_MS = 900_000;

    public function __construct(private readonly RideAccess $access) {}

    public function create(User $owner, array $data): array
    {
        return DB::transaction(function () use ($owner, $data): array {
            $id = $this->id();
            $now = $this->now();
            $expiresAt = $now + self::LIFETIME_MS;
            DB::table('rides')->insert([
                'id' => $id, 'owner_id' => $owner->id, 'title' => $data['title'], 'mode' => $data['mode'],
                'status' => 'lobby', 'created_at' => $now, 'expires_at' => $expiresAt,
            ] + $this->checkpointColumns($data['checkpoint']));
            DB::table('ride_members')->insert([
                'id' => $this->id(), 'ride_id' => $id, 'user_id' => $owner->id,
                'display_name' => $data['display_name'], 'joined_at' => $now,
            ]);

            return ['ride_id' => $id, 'expires_at' => $expiresAt, 'code' => $this->issueCode($id, $expiresAt)];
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
            if ($this->currentMembers($ride->id)->count() >= self::CAPACITY) {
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
            $isLeader = str_contains($request->bearerToken() ?? '', '|');
            if ($isLeader) {
                $this->requireOwner($this->access->leader($request), $ride);
                $this->requireOpen($ride, $now);
            } else {
                $this->requireMember($request, $ride, $now);
            }

            $members = $this->currentMembers($ride->id)->orderBy('id')->get()->map(static fn (stdClass $member): array => [
                'id' => $member->id,
                'display_name' => $member->display_name,
                'role' => $member->user_id !== null ? 'leader' : ($ride->sweep_member_id === $member->id ? 'sweep' : 'rider'),
                'sharing' => false,
                'location' => null,
            ])->all();

            return [
                'server_time' => $now,
                'ride' => ['id' => $ride->id, 'title' => $ride->title, 'status' => $ride->status, 'mode' => $ride->mode, 'expires_at' => (int) $ride->expires_at],
                'viewer' => ['role' => $isLeader ? 'leader' : 'rider'],
                'invite_active' => $isLeader && DB::table('ride_invites')->where('ride_id', $ride->id)->where('code_digits', 8)
                    ->whereNull('revoked_at')->where('expires_at', '>', $now)->exists(),
                'members' => $members,
                'pins' => [],
                'checkpoint' => $ride->checkpoint_label === null ? null : [
                    'label' => $ride->checkpoint_label, 'address' => $ride->checkpoint_address,
                    'latitude' => (float) $ride->checkpoint_latitude, 'longitude' => (float) $ride->checkpoint_longitude,
                    'revision' => (int) $ride->checkpoint_revision,
                ],
            ];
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
        DB::table('rides')->whereIn('status', ['lobby', 'active'])->where('expires_at', '<=', $this->now())
            ->chunkById(100, function ($rides): void {
                foreach ($rides as $candidate) {
                    DB::transaction(function () use ($candidate): void {
                        $ride = DB::table('rides')->where('id', $candidate->id)->lockForUpdate()->first();
                        $now = $this->now();
                        if ($ride !== null && $ride->closed_at === null && $ride->expires_at <= $now) {
                            $this->close($ride, 'expired', $now);
                        }
                    }, 3);
                }
            });
        DB::table('ride_join_replays')->whereNotNull('encrypted_token')->where('replay_until', '<=', $this->now())
            ->update(['encrypted_token' => null]);
    }

    private function manage(User $owner, string $id, Closure $change): mixed
    {
        return DB::transaction(function () use ($owner, $id, $change): mixed {
            $ride = $this->lockedRide($id);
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

    private function revokeMember(stdClass $ride, string $member, int $now): void
    {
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
            'checkpoint_label' => null, 'checkpoint_address' => null, 'checkpoint_latitude' => null, 'checkpoint_longitude' => null,
        ]);
        $members = DB::table('ride_members')->where('ride_id', $ride->id)->select('id');
        DB::table('ride_credentials')->whereIn('member_id', $members)->whereNull('revoked_at')->update(['revoked_at' => $now]);
        DB::table('ride_join_replays')->whereIn('member_id', $members)->update(['encrypted_token' => null]);
        $this->revokeInvites($ride->id, $now);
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

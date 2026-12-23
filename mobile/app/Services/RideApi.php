<?php

namespace App\Services;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use LogicException;
use SensitiveParameter;

class RideApi
{
    public function origin(): ?string
    {
        return $this->normalizeOrigin($this->pilotRecord()['origin'] ?? (string) config('rides.api_origin'));
    }

    public function normalizeOrigin(string $origin): ?string
    {
        $origin = trim($origin);
        $url = parse_url($origin);

        if (($url['scheme'] ?? '') !== 'https' || ! isset($url['host'])
            || isset($url['user']) || isset($url['pass'])
            || isset($url['query']) || isset($url['fragment'])
            || ! in_array($url['path'] ?? '', ['', '/'], true)
            || filter_var($origin, FILTER_VALIDATE_URL) === false) {
            return null;
        }

        return rtrim($origin, '/');
    }

    public function verifyPilotAccess(string $origin, #[SensitiveParameter] string $key): bool
    {
        $origin = $this->normalizeOrigin($origin) ?? throw new LogicException('Pilot enrollment requires an HTTPS origin.');
        $response = $this->client($origin)->withHeader('X-Riders-Pilot-Key', $key)->get('pilot-access');

        return $response->noContent() && $response->header('X-Riders-Pilot-Access') === 'ok';
    }

    public function join(#[SensitiveParameter] array $attempt): Response
    {
        return $this->request()->withHeader('Idempotency-Key', $attempt['key'])->post('ride-invites/redeem', [
            'code' => $attempt['code'],
            'display_name' => $attempt['display_name'],
        ]);
    }

    public function snapshot(string $ride, #[SensitiveParameter] string $token): Response
    {
        return $this->request()->withToken($token)->get("rides/{$ride}/snapshot");
    }

    public function leave(string $ride, #[SensitiveParameter] string $token): Response
    {
        return $this->request()->withToken($token)->delete("rides/{$ride}/membership");
    }

    public function signIn(string $email, #[SensitiveParameter] string $password): Response
    {
        return $this->request()->post('leader/login', ['email' => $email, 'password' => $password]);
    }

    public function signOut(#[SensitiveParameter] string $token): Response
    {
        return $this->request()->withToken($token)->post('leader/logout');
    }

    public function listRides(#[SensitiveParameter] string $token): Response
    {
        return $this->request()->withToken($token)->get('rides');
    }

    public function createRide(#[SensitiveParameter] string $token, array $ride): Response
    {
        return $this->request()->withToken($token)->post('rides', $ride);
    }

    public function manage(string $ride, #[SensitiveParameter] string $token, string $action, ?string $member = null): Response
    {
        $request = $this->request()->withToken($token);
        $path = "rides/{$ride}";

        return match ($action) {
            'replace-invite' => $request->put($path.'/invite'),
            'revoke-invite' => $request->delete($path.'/invite'),
            'remove' => $request->delete($path.'/members/'.$member),
            'sweep' => $request->put($path.'/sweep', ['member_id' => $member]),
            'start', 'end' => $request->post($path.'/'.$action),
        };
    }

    private function request(): PendingRequest
    {
        $origin = $this->origin() ?? throw new LogicException('Private rides require an HTTPS API origin.');
        $request = $this->client($origin);
        $pilot = $this->pilotRecord();
        if (($pilot['origin'] ?? null) === $origin && is_string($pilot['key'] ?? null)) {
            $request->withHeader('X-Riders-Pilot-Key', $pilot['key']);
        }

        return $request;
    }

    private function client(string $origin): PendingRequest
    {
        return Http::baseUrl($origin.'/api/v1')
            ->acceptJson()
            ->withHeader('Cache-Control', 'no-store')
            ->withoutRedirecting()
            ->connectTimeout(5)
            ->timeout(8);
    }

    private function pilotRecord(): array
    {
        return config('rides.pilot_enrollment') ? app(RideDevice::class)->read('pilot') ?? [] : [];
    }
}

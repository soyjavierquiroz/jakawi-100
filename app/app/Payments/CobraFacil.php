<?php

namespace App\Payments;

use Illuminate\Support\Facades\{Cache, Http};

class CobraFacil
{
    public function configured(): bool
    {
        return filled(config('cobrafacil.api_key')) && filled(config('cobrafacil.secret'))
            && filled(config('cobrafacil.account')) && filled(config('cobrafacil.holder'));
    }

    public function verificationKey(): string
    {
        return 'cobrafacil:verified:'.hash_hmac('sha256', implode('|', [config('cobrafacil.api_key'), config('cobrafacil.account'), config('cobrafacil.holder')]), (string) config('cobrafacil.secret'));
    }

    public function ready(): bool
    {
        return config('cobrafacil.enabled') && $this->configured() && Cache::get($this->verificationKey()) === true;
    }

    public function collection(): array
    {
        return ['bank'=>'Banco Económico', 'account'=>config('cobrafacil.account'), 'holder'=>config('cobrafacil.holder'),
            'currency'=>'BOB', 'account_key'=>hash('sha256', 'Banco Económico|'.preg_replace('/[\s-]+/', '', (string)config('cobrafacil.account'))), 'version'=>'cobrafacil-v1'];
    }

    public function request(string $method, string $path, ?array $data = null): array
    {
        if (! $this->configured()) throw new CobraFacilException('unconfigured');
        $key = 'cobrafacil:api:'.hash('sha256', (string) config('cobrafacil.api_key'));
        // Database cache/locks are shared by app, workers and scheduler. Caps at 48/min,
        // and never reuses an empty-body signature in the same timestamp second.
        $allowed = Cache::lock($key.':lock', 5)->block(2, function () use ($key) {
            $wait = (float) Cache::get($key.':next', 0) - microtime(true);
            if ($wait > 1.5) return false;
            if ($wait > 0) usleep((int)ceil($wait * 1000000));
            Cache::put($key.':next', floor(microtime(true)) + 1.01, 180);
            $recent = array_values(array_filter(Cache::get($key.':calls', []), fn ($at) => $at > microtime(true) - 60));
            if (count($recent) >= 48) return false;
            $recent[] = microtime(true);
            Cache::put($key.':calls', $recent, 120);
            return true;
        });
        if (! $allowed) throw new CobraFacilException('rate_limited');
        $body = $data === null ? '' : json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $timestamp = (string) time();
        try {
            $response = Http::connectTimeout(4)->timeout(12)->acceptJson()->withHeaders([
                'X-Api-Key'=>(string) config('cobrafacil.api_key'), 'X-Timestamp'=>$timestamp,
                'X-Signature'=>hash_hmac('sha256', $body.$timestamp, (string) config('cobrafacil.secret')),
            ])->withBody($body, 'application/json')->send($method, config('cobrafacil.base_url').'/v1/'.$path);
        } catch (\Throwable) {
            throw new CobraFacilException('connection', $method === 'POST');
        }
        if (! $response->successful()) {
            $code = $response->status();
            if ($code === 401) Cache::forget($this->verificationKey());
            if ($code === 429) Cache::put($key.':next', microtime(true) + max(60, min(300, (int)$response->header('Retry-After'))), 360);
            throw new CobraFacilException('http_'.$code, $method === 'POST' && $code >= 500);
        }
        $json = $response->json();
        if (! is_array($json) || ($json['success'] ?? null) !== true) throw new CobraFacilException('invalid_response', $method === 'POST');
        return $json;
    }

    public function generate(array $data): array
    {
        $result = $this->request('POST', 'payments/generate-qr', $data)['data'] ?? null;
        if (! is_array($result)) throw new CobraFacilException('invalid_response', true);
        return $result;
    }
    public function status(string $id): array
    {
        $result = $this->request('GET', 'payments/'.rawurlencode($id).'/status')['data'] ?? null;
        if (! is_array($result)) throw new CobraFacilException('invalid_response');
        return $result;
    }
    public function cancel(string $id): void { $this->request('POST', 'payments/'.rawurlencode($id).'/cancel'); }
}

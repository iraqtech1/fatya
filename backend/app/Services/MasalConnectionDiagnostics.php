<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

/** Owner-only, allowlisted diagnostics. Provider bodies and credentials are never retained. */
class MasalConnectionDiagnostics
{
    private function key(int $version, string $endpoint): string
    {
        return 'masal-read-diagnostics:'.$version.':'.$endpoint;
    }

    public function record(int $version, string $path, string $started, ?int $status, string $outcome, mixed $data = null): void
    {
        $endpoint = $path === '/api/v1/balance' ? 'balance' : 'products';
        $result = null;
        if ($outcome === 'success' && is_array($data)) {
            $result = $endpoint === 'balance' ? ['available' => $this->money($data['data']['available'] ?? null), 'reserved' => $this->money($data['data']['reserved'] ?? null), 'currency' => 'IQD'] : $this->products($data['data'] ?? []);
        }
        Cache::forever($this->key($version, $endpoint), ['method' => 'GET', 'endpoint' => 'https://masal-iq.com'.$path, 'requestedAt' => $started, 'completedAt' => now()->toIso8601String(), 'httpStatus' => $status, 'outcome' => $outcome, 'result' => $result]);
    }

    private function money(mixed $value): ?string
    {
        try {
            return StockOrders::money(is_scalar($value) ? (string) $value : null);
        } catch (\Throwable) {
            return null;
        }
    }

    private function products(mixed $rows, int $pages = 1): ?array
    {
        if (! is_array($rows) || ! array_is_list($rows)) {
            return null;
        }
        $types = $reasons = $samples = [];
        $purchasable = 0;
        foreach ($rows as $row) {
            if (! is_array($row)) {
                return null;
            }
            $type = is_string($row['type'] ?? null) ? mb_substr($row['type'], 0, 64) : 'unknown';
            $types[$type] = ($types[$type] ?? 0) + 1;
            $reason = is_string($row['blocking_reason'] ?? null) ? mb_substr($row['blocking_reason'], 0, 100) : null;
            if ($reason !== null && $reason !== '') {
                $reasons[$reason] = ($reasons[$reason] ?? 0) + 1;
            }
            $purchasable += ($row['purchasable'] ?? null) === true ? 1 : 0;
            if (in_array($type, ['recharge', 'bundle'], true) && ! isset($samples[$type])) {
                $id = $row['id'] ?? null;
                $name = $row['name'] ?? $row['title'] ?? '';
                $samples[$type] = ['name' => is_string($name) ? mb_substr($name, 0, 200) : '', 'id' => is_string($id) || is_int($id) ? mb_substr((string) $id, 0, 100) : null, 'price' => $this->money($row['price'] ?? null), 'amount' => $this->money($row['amount'] ?? null), 'purchasable' => is_bool($row['purchasable'] ?? null) ? $row['purchasable'] : null, 'blocking_reason' => $reason];
            }
        }

        return ['received' => count($rows), 'pages' => $pages, 'types' => $types, 'purchasable' => $purchasable, 'blockingReasons' => $reasons, 'samples' => $samples];
    }

    public function aggregate(int $version, array $rows, int $pages): void
    {
        $key = $this->key($version, 'products');
        $record = Cache::get($key);
        if ($record && $record['outcome'] === 'success') {
            $record['result'] = $this->products($rows, $pages);
            Cache::forever($key, $record);
        }
    }

    public function refresh(int $version): void
    {
        $limit = 'masal-owner-read-check:'.request()->ip();
        if (RateLimiter::tooManyAttempts($limit, 4)) {
            throw new \App\Exceptions\ApiError('انتظر دقيقة قبل إعادة فحص الاتصال', 429);
        }
        RateLimiter::hit($limit, 60);
        $lock = Cache::lock('masal-owner-read-check', 90);
        if (! $lock->get()) {
            throw new \App\Exceptions\ApiError('يوجد فحص اتصال جارٍ', 409);
        }
        try {
            foreach (['/api/v1/balance', '/api/v1/products'] as $path) {
                $started = now()->toIso8601String();
                $sent = false;
                try {
                    $raw = app(DigitalProviders::class)->request('topup', $path);
                    $sent = true;
                    if ($path === '/api/v1/products') {
                        $all = app(CompanyCatalogPages::class)->collect($raw, fn ($page) => app(DigitalProviders::class)->request('topup', $path, ['page' => $page]));
                        $this->aggregate($version, $all['data'], $all['catalogPages']);
                    }
                } catch (\App\Exceptions\ApiError) {
                    $last = Cache::get($this->key($version, $path === '/api/v1/balance' ? 'balance' : 'products'));
                    $this->record($version, $path, $started, $sent ? ($last['httpStatus'] ?? 200) : null, $sent ? 'incomplete_catalog' : 'not_sent');
                } catch (\App\Exceptions\ProviderTransportError) {
                    // The transport already recorded only status and its safe outcome code.
                }
            }
        } finally {
            $lock->release();
        }
    }

    public function read(int $version): array
    {
        $catalog = app(DigitalProviders::class)->catalogRecord('topup');
        $accepted = $catalog ? json_decode($catalog->snapshot, true) : [];
        $links = DB::table('digital_publications')->where('connection', 'topup')->get()->filter(fn ($link) => json_decode($link->snapshot, true)['localCatalog'] ?? false);
        $products = DB::table('products')->whereIn('id', $links->pluck('product_id'))->get()->map(fn ($row) => json_decode($row->payload, true));

        return ['balance' => Cache::get($this->key($version, 'balance')), 'products' => Cache::get($this->key($version, 'products')), 'local' => ['acceptedCatalog' => count($accepted['offers'] ?? []), 'linkedCards' => $products->count(), 'visibleCards' => $products->where('active', true)->count(), 'unpricedCards' => $products->filter(fn ($p) => (float) ($p['prices'][0] ?? 0) <= 0)->count(), 'manualTopupEnabled' => (bool) config('digital.manual_topup_enabled'), 'externalPurchasesEnabled' => (bool) config('digital.purchases_enabled'), 'companyProtocolReadOnly' => config('digital.topup.protocol', 'company_v1') === 'company_v1']];
    }
}

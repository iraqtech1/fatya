<?php

namespace Tests\Unit;

use App\Services\Accounts;
use App\Services\DigitalProviders;
use App\Services\Inventory;
use App\Services\OrderFulfillment;
use App\Services\StockOrders;
use App\Services\Store;
use App\Services\VerifiedPayment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ProcurementTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::connection()->getPdo()->sqliteCreateCollation('utf8mb4_bin', strcmp(...));
        }
    }

    public function test_stock_history_includes_orders_beyond_the_first_hundred(): void
    {
        for ($i = 0; $i < 105; $i++) {
            DB::table('stock_batches')->insert(['id' => 'batch-'.$i, 'request_id' => 'request-'.$i, 'request_hash' => str_repeat('a', 64), 'summary' => json_encode(['id' => 'batch-'.$i, 'status' => 'approved']), 'created' => $i]);
        }
        $rows = app(StockOrders::class)->batches();
        $this->assertCount(105, $rows);
        $this->assertSame('batch-104', $rows[0]['id']);
        $this->assertSame('batch-0', $rows[104]['id']);
    }

    public function test_batch_expiry_uses_only_its_actual_cards_without_changing_history(): void
    {
        $this->fixture();
        foreach (['a', 'b', 'empty'] as $id) {
            DB::table('stock_batches')->insert(['id' => $id, 'request_id' => 'expiry-'.$id, 'request_hash' => str_repeat('a', 64), 'summary' => json_encode(['id' => $id, 'status' => 'approved']), 'created' => 1]);
        }
        $before = DB::table('stock_batches')->orderBy('id')->pluck('summary')->all();
        foreach ([['a', '2030-01-01'], ['a', '2031-02-01'], ['a', null], ['b', '2032-03-01']] as $index => [$batch, $expiry]) {
            DB::table('inventory_cards')->insert(['product_id' => '1', 'denomination' => 5000, 'code_hash' => hash('sha256', 'expiry-'.$index), 'encrypted_code' => Crypt::encryptString('private-fixture-'.$index), 'batch_id' => $batch, 'expires_on' => $expiry]);
        }
        $rows = collect(app(StockOrders::class)->batches())->keyBy('id');
        $this->assertSame(['first' => '2030-01-01', 'last' => '2031-02-01', 'dated' => 2, 'withoutDate' => 1], $rows['a']['cardExpiry']);
        $this->assertSame('2032-03-01', $rows['b']['cardExpiry']['first']);
        $this->assertSame(['first' => null, 'last' => null, 'dated' => 0, 'withoutDate' => 0], $rows['empty']['cardExpiry']);
        $this->assertSame($before, DB::table('stock_batches')->orderBy('id')->pluck('summary')->all());
        $this->assertStringNotContainsString('encrypted_code', json_encode($rows));
    }

    private function fixture(): array
    {
        Http::preventStrayRequests();
        $s = app(Store::class)->read();
        $s['categories'] = [['id' => 'c', 'name' => 'Cards', 'active' => true]];
        $s['products'] = [['id' => 1, 'name' => 'Fixture', 'active' => true, 'category' => 'Cards', 'unit' => 'IQD', 'values' => [5000], 'prices' => [5000.25], 'stock' => [0]]];
        $s['customers'] = [Accounts::newCustomer(['name' => 'Fixture', 'email' => ''], '07700000000')];
        app(Store::class)->save($s);

        return $s;
    }

    private function admin(): void
    {
        $this->withCredentials()->withUnencryptedCookie('masal_admin', app(Accounts::class)->issue('admin')->getValue())->withHeaders(['X-Fatya-Request' => '1']);
    }

    private function body(array $s, array $rows): array
    {
        return ['revision' => $s['revision'], 'supplier' => 'Fixture supplier', 'source' => 'Invoice 1', 'lines' => [['productId' => '1', 'denom' => 0, 'cost' => '4500.001', 'rows' => $rows]]];
    }

    private function approve(array $p, string $key = 'fixture-key-001', bool $exclude = false): array
    {
        return ['requestId' => $key, 'previewId' => $p['previewId'], 'previewHash' => $p['previewHash'], 'excludeRejected' => $exclude];
    }

    public function test_admin_authorization_and_missing_keys_fail_closed_without_network(): void
    {
        $this->fixture();
        $this->getJson('/api/admin/procurement/digital')->assertUnauthorized();
        $this->withHeaders(['X-Fatya-Request' => '1'])->postJson('/api/admin/procurement/stock-orders/preview', ['revision' => 0])->assertUnauthorized();
        $this->admin();
        $this->getJson('/api/admin/procurement/digital')->assertOk()->assertJsonPath('purchaseEnabled', false);
        $this->postJson('/api/admin/procurement/digital/catalog', ['provider' => 'topup'])->assertStatus(409);
        $this->postJson('/api/admin/procurement/digital/purchase', ['confirm' => true])->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_preview_is_non_mutating_private_and_approval_is_idempotent(): void
    {
        $s = $this->fixture();
        $rows = [['pin' => '0000123456789012', 'serial' => '000001'], ['pin' => '0000123456789013', 'serial' => '000002']];
        $p = app(StockOrders::class)->preview($this->body($s, $rows));
        $this->assertSame('9000.002', $p['costTotal']);
        $this->assertSame('10000.000', $p['nominalTotal']);
        $this->assertSame('10000.500', $p['retailTotal']);
        $this->assertDatabaseCount('inventory_cards', 0);
        $this->assertStringNotContainsString('0000123456789012', json_encode($p));
        $this->assertStringNotContainsString('0000123456789012', DB::table('stock_order_previews')->value('encrypted_draft'));
        $b = $this->approve($p);
        $a = app(StockOrders::class)->approve($b);
        $this->assertSame($a, app(StockOrders::class)->approve($b));
        $this->assertDatabaseCount('inventory_cards', 2);
        $this->assertDatabaseCount('stock_batches', 1);
        $this->assertSame('0000123456789012', Crypt::decryptString(DB::table('inventory_cards')->orderBy('id')->value('encrypted_code')));
        $this->assertSame('000001', DB::table('inventory_cards')->orderBy('id')->value('serial'));
        $this->admin();
        $this->postJson('/api/admin/procurement/stock-orders/approve', [...$b, 'excludeRejected' => true])->assertConflict();
    }

    public function test_duplicates_expiry_numeric_pin_and_explicit_exclusion(): void
    {
        $this->travelTo(now()->setDate(2026, 10, 28));
        $s = $this->fixture();
        $p = app(StockOrders::class)->preview($this->body($s, [
            ['pin' => '00001', 'serial' => '0001'], ['pin' => '00001'], ['pin' => 12345],
            ['pin' => 'expired', 'expiry' => '2026-10-27'], ['pin' => 'warn', 'expiry' => '2026-02-31'],
        ]));
        $this->assertSame(2, $p['quantity']);
        $this->assertSame(3, $p['rejected']);
        $this->assertCount(1, $p['warnings']);
        $this->admin();
        $this->postJson('/api/admin/procurement/stock-orders/approve', $this->approve($p))->assertStatus(422);
        $this->assertDatabaseCount('inventory_cards', 0);
        $this->postJson('/api/admin/procurement/stock-orders/approve', $this->approve($p, exclude: true))->assertOk();
        $s = app(Store::class)->read();
        $p = app(StockOrders::class)->preview($this->body($s, [['pin' => '00001'], ['pin' => 'another', 'serial' => '0001']]));
        $this->assertSame(0, $p['quantity']);
        $this->assertSame(2, $p['rejected']);
    }

    public function test_changed_revision_or_expired_preview_requires_new_preview(): void
    {
        $s = $this->fixture();
        $p = app(StockOrders::class)->preview($this->body($s, [['pin' => 'fixture']]));
        app(Store::class)->save($s);
        $this->admin();
        $this->postJson('/api/admin/procurement/stock-orders/approve', $this->approve($p))->assertConflict();
        $p = app(StockOrders::class)->preview($this->body($s, [['pin' => 'fixture']]));
        DB::table('stock_order_previews')->update(['expires' => time() - 1]);
        $this->postJson('/api/admin/procurement/stock-orders/approve', $this->approve($p))->assertConflict();
        $this->assertDatabaseCount('inventory_cards', 0);
    }

    public function test_expired_cards_are_not_available_and_cost_profit_are_admin_only(): void
    {
        $s = $this->fixture();
        $p = app(StockOrders::class)->preview($this->body($s, [['pin' => 'fixture-financial']]));
        app(StockOrders::class)->approve($this->approve($p));
        $customer = $s['customers'][0];
        $o = app(OrderFulfillment::class)->reserve($customer, ['productId' => 1, 'denom' => 0, 'quantity' => 1, 'payment' => 'Qi', 'reference' => 'fixture-sale'])['order'];
        app(OrderFulfillment::class)->confirm(new VerifiedPayment($o['id'], 'Qi', 'fixture-paid', 'fixture-event', '5000.250', 'IQD'));
        $sale = app(Store::class)->read()['orders'][0];
        $this->assertSame('4500.001', $sale['costTotal']);
        $this->assertSame('500.249', $sale['profitBeforeFees']);
        $this->withCredentials()->withUnencryptedCookie('masal_customer', app(Accounts::class)->issue('customer', $customer['id'])->getValue());
        $state = $this->getJson('/api/state')->assertOk()->json();
        $this->assertArrayNotHasKey('costTotal', $state['orders'][0]);
        $this->assertArrayNotHasKey('profitBeforeFees', $state['orders'][0]);
        DB::table('inventory_cards')->update(['reserved_order_id' => null, 'sold_order_id' => null, 'expires_on' => now()->subDay()->toDateString()]);
        $s = app(Store::class)->read();
        app(Inventory::class)->refreshStock($s);
        $this->assertSame(0, $s['products'][0]['stock'][0]);
    }

    public function test_company_token_reads_all_product_types_without_financial_requests(): void
    {
        $this->fixture();
        config(['digital.topup.protocol' => 'company_v1', 'digital.topup.enabled' => true, 'digital.topup.key' => 'fixture-company']);
        Http::fake([
            'masal-iq.com/api/v1/balance' => Http::response(['data' => ['available' => '12500.250', 'reserved' => '500.000']]),
            'masal-iq.com/api/v1/products' => Http::response(['data' => [
                ['id' => 'asiacell-5000', 'name' => 'Asia 5000', 'type' => 'recharge', 'amount' => 5000, 'price' => 4750, 'purchasable' => true],
                ['id' => 'blocked', 'type' => 'recharge', 'amount' => 10000, 'price' => 9500, 'purchasable' => false],
                ['id' => 'other', 'type' => 'bundle'],
            ]]),
        ]);
        $service = app(DigitalProviders::class);
        $balance = $service->balance();
        $this->assertSame('12500.250', $balance['balance']);
        $this->assertSame('500.000', $balance['reserved']);
        $catalog = $service->catalog('topup');
        $this->assertCount(3, $catalog['offers']);
        $this->assertSame('asiacell-5000', $catalog['offers'][0]['providerId']);
        $this->assertSame('5000.000', $catalog['offers'][0]['amount']);
        $this->assertSame('4750.000', $catalog['offers'][0]['cost']);
        $this->assertTrue($catalog['offers'][0]['available']);
        $this->assertFalse($catalog['offers'][1]['available']);
        $this->assertSame('bundle', $catalog['offers'][2]['type']);
        $this->assertNull($catalog['offers'][2]['cost']);
        $this->assertFalse($catalog['offers'][2]['available']);
        $this->assertSame(3, $catalog['coverage']['received']);
        $this->assertSame(3, $catalog['coverage']['displayed']);
        $this->assertSame(0, $catalog['coverage']['excluded']);
        Http::assertSentCount(2);
        Http::assertSent(fn ($r) => $r->hasHeader('Authorization', 'Bearer fixture-company') && $r->hasHeader('Accept', 'application/json') && ! $r->hasHeader('x-api-key'));
        Http::assertNotSent(fn ($r) => $r->method() !== 'GET');
    }

    public function test_company_catalog_follows_all_pages_and_preserves_non_recharge_metadata(): void
    {
        $this->fixture();
        config(['digital.topup.protocol' => 'company_v1', 'digital.topup.enabled' => true, 'digital.topup.key' => 'fixture-company']);
        Http::fake([
            'masal-iq.com/api/v1/products?page=2' => Http::response(['data' => [['id' => 'x', 'type' => 'gift_card', 'title' => 'Store card', 'price' => 9000, 'purchasable' => true, 'image' => '/card.png']], 'meta' => ['current_page' => 2, 'last_page' => 2, 'total' => 2]]),
            'masal-iq.com/api/v1/products' => Http::response(['data' => [['id' => 'x', 'type' => 'bundle', 'name' => 'Data bundle', 'price' => 5000, 'purchasable' => false]], 'meta' => ['current_page' => 1, 'last_page' => 2, 'total' => 2], 'links' => ['next' => 'https://masal-iq.com/api/v1/products?page=2']]),
        ]);
        $catalog = app(DigitalProviders::class)->catalog('topup');
        $this->assertCount(2, $catalog['offers']);
        $this->assertSame('gift_card', $catalog['offers'][1]['type']);
        $this->assertSame(['https://masal-iq.com/card.png'], $catalog['offers'][1]['images']);
        $this->assertTrue($catalog['offers'][1]['available']);
        $this->assertSame(2, $catalog['coverage']['pages']);
        $this->assertSame(['bundle' => 1, 'gift_card' => 1], $catalog['coverage']['types']);
        Http::assertSentCount(2);
        Http::assertNotSent(fn ($r) => $r->method() !== 'GET');
    }

    public function test_incomplete_company_catalog_does_not_replace_previous_snapshot(): void
    {
        $this->fixture();
        config(['digital.topup.protocol' => 'company_v1', 'digital.topup.enabled' => true, 'digital.topup.key' => 'fixture-company']);
        DB::table('digital_catalog')->insert(['connection' => 'topup', 'snapshot' => '{"offers":[],"hash":"preserved"}', 'synced' => time()]);
        Http::fake(['*' => Http::response(['data' => [], 'meta' => ['total' => 10]])]);
        try {
            app(DigitalProviders::class)->catalog('topup');
            $this->fail('Partial catalog must be refused.');
        } catch (\App\Exceptions\ApiError $e) {
            $this->assertSame(502, $e->status);
        }
        $this->assertSame('{"offers":[],"hash":"preserved"}', DB::table('digital_catalog')->value('snapshot'));
    }

    public function test_company_pagination_never_forwards_token_to_next_url(): void
    {
        $this->fixture();
        config(['digital.topup.protocol' => 'company_v1', 'digital.topup.enabled' => true, 'digital.topup.key' => 'fixture-company']);
        Http::fake(['*' => Http::response(['data' => [['id' => 'x']], 'links' => ['next' => 'https://example.com/api/v1/products?page=2']])]);
        try {
            app(DigitalProviders::class)->catalog('topup');
            $this->fail('Untrusted pagination must be refused.');
        } catch (\App\Exceptions\ApiError $e) {
            $this->assertSame(502, $e->status);
        }
        Http::assertSentCount(1);
        Http::assertNotSent(fn ($r) => ! str_starts_with($r->url(), 'https://masal-iq.com/'));
    }

    public function test_all_58_accepted_company_services_are_publicly_browsable_without_wholesale_prices_or_orders(): void
    {
        $this->fixture();
        $offers = [];
        for ($i = 0; $i < 58; $i++) {
            $offers[] = ['providerId' => 'remote-'.$i, 'title' => 'Service '.$i, 'type' => $i < 10 ? 'topup' : 'bundle', 'available' => false, 'cost' => '4321.123', 'supplierDetails' => [['label' => 'private', 'value' => 'private-evidence']], 'images' => [], 'description' => 'Public description', 'groupPath' => [], 'serviceInfo' => []];
        }
        DB::table('digital_catalog')->insert(['connection' => 'topup', 'snapshot' => Store::json(['coverage' => ['received' => 58], 'offers' => $offers, 'encryptedSource' => 'private-encrypted-source']), 'synced' => time()]);
        $before = DB::table('products')->count();
        $state = $this->getJson('/api/state')->assertOk()->json();
        $display = collect($state['products'])->firstWhere('catalogOnly', true);
        $this->assertNotNull($display);
        $this->assertCount(58, $display['providerServices']);
        $this->assertCount(10, array_filter($display['providerServices'], fn ($o) => $o['type'] === 'topup'));
        $this->assertCount(48, array_filter($display['providerServices'], fn ($o) => $o['type'] === 'bundle'));
        foreach ($display['providerServices'] as $service) {
            $this->assertNull($service['price']);
            $this->assertFalse($service['purchasable']);
            $this->assertArrayNotHasKey('cost', $service);
            $this->assertArrayNotHasKey('supplierDetails', $service);
        }
        $this->assertStringNotContainsString('private-evidence', Store::json($state));
        $this->assertStringNotContainsString('private-encrypted-source', Store::json($state));
        $this->assertSame($before, DB::table('products')->count());
        $this->assertDatabaseCount('order_fulfillments', 0);
    }

    public function test_company_links_keep_local_edits_and_group_hierarchy_after_resync(): void
    {
        $this->fixture();
        config(['digital.topup.protocol' => 'company_v1', 'digital.topup.enabled' => true, 'digital.topup.key' => 'fixture-company']);
        $rows = [];
        for ($i = 0; $i < 58; $i++) {
            $rows[] = ['id' => 'local-'.$i, 'type' => $i < 10 ? 'recharge' : 'bundle', 'name' => 'Original '.$i, 'amount' => 5000, 'price' => 4750, 'purchasable' => false, 'bundle_group' => $i < 10 ? '—' : 'Free Social Packages'];
        }
        Http::fake(['*' => Http::response(['data' => $rows])]);
        app(DigitalProviders::class)->catalog('topup');
        $state = app(Store::class)->read();
        $local = collect($state['products'])->firstWhere('companyCatalog', true);
        $this->assertCount(58, array_filter($state['products'], fn ($p) => $p['companyCatalog'] ?? false));
        $this->assertDatabaseCount('digital_publications', 58);
        $this->assertSame('شحن الرصيد', collect($state['companies'])->firstWhere('id', $local['manufacturerId'])['name']);
        $zeroDraft = [...$local, 'name' => 'Name before pricing', 'translations' => [...$local['translations'], 'ar' => [...$local['translations']['ar'], 'name' => 'Name before pricing']]];
        app(\App\Services\CatalogEditor::class)->update($state, 'products', $zeroDraft);
        $this->assertSame(0, collect($state['products'])->firstWhere('id', $local['id'])['prices'][0]);
        $groupIndex = array_search($local['manufacturerId'], array_column($state['companies'], 'id'), true);
        $state['companies'][$groupIndex]['name'] = 'Custom group name';
        $draft = [...$local, 'name' => 'Local edited name', 'image' => 'cards/asiacell-150k-fit-1200x750-v1.webp', 'displayOrder' => 987, 'prices' => [6000], 'translations' => [...$local['translations'], 'ar' => [...$local['translations']['ar'], 'name' => 'Local edited name']]];
        app(\App\Services\CatalogEditor::class)->update($state, 'products', $draft);
        app(Store::class)->save($state);
        $current = collect($state['products'])->firstWhere('id', $local['id']);
        $override = [...$current, 'denomNames' => ['Local denomination title'], 'denomDescriptions' => ['Local detailed description'], 'denomImages' => ['cards/asiacell-150k-fit-1200x750-v1.webp'], 'translations' => [...$current['translations'], 'ar' => [...$current['translations']['ar'], 'denomNames' => ['Local denomination title'], 'denomDescriptions' => ['Local detailed description'], 'denomImages' => ['cards/asiacell-150k-fit-1200x750-v1.webp']]]];
        app(\App\Services\CatalogEditor::class)->update($state, 'products', $override);
        app(Store::class)->save($state);
        $before = collect($state['products'])->firstWhere('id', $local['id']);
        $rows[0]['name'] = 'Provider renamed';
        $rows[0]['price'] = 4900;
        Http::fake(['*' => Http::response(['data' => $rows])]);
        app(DigitalProviders::class)->catalog('topup');
        $after = collect(app(Store::class)->read()['products'])->firstWhere('id', $local['id']);
        $this->assertSame($before, $after);
        $this->assertSame('Custom group name', collect(app(Store::class)->read()['companies'])->firstWhere('id', $local['manufacturerId'])['name']);
        $this->assertDatabaseCount('digital_publications', 58);
        $state = $this->getJson('/api/state')->assertOk()->json();
        $public = collect($state['products'])->firstWhere('id', $local['id']);
        $this->assertSame('Local denomination title', $public['providerServices'][0]['title']);
        $this->assertSame('Local detailed description', $public['providerServices'][0]['description']);
        $this->assertSame(['cards/asiacell-150k-fit-1200x750-v1.webp'], $public['providerServices'][0]['images']);
        $this->assertSame('6000.000', $public['providerServices'][0]['price']);
        $this->assertFalse($public['providerServices'][0]['purchasable']);
        $this->assertSame([], $public['values']);
        $this->assertSame(58, collect($state['products'])->sum(fn ($p) => count($p['providerServices'] ?? [])));
        $this->assertDatabaseCount('inventory_cards', 0);
        $this->assertDatabaseCount('order_fulfillments', 0);
    }

    public function test_local_company_product_can_keep_zero_unset_price_but_regular_cards_cannot(): void
    {
        $state = $this->fixture();
        $draft = [...$state['products'][0], 'prices' => [0]];
        try {
            app(\App\Services\CatalogEditor::class)->update($state, 'products', $draft);
            $this->fail('Regular card cannot have a zero price.');
        } catch (\App\Exceptions\ApiError) {
        }
    }

    public function test_owner_masal_diagnostics_capture_http_samples_without_business_mutations_or_credentials(): void
    {
        $this->fixture();
        $this->admin();
        config(['digital.topup.protocol' => 'company_v1', 'digital.topup.enabled' => true, 'digital.topup.key' => 'fixture-company']);
        $before = app(Store::class)->read();
        Http::fake([
            'masal-iq.com/api/v1/balance' => Http::response(['data' => ['available' => '12000', 'reserved' => '500'], 'token' => 'private-provider-token']),
            'masal-iq.com/api/v1/products' => Http::response(['data' => [
                ['id' => 'recharge-id', 'type' => 'recharge', 'name' => 'Recharge sample', 'price' => 5000, 'amount' => 5000, 'purchasable' => false, 'blocking_reason' => 'PROVIDER_DISABLED', 'api_key' => 'private-provider-token'],
                ['id' => 'bundle-id', 'type' => 'bundle', 'name' => 'Bundle sample', 'price' => 1250, 'purchasable' => false, 'blocking_reason' => 'BUNDLE_CONTRACT_REQUIRED'],
            ]]),
        ]);
        $response = $this->getJson('/api/admin/procurement/digital?readDiagnostics=topup')->assertOk();
        $diagnostics = $response->json('connections.0.diagnostics');
        $this->assertSame(200, $diagnostics['balance']['httpStatus']);
        $this->assertNotEmpty($diagnostics['balance']['requestedAt']);
        $this->assertSame('12000.000', $diagnostics['balance']['result']['available']);
        $this->assertSame('500.000', $diagnostics['balance']['result']['reserved']);
        $this->assertSame(['recharge' => 1, 'bundle' => 1], $diagnostics['products']['result']['types']);
        $this->assertSame('recharge-id', $diagnostics['products']['result']['samples']['recharge']['id']);
        $this->assertFalse($diagnostics['products']['result']['samples']['bundle']['purchasable']);
        $this->assertSame('BUNDLE_CONTRACT_REQUIRED', $diagnostics['products']['result']['samples']['bundle']['blocking_reason']);
        $this->assertTrue($diagnostics['local']['companyProtocolReadOnly']);
        $this->assertStringNotContainsString('fixture-company', $response->getContent());
        $this->assertStringNotContainsString('private-provider-token', $response->getContent());
        $this->assertSame($before, app(Store::class)->read());
        $this->assertDatabaseCount('digital_catalog_previews', 0);
        $this->assertDatabaseCount('digital_catalog', 0);
        $this->assertDatabaseCount('digital_publications', 0);
        $this->assertDatabaseCount('digital_dispatches', 0);
        Http::assertSentCount(2);
        Http::assertNotSent(fn ($r) => $r->method() !== 'GET');
    }

    public function test_masal_diagnostics_keep_failed_http_status_without_returning_provider_error_bodies(): void
    {
        $this->fixture();
        $this->admin();
        config(['digital.topup.protocol' => 'company_v1', 'digital.topup.enabled' => true, 'digital.topup.key' => 'fixture-company']);
        Http::fake(['*/balance' => Http::response(['message' => 'private-provider-token'], 401), '*/products' => Http::response(['data' => []])]);
        $response = $this->getJson('/api/admin/procurement/digital?readDiagnostics=topup')->assertOk();
        $this->assertSame(401, $response->json('connections.0.diagnostics.balance.httpStatus'));
        $this->assertSame('http_error', $response->json('connections.0.diagnostics.balance.outcome'));
        $this->assertNull($response->json('connections.0.diagnostics.balance.result'));
        $this->assertStringNotContainsString('private-provider-token', $response->getContent());
        $next = app(\App\Services\MasalConnectionDiagnostics::class)->read(99);
        $this->assertNull($next['balance']);
        $this->assertNull($next['products']);
    }

    public function test_company_read_only_rollout_refuses_order_before_payment_reservation(): void
    {
        $s = $this->fixture();
        config(['digital.topup.protocol' => 'company_v1', 'digital.topup.enabled' => true, 'digital.topup.key' => 'fixture-company']);
        try {
            app(\App\Services\DigitalSales::class)->reserve($s, [], ['payment' => 'Qi', 'quantity' => 1], [], 0, (object) ['connection' => 'topup']);
            $this->fail('Company order must be refused before payment.');
        } catch (\App\Exceptions\ApiError $e) {
            $this->assertSame(409, $e->status);
        }
        $this->assertDatabaseCount('order_fulfillments', 0);
        $this->assertDatabaseCount('digital_executions', 0);
        Http::assertNothingSent();
    }

    public function test_company_contract_blocks_legacy_purchase_before_transport(): void
    {
        $this->fixture();
        config(['digital.topup.protocol' => 'company_v1', 'digital.topup.enabled' => true, 'digital.topup.key' => 'fixture-company', 'digital.purchases_enabled' => true]);
        try {
            app(DigitalProviders::class)->request('topup', '/api/v1/transactions', [], true, 'fixture-order');
            $this->fail('Legacy financial endpoint must be blocked.');
        } catch (\App\Exceptions\ApiError $e) {
            $this->assertNotEmpty($e->getMessage());
        }
        Http::assertNothingSent();
    }

    public function test_topup_balance_large_identifiers_filtering_and_strict_eligibility(): void
    {
        $this->fixture();
        config(['digital.topup.enabled' => true, 'digital.topup.key' => 'fixture-key']);
        Http::fake([
            'masal-co.com/api/v1/inventory' => Http::response('100000'),
            'masal-co.com/api/v1/products' => Http::response('{"status":"ok","products":[{"id":9000000000000000001,"title":"Shown","type":"topup","show2site":1,"price":6000},{"id":2,"title":"Group","type":"bundle","show2site":1,"price":0},{"id":3,"title":"Hidden","type":"bill","show2site":0,"price":1}]}'),
            'masal-co.com/api/v1/checkEligibility' => Http::response(['status' => 'true']),
        ]);
        $service = app(DigitalProviders::class);
        $this->assertSame('100000.000', $service->balance()['balance']);
        $catalog = $service->catalog('topup');
        $this->assertCount(1, $catalog['offers']);
        $this->assertSame('9000000000000000001', $catalog['offers'][0]['providerId']);
        $this->assertSame('zero_price', $catalog['excluded'][0]['reason_code']);
        $result = $service->eligibility(['mobile' => '07700000000', 'confirmMobile' => '+9647700000000', 'providerId' => '9000000000000000001']);
        $this->assertFalse($result['eligible']);
        Http::assertSent(fn ($r) => $r->url() === 'https://masal-co.com/api/v1/checkEligibility' && $r['mobile'] === '9647700000000' && $r->hasHeader('x-api-key', 'fixture-key'));
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/transactions'));
    }

    public function test_rabiaa_catalog_is_scoped_to_province_and_saved_mapping_uses_current_snapshot(): void
    {
        $s = $this->fixture();
        config(['digital.rabiaa.enabled' => true, 'digital.rabiaa.key' => 'fixture-key', 'digital.rabiaa.owner_city' => 'Fixture']);
        Http::fake(['*/vendor/provinces' => Http::response(['data' => [['id' => 2, 'title' => 'Fixture']]]), '*/vendor/catalog*' => Http::response(['data' => [['catalogId' => 71, 'title' => 'Card', 'publicPrice' => 4300.75, 'vendorPrice' => 0, 'inStock' => true, 'packageType' => 'standard']]])]);
        $catalog = app(DigitalProviders::class)->catalog('rabiaa', '2');
        $this->assertSame('4300.750', $catalog['offers'][0]['cost']);
        $this->admin();
        $b = ['revision' => $s['revision'], 'provider' => 'rabiaa', 'providerId' => '71', 'catalogHash' => $catalog['hash'], 'productId' => '1', 'denom' => 0, 'retail' => '5000.250', 'active' => true];
        $this->putJson('/api/admin/procurement/digital/offers', [...$b, 'catalogHash' => 'wrong'])->assertConflict();
        $this->putJson('/api/admin/procurement/digital/offers', $b)->assertOk()->assertJsonPath('offers.0.retail', '5000.250');
        $this->assertDatabaseCount('digital_offers', 1);
        $this->getJson('/api/state')->assertOk()->assertJsonCount(0, 'suppliers');
        Http::assertSent(fn ($r) => str_contains($r->url(), '/vendor/catalog?provinceId=2'));
        Http::assertNotSent(fn ($r) => $r->method() !== 'GET');
    }

    public function test_unapproved_host_cannot_receive_provider_key(): void
    {
        $this->fixture();
        config(['digital.topup.enabled' => true, 'digital.topup.key' => 'fixture-key', 'digital.topup.base' => 'https://example.com']);
        $this->admin();
        $this->getJson('/api/admin/procurement/digital/balance')->assertConflict();
        Http::assertNothingSent();
    }

    public function test_maximum_order_size_and_default_expiry_are_enforced(): void
    {
        $s = $this->fixture();
        $rows = array_map(fn ($i) => ['pin' => 'bulk-fixture-'.str_pad((string) $i, 7, '0', STR_PAD_LEFT)], range(1, 50000));
        $body = $this->body($s, $rows);
        $body['lines'][0]['expiry'] = now()->addYear()->toDateString();
        $body['lines'][0]['rows'][0]['expiry'] = '';
        $p = app(StockOrders::class)->preview($body);
        $this->assertSame(50000, $p['quantity']);
        $this->assertSame('225000050.000', $p['costTotal']);
        app(StockOrders::class)->approve($this->approve($p));
        $this->assertDatabaseCount('inventory_cards', 50000);
        $this->assertSame($body['lines'][0]['expiry'], DB::table('inventory_cards')->value('expires_on'));
        $this->admin();
        $this->postJson('/api/admin/procurement/stock-orders/preview', $this->body(app(Store::class)->read(), [...$rows, ['pin' => 'too-many']]))->assertStatus(422);
    }
}

<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Persist local presentation once; subsequent provider syncs never rewrite local edits. */
class CompanyCatalogLinks
{
    private function stableId(string $key): string
    {
        $hex = hash('sha256', 'masal-local:'.$key);

        return substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-'.substr($hex, 12, 4).'-'.substr($hex, 16, 4).'-'.substr($hex, 20, 12);
    }

    public function sync(array $catalog): void
    {
        if (! isset($catalog['coverage']) || ! ($catalog['offers'] ?? [])) {
            return;
        }
        $store = app(Store::class);
        $state = $store->read(true);
        $existing = DB::table('digital_publications')->where('connection', 'topup')->get()->keyBy('identity');
        $new = [];
        foreach ($catalog['offers'] as $offer) {
            $identity = hash('sha256', Store::json(['topup', $offer['type'], $offer['providerId']]));
            $old = $existing->get($identity);
            if ($old) {
                $saved = json_decode($old->snapshot, true);
                if ($saved['localCatalog'] ?? false) {
                    DB::table('digital_publications')->where('id', $old->id)->update(['snapshot' => Store::json([...$offer, 'localCatalog' => true]), 'updated' => time()]);
                }
                continue;
            }
            $new[] = [$identity, $offer];
        }
        if (! $new) {
            return;
        }
        $category = collect($state['categories'])->first(fn ($row) => $row['id'] === $this->stableId('telecom') || in_array($row['name'], ['اتصالات', 'الاتصالات'], true));
        if (! $category) {
            $category = ['id' => $this->stableId('telecom'), 'name' => 'اتصالات', 'en' => 'Telecom', 'icon' => 'Signal', 'active' => true, 'image' => '', 'displayOrder' => count($state['categories']) * 10];
            $state['categories'][] = $category;
        }
        $company = collect($state['companies'])->first(fn ($row) => ($row['id'] === $this->stableId('asiacell') || in_array($row['name'], ['آسياسيل', 'آسيا سيل', 'Asiacell'], true)) && in_array($row['role'], ['manufacturer', 'both'], true));
        if (! $company) {
            $company = ['id' => $this->stableId('asiacell'), 'name' => 'آسياسيل', 'role' => 'manufacturer', 'active' => true, 'image' => 'cards/asiacell-150k-fit-1200x750-v1.webp', 'parentId' => '', 'sourceId' => '', 'displayOrder' => count($state['companies']) * 10];
            $state['companies'][] = $company;
        }
        $next = max([0, ...array_map(fn ($p) => is_numeric($p['id']) ? (int) $p['id'] : 0, $state['products'])]);
        $rows = [];
        foreach ($new as [$identity, $offer]) {
            $image = $offer['images'][0] ?? 'cards/asiacell-150k-fit-1200x750-v1.webp';
            $value = isset($offer['amount']) && is_numeric($offer['amount']) && (float) $offer['amount'] > 0 ? (float) $offer['amount'] : 1;
            $parent = $company;
            foreach ($offer['groupPath'] ?? [] as $group) {
                $groupId = $this->stableId('group:'.$group['remote_id']);
                $branch = collect($state['companies'])->firstWhere('id', $groupId);
                if (! $branch) {
                    $branch = ['id' => $groupId, 'name' => mb_substr($group['name'], 0, 80), 'role' => 'manufacturer', 'active' => true, 'image' => '', 'parentId' => $parent['id'], 'sourceId' => '', 'displayOrder' => count($state['companies']) * 10];
                    $state['companies'][] = $branch;
                }
                $parent = $branch;
            }
            $product = ['id' => ++$next, 'name' => mb_substr($offer['title'], 0, 60), 'en' => 'MASAL-'.$next, 'category' => $category['name'], 'active' => true, 'companyCatalog' => true, 'unit' => 'د.ع', 'image' => $image, 'color' => '#c1343a', 'tag' => mb_substr($offer['description'] ?? '', 0, 40), 'manufacturerId' => $parent['id'], 'supplierCompanyId' => '', 'values' => [$value], 'prices' => [0], 'stock' => [0], 'denomImages' => ['']];
            ProductFields::product($product, $product, null, $state);
            $state['products'][] = $product;
            $rows[] = ['id' => (string) Str::uuid(), 'identity' => $identity, 'product_id' => (string) $product['id'], 'connection' => 'topup', 'provider_id' => $offer['providerId'], 'snapshot' => Store::json([...$offer, 'localCatalog' => true]), 'retail' => '0.000', 'active' => true, 'version' => 1, 'updated' => time()];
        }
        $store->event($state, 'ربط '.count($rows).' فئة من ماسال بالبطاقات المحلية');
        $store->save($state);
        foreach (array_chunk($rows, 100) as $chunk) {
            DB::table('digital_publications')->insert($chunk);
        }
        ProcurementAudit::record('digital.catalog_linked', null, ['count' => count($rows)]);
    }
}

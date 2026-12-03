<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/** Browse accepted company products without publishing wholesale prices or enabling orders. */
class CompanyCatalogDisplay
{
    public function decorate(array &$state): void
    {
        $record = app(DigitalProviders::class)->catalogRecord('topup');
        $catalog = $record ? json_decode($record->snapshot, true) : [];
        if (! isset($catalog['coverage'])) {
            return;
        }
        // Existing publication controls continue to own explicitly published/hidden identities.
        $managed = DB::table('digital_publications')->where('connection', 'topup')->get()->mapWithKeys(function ($row) {
            $saved = json_decode($row->snapshot, true);

            return [($saved['type'] ?? '').':'.$row->provider_id => true];
        });
        $services = [];
        foreach ($catalog['offers'] ?? [] as $offer) {
            $key = $offer['type'].':'.$offer['providerId'];
            if ($managed->has($key)) {
                continue;
            }
            $services[] = ['id' => 'catalog:'.hash('sha256', $key), 'type' => $offer['type'], ...ServiceDisplay::fields($offer, []), 'serviceInfo' => $offer['serviceInfo'] ?? [], 'groupPath' => $offer['groupPath'] ?? [], 'price' => null, 'purchasable' => false, 'catalogOnly' => true, 'payment' => 'Manual'];
        }
        if (! $services) {
            return;
        }
        $categoryName = collect($state['categories'])->first(fn ($category) => in_array($category['name'], ['اتصالات', 'الاتصالات'], true))['name'] ?? 'اتصالات';
        if (! collect($state['categories'])->contains('name', $categoryName)) {
            $state['categories'][] = ['id' => 'masal-company-telecom', 'name' => $categoryName, 'en' => 'Telecom', 'active' => true, 'icon' => 'Smartphone', 'image' => '', 'displayOrder' => 0];
        }
        $image = '/cards/asiacell-150k-fit-1200x750-v1.webp';
        $company = ['id' => 'masal-company-asiacell', 'name' => 'آسياسيل', 'en' => 'Asiacell', 'image' => $image, 'active' => true, 'parentId' => '', 'displayOrder' => 0];
        $state['companies'][] = $company;
        $state['products'][] = ['id' => 'masal-company-catalog', 'name' => 'آسياسيل', 'en' => 'Asiacell', 'category' => $categoryName, 'active' => true, 'unit' => 'د.ع', 'image' => $image, 'color' => '#c1343a', 'tag' => 'البطاقات والباقات', 'values' => [], 'prices' => [], 'stock' => [], 'availability' => [], 'catalogOnly' => true, 'manufacturerId' => $company['id'], 'manufacturer' => $company, 'manufacturerPath' => [$company], 'providerServices' => $services];
    }
}

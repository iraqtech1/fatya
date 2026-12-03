<?php

namespace App\Services;

use App\Exceptions\ApiError;

/** Keep every company catalog row; incomplete records remain visible but unavailable. */
class CompanyTopupCatalog
{
    private function money(mixed $value): ?string
    {
        try {
            return StockOrders::money(is_scalar($value) ? (string) $value : null);
        } catch (ApiError) {
            return null;
        }
    }

    public function normalize(array $products): array
    {
        $catalog = [];
        $seen = [];
        foreach ($products as $row) {
            if (! is_array($row)) {
                throw new ApiError('سجل فئة الشركة غير صحيح', 502);
            }
            $providerType = $row['type'] ?? null;
            if (! is_string($providerType) || ! preg_match('/^[a-zA-Z0-9_-]{1,64}$/D', $providerType)) {
                throw new ApiError('نوع فئة الشركة غير صحيح؛ لم يُستبدل الكتالوج', 502);
            }
            $type = $providerType === 'recharge' ? 'topup' : $providerType;
            $id = $row['id'] ?? null;
            $id = is_int($id) ? (string) $id : $id;
            if (! is_string($id) || ! preg_match('/^[^\x00-\x20\x7f]{1,100}$/uD', $id) || isset($seen[$type.':'.$id])) {
                throw new ApiError('فئة الشركة لا تطابق عقد الربط', 502);
            }
            $seen[$type.':'.$id] = true;
            $cost = $this->money($row['price'] ?? null);
            $amount = $this->money($row['amount'] ?? null);
            $available = ($row['purchasable'] ?? null) === true && $cost !== null && \Brick\Math\BigDecimal::of($cost)->isGreaterThan(0) && ($row['currency'] ?? 'IQD') === 'IQD';
            $name = $row['name'] ?? $row['title'] ?? 'فئة '.$id;
            if (! is_string($name) || trim($name) === '' || mb_strlen($name) > 200) {
                throw new ApiError('اسم فئة الشركة غير صحيح', 502);
            }
            $group = $providerType === 'recharge' ? 'شحن الرصيد' : ($row['bundle_group'] ?? '');
            $path = is_string($group) && trim($group) !== '' && trim($group) !== '—' && mb_strlen($group) <= 200 ? [['remote_id' => hash('sha256', $providerType.':'.trim($group)), 'name' => trim($group)]] : [];
            $catalog[] = ['remote_id' => $id, 'remote_name' => trim($name), 'type' => $type, 'provider_type' => $providerType, 'available' => $available, 'cost' => $cost, 'amount' => $amount, 'group_path' => $path];
        }

        return ['catalog' => $catalog, 'excluded_catalog' => []];
    }
}

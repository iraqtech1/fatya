<?php

namespace App\Services;

use App\Exceptions\ApiError;

/** Company-token API catalog; legacy bundle/bill rows are never published here. */
class CompanyTopupCatalog
{
    public function normalize(array $products): array
    {
        $catalog = [];
        $seen = [];
        foreach ($products as $row) {
            if (! is_array($row)) {
                throw new ApiError('سجل فئة الشركة غير صحيح', 502);
            }
            if (($row['type'] ?? null) !== 'recharge') {
                continue;
            }
            $id = $row['id'] ?? null;
            $id = is_int($id) ? (string) $id : $id;
            if (! is_string($id) || ! preg_match('/^[^\x00-\x20\x7f]{1,100}$/uD', $id) || isset($seen[$id]) || ! is_bool($row['purchasable'] ?? null) || (isset($row['currency']) && $row['currency'] !== 'IQD')) {
                throw new ApiError('فئة الشركة لا تطابق عقد الربط', 502);
            }
            $seen[$id] = true;
            $cost = StockOrders::money(is_scalar($row['price'] ?? null) ? (string) $row['price'] : null);
            $amount = StockOrders::money(is_scalar($row['amount'] ?? null) ? (string) $row['amount'] : null);
            if (! \Brick\Math\BigDecimal::of($cost)->isGreaterThan(0) || ! \Brick\Math\BigDecimal::of($amount)->isGreaterThan(0)) {
                throw new ApiError('قيمة الشحن أو سعر الشركة غير صحيح', 502);
            }
            $name = $row['name'] ?? $row['title'] ?? 'آسيا سيل — '.$amount.' د.ع';
            if (! is_string($name) || trim($name) === '' || mb_strlen($name) > 200) {
                throw new ApiError('اسم فئة الشركة غير صحيح', 502);
            }
            $catalog[] = ['remote_id' => $id, 'remote_name' => trim($name), 'type' => 'topup', 'cost' => $cost, 'amount' => $amount, 'group_path' => []];
        }

        return ['catalog' => $catalog, 'excluded_catalog' => []];
    }
}

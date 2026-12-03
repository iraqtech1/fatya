<?php

namespace App\Services;

use App\Exceptions\ApiError;

/** Follow numeric product pages only; never forward credentials to a provider-supplied URL. */
class CompanyCatalogPages
{
    public function collect(mixed $first, callable $fetch): array
    {
        $rows = [];
        $raw = $first;
        $expectedTotal = null;
        for ($page = 1; $page <= 100; $page++) {
            if (! is_array($raw) || ! is_array($raw['data'] ?? null) || ! array_is_list($raw['data'])) {
                $this->incomplete();
            }
            $batch = $raw['data'];
            $rows = array_merge($rows, $batch);
            if (count($rows) > 5000) {
                $this->incomplete();
            }
            $meta = $raw['meta']['pagination'] ?? $raw['pagination'] ?? $raw['meta'] ?? [];
            $current = $meta['current_page'] ?? $meta['currentPage'] ?? $raw['current_page'] ?? $page;
            $last = $meta['last_page'] ?? $meta['pageCount'] ?? $raw['last_page'] ?? null;
            $total = $meta['total'] ?? $raw['total'] ?? null;
            if ($total !== null) {
                if (! ctype_digit((string) $total) || ($expectedTotal !== null && $expectedTotal !== (int) $total)) {
                    $this->incomplete();
                }
                $expectedTotal = (int) $total;
            }
            if ((int) $current !== $page || ($last !== null && (! ctype_digit((string) $last) || (int) $last < $page || (int) $last > 100))) {
                $this->incomplete();
            }
            $next = $meta['nextPage'] ?? $raw['links']['next'] ?? $raw['next_page_url'] ?? null;
            if ($next !== null && $next !== '' && $next !== false) {
                if (is_int($next) || ctype_digit((string) $next)) {
                    if ((int) $next !== $page + 1) {
                        $this->incomplete();
                    }
                } elseif (is_string($next)) {
                    $url = parse_url($next);
                    parse_str($url['query'] ?? '', $query);
                    if (! is_array($url) || (isset($url['host']) && $url['host'] !== 'masal-iq.com') || (isset($url['scheme']) && $url['scheme'] !== 'https') || ($url['path'] ?? '') !== '/api/v1/products' || isset($url['user']) || isset($url['pass']) || isset($url['port']) || isset($url['fragment']) || array_keys($query) !== ['page'] || ! ctype_digit((string) $query['page']) || (int) $query['page'] !== $page + 1) {
                        $this->incomplete();
                    }
                } else {
                    $this->incomplete();
                }
            }
            $more = ! empty($next) || ($last !== null && $page < (int) $last);
            if (! $more) {
                if (($raw['partial'] ?? false) === true || ($raw['complete'] ?? true) === false || ($expectedTotal !== null && count($rows) !== $expectedTotal)) {
                    $this->incomplete();
                }

                return ['data' => $rows, 'catalogPages' => $page];
            }
            if (! $batch || $page === 100) {
                $this->incomplete();
            }
            $raw = $fetch($page + 1);
        }
        $this->incomplete();
    }

    private function incomplete(): never
    {
        throw new ApiError('تعذر التحقق من اكتمال فئات الشركة؛ حُفظ الكتالوج السابق', 502);
    }
}

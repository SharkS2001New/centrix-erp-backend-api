<?php

namespace App\Services\Notifications;

use Illuminate\Database\Eloquent\Builder;

/**
 * Mirrors src/lib/notification-workspace.js so API counts and lists match the bell dropdown.
 */
class NotificationWorkspaceMatcher
{
    /** @var list<string> */
    private const BACKOFFICE_ONLY_REQUEST_TYPES = [
        'discount',
        'order_cancel',
        'customer_return',
        'supplier_return',
        'lpo',
        'lpo_approval',
        'stock_adjustment',
        'stock_transfer',
        'stock_take',
        'stock_take_completion',
        'damage',
        'damage_write_off',
    ];

    /** @var list<string> */
    private const HOSPITALITY_BACKOFFICE_REQUEST_TYPES = [
        'lpo',
        'lpo_approval',
        'stock_adjustment',
        'stock_transfer',
        'stock_take',
        'damage',
        'supplier_return',
    ];

    /** @var array<string, list<string>> */
    private const MODULES_BY_WORKSPACE = [
        'backoffice' => ['sales', 'purchasing', 'inventory'],
        'accounting' => ['accounting'],
        'hr' => ['hr_payroll'],
        'admin' => ['admin'],
        'pos' => ['sales'],
        'hotel_bar_pos' => ['hospitality'],
        'hospitality_backoffice' => ['hospitality', 'purchasing', 'inventory'],
        'distribution' => [],
    ];

    /**
     * Path prefixes per workspace (same ordering intent as the web app).
     *
     * @var array<string, list<string>>
     */
    private const PREFIXES_BY_WORKSPACE = [
        'pos' => ['/pos'],
        'hotel_bar_pos' => ['/hotel-bar-pos'],
        'hospitality_backoffice' => [
            '/hospitality',
            '/inventory',
            '/products',
            '/categories',
            '/uoms',
            '/suppliers',
            '/lpo',
            '/purchases',
        ],
        'backoffice' => [
            '/dashboard',
            '/sales',
            '/inventory',
            '/products',
            '/categories',
            '/sub-categories',
            '/uoms',
            '/retail-package-settings',
            '/vats',
            '/price-history',
            '/customers',
            '/suppliers',
            '/lpo',
            '/purchases',
            '/expenses',
            '/routes',
            '/till-management',
            '/fulfillment/routes',
            '/sales/picking-lists',
            '/sales/trip-charts',
            '/fulfillment/loading-lists',
        ],
        'admin' => ['/admin'],
        'accounting' => ['/accounting', '/expenses', '/finance'],
        'hr' => ['/hr', '/employees'],
        'distribution' => ['/fulfillment', '/dispatch-trips'],
    ];

    public function apply(Builder $query, ?string $workspace): void
    {
        $workspace = strtolower(trim((string) $workspace));
        if ($workspace === '') {
            return;
        }

        $query->where(function (Builder $belongs) use ($workspace) {
            $this->applyBelongsToWorkspace($belongs, $workspace);
        });
    }

    /**
     * @param  array{
     *     action_url?: string|null,
     *     type?: string|null,
     *     title?: string|null,
     *     message?: string|null,
     *     action_request?: array{type?: string|null, module?: string|null}|null
     * }  $item
     */
    public function belongsToWorkspace(array $item, string $workspace): bool
    {
        $workspace = strtolower(trim($workspace));
        if ($workspace === '') {
            return true;
        }

        $requestType = strtolower((string) ($item['action_request']['type'] ?? ''));
        if ($requestType !== '' && in_array($requestType, self::BACKOFFICE_ONLY_REQUEST_TYPES, true)) {
            if ($workspace === 'backoffice') {
                return true;
            }
            if ($workspace === 'pos' && $requestType === 'discount') {
                return true;
            }
            if ($workspace === 'hospitality_backoffice' && in_array($requestType, self::HOSPITALITY_BACKOFFICE_REQUEST_TYPES, true)) {
                return true;
            }

            return false;
        }

        if ($this->isDiscountLikeNotification($item)) {
            return $workspace === 'backoffice' || $workspace === 'pos';
        }

        $path = $this->normalizedPath((string) ($item['action_url'] ?? ''));

        if ($path !== '' && $path !== '/notifications') {
            if ($workspace === 'distribution'
                && (str_starts_with($path, '/sales/') || $path === '/sales' || str_starts_with($path, '/pos'))) {
                return false;
            }

            if ($this->pathMatchesAnyWorkspace($path)) {
                return $this->pathBelongsToWorkspace($path, $workspace);
            }
        }

        $requestModule = (string) ($item['action_request']['module'] ?? '');
        if ($requestModule !== '') {
            return in_array($requestModule, self::MODULES_BY_WORKSPACE[$workspace] ?? [], true);
        }

        return $workspace === 'backoffice';
    }

    private function applyBelongsToWorkspace(Builder $belongs, string $workspace): void
    {
        if ($workspace === 'backoffice') {
            $belongs->orWhereHas('actionRequest', function (Builder $request) {
                $request->whereIn('type', self::BACKOFFICE_ONLY_REQUEST_TYPES);
            });
        }

        if ($workspace === 'pos') {
            $belongs->orWhereHas('actionRequest', function (Builder $request) {
                $request->where('type', 'discount');
            });
        }

        if ($workspace === 'hospitality_backoffice') {
            $belongs->orWhereHas('actionRequest', function (Builder $request) {
                $request->whereIn('type', self::HOSPITALITY_BACKOFFICE_REQUEST_TYPES);
            });
        }

        foreach (self::PREFIXES_BY_WORKSPACE[$workspace] ?? [] as $prefix) {
            $belongs->orWhere(function (Builder $url) use ($prefix) {
                $url->where('action_url', 'like', $prefix.'%');
                foreach ($this->allPrefixesLongestFirst() as $otherPrefix) {
                    if (strlen($otherPrefix) > strlen($prefix)) {
                        $url->where('action_url', 'not like', $otherPrefix.'%');
                    }
                }
            });
        }

        $modules = self::MODULES_BY_WORKSPACE[$workspace] ?? [];
        if ($modules !== []) {
            $belongs->orWhere(function (Builder $moduleFallback) use ($modules) {
                $moduleFallback
                    ->whereHas('actionRequest', function (Builder $request) use ($modules) {
                        $request->whereIn('module', $modules);
                    })
                    ->where(function (Builder $pathUnresolved) {
                        $this->whereActionPathUnresolved($pathUnresolved);
                    });
            });
        }

        if ($workspace === 'backoffice') {
            $belongs->orWhere(function (Builder $unscoped) {
                $unscoped
                    ->where(function (Builder $url) {
                        $url->whereNull('action_url')->orWhere('action_url', '');
                    })
                    ->whereDoesntHave('actionRequest');
            });
        }
    }

    private function whereActionPathUnresolved(Builder $query): void
    {
        $query->where(function (Builder $outer) {
            $outer->whereNull('action_url')
                ->orWhere('action_url', '')
                ->orWhere('action_url', '/notifications')
                ->orWhere(function (Builder $noPrefixMatch) {
                    $noPrefixMatch->whereNotNull('action_url')
                        ->where('action_url', '!=', '')
                        ->where('action_url', '!=', '/notifications');
                    foreach ($this->allPrefixesLongestFirst() as $prefix) {
                        $noPrefixMatch->where('action_url', 'not like', $prefix.'%');
                    }
                });
        });
    }

    /** @return list<string> */
    private function allPrefixesLongestFirst(): array
    {
        $prefixes = [];
        foreach (self::PREFIXES_BY_WORKSPACE as $list) {
            foreach ($list as $prefix) {
                $prefixes[$prefix] = true;
            }
        }
        $keys = array_keys($prefixes);
        usort($keys, fn (string $a, string $b) => strlen($b) <=> strlen($a));

        return $keys;
    }

    private function normalizedPath(string $actionUrl): string
    {
        $url = trim($actionUrl);
        if ($url === '') {
            return '';
        }
        $path = explode('?', $url, 2)[0];

        return $path;
    }

    private function pathPrefixScore(string $path, array $prefixes): int
    {
        $best = -1;
        foreach ($prefixes as $prefix) {
            if ($path === $prefix || str_starts_with($path, $prefix.'/') || str_starts_with($path, $prefix)) {
                $best = max($best, strlen($prefix));
            }
        }

        return $best;
    }

    private function pathBelongsToWorkspace(string $path, string $workspace): bool
    {
        if ($path === '' || $path === '/notifications') {
            return false;
        }

        $score = $this->pathPrefixScore($path, self::PREFIXES_BY_WORKSPACE[$workspace] ?? []);
        if ($score < 0) {
            return false;
        }

        foreach (self::PREFIXES_BY_WORKSPACE as $otherId => $prefixes) {
            if ($otherId === $workspace) {
                continue;
            }
            if ($this->pathPrefixScore($path, $prefixes) > $score) {
                return false;
            }
        }

        return true;
    }

    private function pathMatchesAnyWorkspace(string $path): bool
    {
        if ($path === '' || $path === '/notifications') {
            return false;
        }

        foreach (self::PREFIXES_BY_WORKSPACE as $prefixes) {
            if ($this->pathPrefixScore($path, $prefixes) >= 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array{
     *     type?: string|null,
     *     title?: string|null,
     *     message?: string|null,
     *     action_request?: array{type?: string|null}|null,
     *     discount_approval?: mixed
     * }  $item
     */
    private function isDiscountLikeNotification(array $item): bool
    {
        if (($item['action_request']['type'] ?? null) === 'discount') {
            return true;
        }
        if (! empty($item['discount_approval'])) {
            return true;
        }
        $title = (string) ($item['title'] ?? '');
        $message = (string) ($item['message'] ?? '');

        return stripos($title, 'discount') !== false || stripos($message, 'discount approval') !== false;
    }
}
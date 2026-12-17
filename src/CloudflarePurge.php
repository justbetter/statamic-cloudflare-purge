<?php

namespace JustBetter\StatamicCloudflarePurge;

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Statamic\Facades\Site as SiteFacade;
use Statamic\Sites\Site;

class CloudflarePurge
{
    protected static bool $locked = false;

    public static function isEnabled(): bool
    {
        return filter_var(config('cloudflare-purge.enabled'), FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * @return array<int, string>
     */
    public static function getInvalidateUrls(?string $zone = null): array
    {
        $files = explode("\n", Storage::disk('local')->get(static::getStoragePath($zone)) ?? '');

        /** @var array<int, string> */
        return array_values(Arr::where($files, fn (string $file): bool => $file !== ''));
    }

    public static function clearInvalidateUrls(?string $zone = null): void
    {
        static::withLock(function () use ($zone): void {
            Storage::disk('local')->delete(static::getStoragePath($zone));

            static::removeZone($zone);
        });
    }

    /**
     * @return array<int, string>
     */
    public static function popInvalidateUrls(?string $zone = null): array
    {
        return static::withLock(function () use ($zone): array {
            $files = static::getInvalidateUrls($zone);

            static::clearInvalidateUrls($zone);

            return $files;
        });
    }

    public static function appendInvalidateUrl(string $url, ?string $zone = null): void
    {
        if (! static::isEnabled()) {
            return;
        }

        $zone ??= static::getZoneByUrl($url);

        if (! $zone) {
            return;
        }

        static::withLock(function () use ($url, $zone): void {
            if (in_array($url, static::getInvalidateUrls($zone), true)) {
                return;
            }

            Storage::disk('local')->append(static::getStoragePath($zone), $url);

            static::appendZone($zone);
        });
    }

    public static function getStoragePath(?string $zone = null): string
    {
        if (! $zone) {
            $zone = static::getCurrentZone();
        }

        return '/.cloudflare-invalidate-urls-'.$zone;
    }

    public static function appendZone(?string $zone = null): void
    {
        if (! static::isEnabled()) {
            return;
        }

        if (! $zone) {
            $zone = static::getCurrentZone();
        }

        if ($zone === null) {
            return;
        }

        static::withLock(function () use ($zone): void {
            if (in_array($zone, static::getZones(), true)) {
                return;
            }

            Storage::disk('local')->append('/.cloudflare-invalidate-zones', $zone);
        });
    }

    public static function removeZone(?string $zone = null): void
    {
        if (! $zone) {
            $zone = static::getCurrentZone();
        }

        if ($zone === null) {
            return;
        }

        static::withLock(function () use ($zone): void {
            $zones = static::getZones();
            $id = array_search($zone, $zones, true);

            if ($id === false) {
                return;
            }

            unset($zones[$id]);

            Storage::disk('local')->put('/.cloudflare-invalidate-zones', implode("\n", $zones));
        });
    }

    /**
     * @return array<int, string>
     */
    public static function getZones(): array
    {
        $zones = explode("\n", Storage::disk('local')->get('/.cloudflare-invalidate-zones') ?? '');

        /** @var array<int, string> */
        return array_values(Arr::where($zones, fn (string $zone): bool => $zone !== ''));
    }

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    protected static function withLock(callable $callback): mixed
    {
        if (static::$locked) {
            return $callback();
        }

        return Cache::lock('cloudflare-purge', 10)->block(5, function () use ($callback): mixed {
            static::$locked = true;

            try {
                return $callback();
            } finally {
                static::$locked = false;
            }
        });
    }

    public static function getZoneByUrl(string $url): ?string
    {
        $zone = config('cloudflare-purge.zone');

        if (! is_array($zone)) {
            return static::getCurrentZone();
        }

        $site = SiteFacade::findByUrl($url);

        if (! $site instanceof Site) {
            return null;
        }

        $handle = $site->handle();

        if (! is_string($handle)) {
            return null;
        }

        $resolved = $zone[$handle] ?? null;

        return is_string($resolved) ? $resolved : null;
    }

    /**
     * @return array<int, string>
     */
    public static function getConfiguredZones(): array
    {
        $zone = config('cloudflare-purge.zone');

        $zones = array_filter(
            is_array($zone) ? $zone : [value($zone)],
            fn (mixed $zone): bool => is_string($zone) && $zone !== ''
        );

        return array_values(array_unique($zones));
    }

    public static function getCurrentZone(): ?string
    {
        $zone = config('cloudflare-purge.zone');

        if (is_array($zone)) {
            $site = SiteFacade::current();

            if (! $site instanceof Site) {
                return null;
            }

            $handle = $site->handle();

            if (! is_string($handle)) {
                return null;
            }

            $resolved = $zone[$handle] ?? null;

            return is_string($resolved) ? $resolved : null;
        }

        $resolved = value($zone);

        return is_string($resolved) ? $resolved : null;
    }
}

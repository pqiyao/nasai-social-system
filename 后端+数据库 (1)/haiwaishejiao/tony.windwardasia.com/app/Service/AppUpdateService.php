<?php

declare(strict_types=1);

namespace App\Service;

use Hyperf\DbConnection\Db;

final class AppUpdateService
{
    private const DEFAULT_CHANNEL = 'official';

    private const LOCALE_FALLBACKS = ['en', 'zh-cn'];

    /**
     * Return the latest published release for the official website.
     * This intentionally does not compare against a client version code.
     */
    public function websiteRelease(array $client, ?int $releaseId = null): ?array
    {
        $release = $releaseId !== null && $releaseId > 0
            ? $this->findPublishedReleaseById($client, $releaseId)
            : $this->findLatestPublishedRelease($client);

        if (!$release || !$this->isSafeHttpsUrl((string) ($release['download_url'] ?? ''))) {
            return null;
        }

        $locale = $this->findLocale((int) $release['id'], (string) ($client['locale'] ?? 'en'));

        return [
            'has_release' => true,
            'release_id' => (int) $release['id'],
            'app_id' => (string) $release['app_id'],
            'package_name' => (string) $release['package_name'],
            'platform' => (string) $release['platform'],
            'channel' => (string) $release['channel'],
            'version_name' => (string) $release['version_name'],
            'version_code' => (int) $release['version_code'],
            'download_strategy' => (string) $release['download_strategy'],
            'download_url' => (string) $release['download_url'],
            'package_size' => (int) $release['package_size'],
            'file_sha256' => (string) $release['file_sha256'],
            'title' => (string) ($locale['title'] ?? ''),
            'release_notes' => $this->normalizeReleaseNotes((string) ($locale['release_notes'] ?? '')),
            'published_at' => (int) ($release['publish_at'] ?? 0),
            'server_time' => time(),
        ];
    }

    public function check(array $client): array
    {
        $currentVersionCode = (int) $client['version_code'];
        $release = $this->findRelease($client, $currentVersionCode);

        if (!$release || !$this->isSafeHttpsUrl((string) ($release['download_url'] ?? ''))) {
            return [
                'has_update' => false,
                'server_time' => time(),
            ];
        }

        $isForced = $this->isForced($release, $currentVersionCode);
        $locale = $this->findLocale((int) $release['id'], (string) $client['locale']);
        $notes = $this->normalizeReleaseNotes((string) ($locale['release_notes'] ?? ''));

        return [
            'has_update' => true,
            'release_id' => (int) $release['id'],
            'target_version_name' => (string) $release['version_name'],
            'target_version_code' => (int) $release['version_code'],
            'min_supported_version_code' => (int) $release['min_supported_version_code'],
            'update_mode' => $isForced ? 'force' : 'optional',
            'title' => (string) ($locale['title'] ?? ''),
            'release_notes' => $notes,
            'download_strategy' => (string) $release['download_strategy'],
            'download_url' => (string) $release['download_url'],
            'can_ignore' => !$isForced && (int) $release['allow_ignore'] === 1,
            'remind_after_seconds' => max(3600, (int) $release['remind_after_hours'] * 3600),
            'policy_revision' => max(1, (int) $release['policy_revision']),
            'package_size' => (int) $release['package_size'],
            'sha256' => (string) $release['file_sha256'],
            'platform' => (string) $release['platform'],
            'channel' => (string) $release['channel'],
            'published_at' => (int) ($release['publish_at'] ?? 0),
            'server_time' => time(),
        ];
    }

    public function isForced(array $release, int $currentVersionCode): bool
    {
        return (string) ($release['update_mode'] ?? '') === 'force'
            || $currentVersionCode < (int) ($release['min_supported_version_code'] ?? 0);
    }

    private function findRelease(array $client, int $currentVersionCode): ?array
    {
        $channels = array_values(array_unique([(string) $client['channel'], self::DEFAULT_CHANNEL]));

        foreach ($channels as $channel) {
            $release = Db::table('app_release')
                ->where('app_id', (string) $client['app_id'])
                ->where('package_name', (string) $client['package_name'])
                ->where('platform', (string) $client['platform'])
                ->where('channel', $channel)
                ->where('status', 'published')
                ->where('version_code', '>', $currentVersionCode)
                ->where(function ($query) {
                    $query->whereNull('publish_at')->orWhere('publish_at', '<=', time());
                })
                ->orderByDesc('version_code')
                ->orderByDesc('id')
                ->first();

            $normalizedRelease = $this->normalizeDatabaseRow($release);
            if ($normalizedRelease) {
                return $normalizedRelease;
            }
        }

        return null;
    }

    private function findLatestPublishedRelease(array $client): ?array
    {
        $channels = array_values(array_unique([(string) $client['channel'], self::DEFAULT_CHANNEL]));

        foreach ($channels as $channel) {
            $release = Db::table('app_release')
                ->where('app_id', (string) $client['app_id'])
                ->where('package_name', (string) $client['package_name'])
                ->where('platform', (string) $client['platform'])
                ->where('channel', $channel)
                ->where('status', 'published')
                ->where(function ($query) {
                    $query->whereNull('publish_at')->orWhere('publish_at', '<=', time());
                })
                ->orderByDesc('version_code')
                ->orderByDesc('id')
                ->first();

            $normalizedRelease = $this->normalizeDatabaseRow($release);
            if ($normalizedRelease) {
                return $normalizedRelease;
            }
        }

        return null;
    }

    private function findPublishedReleaseById(array $client, int $releaseId): ?array
    {
        $release = Db::table('app_release')
            ->where('id', $releaseId)
            ->where('app_id', (string) $client['app_id'])
            ->where('package_name', (string) $client['package_name'])
            ->where('platform', (string) $client['platform'])
            ->where('channel', (string) $client['channel'])
            ->where('status', 'published')
            ->where(function ($query) {
                $query->whereNull('publish_at')->orWhere('publish_at', '<=', time());
            })
            ->first();

        return $this->normalizeDatabaseRow($release);
    }

    private function findLocale(int $releaseId, string $requestedLocale): array
    {
        $rows = Db::table('app_release_locale')
            ->where('release_id', $releaseId)
            ->get();
        $locales = [];

        foreach ($rows as $row) {
            $normalizedRow = $this->normalizeDatabaseRow($row);
            if ($normalizedRow) {
                $locales[strtolower((string) $normalizedRow['locale'])] = $normalizedRow;
            }
        }

        $candidates = array_values(array_unique(array_merge(
            [strtolower($requestedLocale)],
            self::LOCALE_FALLBACKS
        )));

        foreach ($candidates as $candidate) {
            if (isset($locales[$candidate])) {
                return $locales[$candidate];
            }
        }

        return $locales ? reset($locales) : [];
    }

    private function normalizeReleaseNotes(string $notes): array
    {
        $items = preg_split('/\r\n|\r|\n/', $notes) ?: [];
        $items = array_values(array_filter(array_map(static function ($item): string {
            return trim(strip_tags((string) $item));
        }, $items)));

        return array_slice($items, 0, 20);
    }

    private function normalizeDatabaseRow($row): ?array
    {
        if (is_array($row)) {
            return $row;
        }
        if (is_object($row)) {
            return get_object_vars($row);
        }

        return null;
    }

    private function isSafeHttpsUrl(string $url): bool
    {
        if (!filter_var($url, FILTER_VALIDATE_URL)) {
            return false;
        }

        return strtolower((string) parse_url($url, PHP_URL_SCHEME)) === 'https';
    }
}

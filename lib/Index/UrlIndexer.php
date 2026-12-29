<?php

namespace FriendsOfRedaxo\SearchIt\Index;

use FriendsOfRedaxo\SearchIt\Helper\UrlAddon;
use FriendsOfRedaxo\SearchIt\SearchIt;
use rex;
use rex_addon;
use rex_config;
use rex_file;
use rex_path;
use rex_sql;

use function count;

/**
 * Brings the index in line with the URLs of the URL addon: removes deleted URLs, adds new and changed ones.
 *
 * Every URL is fetched from the own website via HTTP. While a run waits for a page it occupies one PHP process and the
 * page needs a second one. Unlimited or parallel runs can therefore occupy all PHP processes and then wait for each
 * other. To prevent this
 *
 * - only one run is active at a time,
 * - an automatic run at the end of a backend request is limited in time and number of URLs, the next backend request
 *   continues,
 * - a run stops as soon as the website does not answer or reports itself unavailable. The next attempt follows after a
 *   waiting time,
 * - there is no run while the maintenance addon blocks the frontend,
 * - URLs that cannot be indexed (e.g. HTTP 404) are skipped until the URL addon writes them again, at the latest they
 *   are tried again with the next change after one day.
 */
final class UrlIndexer
{
    public const DONE = 'done';
    /** Limit reached, the next run continues */
    public const PARTIAL = 'partial';
    /** Another run is active */
    public const BUSY = 'busy';
    /** The maintenance addon blocks the frontend */
    public const MAINTENANCE = 'maintenance';
    /** The website does not answer, next attempt after a waiting time */
    public const UNAVAILABLE = 'unavailable';

    private const CONFIG_KEY = 'update_urls';

    /** Limits of an automatic run */
    private const MAX_SECONDS = 10;
    private const MAX_URLS = 50;

    /** Seconds until the website has to answer */
    private const REQUEST_TIMEOUT = 10;

    /** Seconds until the next attempt if the website does not answer, doubles with every further failure */
    private const RETRY_MIN = 300;
    private const RETRY_MAX = 3600;

    /** A URL that did not answer is skipped after this number of attempts */
    private const MAX_ATTEMPTS = 5;
    private const SKIP_SECONDS = 86400;

    /**
     * Requests an update of the index, it runs at the end of this or one of the next backend requests.
     */
    public static function request(): void
    {
        // a new value with every change: an active run can tell that it does not cover this change
        rex_config::set('search_it', self::CONFIG_KEY, uniqid('', true));
    }

    /**
     * Runs a requested update with limits, for the end of a backend request.
     */
    public static function runRequested(): void
    {
        if (!rex::isBackend() || !rex_config::has('search_it', self::CONFIG_KEY)) {
            return;
        }
        if (self::loadState()['retry_after'] > time()) {
            return;
        }

        $request = rex_config::get('search_it', self::CONFIG_KEY);
        // the run may take a while, other requests should know about the changes of this one
        rex_config::save();

        if (self::run(self::MAX_SECONDS, self::MAX_URLS) !== self::DONE) {
            return;
        }

        // keep the request if URLs were changed again in the meantime
        $current = rex_sql::factory()->getArray('SELECT `value` FROM ' . rex::getTable('config') . ' WHERE `namespace` = ? AND `key` = ?', ['search_it', self::CONFIG_KEY]);
        if (count($current) === 0 || json_decode((string) $current[0]['value'], true) === $request) {
            rex_config::remove('search_it', self::CONFIG_KEY);
            rex_config::save();
        }
    }

    /**
     * Without limits (null) the run covers all URLs, e.g. in a cronjob.
     *
     * @return self::DONE|self::PARTIAL|self::BUSY|self::MAINTENANCE|self::UNAVAILABLE
     */
    public static function run(?int $maxSeconds = null, ?int $maxUrls = null): string
    {
        if (!rex_addon::get('search_it')->getConfig('index_url_addon') || !UrlAddon::isAvailable()) {
            return self::DONE;
        }
        if (self::isMaintenanceActive()) {
            return self::MAINTENANCE;
        }

        // Advisory lock of the database: does not wait, and the database releases it when the process ends for
        // whatever reason. The name is valid for the whole database server, max. 64 characters.
        $lock = 'search_it_urls_' . md5(rex::getDbConfig(1)->name . '|' . rex::getTablePrefix());
        $sql = rex_sql::factory();
        if ((int) $sql->getArray('SELECT GET_LOCK(?, 0) AS locked', [$lock])[0]['locked'] !== 1) {
            return self::BUSY;
        }

        // the response is already sent, a closed connection must not end the run halfway
        $ignoreUserAbort = ignore_user_abort(true);
        try {
            return self::update($maxSeconds, $maxUrls);
        } finally {
            $sql->setQuery('SELECT RELEASE_LOCK(?)', [$lock]);
            ignore_user_abort((bool) $ignoreUserAbort);
        }
    }

    /**
     * @return self::DONE|self::PARTIAL|self::UNAVAILABLE
     */
    private static function update(?int $maxSeconds, ?int $maxUrls): string
    {
        $start = microtime(true);
        $state = self::loadState();
        $failed = $state['failed'];

        $searchIt = new SearchIt();
        $searchIt->setRequestTimeout(self::REQUEST_TIMEOUT);
        $searchIt->unindexDeletedURLs();

        $result = self::DONE;
        $requests = 0;
        $indexed = 0;

        foreach (self::getOutdatedUrls($failed) as $url) {
            if (($maxUrls !== null && $requests >= $maxUrls) || ($maxSeconds !== null && microtime(true) - $start >= $maxSeconds)) {
                $result = self::PARTIAL;
                break;
            }

            $hash = $url['url_hash'];
            $returns = $searchIt->indexURL($hash, (int) $url['article_id'], (int) $url['clang_id'], (int) $url['profile_id'], (int) $url['data_id']);

            if ($returns === [] || in_array(SearchIt::ART_IDNOTFOUND, $returns, true)) {
                // article is offline or missing: nothing was fetched, check again next time
                continue;
            }
            ++$requests;

            if (in_array(SearchIt::URL_GENERATED, $returns, true)) {
                ++$indexed;
                unset($failed[$hash]);
                $state['failures'] = 0;
                // Pages with a date of change in the future would be outdated again right away
                if (strtotime($url['lastmod']) > time()) {
                    $failed[$hash] = ['attempts' => self::MAX_ATTEMPTS, 'time' => time()];
                }
                continue;
            }

            if ($searchIt->isServerUnavailable()) {
                $failed[$hash] = ['attempts' => min(self::MAX_ATTEMPTS, ($failed[$hash]['attempts'] ?? 0) + 1), 'time' => time()];
                ++$state['failures'];
                $state['retry_after'] = time() + min(self::RETRY_MAX, self::RETRY_MIN * 2 ** min(10, $state['failures'] - 1));
                $result = self::UNAVAILABLE;
                break;
            }

            $failed[$hash] = ['attempts' => self::MAX_ATTEMPTS, 'time' => time()];
        }

        if ($indexed > 0) {
            $searchIt->deleteCache();
        }

        $state['failed'] = $failed;
        self::saveState($state);

        return $result;
    }

    /**
     * URLs that are missing in the index or changed since they were indexed, those with few failed attempts first.
     *
     * @param array<string, array{attempts: int, time: int}> $failed
     * @return list<array<string, mixed>>
     */
    private static function getOutdatedUrls(array $failed): array
    {
        $urls = rex_sql::factory()->getArray(
            'SELECT url.url_hash, url.article_id, url.clang_id, url.profile_id, url.data_id, url.lastmod, url.updatedate '
            . 'FROM `' . UrlAddon::getTableName() . '` AS url '
            . 'LEFT JOIN `' . rex::getTable(rex::getTempPrefix() . 'search_it_index') . '` AS search_it ON url.url_hash = search_it.fid '
            . 'WHERE search_it.fid IS NULL OR search_it.lastindexed < url.lastmod '
            . 'GROUP BY url.id ORDER BY search_it.fid IS NOT NULL, url.id',
        );

        $urls = array_filter($urls, static function (array $url) use ($failed): bool {
            $failure = $failed[$url['url_hash']] ?? null;
            return $failure === null
                || $failure['attempts'] < self::MAX_ATTEMPTS
                || (int) strtotime((string) $url['updatedate']) >= $failure['time'];
        });
        usort($urls, static fn (array $a, array $b): int => ($failed[$a['url_hash']]['attempts'] ?? 0) <=> ($failed[$b['url_hash']]['attempts'] ?? 0));

        return $urls;
    }

    /**
     * The website answers with an error page as long as the maintenance addon blocks the frontend.
     */
    public static function isMaintenanceActive(): bool
    {
        $maintenance = rex_addon::get('maintenance');

        return $maintenance->isAvailable() && (bool) $maintenance->getConfig('block_frontend');
    }

    /**
     * @return array{retry_after: int, failures: int, failed: array<string, array{attempts: int, time: int}>}
     */
    private static function loadState(): array
    {
        $state = rex_file::getCache(self::getStateFile());
        $failed = array_filter($state['failed'] ?? [], static fn (array $failure): bool => $failure['time'] > time() - self::SKIP_SECONDS);

        return [
            'retry_after' => (int) ($state['retry_after'] ?? 0),
            'failures' => (int) ($state['failures'] ?? 0),
            'failed' => $failed,
        ];
    }

    /**
     * @param array{retry_after: int, failures: int, failed: array<string, array{attempts: int, time: int}>} $state
     */
    private static function saveState(array $state): void
    {
        rex_file::putCache(self::getStateFile(), $state);
    }

    private static function getStateFile(): string
    {
        return rex_path::addonCache('search_it', 'url_indexer.cache');
    }
}

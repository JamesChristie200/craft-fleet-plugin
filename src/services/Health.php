<?php

namespace statuo\craftfleet\services;

use Craft;
use craft\queue\Queue;
use statuo\craftfleet\Plugin;
use yii\db\Query;
use yii\web\HttpException;

class Health
{
    private const ERRORS = 'craft-fleet:web-errors';
    public const UPDATE_CHECK = 'craft-fleet:last-update-check';

    public static function collect(): array
    {
        $app = Craft::$app;
        $checks = [
            'online' => fn() => $app->getIsLive() && !$app->getIsInMaintenanceMode(),
            'devMode' => fn() => $app->getConfig()->getGeneral()->devMode,
            'allowAdminChanges' => fn() => $app->getConfig()->getGeneral()->allowAdminChanges,
            'pendingMigrations' => fn() => $app->getUpdates()->getAreMigrationsPending(),
            'cacheDriver' => [self::class, 'cacheDriver'],
            'errors24h' => [self::class, 'errorCount'],
            'updateCheckedAt' => function () use ($app) {
                $time = $app->getCache()->get(self::UPDATE_CHECK);
                return is_int($time) ? $time : null;
            },
        ];
        $health = [];
        foreach ($checks as $key => $check) {
            $value = self::optional($check);
            if ($value !== null) {
                $health[$key] = $value;
            }
        }
        $health += self::optional([OperatingSystem::class, 'detect']) ?? [];
        foreach (['database', 'queue', 'images', 'memory'] as $group) {
            $health += self::optional([self::class, $group]) ?? [];
        }
        $sites = self::optional([self::class, 'sites']);
        if (is_array($sites)) {
            $health['siteCount'] = count($sites);
            if ($sites !== []) {
                $health['sites'] = $sites;
            }
        }

        return $health;
    }

    /**
     * Every site, including disabled ones. The count includes them too.
     *
     * @return array<int, array{name: string, enabled: bool}>
     */
    private static function sites(): array
    {
        $rows = [];
        foreach (Craft::$app->getSites()->getAllSites(true) as $site) {
            $name = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $site->getName()) ?? '');
            if ($name === '') {
                $name = trim((string) $site->handle);
            }
            if ($name === '') {
                continue;
            }
            $rows[] = [
                'name' => mb_substr($name, 0, 100),
                'enabled' => $site->getEnabled() === true,
            ];
            if (count($rows) === 50) {
                break;
            }
        }

        return $rows;
    }

    private static function optional(callable $check)
    {
        try {
            return $check();
        } catch (\Throwable $e) {
            // Missing services, custom drivers and restricted DB permissions are not zeroes.
            return null;
        }
    }

    private static function database(): array
    {
        $db = Craft::$app->getDb();
        $version = $db->getSchema()->getServerVersion();
        if ($db->getIsMysql()) {
            $engine = stripos($version, 'mariadb') !== false ? 'MariaDB' : 'MySQL';
            $version = preg_replace('/^5\.5\.5-/', '', $version);
            $sql = 'SELECT SUM(data_length + index_length) FROM information_schema.tables WHERE table_schema = DATABASE()';
        } elseif ($db->getIsPgsql()) {
            $engine = 'PostgreSQL';
            $sql = 'SELECT pg_database_size(current_database())';
        } else {
            return [];
        }

        $result = ['dbEngine' => $engine];
        if (preg_match('/\d+\.\d+(?:\.\d+)?/', $version, $match)) {
            $result['dbVersion'] = $match[0];
        }
        $size = self::optional(function () use ($db, $sql) {
            return $db->createCommand($sql)->queryScalar();
        });
        if (is_numeric($size)) {
            $result['dbSizeBytes'] = (int) $size;
        }
        return $result;
    }

    private static function queue(): array
    {
        $queue = Craft::$app->getQueue();
        if (!$queue instanceof Queue) {
            return [];
        }

        // Aggregate only. Never load job payloads, descriptions or exception text.
        $base = (new Query())->from($queue->tableName)->where(['channel' => $queue->channel ?? 'queue']);
        $now = time();
        $waiting = (clone $base)->andWhere(['fail' => false, 'timeUpdated' => null])
            ->andWhere('[[timePushed]] + [[delay]] <= :now', [':now' => $now])
            ->select(['total' => 'COUNT(*)', 'oldest' => 'MIN([[timePushed]] + [[delay]])'])
            ->one($queue->db);

        $result = [
            'failedJobs' => (int) $base->andWhere(['fail' => true])->count('*', $queue->db),
            'waitingJobs' => (int) $waiting['total'],
        ];
        if (isset($waiting['oldest'])) {
            $result['oldestWaitingSeconds'] = $now - (int) $waiting['oldest'];
        }
        return $result;
    }

    private static function cacheDriver(): string
    {
        $cache = Craft::$app->getCache();
        foreach ([
            'File' => \yii\caching\FileCache::class,
            'Redis' => \yii\redis\Cache::class,
            'Memcached' => \yii\caching\MemCache::class,
            'APCu' => \yii\caching\ApcCache::class,
            'Database' => \yii\caching\DbCache::class,
            'Disabled' => \yii\caching\DummyCache::class,
        ] as $name => $class) {
            if ($cache instanceof $class) {
                return $name;
            }
        }
        return 'Other';
    }

    private static function images(): array
    {
        $images = Craft::$app->getImages();
        if ($images->getIsImagick()) {
            $driver = 'Imagick';
        } elseif ($images->getIsGd()) {
            $driver = 'GD';
        } else {
            return [];
        }
        $result = ['imageDriver' => $driver];
        $version = $driver === 'GD' && defined('GD_VERSION') ? GD_VERSION : phpversion(strtolower($driver));
        if (preg_match('/\d+\.\d+(?:\.\d+)?/', (string) $version, $match)) {
            $result['imageVersion'] = $match[0];
        }
        return $result;
    }

    private static function memory(): array
    {
        return Plugin::getInstance()->get('pageTiming')->memorySummary();
    }

    public static function recordError($event): void
    {
        if ($event->exception instanceof HttpException && $event->exception->statusCode < 500) {
            return;
        }
        // Keep only minute buckets, even if Craft is handling an error in the cache itself.
        self::optional(function () {
            $minute = intdiv(time(), 60);
            $counts = self::recentErrors($minute);
            $counts[$minute] = ($counts[$minute] ?? 0) + 1;
            Craft::$app->getCache()->set(self::ERRORS, $counts, 86400);
        });
    }

    private static function recentErrors(int $minute): array
    {
        $counts = Craft::$app->getCache()->get(self::ERRORS);
        return is_array($counts) ? array_filter($counts, function ($key) use ($minute) {
            return $key > $minute - 1440;
        }, ARRAY_FILTER_USE_KEY) : [];
    }

    private static function errorCount(): ?int
    {
        if (!defined('craft\web\ErrorHandler::EVENT_BEFORE_HANDLE_EXCEPTION')
            || Craft::$app->getCache() instanceof \yii\caching\DummyCache) {
            return null;
        }
        return array_sum(self::recentErrors(intdiv(time(), 60)));
    }
}

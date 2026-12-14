<?php

// From dev/: ddev exec -d /var/www/html/craft-app php /var/www/plugin/tests/HealthReporting.php
use craft\models\Updates as UpdatesModel;
use craft\services\Updates;
use statuo\craftfleet\Plugin;
use statuo\craftfleet\services\Health;
use statuo\craftfleet\services\OperatingSystem;
use statuo\craftfleet\services\PageTiming;
use yii\caching\ArrayCache;
use yii\web\NotFoundHttpException;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require 'bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';
$plugin = Plugin::getInstance();
$builder = $plugin->get('reportBuilder');

function check(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

foreach ([
    ["NAME=\"Debian GNU/Linux\"\nVERSION_ID=\"12\"\nBUILD_ID=private", 'Debian GNU/Linux', '12'],
    ["ID=ubuntu\nVERSION_ID='24.04'", 'Ubuntu', '24.04'],
    ["NAME=\"Rocky Linux\"\nID_LIKE=rhel\nVERSION_ID=9.5", 'Rocky Linux', '9.5'],
    ["NAME='Alpine Linux'\nVERSION_ID=3.21.2", 'Alpine Linux', '3.21.2'],
    ["NAME=Fedora\nVERSION=\"41 (Server Edition)\"", 'Fedora', '41'],
] as [$release, $name, $version]) {
    check(OperatingSystem::fromRelease($release) === ['osName' => $name, 'osVersion' => $version], "Wrong OS for $name");
}
foreach (['', 'NAME=Ubuntu', 'VERSION_ID=12', "NAME=Linux\nVERSION_ID=12-private", "NAME=\${HOSTNAME}\nVERSION_ID=12"] as $invalid) {
    check(OperatingSystem::fromRelease($invalid) === [], 'Unexpected OS metadata');
}

// Use a process-local cache and fixtures; no update API calls or dashboard sends.
$app->set('cache', new ArrayCache());
$cache = $app->getCache();
$updates = new class extends Updates {
    public $fixture = ['cms' => ['status' => 'eligible']];

    public function getUpdates(bool $refresh = false): UpdatesModel
    {
        return $this->cacheUpdates($this->fixture);
    }
};
$app->set('updates', $updates);

// No job payload column: the probe must work with aggregate metadata alone.
$db = $app->getDb();
$db->createCommand('CREATE TEMPORARY TABLE fleet_test_queue (
    channel VARCHAR(24), fail BOOLEAN, [[timePushed]] INT, [[delay]] INT, [[timeUpdated]] INT
)')->execute();
$now = time();
$db->createCommand()->batchInsert('fleet_test_queue', ['channel', 'fail', 'timePushed', 'delay', 'timeUpdated'], [
    ['test', false, $now - 100, 10, null],
    ['test', false, $now - 60, 0, null],
    ['test', true, $now - 110, 0, null],
    ['test', false, $now - 120, 0, $now],
    ['test', false, $now - 130, 3600, null],
    ['other', false, $now - 140, 0, null],
])->execute();
$app->getQueue()->tableName = 'fleet_test_queue';
$app->getQueue()->channel = 'test';

$cache->set(PageTiming::CACHE_KEY, [
    123,
    ['ms' => 100, 'peak' => 900, 'limit' => 1000],
    ['ms' => 140, 'peak' => 200, 'limit' => 500],
    ['ms' => 150, 'peak' => 100, 'limit' => 500],
]);
$minute = intdiv(time(), 60);
$cache->set('craft-fleet:web-errors', [$minute - 1440 => 3, $minute - 10 => 2]);
Health::recordError((object) ['exception' => new NotFoundHttpException()]);
Health::recordError((object) ['exception' => new RuntimeException('private error')]);

$report = $builder->build();
$health = $report['health'];
check($report['pageTiming']['sampleCount'] === 4, 'Old timing samples were lost');
check($health['peakMemoryBytes'] === 200 && $health['memoryLimitBytes'] === 500 && $health['memorySamples'] === 2, 'Mixed memory limits');
check($health['errors24h'] === 3 && strpos(json_encode($report), 'private error') === false, 'Incorrect error aggregate');
check($health['waitingJobs'] === 2 && $health['failedJobs'] === 1, 'Incorrect queue counts');
check($health['oldestWaitingSeconds'] >= 90 && $health['oldestWaitingSeconds'] <= time() - $now + 90, 'Incorrect oldest ready job');
check($health['updateCheckedAt'] >= $now, 'Successful fresh check missing');
check($report['plugins'][0]['status'] === 'upToDate', 'Fresh update data not recognized');
check(array_column($report['plugins'], 'enabled', 'handle')['craft-fleet'] === true, 'Missing plugin state');
check(is_int($health['siteCount']) && $health['siteCount'] >= 1 && count($health['sites']) === $health['siteCount'], 'Site list does not match the count');
check(is_string($health['sites'][0]['name']) && $health['sites'][0]['name'] !== '' && is_bool($health['sites'][0]['enabled']), 'Site name or status missing');

$cache->set(Health::UPDATE_CHECK, $now - 600);
check($builder->build()['health']['updateCheckedAt'] === $now - 600, 'Cache hit reset update time');
$updates->fixture = [];
$cache->set(Health::UPDATE_CHECK, $now - 259200);
$failed = $builder->build();
check($failed['plugins'][0]['status'] === 'unknown', 'Empty update response counted as success');
check($failed['health']['updateCheckedAt'] === $now - 259200, 'Failure erased last success');
echo "Health reporting checks passed.\n";

<?php

// From dev/: ddev exec -d /var/www/html/craft-app php /var/www/plugin/tests/AutomaticReporting.php
use payload\craftfleet\jobs\SendReport;
use payload\craftfleet\Plugin;
use payload\craftfleet\services\CheckIn;
use yii\caching\ArrayCache;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require 'bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';
$plugin = Plugin::getInstance();
$checkIn = $plugin->get('checkIn');

// Exercise Craft's job and service without changing the installed site's schedule or sending data.
$queue = new class extends \craft\queue\Queue {
    public $jobs = [];

    public function push($job): ?string
    {
        $this->jobs[] = $job;
        return (string) count($this->jobs);
    }
};
$app->set('queue', $queue);
$builder = new class {
    public $attempts = 0;

    public function build()
    {
        $this->attempts++;
        throw new RuntimeException('Simulated report failure');
    }
};
$plugin->set('reportBuilder', $builder);

function check(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

foreach ([[true, 86340, 0], [true, 86400, 1], [false, 3540, 0], [false, 3600, 1]] as [$ok, $age, $expected]) {
    $app->set('cache', new ArrayCache());
    $app->getCache()->set(CheckIn::CACHE_KEY, ['ok' => $ok, 'at' => time() - $age]);
    $queue->jobs = [];
    $checkIn->queueIfDue();
    $checkIn->queueIfDue();
    check(count($queue->jobs) === $expected, "Wrong job count after $age seconds");
}

$app->set('cache', new ArrayCache());
$queue->jobs = [];
$checkIn->queueIfDue();
check(count($queue->jobs) === 1 && $queue->jobs[0] instanceof SendReport, 'Missing initial job');
$job = $queue->jobs[0];
$job->execute($queue);
check($checkIn->lastResult()['ok'] === false, 'Failure was not recorded');
$job->execute($queue);
check($builder->attempts === 1, 'Duplicate job did not respect retry delay');
$checkIn->send();
check($builder->attempts === 2, 'Manual reporting did not override delay');
$app->getCache()->set(CheckIn::CACHE_KEY, ['ok' => true, 'at' => time()]);
$job->execute($queue);
check($builder->attempts === 2, 'Worker did not respect a more recent success');
echo "Automatic reporting checks passed.\n";

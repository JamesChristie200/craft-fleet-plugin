<?php

// From dev/: ddev exec -d /var/www/html/craft-app php /var/www/plugin/tests/AutomaticReporting.php
use statuo\craftfleet\jobs\SendReport;
use statuo\craftfleet\Plugin;
use statuo\craftfleet\services\CheckIn;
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

$saved = [];
foreach (['CRAFT_FLEET_TOKEN', 'CRAFT_FLEET_URL'] as $name) {
    $saved[$name] = [
        'server' => array_key_exists($name, $_SERVER) ? $_SERVER[$name] : null,
        'env' => array_key_exists($name, $_ENV) ? $_ENV[$name] : null,
        'getenv' => getenv($name),
    ];
}
$token = 'ping-test-token-value-123456';
$_SERVER['CRAFT_FLEET_TOKEN'] = $token;
$_ENV['CRAFT_FLEET_TOKEN'] = $token;
$_SERVER['CRAFT_FLEET_URL'] = 'https://fleet.example';
$_ENV['CRAFT_FLEET_URL'] = 'https://fleet.example';
putenv('CRAFT_FLEET_TOKEN=' . $token);
putenv('CRAFT_FLEET_URL=https://fleet.example');
try {
    $app->set('cache', new ArrayCache());
    $before = $builder->attempts;
    check($checkIn->acceptPing('not-the-hash') === false, 'A ping with the wrong hash was accepted');
    check($checkIn->acceptPing(str_repeat('ab', 32)) === false, 'A ping with a different hash was accepted');
    check($builder->attempts === $before, 'A rejected ping built a report');
    check($checkIn->lastResult() === null, 'A rejected ping changed the report schedule');
    check(CheckIn::pingUrlFor('http://fleet.example') === '', 'An http site advertised a ping URL');
    $trigger = $app->getConfig()->getGeneral()->actionTrigger;
    check(CheckIn::pingUrlFor('https://fleet.example/uk') === 'https://fleet.example/uk/' . $trigger . '/craft-fleet/ping', 'Site path was dropped from the ping URL');

    $hash = hash('sha256', $token);
    check($checkIn->acceptPing(strtoupper($hash)) === true, 'The token hash was rejected');
    check($builder->attempts === $before + 1, 'An accepted ping did not build a report');
    check($checkIn->acceptPing($hash) === true, 'A repeated ping was rejected');
    check($builder->attempts === $before + 1, 'A repeated ping built another report');
} finally {
    foreach ($saved as $name => $values) {
        if ($values['server'] === null) {
            unset($_SERVER[$name]);
        } else {
            $_SERVER[$name] = $values['server'];
        }
        if ($values['env'] === null) {
            unset($_ENV[$name]);
        } else {
            $_ENV[$name] = $values['env'];
        }
        if ($values['getenv'] === false) {
            putenv($name);
        } else {
            putenv($name . '=' . $values['getenv']);
        }
    }
}
echo "Automatic reporting checks passed.\n";

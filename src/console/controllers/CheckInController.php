<?php

namespace payload\craftfleet\console\controllers;

use craft\console\Controller;
use payload\craftfleet\Plugin;
use yii\console\ExitCode;

class CheckInController extends Controller
{
    /**
     * @var string
     */
    public $defaultAction = 'index';

    /**
     * Send the current report to the dashboard.
     *
     * @return int
     */
    public function actionIndex()
    {
        return $this->send(false);
    }

    /**
     * Check the daily/retry schedule from cron on sites with little traffic.
     */
    public function actionIfDue(): int
    {
        return $this->send(true);
    }

    private function send(bool $onlyIfDue): int
    {
        $result = Plugin::getInstance()->get('checkIn')->send($onlyIfDue);
        $this->stdout($result['message'] . PHP_EOL);

        return !empty($result['ok']) ? ExitCode::OK : ExitCode::UNSPECIFIED_ERROR;
    }
}

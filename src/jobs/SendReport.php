<?php

namespace statuo\craftfleet\jobs;

use craft\queue\BaseJob;
use statuo\craftfleet\Plugin;

class SendReport extends BaseJob
{
    public function execute($queue): void
    {
        // Resolve credentials only at execution time, never in the serialized job.
        $plugin = Plugin::getInstance();
        if ($plugin !== null) {
            $plugin->get('checkIn')->send(true, 'visit');
        }
    }

    protected function defaultDescription(): ?string
    {
        return 'Sending Craft Fleet report';
    }
}

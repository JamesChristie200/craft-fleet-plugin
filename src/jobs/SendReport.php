<?php

namespace payload\craftfleet\jobs;

use craft\queue\BaseJob;
use payload\craftfleet\Plugin;

class SendReport extends BaseJob
{
    public function execute($queue): void
    {
        // Resolve credentials only at execution time, never in the serialized job.
        $plugin = Plugin::getInstance();
        if ($plugin !== null) {
            $plugin->get('checkIn')->send(true);
        }
    }

    protected function defaultDescription(): ?string
    {
        return 'Sending Craft Fleet report';
    }
}

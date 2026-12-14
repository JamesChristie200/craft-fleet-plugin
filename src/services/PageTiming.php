<?php

namespace payload\craftfleet\services;

use Craft;
use craft\base\Component;
use craft\helpers\App;
use yii\base\Application;
use yii\base\Event;

class PageTiming extends Component
{
    const CACHE_KEY = 'craft-fleet:page-times';
    const MAX_SAMPLES = 20;

    public function register()
    {
        Event::on(Application::class, Application::EVENT_AFTER_REQUEST, function () {
            try {
                $this->record();
            } catch (\Throwable $e) {
                // Optional sampling must never interrupt the response.
            }
        });
    }

    public function record()
    {
        $request = Craft::$app->getRequest();
        if (!method_exists($request, 'getIsSiteRequest') || !$request->getIsSiteRequest()) {
            return;
        }

        if (!isset($_SERVER['REQUEST_TIME_FLOAT'])) {
            return;
        }

        $started = (float) $_SERVER['REQUEST_TIME_FLOAT'];
        $ms = (microtime(true) - $started) * 1000;
        if (!is_finite($ms) || $ms < 0 || $ms > 120000) {
            return;
        }

        $samples = Craft::$app->getCache()->get(self::CACHE_KEY);
        if (!is_array($samples)) {
            $samples = [];
        }

        $sample = ['ms' => (int) round($ms)];
        if (function_exists('memory_get_peak_usage') && function_exists('ini_get') && method_exists(App::class, 'phpConfigValueInBytes')) {
            $sample['peak'] = memory_get_peak_usage(true);
            $sample['limit'] = (int) App::phpConfigValueInBytes('memory_limit');
        }
        $samples[] = $sample;
        if (count($samples) > self::MAX_SAMPLES) {
            $samples = array_slice($samples, -self::MAX_SAMPLES);
        }

        Craft::$app->getCache()->set(self::CACHE_KEY, array_values($samples), 86400 * 30);
    }

    public function memorySummary(): array
    {
        $samples = Craft::$app->getCache()->get(self::CACHE_KEY);
        $peaks = [];
        foreach (is_array($samples) ? $samples : [] as $sample) {
            if (isset($sample['peak'], $sample['limit'])) {
                $limit = $sample['limit'];
                $peaks[$limit][] = $sample['peak'];
            }
        }

        // Compare only requests with the latest web limit, never a worker's limit.
        if (isset($limit)) {
            return [
                'memoryLimitBytes' => $limit,
                'peakMemoryBytes' => max($peaks[$limit]),
                'memorySamples' => count($peaks[$limit]),
            ];
        }
        return ['memorySamples' => 0];
    }

    /**
     * @return array{sampleCount:int,medianMs:int,maxMs:int}
     */
    public function summary()
    {
        $samples = Craft::$app->getCache()->get(self::CACHE_KEY);
        if (!is_array($samples) || $samples === []) {
            return [
                'sampleCount' => 0,
                'medianMs' => 0,
                'maxMs' => 0,
            ];
        }

        $clean = [];
        foreach ($samples as $sample) {
            // Existing cache entries contain only the duration.
            $sample = is_array($sample) ? ($sample['ms'] ?? null) : $sample;
            if (is_int($sample) || (is_string($sample) && ctype_digit($sample))) {
                $clean[] = (int) $sample;
            }
        }

        if ($clean === []) {
            return [
                'sampleCount' => 0,
                'medianMs' => 0,
                'maxMs' => 0,
            ];
        }

        $sorted = $clean;
        sort($sorted, SORT_NUMERIC);
        $count = count($sorted);
        $middle = (int) floor(($count - 1) / 2);

        return [
            'sampleCount' => $count,
            'medianMs' => $sorted[$middle],
            'maxMs' => $sorted[$count - 1],
        ];
    }
}

<?php

namespace payload\craftfleet\services;

use Craft;
use craft\base\Component;
use payload\craftfleet\jobs\SendReport;
use payload\craftfleet\Plugin;

class CheckIn extends Component
{
    const CACHE_KEY = 'craft-fleet:last-result';
    private const QUEUED_KEY = 'craft-fleet:queued';
    private const SEND_LOCK = 'craft-fleet:send';
    private const DAILY_INTERVAL = 86400;
    private const RETRY_INTERVAL = 3600;

    /**
     * @param string $url
     * @return bool
     */
    public static function isAllowedUrl($url)
    {
        if (!is_string($url) || $url === '') {
            return false;
        }

        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return false;
        }

        if (strtolower((string) $parts['scheme']) !== 'https') {
            return false;
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        return true;
    }

    /**
     * @return array{ok:bool,message:string,at:int}|null
     */
    public function lastResult()
    {
        $cached = Craft::$app->getCache()->get(self::CACHE_KEY);

        return is_array($cached) ? $cached : null;
    }

    private function isDue(): bool
    {
        $last = $this->lastResult();
        if ($last === null) {
            return true;
        }

        $interval = $last['ok'] ? self::DAILY_INTERVAL : self::RETRY_INTERVAL;

        return time() >= $last['at'] + $interval;
    }

    private function configured(): bool
    {
        return self::isAllowedUrl(Plugin::dashboardUrl()) && Plugin::token() !== '';
    }

    public function queueIfDue(): void
    {
        try {
            if (!$this->configured() || !$this->isDue()) {
                return;
            }

            // Suppress repeat pushes while waiting for a worker. Expire even if the job is lost.
            if (Craft::$app->getCache()->add(self::QUEUED_KEY, true, self::RETRY_INTERVAL)) {
                Craft::$app->getQueue()->push(new SendReport());
            }
        } catch (\Throwable $e) {
            // Reporting must never break a page request or expose configuration in logs.
            Craft::warning('Could not queue the Craft Fleet report.', __METHOD__);
        }
    }

    /**
     * @return array{ok:bool,message:string}
     */
    public function send(bool $onlyIfDue = false)
    {
        $mutex = Craft::$app->getMutex();
        if (!$mutex->acquire(self::SEND_LOCK, 0)) {
            return ['ok' => false, 'message' => 'A report is already being sent.'];
        }

        try {
            // A manual send or another worker may have finished since this job was queued.
            if ($onlyIfDue && (!$this->configured() || !$this->isDue())) {
                return ['ok' => true, 'message' => 'No report due.'];
            }

            return $this->sendReport();
        } catch (\Throwable $e) {
            return $this->finish(false, 'The report could not be built or sent.');
        } finally {
            $mutex->release(self::SEND_LOCK);
        }
    }

    private function sendReport(): array
    {
        $url = Plugin::dashboardUrl();
        $token = Plugin::token();

        if (!self::isAllowedUrl($url)) {
            return $this->finish(false, 'CRAFT_FLEET_URL must be an https:// address.');
        }

        if ($token === '') {
            return $this->finish(false, 'CRAFT_FLEET_TOKEN is not set.');
        }

        $report = Plugin::getInstance()->get('reportBuilder')->build();
        $body = json_encode($report);
        if (!is_string($body)) {
            return $this->finish(false, 'The report could not be encoded.');
        }

        $endpoint = rtrim($url, '/') . '/ingest';
        $header = "Content-Type: application/json\r\n"
            . "Accept: application/json\r\n"
            . 'Authorization: Bearer ' . $token . "\r\n"
            . 'Content-Length: ' . strlen($body) . "\r\n";

        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => $header,
                'content' => $body,
                'timeout' => 15,
                'ignore_errors' => true,
                'follow_location' => 0,
                'max_redirects' => 0,
            ],
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
            ],
        ]);

        $response = @file_get_contents($endpoint, false, $context);
        $status = $this->responseStatus(isset($http_response_header) ? $http_response_header : []);

        if ($response === false || $status === 0) {
            return $this->finish(false, 'The dashboard could not be reached.');
        }

        if ($status === 401) {
            return $this->finish(false, 'The dashboard rejected the token.');
        }

        if ($status < 200 || $status >= 300) {
            return $this->finish(false, 'The dashboard returned HTTP ' . $status . '.');
        }

        return $this->finish(true, 'Report sent.');
    }

    /**
     * @param string[] $headers
     * @return int
     */
    private function responseStatus(array $headers)
    {
        foreach ($headers as $header) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', (string) $header, $matches)) {
                return (int) $matches[1];
            }
        }

        return 0;
    }

    /**
     * @param bool $ok
     * @param string $message
     * @return array{ok:bool,message:string}
     */
    private function finish($ok, $message)
    {
        Craft::$app->getCache()->set(self::CACHE_KEY, [
            'ok' => $ok,
            'message' => $message,
            'at' => time(),
        ], 86400 * 14);

        Craft::info($ok ? 'Craft Fleet check-in succeeded.' : 'Craft Fleet check-in failed: ' . $message, __METHOD__);

        return [
            'ok' => $ok,
            'message' => $message,
        ];
    }
}

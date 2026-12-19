<?php

namespace statuo\craftfleet\services;

use Craft;
use craft\base\Component;
use statuo\craftfleet\jobs\SendReport;
use statuo\craftfleet\Plugin;

class CheckIn extends Component
{
    const CACHE_KEY = 'craft-fleet:last-result';
    private const QUEUED_KEY = 'craft-fleet:queued';
    private const SEND_LOCK = 'craft-fleet:send';
    private const PING_LOCK = 'craft-fleet:ping';
    private const DAILY_INTERVAL = 86400;
    private const RETRY_INTERVAL = 3600;
    private const PING_INTERVAL = 3600;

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

    /**
     * Action URL the dashboard can POST to. Empty unless the primary site URL
     * is https on port 443. A site path is kept so the action stays on that install.
     *
     * @param string $baseUrl
     * @return string
     */
    public static function pingUrlFor($baseUrl)
    {
        if (!is_string($baseUrl) || !self::isAllowedUrl($baseUrl)) {
            return '';
        }

        $parts = parse_url($baseUrl);
        if (!is_array($parts) || empty($parts['host']) || strtolower((string) $parts['scheme']) !== 'https') {
            return '';
        }
        if (isset($parts['port']) && (int) $parts['port'] !== 443) {
            return '';
        }
        if (isset($parts['query']) || isset($parts['fragment']) || isset($parts['user']) || isset($parts['pass'])) {
            return '';
        }

        $trigger = Craft::$app->getConfig()->getGeneral()->actionTrigger;
        if (!is_string($trigger) || !preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $trigger)) {
            return '';
        }

        $path = isset($parts['path']) ? rtrim((string) $parts['path'], '/') : '';
        if ($path === '/') {
            $path = '';
        }
        if ($path !== '' && !self::isSafePath($path)) {
            return '';
        }

        return 'https://' . strtolower((string) $parts['host']) . $path . '/' . $trigger . '/craft-fleet/ping';
    }

    /**
     * Send a report when the header is the SHA-256 hash of the pairing token.
     * A miss does not touch the report schedule. Another accepted ping in the
     * same hour does not build a report.
     *
     * @param mixed $presented
     * @return bool
     */
    public function acceptPing($presented)
    {
        if (!$this->hashMatches($presented) || !$this->configured()) {
            return false;
        }

        if (!Craft::$app->getCache()->add(self::PING_LOCK, true, self::PING_INTERVAL)) {
            return true;
        }

        try {
            $this->send(false, 'ping');
        } catch (\Throwable $e) {
            Craft::warning('Could not send the Craft Fleet report.', __METHOD__);
        }

        return true;
    }

    /**
     * @param mixed $presented
     * @return bool
     */
    private function hashMatches($presented)
    {
        $token = Plugin::token();
        if ($token === '' || !is_string($presented)) {
            return false;
        }

        $given = strtolower(trim($presented));
        if (!preg_match('/\A[a-f0-9]{64}\z/', $given)) {
            return false;
        }

        return hash_equals(hash('sha256', $token), $given);
    }

    /**
     * @param string $path
     * @return bool
     */
    private static function isSafePath($path)
    {
        if (strpos($path, '\\') !== false || strpos($path, '%') !== false || $path === '' || $path[0] !== '/') {
            return false;
        }

        foreach (explode('/', substr($path, 1)) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return false;
            }
            if (!preg_match('/\A[A-Za-z0-9._~-]{1,80}\z/', $segment)) {
                return false;
            }
        }

        return true;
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
     * Page views and control-panel visits use "visit". The dashboard's daily
     * ping uses "ping". A manual send leaves the source blank.
     *
     * @param string $trigger
     * @return array{ok:bool,message:string}
     */
    public function send(bool $onlyIfDue = false, string $trigger = '')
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

            return $this->sendReport($trigger);
        } catch (\Throwable $e) {
            return $this->finish(false, 'The report could not be built or sent.');
        } finally {
            $mutex->release(self::SEND_LOCK);
        }
    }

    /**
     * @param string $trigger
     * @return array{ok:bool,message:string}
     */
    private function sendReport(string $trigger): array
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
        if ($trigger === 'visit' || $trigger === 'ping') {
            $report['trigger'] = $trigger;
        }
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

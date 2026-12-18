<?php

namespace statuo\craftfleet\services;

use Craft;
use craft\base\Component;
use statuo\craftfleet\Plugin;

class ReportBuilder extends Component
{
    /**
     * Installed versions are always included. Update status is "unknown" when
     * Craft's cached update check has nothing to report.
     *
     * @return array
     */
    public function build()
    {
        $updates = $this->cachedUpdates();
        $updatesKnown = $updates !== null;
        $expiries = $this->licenseExpiries();

        $plugins = [];
        $plugins[] = $this->craftRow($updates, $updatesKnown, $expiries);

        $info = Craft::$app->getPlugins()->getAllPluginInfo();
        foreach ($info as $handle => $pluginInfo) {
            if (!is_array($pluginInfo) || empty($pluginInfo['isInstalled'])) {
                continue;
            }
            $plugins[] = $this->pluginRow((string) $handle, $pluginInfo, $updates, $updatesKnown, $expiries);
        }

        $report = [
            'name' => $this->clip($this->siteName(), 200),
            'url' => $this->publicUrl(),
            'environment' => $this->clip((string) Craft::$app->env, 40),
            'craftVersion' => (string) Craft::$app->getVersion(),
            'craftEdition' => $this->editionName(),
            'phpVersion' => PHP_VERSION,
            'plugins' => $plugins,
            'pageTiming' => Plugin::getInstance()->get('pageTiming')->summary(),
            'health' => Health::collect(),
        ];

        $disk = $this->disk();
        if ($disk !== null) {
            $report['disk'] = $disk;
        }

        $pingUrl = CheckIn::pingUrlFor($report['url']);
        if ($pingUrl !== '') {
            $report['pingUrl'] = $pingUrl;
        }

        return $report;
    }

    /**
     * @return \craft\models\Updates|null
     */
    private function cachedUpdates()
    {
        try {
            $service = Craft::$app->getUpdates();
            $cached = $service->getIsUpdateInfoCached();
            $updates = $service->getUpdates(false);
            if (!isset($updates->cms)) {
                return null;
            }

            // Craft wraps failed checks in a normal-looking model but caches an empty array.
            $cache = Craft::$app->getCache();
            $raw = $cache->get($service->cacheKey ?? 'updates');
            if (!is_array($raw) || empty($raw['cms'])) {
                return null;
            }
            if (!$cached) {
                $cache->set(Health::UPDATE_CHECK, time(), 90 * 86400);
            } elseif (($last = $cache->get(Health::UPDATE_CHECK)) && $last < time() - 86400) {
                // A different request refreshed Craft's 24-hour cache; its exact time is unknown.
                $cache->delete(Health::UPDATE_CHECK);
            }
        } catch (\Throwable $e) {
            return null;
        }

        return $updates;
    }

    /**
     * @param \craft\models\Updates|null $updates
     * @return array
     */
    private function craftRow($updates, $updatesKnown, array $expiries)
    {
        $update = ($updatesKnown && isset($updates->cms)) ? $updates->cms : null;
        $row = [
            'name' => 'Craft CMS',
            'handle' => 'craftcms/cms',
            'version' => (string) Craft::$app->getVersion(),
            'latestVersion' => $this->latestVersion($update),
            'status' => $this->updateStatus($update, $updatesKnown, (string) Craft::$app->getVersion()),
            'abandoned' => false,
            'licenseStatus' => $this->craftLicenseStatus($update),
        ];
        if (isset($expiries['craftcms/cms'])) {
            $row['licenseExpiresOn'] = $expiries['craftcms/cms'];
        }

        return $row;
    }

    /**
     * @param string $handle
     * @param array $pluginInfo
     * @param \craft\models\Updates|null $updates
     * @return array
     */
    private function pluginRow($handle, array $pluginInfo, $updates, $updatesKnown, array $expiries)
    {
        $update = null;
        if ($updatesKnown && isset($updates->plugins[$handle])) {
            $update = $updates->plugins[$handle];
        }

        $version = isset($pluginInfo['version']) ? (string) $pluginInfo['version'] : '';
        $row = [
            'name' => $this->clip(isset($pluginInfo['name']) ? (string) $pluginInfo['name'] : $handle, 200),
            'handle' => $this->clip($handle, 120),
            'enabled' => isset($pluginInfo['isEnabled']) ? (bool) $pluginInfo['isEnabled'] : null,
            'version' => $this->clip($version, 40),
            'latestVersion' => $this->latestVersion($update),
            'status' => $this->updateStatus($update, $updatesKnown, $version),
            'abandoned' => is_object($update) && !empty($update->abandoned),
            'licenseStatus' => $this->pluginLicenseStatus($handle, $pluginInfo, $update),
        ];
        if (isset($expiries[$handle])) {
            $row['licenseExpiresOn'] = $expiries[$handle];
        }

        return $row;
    }

    /**
     * @param object|null $update
     * @return string
     */
    private function latestVersion($update)
    {
        if (!is_object($update) || !method_exists($update, 'getLatest')) {
            return '';
        }

        $release = $update->getLatest();
        if (is_object($release) && isset($release->version)) {
            return $this->clip((string) $release->version, 40);
        }

        return '';
    }

    /**
     * @param object|null $update
     * @return string
     */
    private function updateStatus($update, $updatesKnown, $installed)
    {
        if (!$updatesKnown || !is_object($update)) {
            return 'unknown';
        }

        $critical = method_exists($update, 'getHasCritical') && $update->getHasCritical();
        if ($critical) {
            return 'critical';
        }

        if (!empty($update->abandoned)) {
            return 'abandoned';
        }

        $latest = $this->latestVersion($update);
        if ($latest !== '' && $installed !== '' && version_compare($latest, $installed, '>')) {
            return 'updateAvailable';
        }

        $status = $this->asString(isset($update->status) ? $update->status : '');
        if ($status === 'eligible' || $status === 'expired') {
            $releases = isset($update->releases) && is_array($update->releases) ? $update->releases : [];
            if (count($releases) > 0 && $latest !== '' && $latest !== $installed) {
                return 'updateAvailable';
            }
        }

        return 'upToDate';
    }

    /**
     * @param object|null $update
     * @return string
     */
    private function craftLicenseStatus($update)
    {
        if (is_object($update) && $this->asString(isset($update->status) ? $update->status : '') === 'expired') {
            return 'renewal';
        }

        $cached = Craft::$app->getCache()->get('licenseInfo');
        $status = '';
        if (is_array($cached) && isset($cached['craft']) && is_array($cached['craft'])) {
            $status = $this->asString(isset($cached['craft']['status']) ? $cached['craft']['status'] : '');
        }

        return $this->foldLicense($status, [], false);
    }

    /**
     * @param string $handle
     * @param array $pluginInfo
     * @param object|null $update
     * @return string
     */
    private function pluginLicenseStatus($handle, array $pluginInfo, $update)
    {
        $issues = $this->licenseIssues($handle);
        $status = $this->asString(isset($pluginInfo['licenseKeyStatus']) ? $pluginInfo['licenseKeyStatus'] : '');
        $trial = !empty($pluginInfo['isTrial']) || $status === 'trial';
        $expired = is_object($update) && $this->asString(isset($update->status) ? $update->status : '') === 'expired';

        if ($expired) {
            $issues[] = 'expired';
        }

        return $this->foldLicense($status, $issues, $trial);
    }

    /**
     * @param string $handle
     * @return string[]
     */
    private function licenseIssues($handle)
    {
        $plugins = Craft::$app->getPlugins();
        if (!method_exists($plugins, 'getLicenseIssues')) {
            return [];
        }

        try {
            $raw = $plugins->getLicenseIssues($handle);
        } catch (\Throwable $e) {
            return [];
        }

        if (!is_array($raw)) {
            return [];
        }

        $issues = [];
        foreach ($raw as $issue) {
            $value = $this->asString($issue);
            if ($value !== '') {
                $issues[] = $value;
            }
        }

        return $issues;
    }

    /**
     * @param string $status
     * @param string[] $issues
     * @return string
     */
    private function foldLicense($status, array $issues, $trial)
    {
        $unlicensed = ['required', 'invalid', 'mismatched', 'wrong_edition'];
        foreach ($issues as $issue) {
            if (in_array($issue, $unlicensed, true) || in_array($status, ['invalid', 'mismatched'], true)) {
                return 'unlicensed';
            }
        }
        if (in_array($status, ['invalid', 'mismatched'], true)) {
            return 'unlicensed';
        }

        foreach ($issues as $issue) {
            if ($issue === 'astray' || $issue === 'expired') {
                return 'renewal';
            }
        }

        if (in_array('no_trials', $issues, true)) {
            return 'unlicensed';
        }

        if ($trial || $status === 'trial' || in_array('trial', $issues, true)) {
            return 'trial';
        }

        if ($status === 'valid') {
            return 'valid';
        }

        return 'unknown';
    }

    /**
     * Calendar dates only. License keys in the API response are never returned.
     *
     * @return array<string, string>
     */
    private function licenseExpiries()
    {
        try {
            $info = Craft::$app->getApi()->getLicenseInfo(['plugins']);
        } catch (\Throwable $e) {
            return [];
        }
        if (!is_array($info)) {
            return [];
        }

        $dates = [];
        $craft = $this->dateOnly(isset($info['expiresOn']) ? $info['expiresOn'] : null);
        if ($craft !== null) {
            $dates['craftcms/cms'] = $craft;
        }

        $licenses = isset($info['pluginLicenses']) && is_array($info['pluginLicenses']) ? $info['pluginLicenses'] : [];
        foreach ($licenses as $license) {
            if (!is_array($license)) {
                continue;
            }
            $handle = '';
            if (isset($license['plugin']['handle'])) {
                $handle = (string) $license['plugin']['handle'];
            } elseif (isset($license['pluginHandle'])) {
                $handle = (string) $license['pluginHandle'];
            }
            $date = $this->dateOnly(isset($license['expiresOn']) ? $license['expiresOn'] : null);
            if ($handle === '' || $date === null || !$this->matchesInstalledLicense($handle, $license)) {
                continue;
            }
            $dates[$handle] = $date;
        }

        return $dates;
    }

    /**
     * @param string $handle
     * @param array $license
     * @return bool
     */
    private function matchesInstalledLicense($handle, array $license)
    {
        $plugins = Craft::$app->getPlugins();
        try {
            $installed = $plugins->getPluginLicenseKey($handle);
        } catch (\Throwable $e) {
            $installed = null;
        }
        if (!is_string($installed) || $installed === '') {
            return true;
        }

        $reported = isset($license['key']) ? (string) $license['key'] : '';
        if ($reported === '') {
            return false;
        }
        if (method_exists($plugins, 'normalizePluginLicenseKey')) {
            $installed = (string) $plugins->normalizePluginLicenseKey($installed);
            $reported = (string) $plugins->normalizePluginLicenseKey($reported);
        }

        return $installed === $reported;
    }

    /**
     * @param mixed $value
     * @return string|null
     */
    private function dateOnly($value)
    {
        if (!is_string($value) || !preg_match('/\A(\d{4})-(\d{2})-(\d{2})/', $value, $match)) {
            return null;
        }
        if (!checkdate((int) $match[2], (int) $match[3], (int) $match[1])) {
            return null;
        }

        return $match[1] . '-' . $match[2] . '-' . $match[3];
    }

    /**
     * @return array|null
     */
    private function disk()
    {
        if (!function_exists('disk_free_space') || !function_exists('disk_total_space')) {
            return null;
        }

        $path = Craft::getAlias('@storage');
        if (!is_string($path) || $path === '') {
            return null;
        }

        $free = @disk_free_space($path);
        $total = @disk_total_space($path);
        if ($free === false || $total === false || $total <= 0) {
            return null;
        }

        $used = max(0, $total - $free);

        return [
            'freeBytes' => (int) $free,
            'totalBytes' => (int) $total,
            'percentUsed' => (int) round(($used / $total) * 100),
        ];
    }

    /**
     * @return string
     */
    private function siteName()
    {
        $site = Craft::$app->getSites()->getPrimarySite();
        if ($site && isset($site->name)) {
            return (string) $site->name;
        }

        return '';
    }

    /**
     * @return string
     */
    private function publicUrl()
    {
        $site = Craft::$app->getSites()->getPrimarySite();
        if (!$site || !method_exists($site, 'getBaseUrl')) {
            return '';
        }

        $url = (string) $site->getBaseUrl();
        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return '';
        }

        $scheme = strtolower((string) $parts['scheme']);
        if ($scheme !== 'http' && $scheme !== 'https') {
            return '';
        }

        return $this->clip($url, 300);
    }

    /**
     * @return string
     */
    private function editionName()
    {
        $app = Craft::$app;
        if (method_exists($app, 'getEditionName')) {
            return $this->clip((string) $app->getEditionName(), 40);
        }

        $edition = isset($app->edition) ? $app->edition : null;
        $value = $this->asString($edition);

        return $this->clip($value, 40);
    }

    /**
     * Reads a Craft 3 string or a Craft 5 enum without using PHP 8 syntax.
     *
     * @param object|string|int|float|null $value
     * @return string
     */
    private function asString($value)
    {
        if (is_string($value) || is_numeric($value)) {
            return (string) $value;
        }

        if (is_object($value)) {
            if (isset($value->value) && (is_string($value->value) || is_numeric($value->value))) {
                return (string) $value->value;
            }
            if (method_exists($value, '__toString')) {
                return (string) $value;
            }
        }

        return '';
    }

    /**
     * @param string $value
     * @param int $length
     * @return string
     */
    private function clip($value, $length)
    {
        if (function_exists('mb_substr')) {
            return mb_substr($value, 0, $length);
        }

        return substr($value, 0, $length);
    }
}

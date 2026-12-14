<?php

namespace payload\craftfleet\services;

final class OperatingSystem
{
    public static function detect(): array
    {
        if (PHP_OS_FAMILY === 'Darwin') {
            $plist = @file_get_contents('/System/Library/CoreServices/SystemVersion.plist', false, null, 0, 8192);
            if ($plist && preg_match('~<key>ProductVersion</key>\s*<string>([\d.]+)</string>~', $plist, $match)) {
                return self::fields('macOS', $match[1]);
            }
            return [];
        }

        if (in_array(PHP_OS_FAMILY, ['Windows', 'BSD', 'Solaris'], true)) {
            // Request only the release, never the hostname or full build string.
            $name = PHP_OS_FAMILY === 'Windows' ? 'Windows NT' : PHP_OS;
            if (function_exists('php_uname') && preg_match('/^\d+(?:\.\d+)*/', php_uname('r'), $match)) {
                return self::fields($name, $match[0]);
            }
            return [];
        }

        // Containers expose their own distribution. A kernel release is not a distro version.
        $path = @file_exists('/etc/os-release') ? '/etc/os-release' : '/usr/lib/os-release';
        $release = @file_get_contents($path, false, null, 0, 8192);
        return $release === false ? [] : self::fromRelease($release);
    }

    public static function fromRelease(string $release): array
    {
        // Read literal fields only; don't evaluate shell syntax or expand variables.
        $values = [];
        foreach (explode("\n", $release) as $line) {
            if (preg_match('/^(NAME|ID|VERSION_ID|VERSION)=(["\']?)([^"\']+)\2$/D', trim($line), $match)) {
                $values[$match[1]] = $match[3];
            }
        }

        $name = $values['NAME'] ?? ucfirst($values['ID'] ?? '');
        $version = $values['VERSION_ID'] ?? '';
        if ($version === '' && preg_match('/^(\d+(?:\.\d+)*)(?:\s|$)/', $values['VERSION'] ?? '', $match)) {
            $version = $match[1];
        }
        return self::fields($name, $version);
    }

    private static function fields(string $name, string $version): array
    {
        if (!preg_match('~^[A-Za-z0-9][A-Za-z0-9 ._+()/-]{0,63}$~D', $name)
            || !preg_match('/^\d{1,8}(?:\.\d{1,8}){0,3}$/D', $version)) {
            return [];
        }
        return ['osName' => $name, 'osVersion' => $version];
    }
}

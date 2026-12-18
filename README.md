# Craft Fleet

Outbound reporter for Craft 3.7, 4, and 5. The site sends its Craft version, installed plugins, and update status to a dashboard you run. Once a site has reported, the dashboard can ask it to send again. That request must carry the SHA-256 hash of the pairing token. Any other request does nothing.

The report is an allowlist. It does not include license keys, renewal links, prices, environment variables, database credentials, control-panel users, plugin settings, server paths, or page URLs.

## Install

In the Craft project's `composer.json`, add this to the `repositories` list:

```json
{
  "type": "vcs",
  "url": "https://github.com/JamesChristie200/craft-fleet-plugin.git"
}
```

There is no Packagist release yet, so Composer has to read that GitHub repository. If the repository is private, give Composer a GitHub token that can read it before requiring the package.

```bash
composer require statuo/craft-fleet:^1.0
php craft plugin/install craft-fleet
```

Releases are **git tags** on this repository (`1.0.0`, `1.0.1`, …). Prefer `^1.0` over `1.0.x-dev` so `composer update` / Craft’s updater can resolve new tags. After a new tag is pushed, sites run `composer update statuo/craft-fleet`.

Set these in the server environment, not in project config:

```bash
CRAFT_FLEET_URL=https://craftfleet.ddev.site
CRAFT_FLEET_TOKEN=the-token-shown-once-when-you-pair-the-environment
```

The URL must be HTTPS. `http://` is refused, including localhost.

## Check-in

Reporting starts automatically when both environment variables are configured. The first successful page visit to Craft (site or control panel) queues a report. After a successful send, the next report is due in 24 hours. After a failed send, the next retry is due in one hour. The first eligible visit after each deadline queues the job. The schedule is stored in Craft's cache, so clearing it can trigger an earlier report.

The dashboard's daily ping is a separate trigger. It POSTs to the site's Craft action URL with the token hash in a header. The plugin sends the usual report only when that hash matches, and at most once an hour. A wrong hash, a GET request, or a site that has not set both environment variables does not change the page-view schedule. Page visits keep working whether or not the ping is used.

Craft’s queue must be running, either automatically or via a worker. Fully cached pages that bypass Craft cannot schedule jobs. For quiet sites or a predictable retry window, optionally run this command every five minutes from cron in the Craft project directory. It sends only when due, even if there is no web traffic:

```bash
php craft craft-fleet/check-in/if-due
```

To send immediately, use **Send report now** in the plugin settings or run the command below. Manual sends reset the same schedule.

```bash
php craft craft-fleet/check-in
```

The command uses Craft’s normal update check, which can contact Craft’s update service on a cache miss. It never forces a refresh. An empty or failed check leaves update status unknown. The plugin records a successful check time only when it observes a fresh result. Reading cached data does not advance the timestamp.

The dashboard treats a check-in older than 48 hours as stopped reporting.

## Health snapshot

Each report includes available system and maintenance status, dev mode, administrative changes, pending Craft/plugin migrations, site count, plugin enabled states, cache and image drivers, image extension version, and database engine, version and size. Database size is an estimate for the current database, including any shared tables. The standard Craft database queue reports failed jobs, ready jobs and the age of the oldest ready job, excluding scheduled and reserved work. No job contents are read.

The report includes the operating system name and numeric release visible to PHP (e.g. `Debian GNU/Linux 12` or `Ubuntu 24.04`). Linux uses `/etc/os-release` or `/usr/lib/os-release`; macOS uses its product version, and Windows NT, BSD and Solaris use the system release. Missing, unreadable or invalid information is omitted. In containers this describes the container, not the host. No hostname or full build string is sent.

The last 20 front-end requests contribute page timings and peak PHP memory, without URLs. Only requests with the latest sampled web memory limit contribute to the memory peak. Console and control-panel requests do not contribute. Web errors are a best-effort rolling 24-hour count of unhandled exceptions, excluding HTTP responses below 500. No logs, error messages or traces are collected. Clearing Craft’s cache resets these measurements.

Unavailable measurements are omitted. These are check-in snapshots, not uptime probes. A stalled queue or offline site may not be able to send a report; the independent cron command above can help.

## Local site

The dashboard runs at https://craftfleet.ddev.site. A Craft 5 app for trying the plugin lives in `dev/`, which git ignores, at https://craftfleet-site.ddev.site. GitHub receives this plugin only. Inside that app, `craftfleet.ddev.site` is pointed at the host gateway so the check-in reaches the dashboard instead of the Craft container itself.

```bash
cd dev
ddev start
ddev exec php craft-app/craft craft-fleet/check-in/if-due
ddev exec -d /var/www/html/craft-app php /var/www/plugin/tests/AutomaticReporting.php
ddev exec -d /var/www/html/craft-app php /var/www/plugin/tests/HealthReporting.php
```

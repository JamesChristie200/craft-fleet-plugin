# Changelog

All notable changes to this project are documented here.

The format is based on [Keep a Changelog](https://keepachangelog.com/).  
Version numbers follow [Semantic Versioning](https://semver.org/) and are published as **git tags** (e.g. `1.0.0`). Composer reads those tags from the VCS repository — do not put a `version` field in `composer.json`.

## [1.1.0] - 2026-12-19

### Added

- Reports from a page view or control-panel visit are marked `visit`, and reports from the dashboard ping are marked `ping`, so the two check-ins can be shown separately.

## [1.0.2] - 2026-12-18

### Changed

- Agent docs: require publishing versions via CLI git tags (not the GitHub Releases UI).

## [1.0.1] - 2026-12-18

### Changed

- Clarified package description (dashboard never connects back to the site).

## [1.0.0] - 2026-12-18

### Added

- Initial semver release for VCS installs (`composer require statuo/craft-fleet:^1.0`).
- Outbound Craft/plugin reporting, health snapshot, page timing, dashboard ping, and CP/console check-in.

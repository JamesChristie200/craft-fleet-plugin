# Agent notes — Craft Fleet

- **Versioning is mandatory.** Read and follow `.cursor/rules/versioning.mdc` on every change.
- Publish versions with **CLI git tags only** (`git tag -a …` then `git push origin HEAD` and `git push origin <tag>`). Do not use the GitHub Releases website as the primary path.
- Document each release in `CHANGELOG.md`.
- Sites should require `"statuo/craft-fleet": "^1.0"` via the VCS repository entry in their `composer.json`.
- After a tag is on the remote, consumers run `composer update statuo/craft-fleet` and should see a real version (e.g. `1.0.2`), not `dev-master`.

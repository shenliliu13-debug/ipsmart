# IPIPD source versioning

This repository contains the IPIPD service module, its IDCsmart administration
add-on, dedicated validation tools and IPIPD documentation.

## Branches

- `develop` receives routine source updates after the file and secret checks.
- `main` is updated only after the user confirms that testing passed.
- Source updates do not create tags, release archives or GitHub Releases.

## Publishing

Create a version tag, a release ZIP and a GitHub Release only when the user
explicitly requests a new release. The installed update client reads the latest
GitHub Release, so pushing to `develop` does not trigger a production upgrade.

## Safety rules

- Never force push or rewrite remote history.
- Do not delete remote files as part of a routine synchronization.
- Do not commit IDCsmart core code, other plugins, vendor packages, database
  configuration, credentials, logs, caches or local release archives.
- Inspect `git status`, the complete file list and secret scan results before
  every commit.

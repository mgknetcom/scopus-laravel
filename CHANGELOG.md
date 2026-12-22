# Changelog

All notable changes to this package are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the package uses
[Semantic Versioning](https://semver.org/).

## [2.0.0] - 2026-12-22

### Fixed

- Discovery no longer aborts on databases that enforce `VARCHAR` lengths
  (MySQL, PostgreSQL) when Scopus returns a title, source title, conference or
  publisher longer than its column: such values are cut to the column width.
- A profile whose owner model was deleted can be synchronized again. The owner
  is now validated only when it is set or changed, not on every save.
- `scopus:prune` no longer deletes imported or ignored suggestions. Deleting
  one let the next discovery offer the same work again as pending; only matched
  and failed suggestions expire now.
- When the host matcher recognises a work that an administrator already
  imported or ignored, discovery refreshes its metadata but keeps the decision
  and the linked model instead of overwriting them with a new match.
- Rate-limiter releases and `429` responses no longer use up a job's attempts.
  Jobs retry for `SCOPUS_RETRY_FOR_MINUTES` (default 360) and fail after three
  thrown errors.
- Errors that a retry cannot fix (rejected credentials, a missing record, a
  missing API key) now fail the job at once instead of spending quota on
  retries.
- Overlapping jobs for the same profile wait 60 seconds before running again
  instead of being released straight back onto the queue.
- `WorkDiscovered` for an automatically imported work now carries the
  suggestion's final status.
- Reopening a failed suggestion in Filament clears its stored error message.
- Author lists keep the first author in surname-first form even when Scopus
  returns a malformed first entry.
- Profile jobs can be deserialized by Laravel 12 workers on PHP 8.3.
- A year nested in an array no longer raises an "Array to string conversion"
  warning, and years are only taken from standalone four-digit numbers.

### Added

- `429` responses without `Retry-After` honour Elsevier's `X-RateLimit-Reset`
  header.
- DOIs given as `doi:10.…` are normalised like resolver URLs.
- Scopus author IDs are trimmed before they are saved.
- `scopus:profiles:sync` and `scopus:works:discover` fail with a clear message
  when the selected profile does not exist.
- `composer check`, `composer format` and `composer test:coverage` scripts.
- CI on Laravel 12 and 13 across PHP 8.3 to 8.6, including a lowest-dependency
  run and a Composer security audit; Dependabot for actions and dependencies.
- Architecture tests and broad regression coverage, including real queue workers.

### Changed

- Both queue jobs share a `ScopusProfileJob` base class; the public job
  classes, constructors and `profileId` property are unchanged. The `$tries`
  property is replaced by `retryUntil()` and `$maxExceptions`.

## [1.0.0] - 2026-09-08

- Initial open-source release.

[2.0.0]: https://github.com/mgknetcom/scopus-laravel/compare/v1.0.0...v2.0.0
[1.0.0]: https://github.com/mgknetcom/scopus-laravel/releases/tag/v1.0.0

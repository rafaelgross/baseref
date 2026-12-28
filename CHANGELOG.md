# Changelog

All notable changes to BaseRef. Versions follow [semantic versioning](https://semver.org/).

## [Unreleased]

### Changed
- Citation texts point to the article published in SoftwareX: [10.1016/j.softx.2026.103375](https://doi.org/10.1016/j.softx.2026.103375).

## [1.1.1] - 2026-12-27

Corrections after 1.1.0. Upgrading is recommended: this version closes access-control and script-injection flaws.
Installations created before 1.1.1 must run `sql/add_protocol_and_history.sql` once.

### Security
- Project access is checked on every write endpoint.
- Imported fields and user-provided names are escaped in every screen.
- The session cookie has the Secure flag when the site is served over HTTPS.

### Added
- Full review record export and vote history (each decision and each change, with date and reviewer).
- Pilot review data in `pilot_data/`.
- `CITATION.cff` and this changelog.

### Changed
- Title duplicate detection is much faster on large projects and finds the same pairs as the full comparison.
- Duplicate records are kept and marked; they can no longer be permanently deleted.

### Fixed
- Fresh installation: `sql/install.sql` now matches the code.
- Resetting duplicates and several export problems.
- LaTeX accents in imported names and titles.
- RIS files: a conference name in the `CP` field is no longer stored as the issue number.
- A value longer than its database column no longer makes the whole file fail to import.

## [1.1.0] - 2026-10-16

- Multi-reviewer screening with Cohen's kappa; full-text agreement is calculated on the assessed reports.
- Data extraction (PICO) and quality / risk-of-bias assessment.
- OpenAlex enrichment, optional AI screening suggestions and CSV import.
- Bibliometrics filtered by database, with XLSX export and text in Portuguese, English and Spanish.
- Fonts and JavaScript libraries served locally; Docker setup, installation guide and automated tests.

## [1.0.0] - 2026-07-02

- First stable release, archived on Zenodo: [10.5281/zenodo.21119457](https://doi.org/10.5281/zenodo.21119457).

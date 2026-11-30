# Changelog of the uaiblaine fork

Changes the fork carries over upstream (learnweb/moodle-mod_scheduler). Upstream's own release
notes are in `CHANGES.md`.

## Unreleased

- Moodle 5.3 only: `$plugin->requires = 2026100500`, `$plugin->supported = [503, 503]`. The version
  number keeps upstream's dates.
- CI: the MAH reusable workflow (`uaiblaine/moodle-workflows`), one job for `MOODLE_503_STABLE`,
  replaces upstream's learnweb workflow.
- Licence files `LICENSE` and `COPYING.txt`, `.gitattributes` export rules, `phpcs.xml`.
- `tests/marketplace_readiness_test.php`, and a README that names every table, capability and
  setting.

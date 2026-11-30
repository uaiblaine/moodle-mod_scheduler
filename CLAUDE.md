# Claude instructions for `mod_scheduler`

Fleet-wide standards live in `~/dev/CLAUDE.md`; this file keeps only what is true for this plugin.

Plugin context: the Scheduler activity module, a **fork of learnweb/moodle-mod_scheduler**.
Teachers publish time slots, students book them, teachers record attendance, a grade and notes.
Own tables `scheduler`, `scheduler_slots`, `scheduler_appointment`; course groups are created per
slot or booking (`classes/course_group_helper.php`). Supports Moodle **5.3 only**
(`$plugin->requires = 2026100500`, `$plugin->supported = [503, 503]`). Mounted on m503, m503b and the
mini cluster at `mod/scheduler`.

## Fork rules

- Branches: `MOODLE_503_STABLE` is the default branch and where work lands; `main` is a
  fast-forward mirror of `upstream/main` and never carries fork commits. Remotes: `origin` =
  uaiblaine, `upstream` = learnweb.
- **Version numbers keep upstream's scheme** (`YYYYMMDDXX` of the day, not the fleet `20261005XX`
  namespace; owner, 2026-11-30): a fork bump takes the day's date above upstream's last number, so
  an upstream merge never lands below an applied savepoint. On a `version.php` conflict keep the
  higher number and the fork's `requires`/`supported`.
- Sync: `git merge upstream/main` on a `sync/upstream-<date>` branch; keep the fork's
  `.github/workflows/ci.yml`, `requires` and `supported`. Upstream's learnweb workflow
  (`moodle-plugin-ci.yml`, `config.json`) is deleted in the fork: a sync that brings it back gets
  it deleted again.
- Fork changes go to `CHANGELOG.md`; upstream's `CHANGES.md` is left to upstream.
- `lang/en` keeps upstream's order (not sorted) and there is no `lang/pt_br` in git: sorting or
  adding packs would conflict with every upstream string change; the Portuguese strings come from
  AMOS.

## Agent orchestration budget (fleet rule, repeated here on purpose)

Section 6 of `~/dev/CLAUDE.md` is the authority. Every subagent gets the model and effort of its
role from its `fleet-*` agent definition, never the session model: `fleet-sweeper` (haiku,
mechanical), `fleet-checker` (haiku, checklists), `fleet-reader` (sonnet, readers),
`fleet-verifier` (sonnet high, refuters), `fleet-fixer` (sonnet, scoped implementation),
`fleet-implementer` (opus high, open design), `fleet-synthesist` (opus high, consolidation). No
long command inside a subagent: `mdl ci --matrix`, `mdl mutate` and Behat run from the main
session in a background command. Workflows only on the user's opt-in, under 10 agents.

## Commands

```sh
mdl ci moodle-mod_scheduler --branch MOODLE_503_STABLE   # one leg
mdl phpunit m503 mod_scheduler
mdl behat m503 @mod_scheduler
mdl grunt m503 mod/scheduler                              # after an amd/src edit
```

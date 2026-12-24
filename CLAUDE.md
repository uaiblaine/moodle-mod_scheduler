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

## Decisions the code relies on

- "No grade" is `null` in `scheduler_appointment.grade`; -1 is only the value of the select's option.
- A teacher-side write decides on rows read again inside `booking::with_lock()`: the slot form throws
  `slot_changed_exception` before its first write, and the screens show the form again.
- The visibility of a generated course group follows the slot's (`course_group_helper::group_visibility()`):
  anonymous is `GROUPS_VISIBILITY_OWN`, so core turns off its participation. Core's `groups_is_member()`
  answers for the current user, so memberships of these groups are read from the table.
- `slot::save()` writes only the appointments and events that changed: a new field of an appointment or an
  event needs no flag, but a side effect of saving an unchanged one no longer runs. Booking and cancelling do not
  save the slot at all: they write their own appointment, its student's event and the teacher's.
- Lists that print grades to a teacher ask `rules::can_view_grade()`, and leave the cell empty when it refuses.

## Agent orchestration budget (fleet rule, repeated here on purpose)

Section 6 of `~/dev/CLAUDE.md` (`moodle-dev/CLAUDE.fleet.md`) is the authority and says why.
This short copy reaches sessions that do not load that file: cloud sessions and checkouts
outside `~/dev`. Every subagent gets the model and effort of its role from its agent
definition, and none runs on the session model.

| Role | model | effort | agent |
|---|---|---|---|
| Mechanical sweeps, greps, renames, counts, log reading | `haiku` | `medium` | `fleet-sweeper` |
| Checklists against evidence (handoff counts, spec lines against a sweep log, lang lockstep) | `haiku` | `high` | `fleet-checker` |
| Readers, measurers, graders | `sonnet` | `medium` | `fleet-reader` |
| Refuters and verifiers of a blocking finding | `sonnet` | `high` | `fleet-verifier` |
| Well-scoped implementation (established cause, settled design, written recipe) | `sonnet` | `medium` | `fleet-fixer` |
| Non-trivial implementation (open design, several files, long tasks) | `opus` | `medium`, `high` for tier 3 | `fleet-implementer` |
| Consolidators, critics, estimators, ADR and documentation drafters | `opus` | `medium` | `fleet-synthesist` |

- Launch the `Agent` tool with `subagent_type: "fleet-*"`; the definition carries the role's
  model and effort (`mdl claude-setup` installs them). Where they are not installed, pass
  `model` and `effort`. Aliases only; never `fable`; raise an implementer to `high` for a tier-3
  change (SQL, upgrade steps, privacy, web services, authentication, capabilities, file serving),
  to `xhigh` only for a long-horizon task whose prompt says why; never `xhigh`/`max` on Sonnet or
  Haiku.
- No long command inside a subagent: `mdl ci --matrix`, `mdl mutate` and Behat run from the
  main session in a background Bash command; a subagent runs the fast gate its prompt names and
  reports the command with its counts.
- Workflows only on the user's opt-in, every `agent()` with `agentType: 'fleet-*'`, under 10
  agents. Advisor off by default.
- Check once, in proportion: the tests of what you changed once, the tier's gate once on the
  final head, no benchmark or re-run of a passing test unless asked. Checks a rule requires
  (refusal tests, mutation sweep) stay, and a tier-3 change or a bug that is hard to reproduce
  gets as much checking as it needs.
- Do what was asked; list other work worth doing at the end and leave it alone. The same defect
  at a sibling is part of the fix.
- Think independently: another agent's finding or objection is a claim to check against the
  source, not an order, and only the owner authorises a commit, a push or a merge.

## Commands

```sh
mdl ci moodle-mod_scheduler --branch MOODLE_503_STABLE   # one leg
mdl phpunit m503 mod_scheduler
mdl behat m503 @mod_scheduler
mdl grunt m503 mod/scheduler                              # after an amd/src edit
```

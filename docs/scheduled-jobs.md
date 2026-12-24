# Scheduled jobs (2026-12)

`gc_logic_check` and `gc_daily_summary` run inside REDCap's own cron, one project after the other. No project is open at that
moment, so the code that awards a card must not use functions that need one:

- The check for an earlier reward reads events from `new Project($pid)`. `REDCap::isLongitudinal()` and `REDCap::getEventNames()`
  stop with an error when no project is open.
- The subject and text of the notification email are filled in with the study project's number, so `[field]` and `[record-name]`
  work.
- Log entries go to the study project's Logging page.
- A project that fails is logged and skipped. The other projects still run.
- Projects without a gift card library or without rewards are skipped.

## Tests

Run through REDCap's `JobRunner` on local REDCap 17.6.7 with made-up projects: a project with one event and one with two events,
two records with the same address, placeholders in the email, a second run (nothing is awarded twice) and the daily summary.

# Upgrading from 3.4.0 to 3.5.0

Turn on version 3.5.0 in Control Center > External Modules > Manage. No project setting has to be changed.

## What changes for recipients

- The link in the reward email opens a page with a "Claim reward" button. The code is shown, and the card is marked as claimed,
  when the button is pressed. Before, opening the link was enough.
- A recipient can email the code only to the address on their project record.
- Links in emails sent before the upgrade keep working.

## What changes for study teams

- `Email Address where reward was sent` and `url` in the Gift Card Library are filled in when a card is reserved. For cards issued
  earlier, see [backfill-tool.md](backfill-tool.md).
- When the same record is saved several times at once, one card is awarded.
- Scripts and positioning are removed from the custom header of the reward page. Text formatting and pictures stay.
- The Batch Processing page shows record values as plain text, and works for rewards whose title has dots or quotes.

## What changes for administrators

- `src/DailySummary` and `src/ProcessCron` can no longer be opened by address. The two scheduled jobs run inside REDCap's own
  cron. If something at your institution calls one of these addresses, remove it.
- The module's log now also gets entries from the reward page, which is used without login (`enable-no-auth-logging`).
- Control Center has a new page, "Gift Cards: Backfill Reward Email Address", for administrators only.

## After the upgrade

1. In a test project, award a card to yourself, open the link, press "Claim reward" and send yourself a copy.
2. The next day, check in Control Center > Cron Jobs that `gc_logic_check` and `gc_daily_summary` completed.

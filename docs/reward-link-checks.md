# Checks on the reward link (2026-12)

`src/DisplayReward.php` opens from the link in the reward email.

- `reward_token` must be letters and digits only, as `createRewardHash()` makes it, and `pid` a project number.
- The project must have a gift card library (`gcr-pid`).
- The card that is found must carry exactly this token and this project number.

Otherwise the page says "Problem locating your reward", and nothing is changed.

Tested with fake projects in local REDCap 17.6.7: a valid link shows its card and marks it claimed, the card can be sent by email
(1280 and 390 px), and links with a wrong, missing or malformed token, or a token of another project, show the message and leave all
cards as they were.

## Claim page

- Opening the link does not claim the card, because mail scanners open links too. The recipient presses "Claim reward".
- Both POSTs (claim and send) carry `redcap_csrf_token`. That is the only name the framework accepts for its own check, also on pages
  without login. `csrf_token` is this page's own token.
- The codes can be sent only to the address on the project record, at most 3 times in 5 minutes, and that address is stored in the
  library field `reward_email_addr`.
- The reward header keeps text formatting and pictures from the rich text editor. Scripts, event handlers and positioning are removed.
- Values and Smart Variables (`[record-name]`) in the header and subject are filled in as plain text.

Tests: `e2e/claim-page.js` with `verify plain claimed` (see `e2e-testing.md`).

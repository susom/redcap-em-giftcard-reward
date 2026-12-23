# Checks on the reward link (2026-12)

`src/DisplayReward.php` opens from the link in the reward email.

- `reward_token` must be letters and digits only, as `createRewardHash()` makes it, and `pid` a project number.
- The project must have a gift card library (`gcr-pid`).
- The card that is found must carry exactly this token and this project number.

Otherwise the page says "Problem locating your reward", and nothing is changed.

Tested with fake projects in local REDCap 17.6.7: a valid link shows its card and marks it claimed, the card can be sent by email
(1280 and 390 px), and links with a wrong, missing or malformed token, or a token of another project, show the message and leave all
cards as they were.

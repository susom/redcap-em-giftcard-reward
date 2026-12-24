# One card per person when saves overlap (2026-12)

The save hook reads the reward id field first and then waits for the lock on the gift card library. When the same record was
saved several times at the same moment, every request had already seen an empty field, so each one reserved a card.

`RewardInstance::processReward()` now takes the lock first and then checks two things again:

1. Does this record already hold a card for this reward? If so, nothing is reserved and no email is sent.
2. Did another record with the same email address already get this reward? This check was there before, but ran outside the lock.

The lock is always released, also when nothing is awarded.

## Tests

Local REDCap 17.6.7, made-up projects: four saves of one record at the same moment gave four cards before and give one now.
Two ordinary saves in a row, two records with the same address, and the scheduled jobs still award one card each.

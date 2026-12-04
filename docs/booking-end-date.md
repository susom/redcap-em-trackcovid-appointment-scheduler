# Latest bookable date (`booking-end-date`)

An optional per-instance setting that puts a hard stop on a visit. It was added for RSSD-29293, where a study's first
visit (CV1) had to stop being bookable after enrollment closed on 2027-02-28. Before this, a CV1 with no baseline
could only be booked up to Dec 31 of the current year, with no way to extend it or cap it at a fixed date.

## Behaviour

Setting: *Configure Appointment Scheduler Instance* → "Latest bookable date for this visit (YYYY-MM-DD)".
It's a text field with `date_ymd` validation. The cut-off includes the whole day (up to 23:59:59).

| Visit state | Blank (default) | Set to D |
| --- | --- | --- |
| Baseline visit (offset 0) with no baseline and no offset date (for example a new participant's CV1) | now to Dec 31 of the current year | now to D. **Replaces** the Dec 31 cap, so it can reach into next year |
| Follow-up visit (offset > 0) with no baseline yet | its usual window (empty when the start lands past Dec 31) | the same, cut at D. It never opens the visit early |
| Baseline or offset date known | start to start + `window-size` | the same window, cut at D if it runs past D |
| Today is after D | n/a | the row shows "Booking for this visit closed on MM/DD/YYYY." instead of **Schedule** (Skip still shows for staff) |
| `src/book.php` receives a slot after D | n/a | refused with "This visit can only be booked through MM/DD/YYYY." (HTTP 404 + JSON error, same as other booking errors) |
| `src/book.php` receives any booking after D has passed | n/a | refused with "Booking for this visit closed on MM/DD/YYYY.", whatever the slot date, so the closed row can't be bypassed by a crafted POST (PR #3 review) |

An unparseable value is ignored, which means no limit, and logged with `emError`.

Things to know when setting it:

- **Keep `window-size` large enough to reach D.** Visits with an offset date get start to start + window, cut at D.
  A small window can end before D (for example 50 days from Jan 4 is Feb 23).
- **`hours-lock` still applies.** Slots within the lock period of now are hidden, so the last bookable day comes
  earlier. Local PID 233 has a 280-hour lock on CV1: from about 280 hours before D (Feb 16-17 for D = 2/28), nothing
  up to D can be booked. The row still reads "Schedule between ... and D", but the list is empty.
- **No staff exception.** After D nobody can book or reschedule that visit, including coordinators on the manager
  view.

The server-side check matters because before this change `book.php` didn't check the window at all. A crafted POST
could book any slot (reproduced: a CV1 reservation was saved on a 03/09/2027 slot that the list never offered).

## Changes to existing behaviour (setting blank)

`getStartEndWindow()` also had a broken year-end block, which is now removed:

```php
if ($start > $end) {   // string compare; then strtotime() of an int => false => window ends at start => empty
```

That block always produced an empty window whenever `start` landed past Dec 31. Visits with an offset (6/12/18/24
months) and no baseline therefore stayed closed until the baseline was booked. The new code keeps that on purpose:
the end is Dec 31 23:59:59 of the current year, and a start past it means an empty window.

A regression run compared the old and new function at 5 fixed dates, 3 baselines, 5 offsets, 3 `elig_child` values
and cancelled or not: 450 combinations. Only 2 differ, both on **Dec 31 itself**. The CV1 window used to be empty that
day (end was Dec 31 00:00) and now runs to 23:59:59. Slots on Dec 31 are therefore bookable now.

Other small changes:

- `getStartEndWindow()` takes an optional `$now` argument (for tests) and is now public.
- `$add` is initialised, so PHP no longer warns about an undefined variable.

## Tests

```bash
# window arithmetic at fixed dates (pure computation, no data)
docker exec redcap_2023_1_web php /var/www/html/modules-local/trackcovid_shared_scheduler_v9.9.9/tests/window_test.php

# E2E on local PID 233 (participant page, desktop + phone)
F=/var/www/html/modules-local/trackcovid_shared_scheduler_v9.9.9/e2e/fixtures/seed_cv1_window.php
docker exec redcap_2023_1_web php $F seed                 # 7 test slots 2027-01-12 .. 2027-03-09
docker exec redcap_2023_1_web php $F end-date-on          # CV1 booking-end-date = 2027-02-28 (optional date arg)
node e2e/cv1-window.js run                                # BOOK=1 books via UI; TAMPER=<slot id> posts directly
docker exec redcap_2023_1_web php $F end-date-off && docker exec redcap_2023_1_web php $F clean
```

Results on 2026-12-04. The two booking rows were rerun on the final code. The other rows ran before the last change,
which only affects follow-up instances that have an end date set; the CV1 path they cover is unchanged.

| Scenario | Result |
| --- | --- |
| Setting blank, new CV1 | window to 2026-12-31, last slot 12/18. Unchanged |
| End date 2/28, new CV1 (no offset date) | window to 2027-02-28. Jan/Feb slots and the 02/28 15:00 slot offered, nothing after |
| End date 2/28 + offset date + 90-day window | window cut to 2027-02-28 |
| Direct POST for the 03/09 slot | refused (404, message above); nothing saved |
| Booking 02/28 15:00 (the edge) | accepted |
| Participant books 01/12 through the UI | saved; confirmation message shown |
| End date in the past (2026-12-01) | "Booking for this visit closed on 12/01/2026." |

Follow-up for the PR #3 review, rerun on the final code. The fixture adds a 2026-11-30 slot, and the end date is set
to 2026-12-01, which has already passed:

| Scenario | Before the fix | After |
| --- | --- | --- |
| Closed; crafted POST for the 11/30 slot (on/before D) | **saved** (200) | refused (404, "Booking for this visit closed on 12/01/2026."); nothing saved |
| Closed; crafted POST for a 01/12/2027 slot | n/a | refused; nothing saved |

The open-window scenarios were rerun on the same code: the 03/09 POST is refused, while the 02/28 edge booking and
the 01/12 UI booking save. With the setting blank the window still ends 12/31.

Not addressed here (existing behaviour): `book.php` doesn't reject slots in the past when no end date is set.

No JS errors in any run. `window_test.php`: 18/18 checks pass (14 window cases, 4 end-date parsing checks).

**Not tested:** the EM configuration dialog itself (no local admin login for Playwright). The framework does read
the setting from `config.json` as `type=text validation=date_ymd`.

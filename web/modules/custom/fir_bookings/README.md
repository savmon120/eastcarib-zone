# FIR Bookings

ATC station bookings for Drupal 10.2+ and 11, synchronised with the VATSIM ATC
Bookings API. Ported from the WordPress plugin
[VATCAR FIR Station Booking](https://github.com/savmon120/curacao-controller-bookings-plugin)
1.4.4 by Sav Monzac. GPL-3.0, like the original (see LICENSE.txt).

## Install

1. Copy this folder to `web/modules/custom/fir_bookings`.
2. Run `drush en fir_bookings`.
3. Enter the VATSIM API key at `/admin/atc-bookings/settings`, or in `settings.php`:
   `$settings['fir_bookings_api_key'] = '...';`. It is never part of exported configuration.
4. On the same page, check the FIRs and stations. Only Curaçao is set up by
   default. To add Piarco, add `PIA|Piarco` to the subdivisions and stations such
   as `TTPP_TWR|PIA`.
5. Permissions: *Book ATC stations* is granted to the `controller` role if that
   role exists. Give *Administer ATC bookings* to your staff role.
6. **Run cron every 15 minutes.** Compliance is only recorded within 30 minutes
   of a booking starting. Drupal's default of 3 hours misses most bookings.

## How controllers are identified

The CID comes from the user field `field_vatsim_cid`, or from the username if
that is a CID. Names come from `field_vatsim_first_name` and
`field_vatsim_last_name`. All three can be changed under *Advanced*. The CID
decides who owns a booking, so only user administrators can edit that field.
Code that sets it, such as an SSO login, is not affected.

Division, subdivision and rating are looked up at VATSIM for every booking.

## Where things went

| WordPress | Drupal |
|---|---|
| `[vatcar_atc_booking]` | `/book-a-slot` |
| `[vatcar_atc_schedule]` | `/controller-schedule` |
| `[vatcar_my_bookings]` | `/my-bookings` |
| My ATC Bookings widget | *My ATC Bookings* block |
| ATC Bookings admin menu | `/admin/atc-bookings` |
| `manage_options` | *Administer ATC bookings* |
| `controller` role check | *Book ATC stations* |
| FIR detected from the hostname | FIR subdivisions setting |
| `VATCAR_VATSIM_API_CID` | *Service account CID* setting |
| Debug mode and diagnostic URL | *Test connection* button and the Drupal log |

## Differences from the plugin

- Editing works: the plugin counted a booking as overlapping itself.
- Controllers can edit their own bookings until the minimum notice before the start. The notice (default 2 hours, minimum 15 minutes), the minimum booking length (default 1 hour) and an optional maximum days ahead are set under Booking rules on the settings page.
- Several FIRs can share a site. Controllers must belong to the station's FIR.
- An account without a CID cannot book. The plugin fell back to the user ID.
- Solo certifications need at least one position. With none, the plugin allowed
  every position.
- Finished bookings without compliance records show *Unknown*, not *No show*.
- VATSIM is polled at most once a minute, not on every page view.
- Each booking counts once in the compliance history and statistics. Cron checks
  every booking about every 15 minutes while it runs, and once it has ended
  records one outcome from those checks: *No show* if the controller was online
  for less than the minimum share of the booking (default 50%, under Compliance
  on the settings page), otherwise *Early*, *On time* or *Late* depending on when
  they logged in. The plugin recorded a no-show at the first offline check, even
  if the controller logged in later. Bookings cancelled before they end do not
  count.

Kept as in the plugin: bookings deleted directly at VATSIM stay in the local
schedule.

Not ported: the coordination panel (disabled in the plugin), staff booking for
someone else (always refused by the plugin), and the `vatcar_from` link parameter.
Existing WordPress data is not migrated.

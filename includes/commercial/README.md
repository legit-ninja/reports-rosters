# Commercial control screens

These screens and downloads are part of the Reports and Rosters admin. Their user-visible English strings are wrapped with the plugin text domain `intersoccer-reports-rosters`. Admin screens stay in English, so the catalogs have no French or German translations for these strings.

None of these outputs is shown to a customer or coach outside wp-admin. There is no shortcode, public download, email, or front-end page for this code.

Coaches can open Final Reports inside wp-admin because that page uses the `read` capability. That page is still an admin screen, so its seasonal preset buttons stay in English.

| Screen or output | Admin-only | Who can reach it | Strings |
|---|---|---|---|
| Seasonal preset buttons on Booking Report | Yes | Users with `intersoccer_use_booking_reports` (administrators and shop managers), inside wp-admin | Wrapped with the plugin text domain. Stay in English. No FR/DE translations. |
| Seasonal preset buttons on Final Reports | Yes | Logged-in users with `read`, including coaches, inside wp-admin | Wrapped with the plugin text domain. Stay in English. No FR/DE translations. Admin screens stay English even when a coach can open Final Reports. |
| Camp occupancy screen | Yes | Users with `intersoccer_use_booking_reports`, inside wp-admin | Wrapped with the plugin text domain. Stay in English. No FR/DE translations. |
| Occupancy alerts | Yes | Same as the camp occupancy screen | Wrapped with the plugin text domain. Stay in English. No FR/DE translations. |
| Schedule import and alert settings | Yes | Same as the camp occupancy screen | Wrapped with the plugin text domain. Stay in English. No FR/DE translations. |
| Occupancy Excel export | Yes | Same as the camp occupancy screen, from that admin page | Column headers and sheet title are wrapped for consistency. Stay in English. No FR/DE translations. |
| Anonymized weekly CSV/JSON export | Yes | Same as the camp occupancy screen, from that admin page | Download buttons and refusal messages are wrapped and stay in English. Column headers are stable English machine keys for external analysis and are not translated. |

The anonymized export column headers are the keys returned by `AnonymizedWeeklyExport::allowed_keys()`: `year`, `week_start`, `week_end`, `season`, `activity_type`, `region`, `venue`, `age_group`, `booking_count`, `capacity`, `occupancy_pct`, `remaining_seats`, `gross_revenue`, `discount_total`, `net_revenue`, `coupon_redemptions`, and `alert_level`.

## Anonymized export column rules

Every output cell is checked before a CSV or JSON body is built. Surrounding whitespace is ignored. Text comparison ignores case. If any value fails its rule, the whole export is refused: no file is written, and the admin message may name the column but never the refused value. The earlier email, phone, unexpected-date, and identifier checks still run.

Known text values are read from:

- WooCommerce attribute terms, names and slugs: `pa_age-group`, `pa_intersoccer-venues`, `pa_canton-region`, and `pa_city`
- The camp schedule table: `camp_name` (exported as `season`), `venue`, and `region`
- The schedule rows used to build the current export
- Fixed lists in the plugin for `activity_type` and `alert_level`

Roster `age_group` values are not copied onto the allowlist. A free-text name in that field must match a term or a documented age-group pattern.

| Column | Rule | Blank |
|---|---|---|
| `year` | Four-digit year from 2000 through 2100 | Refused |
| `week_start`, `week_end` | Strict `Y-m-d` calendar dates | Refused |
| `season` | Must match a known camp name from the schedule table or the schedule rows in this export | Refused |
| `activity_type` | Must be `Camp` | Refused |
| `region` | Must match a known region term, schedule region, or city term | Allowed. Region is optional on schedule import. |
| `venue` | Must match a known venue term or schedule venue | Refused. Venue is required on schedule import. |
| `age_group` | Must match a `pa_age-group` term or slug, `N/A`, or a tight age-group pattern: `U` plus one or two digits, `Under` plus digits, a numeric range such as `5-12` or `5-13y`, optional session suffixes such as `(Full Day)` or `-half-day`, French and German range labels such as `3-5 ans` or `5-13 Jahre (Ganzer Tag)`, `13+`, and `Pre-K to G5` | Allowed. Empty weeks export one row with a blank age group. |
| `alert_level` | Must be one of `critical`, `warning`, `ok`, `not_yet`, `past`, `over_capacity`, `capacity_unset` | Refused |
| `booking_count`, `capacity`, `remaining_seats`, `coupon_redemptions` | Numeric | Refused |
| `occupancy_pct` | Numeric | Allowed when capacity is unset |
| `gross_revenue`, `discount_total`, `net_revenue` | Numeric | Refused |

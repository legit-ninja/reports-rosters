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

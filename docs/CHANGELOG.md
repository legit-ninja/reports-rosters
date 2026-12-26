# Changelog

## Unreleased

### Notes
- The roster backup table from schema 2.4.0 is removed by the 14-day cleanup on the first admin page load after updating, so it cannot be used as a rollback point.
- Before schema 2.5.0 adds the program_year column, the roster table is copied to a new backup that is kept for 14 days after it is created. This backup ships only with explicit approval.

## 2.12.7 — 2026-12-07

### Added
- The roster move screen shows a progress button while a move is saving (#169).

### Fixed
- Roster move now updates order line meta in place, adds the destination session attribute keys, and stores canonical slugs on those keys (#193).
- Roster move saves complete faster (#169).
- Repair messages in admin stay in English (#170).
- The live completed-order hook now adds under-age lines to the roster and flags them the same way Reconcile does (#258).
- The reconcile-orders command's --no-product-siblings flag now turns product sibling expansion off (#259).
- Fix Issues (Safe) only changes the entered order, builds a full roster row, and skips the year filter when an order is entered and Year is left blank (#260).

### Notes
- The translation template was regenerated from source. No schema change.

## 2.12.5 — 2026-12-05

### Fixed
- Tournament roster CSV exports were empty because merged event signatures were stored as a map and were never converted to a list when the group was finalised. Tournament exports now include the matching rows, the same way camps and courses already did (#253).
- Campaign report season rows now share one label for week buckets and booking rows, so season totals are not doubled. A trailing year is stripped, not-recorded spellings collapse together, and course-day keys are not shown as seasons (#251).
- While a campaign end is still in the future, Word and Excel notes say the figures are as of now and the window is still open. Order counts and line-item counts are labelled separately (#251).

### Notes
- No schema change.

## 2.12.1 — 2026-12-01

### Added
- The daily sales workbook orders sheet has a new Town/Venue column (N) after Currency. Columns A–M are unchanged. Each order's value joins the towns and venues of its lines with "; ". A venue that already contains " - " is kept whole, and a line with no venue or city shows Unknown. The HTML City cell takes an explicit line-level City, Ville or Stadt first, then the town from the line venue, then the town from the variation product venue (#246).

### Fixed
- The daily BF sales email now finds its coupon when the coupon is private, draft, pending or scheduled. Lookup tries the published coupon first, then a case-insensitive title match across those statuses. A trashed or missing coupon is still not found (#250).
- The daily BF sales email now sends a missed final. If the final was never sent, the send time has passed, and the campaign window has ended, one "Final Daily sales report" goes to the Send to list for the last window day and is marked sent. A failed send is not marked, Enable off stays off, and extending the expiry after a final is marked sent does not send it again (#250).
- On roster list pages the Program Year export note now sits on its own line after the filter row, so the Program Year dropdown lines up with Season. The text is unchanged (#248).

### Notes
- Released as a bundle of #246, #248 and #250 (#249). No schema change.
- The Charts sheet (#244) is not part of this release. Booking Summary and region totals stay at canton level.

## 2.11.30 — 2026-11-30

### Added
- A stored Program Year filter on roster list pages. Schema 2.5.0 adds the column and index; existing rows are not filled until the backfill is run from Advanced tools. Roster lists and new bookings keep working before that column exists (#245).

### Notes
- Saved year on a bare page reload is a known follow-up.
- The tournament export and the Export All Rosters nonce are pre-existing issues, not part of this change.
- 2027 appears twice in the year options.

## 2.11.25 — 2026-11-25

### Added
- Capability-gated Advanced tools admin page for roster repairs, with Preview then typed APPLY / GLOBAL / DELETE, JSON backups, and conflict-aware rollback (#240). This includes the season-rename reconcile work from #237.

### Fixed
- Rebuild selected signatures and Repair Day Presence now show their English validation messages when required scope is missing (#240).

## 2.11.2 — 2026-11-01

### Fixed
- Roster move: admin target checks, order-item meta preservation, and safety checks (#104).
- Roster move writes the destination to the order in the order's language, fixes the UPDATE columns, and rolls back the order line if the roster update fails (#175).

## 2.11.1 — 2026-11-01

### Fixed
- Booking Report now includes orders placed on the end date of the selected range (#172, issue #152).

## 2.8.26 — 2026-09-24

### Changed
- **Course Final roster-path perf** — Course Final Final Reports path now uses the intersoccer_rosters roster path (Camp-style joins) instead of heavy order-meta JOINs (#69).
- **Final Reports page access** — Final Reports own-page render capability aligned with menu so editor/read roles can open the page (#70).

## 2.8.25 — 2026-09-24

### Changed
- **Final Course Girls Only venue label** — Girls Only courses now display proper venue labels in Final Reports (#67).
- **WPML row-key canonicalize** — row keys in Final Reports are now canonicalized for WPML multi-language consistency (#67).

## 2.8.24 — 2026-09-23

### Changed
- **Final Reports as its own admin page** (`page=intersoccer-final-reports`) — no longer a hub tab. Camp/Course `activity_type` filters available. Form stays on the Final Reports page after submission. Booking Reports hub now contains only Booking Report + Revenue by Type. Legacy redirects preserved. (#65, #62)

## 2.8.23 — 2026-09-22

### Added
- **Revenue by Product Type** as a dedicated tab in the Booking Reports hub (alongside Booking Report and Final Numbers): Course · Camp · Birthday · Tournament · Other/Unmapped buckets with Net CHF, % of Net, Gross, Final, and Bookings columns.
- Revenue by Product Type dedicated Excel export via the new tab (same metrics as UI).
- `ProductTypeClassifierService` for order-item classification using the chain: `_intersoccer_canonical_activity_type` → FacetNormalizer → PV product type → Other/Unmapped.
- PHPUnit tests for product type classification, birthday inclusion, Net % math, and tournament French/German slug mapping.

### Changed
- Revenue by Product Type moved from embedded block in Booking Report totals to its own tab (`#revenue-by-type`) for cleaner separation.

### Fixed
- Net formula: `Net = Final − refund` (once), where `Final = Gross − discount` (no refund in Final). Previously refund was subtracted twice.
- French slug `tournoi` now correctly maps to Tournament (was incorrectly Birthday).
- Excel percentage format changed from `0.0"%"` to `0.0%` for proper rendering.

### Notes
- **Placement**: Own tab under Reports hub (`#revenue-by-type`), not embedded in Booking Report.
- **Currency**: CHF only (documented in UI help text).
- **BuyClub**: Excluded via existing `billing_company` skip (same as Booking Report).
- **Birthday**: Now appears in revenue breakdown even though Rosters/Final Numbers exclude birthday.
- No CRS changes; commission netting out of scope.

## 2.8.22 — 2026-09-22

### Fixed
- Fatal error from a duplicate `intersoccer_reports_urgency_band_label()` definition in `includes/reports-ui.php` (#59).

### Changed
- Test/CI infrastructure after 2.8.21 (#58). 2.8.21 was already used for taxonomy/canonical keys and cannot be republished on Underdog.

## Docs — 2026-09-10

- Document Final Numbers / Live Snapshot UX after Phase A (#22, #14–#17).

## 2.7.25 — 2026-07-25

### Added
- Campaign Analytics module with FINAL15-aligned orders reporting (admin UI, aggregations, exports, WPML facet normalization).
- Unified Rosters admin listing with activity-type filters (Camps / Courses / Girls Only / Tournaments).
- SQL listing aggregates and caching for faster roster listings; PHPUnit coverage for girls-only and listing performance.
- Camp schedule resolve via meta with stamp and parse fallback (`intersoccer_reports_resolve_camp_schedule`).


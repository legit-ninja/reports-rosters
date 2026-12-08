// reports.js
//
// This file no longer sends Booking Report requests. The inline script that
// includes/reports.php adds to the same handle (intersoccer-reports) owns the
// Booking Report filters, refresh and export. It keeps one debounce timer and
// aborts an in-flight request when a new one starts.
//
// Before this change both scripts bound the same date, year, region and column
// controls and both loaded the report on page load, so every change sent two
// filter requests.

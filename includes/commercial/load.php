<?php
/**
 * Load commercial control classes and install the camp schedule table on init.
 *
 * @package InterSoccer\ReportsRosters\Commercial
 */

defined('ABSPATH') or die('No script kiddies please!');

require_once __DIR__ . '/class-seasonal-preset-resolver.php';
require_once __DIR__ . '/seasonal-preset-ui.php';
require_once __DIR__ . '/class-camp-schedule.php';
require_once __DIR__ . '/class-camp-occupancy.php';
require_once __DIR__ . '/class-anonymized-weekly-export.php';
require_once __DIR__ . '/class-camp-occupancy-excel.php';
require_once __DIR__ . '/camp-occupancy-admin.php';

add_action('init', ['\\InterSoccer\\ReportsRosters\\Commercial\\WpdbCampScheduleStore', 'maybe_install'], 20);

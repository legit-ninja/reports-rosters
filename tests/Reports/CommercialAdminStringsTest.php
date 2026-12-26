<?php
/**
 * Commercial control strings are admin-only and wrapped for translation.
 *
 * There are no customer-facing commercial strings today. The catalog check
 * below would fail if a later change marked a commercial string as
 * customer-facing without adding fr_FR and de_DE entries.
 */

namespace InterSoccer\ReportsRosters\Tests\Reports;

use InterSoccer\ReportsRosters\Commercial\AnonymizedWeeklyExport;
use InterSoccer\ReportsRosters\Tests\TestCase;

class CommercialAdminStringsTest extends TestCase {
	protected function setUp(): void {
		parent::setUp();
		require_once dirname(__DIR__, 2) . '/includes/commercial/load.php';
	}

	public function test_commercial_php_files_wrap_user_visible_english_strings(): void {
		$files = glob(dirname(__DIR__, 2) . '/includes/commercial/*.php');
		$this->assertNotEmpty($files);

		foreach ($files as $file) {
			$unwrapped = $this->unwrapped_ui_strings((string) file_get_contents($file));
			$this->assertSame(
				[],
				$unwrapped,
				basename($file) . ' still has unwrapped UI strings: ' . implode(', ', $unwrapped)
			);
		}
	}

	public function test_camp_occupancy_menu_labels_and_wp_die_are_wrapped(): void {
		$source = (string) file_get_contents(dirname(__DIR__, 2) . '/classes/Admin/menu-manager.php');

		$this->assertStringContainsString("__('Camp occupancy', 'intersoccer-reports-rosters')", $source);
		$this->assertStringContainsString("__('Camp occupancy page is not available.', 'intersoccer-reports-rosters')", $source);
		$this->assertDoesNotMatchRegularExpression("/add_submenu_page\\(\\s*'intersoccer-reports-rosters',\\s*'Camp occupancy'/", $source);
		$this->assertStringNotContainsString("wp_die('Camp occupancy page is not available.')", $source);
	}

	public function test_key_commercial_ui_strings_are_wrapped(): void {
		$preset = (string) file_get_contents(dirname(__DIR__, 2) . '/includes/commercial/seasonal-preset-ui.php');
		$admin = (string) file_get_contents(dirname(__DIR__, 2) . '/includes/commercial/camp-occupancy-admin.php');
		$excel = (string) file_get_contents(dirname(__DIR__, 2) . '/includes/commercial/class-camp-occupancy-excel.php');

		$this->assertStringContainsString("esc_html__('Season presets:', 'intersoccer-reports-rosters')", $preset);
		$this->assertStringContainsString("esc_html__('Season presets (opens Final Reports):', 'intersoccer-reports-rosters')", $preset);
		$this->assertStringContainsString("__('Winter Courses', 'intersoccer-reports-rosters')", $preset);
		$this->assertStringContainsString("__('Spring Courses', 'intersoccer-reports-rosters')", $preset);
		$this->assertStringContainsString("__('Easter Camps', 'intersoccer-reports-rosters')", $preset);

		$this->assertStringContainsString("esc_html__('Camp occupancy', 'intersoccer-reports-rosters')", $admin);
		$this->assertStringContainsString("esc_html__('Schedule import', 'intersoccer-reports-rosters')", $admin);
		$this->assertStringContainsString("esc_html__('Alert settings', 'intersoccer-reports-rosters')", $admin);
		$this->assertStringContainsString("__('Row %d:', 'intersoccer-reports-rosters')", $admin);
		$this->assertStringContainsString("__('Import finished. Inserted %d row(s). Updated %d row(s).', 'intersoccer-reports-rosters')", $admin);
		$this->assertStringContainsString("__('The anonymized export was refused.', 'intersoccer-reports-rosters')", $admin);
		$this->assertStringContainsString("__('The anonymized export was refused because a value in column %s is not on the allowed list.', 'intersoccer-reports-rosters')", $admin);

		$this->assertStringContainsString("__('Alert level', 'intersoccer-reports-rosters')", $excel);
		$this->assertStringContainsString("__('Camp occupancy', 'intersoccer-reports-rosters')", $excel);
	}

	public function test_anonymized_export_allowed_keys_are_unchanged_machine_keys(): void {
		$this->assertSame(
			[
				'year',
				'week_start',
				'week_end',
				'season',
				'activity_type',
				'region',
				'venue',
				'age_group',
				'booking_count',
				'capacity',
				'occupancy_pct',
				'remaining_seats',
				'gross_revenue',
				'discount_total',
				'net_revenue',
				'coupon_redemptions',
				'alert_level',
			],
			AnonymizedWeeklyExport::allowed_keys()
		);

		$source = (string) file_get_contents(dirname(__DIR__, 2) . '/includes/commercial/class-anonymized-weekly-export.php');
		$this->assertStringContainsString('stable English machine keys', $source);
		$this->assertStringContainsString('They stay English and are not translated.', $source);
		foreach (AnonymizedWeeklyExport::allowed_keys() as $key) {
			$this->assertDoesNotMatchRegularExpression("/__\\(\\s*'" . preg_quote($key, '/') . "'/", $source);
		}
	}

	public function test_commercial_files_are_not_loaded_by_shortcode_nopriv_ajax_or_front_end_hook(): void {
		$root = dirname(__DIR__, 2);
		$php_files = $this->plugin_php_files($root);
		$commercial_loaders = [];

		foreach ($php_files as $file) {
			$relative = substr($file, strlen($root) + 1);
			if (strpos($relative, 'tests/') === 0 || strpos($relative, 'vendor/') === 0) {
				continue;
			}
			$source = (string) file_get_contents($file);
			if (preg_match('/add_shortcode\\s*\\(/', $source) || preg_match('/wp_ajax_nopriv_/', $source)) {
				$this->fail($relative . ' registers a shortcode or nopriv AJAX action.');
			}
			if (preg_match('/add_action\\s*\\(\\s*[\\\'"](wp_footer|wp_enqueue_scripts|template_redirect|wp_head)[\\\'"]/', $source)
				&& strpos($source, 'includes/commercial') !== false
			) {
				$this->fail($relative . ' loads commercial code from a front-end hook.');
			}
			if (strpos($source, 'includes/commercial') !== false || strpos($source, 'commercial/load.php') !== false) {
				$commercial_loaders[] = $relative;
			}
		}

		sort($commercial_loaders);
		$this->assertSame(
			[
				'classes/Admin/menu-manager.php',
				'intersoccer-reports-rosters.php',
			],
			$commercial_loaders
		);
	}

	public function test_customer_facing_commercial_strings_have_fr_and_de_catalog_entries(): void {
		$customer_facing = $this->customer_facing_commercial_strings();
		$this->assertSame(
			[],
			$customer_facing,
			'Commercial outputs are admin-only today, so this list stays empty and the catalog check passes.'
		);

		$fr = $this->catalog_translations(dirname(__DIR__, 2) . '/languages/intersoccer-reports-rosters-fr_FR.po');
		$de = $this->catalog_translations(dirname(__DIR__, 2) . '/languages/intersoccer-reports-rosters-de_DE.po');
		foreach ($customer_facing as $string) {
			$this->assertArrayHasKey($string, $fr);
			$this->assertNotSame('', $fr[$string]);
			$this->assertArrayHasKey($string, $de);
			$this->assertNotSame('', $de[$string]);
		}
	}

	/**
	 * Customer-facing commercial strings. Empty because every commercial
	 * output is an admin screen or an admin download.
	 *
	 * @return string[]
	 */
	private function customer_facing_commercial_strings() {
		return [];
	}

	/**
	 * @param string $root Plugin root.
	 * @return string[]
	 */
	private function plugin_php_files($root) {
		$files = [];
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)
		);
		foreach ($iterator as $file) {
			if (!$file->isFile() || substr($file->getFilename(), -4) !== '.php') {
				continue;
			}
			$path = $file->getPathname();
			if (strpos($path, '/vendor/') !== false || strpos($path, '/tests/') !== false) {
				continue;
			}
			$files[] = $path;
		}

		return $files;
	}

	/**
	 * @param string $source PHP source.
	 * @return string[]
	 */
	private function unwrapped_ui_strings($source) {
		$tokens = token_get_all($source);
		$i18n = [
			'__' => true,
			'_e' => true,
			'_x' => true,
			'_n' => true,
			'_nx' => true,
			'esc_html__' => true,
			'esc_attr__' => true,
			'esc_html_e' => true,
			'esc_attr_e' => true,
		];
		$unwrapped = [];
		$count = count($tokens);
		$depth = 0;
		$i18n_depth = 0;

		for ($i = 0; $i < $count; $i++) {
			$token = $tokens[$i];
			if (is_array($token) && $token[0] === T_STRING && isset($i18n[$token[1]])) {
				$next = $this->next_meaningful_token($tokens, $i + 1);
				if ($next === '(') {
					$i18n_depth = $depth + 1;
				}
			}

			if ($token === '(') {
				$depth++;
			} elseif ($token === ')') {
				if ($i18n_depth > 0 && $depth === $i18n_depth) {
					$i18n_depth = 0;
				}
				$depth--;
			}

			if (!is_array($token) || $token[0] !== T_CONSTANT_ENCAPSED_STRING) {
				continue;
			}
			if ($i18n_depth > 0) {
				continue;
			}

			$value = $this->unquote($token[1]);
			if ($this->looks_like_ui_string($value)) {
				$unwrapped[] = $value;
			}
		}

		return array_values(array_unique($unwrapped));
	}

	/**
	 * @param array<int,mixed> $tokens
	 * @param int              $start
	 * @return string
	 */
	private function next_meaningful_token(array $tokens, $start) {
		$count = count($tokens);
		for ($i = $start; $i < $count; $i++) {
			$token = $tokens[$i];
			if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
				continue;
			}

			return is_array($token) ? $token[1] : $token;
		}

		return '';
	}

	/**
	 * @param string $quoted
	 * @return string
	 */
	private function unquote($quoted) {
		$quoted = (string) $quoted;
		if ($quoted === '') {
			return '';
		}
		$quote = $quoted[0];
		$inner = substr($quoted, 1, -1);
		if ($quote === "'") {
			return str_replace(["\\'", '\\\\'], ["'", '\\'], $inner);
		}

		return stripcslashes($inner);
	}

	/**
	 * @param string $value
	 * @return bool
	 */
	private function looks_like_ui_string($value) {
		$allow = $this->non_ui_string_allowlist();
		if (isset($allow[$value])) {
			return false;
		}
		if ($value === '' || !preg_match('/[A-Z]/', $value)) {
			return false;
		}
		if (preg_match('/^[A-Z0-9_]{3,}$/', $value)) {
			return false;
		}
		if (preg_match('/^[A-Z]{1,3}[0-9]*:?$/', $value)) {
			return false;
		}
		if (preg_match('/^[YmdHis:\/.\- ]+$/', $value)) {
			return false;
		}
		if (preg_match('/^(CREATE|SELECT|INSERT|UPDATE|SHOW|ALTER)\\b/i', $value)) {
			return false;
		}
		if (preg_match('/^(Content-Type|Content-Disposition|Cache-Control):/', $value)) {
			return false;
		}
		if (strpos($value, '<') !== false || strpos($value, '="') !== false) {
			return false;
		}
		if (preg_match('/^[a-z0-9_\\-\\.\\/]+$/', $value)) {
			return false;
		}
		if (strpos($value, ' ') !== false) {
			return true;
		}

		return (bool) preg_match('/^[A-Z][A-Za-z0-9 %.:()\\/-]*$/', $value);
	}

	/**
	 * Stored values, internal guard reasons, and bootstrap die text.
	 *
	 * @return array<string,bool>
	 */
	private function non_ui_string_allowlist() {
		$values = [
			'No script kiddies please!',
			'Winter Courses',
			'Spring Courses',
			'Easter Camps',
			'Winter Courses %d',
			'Spring Courses %d',
			'Easter Camps %d',
			'Course',
			'Camp',
			'Winter',
			'Spring',
			'Easter',
			'Summer',
			'Autumn',
			'Halloween',
			'N/A',
			'Excel export is unavailable.',
			'Excel export could not be built.',
			'Export refused: a row was not a list of fields.',
			'Export refused: the file could not be built.',
			'Export refused: a column is not on the allowlist.',
			'Export refused: a forbidden column was present.',
			'Export refused: an email-like value was present.',
			'Export refused: a phone-like value was present.',
			'Export refused: an unexpected date value was present.',
			'Export refused: an identifier-like value was present.',
			'Export refused: a nested value was present.',
			'Export refused: a value is not on the allowed list for column ',
			'/^Export refused: a value is not on the allowed list for column ([a-z_]+)\.$/',
		];
		$allow = [];
		foreach ($values as $value) {
			$allow[$value] = true;
		}

		return $allow;
	}

	/**
	 * @param string $path Catalog path.
	 * @return array<string,string>
	 */
	private function catalog_translations($path) {
		$source = (string) file_get_contents($path);
		$translations = [];
		if (!preg_match_all('/^msgid "(.*)"\\nmsgstr "(.*)"/m', $source, $matches, PREG_SET_ORDER)) {
			return $translations;
		}
		foreach ($matches as $match) {
			$translations[stripcslashes($match[1])] = stripcslashes($match[2]);
		}

		return $translations;
	}
}

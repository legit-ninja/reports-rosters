<?php
/**
 * Main Plugin Class
 * 
 * Central orchestrator for the InterSoccer Reports & Rosters plugin.
 * Handles initialization, dependency management, and core functionality.
 * 
 * @package InterSoccer\ReportsRosters\Core
 * @version 2.0.0
 * @author Jeremy Lee
 */

namespace InterSoccer\ReportsRosters\Core;

use InterSoccer\ReportsRosters\Admin\MenuManager;
use InterSoccer\ReportsRosters\Admin\AssetManager;
use InterSoccer\ReportsRosters\Ajax\AjaxHandler;
use InterSoccer\ReportsRosters\WooCommerce\HooksManager;
use InterSoccer\ReportsRosters\Services\CacheManager;
use InterSoccer\ReportsRosters\Campaign\CampaignModule;
use InterSoccer\ReportsRosters\Services\DailyBfSalesEmail;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Main Plugin Class
 * 
 * Singleton pattern implementation to ensure single instance
 */
final class Plugin {
    
    /**
     * Plugin version
     */
    const VERSION = '2.12.5';
    
    /**
     * Plugin text domain
     */
    const TEXT_DOMAIN = 'intersoccer-reports-rosters';
    
    /**
     * Minimum WordPress version
     */
    const MIN_WP_VERSION = '5.0';
    
    /**
     * Minimum PHP version
     */
    const MIN_PHP_VERSION = '7.4';
    
    /**
     * Singleton instance
     * 
     * @var Plugin|null
     */
    private static $instance = null;
    
    /**
     * Plugin file path
     * 
     * @var string
     */
    private $plugin_file;
    
    /**
     * Plugin directory path
     * 
     * @var string
     */
    private $plugin_path;
    
    /**
     * Plugin URL
     * 
     * @var string
     */
    private $plugin_url;
    
    /**
     * Logger instance
     * 
     * @var Logger
     */
    private $logger;
    
    /**
     * Database instance
     * 
     * @var Database
     */
    private $database;
    
    /**
     * Dependencies checker
     * 
     * @var Dependencies
     */
    private $dependencies;
    
    /**
     * Cache manager
     * 
     * @var CacheManager
     */
    private $cache;
    
    /**
     * Plugin initialization status
     * 
     * @var bool
     */
    private $initialized = false;
    
    /**
     * Private constructor (Singleton)
     * 
     * @param string $plugin_file Main plugin file path
     */
    private function __construct($plugin_file) {
        $this->plugin_file = $plugin_file;
        $this->plugin_path = plugin_dir_path($plugin_file);
        $this->plugin_url = plugin_dir_url($plugin_file);
        
        // Initialize core components
        $this->init_core_components();
        
        // Hook into WordPress
        $this->init_hooks();
    }
    
    /**
     * Get singleton instance
     * 
     * @param string $plugin_file Main plugin file path
     * @return Plugin
     */
    public static function get_instance($plugin_file = null) {
        if (self::$instance === null) {
            if ($plugin_file === null) {
                throw new \InvalidArgumentException('Plugin file must be provided on first call');
            }
            self::$instance = new self($plugin_file);
        }
        return self::$instance;
    }
    
    /**
     * Initialize core components
     * 
     * @return void
     */
    private function init_core_components() {
        try {
            // Initialize logger first (other components may need it)
            $this->logger = new Logger();
            $this->logger->info('InterSoccer Plugin: Initializing core components');
            
            // Initialize database
            $this->database = new Database($this->logger);
            
            // Initialize dependencies checker
            $this->dependencies = new Dependencies($this->logger);
            
            // Initialize cache manager
            $this->cache = new CacheManager($this->logger);
            
            $this->logger->info('InterSoccer Plugin: Core components initialized successfully');
            
        } catch (\Throwable $e) {
            // Fallback logging if logger fails
            error_log('InterSoccer Plugin Fatal Error: ' . get_class($e) . ': ' . $e->getMessage());
            
            // Show admin notice
            add_action('admin_notices', function() use ($e) {
                $message = sprintf(
                    __('InterSoccer Reports & Rosters plugin failed to initialize: %1$s: %2$s', 'intersoccer-reports-rosters'),
                    get_class($e),
                    $e->getMessage()
                );
                printf('<div class="notice notice-error"><p>%s</p></div>', esc_html($message));
            });
        }
    }
    
    /**
     * Initialize WordPress hooks
     * 
     * @return void
     */
    private function init_hooks() {
        // Plugin lifecycle hooks
        register_activation_hook($this->plugin_file, [$this, 'activate']);
        register_deactivation_hook($this->plugin_file, [$this, 'deactivate']);
        
        // WordPress initialization hooks
        add_action('init', [$this, 'init'], 0);
        add_action('plugins_loaded', [$this, 'check_dependencies'], 10);
        // admin_menu fires BEFORE admin_init - must register menu from init
        add_action('admin_menu', [$this, 'register_admin_menu'], 5);
        add_action('admin_init', [$this, 'init_admin'], 10);
        add_action('plugins_loaded', [$this, 'init_woocommerce'], 20);

        if (defined('WP_CLI') && WP_CLI) {
            $cli = $this->plugin_path . 'includes/wp-cli/roster-cli-commands.php';
            if (file_exists($cli)) {
                require_once $cli;
            }
        }
        
        // Debug log only when explicitly enabled to avoid overhead on every request
        if (defined('INTERSOCCER_DEBUG_LOAD') && INTERSOCCER_DEBUG_LOAD) {
            add_action('wp_loaded', function() {
                $this->logger->debug('InterSoccer Plugin: WordPress loaded, plugin hooks initialized');
            });
        }
    }
    
    /**
     * Plugin activation handler
     * 
     * @return void
     */
    public function activate() {
        try {
            $this->logger->info('InterSoccer Plugin: Activation started');
            
            // Check system requirements
            $this->check_system_requirements();
            
            // Check dependencies
            if (!$this->dependencies->check_all()) {
                $missing = $this->dependencies->get_missing_dependencies();
                throw new \Exception('Missing required dependencies: ' . implode(', ', $missing));
            }
            
            // Run activator
            $activator = new Activator($this->database, $this->logger);
            $activator->activate();
            
            $this->logger->info('InterSoccer Plugin: Activation completed successfully');
            
        } catch (\Throwable $e) {
            $detail = get_class($e) . ': ' . $e->getMessage();
            if ($this->logger) {
                $this->logger->error('InterSoccer Plugin: Activation failed', ['error' => $detail]);
            } else {
                error_log('InterSoccer Plugin: Activation failed: ' . $detail);
            }
            
            // Deactivate plugin if activation fails
            deactivate_plugins(plugin_basename($this->plugin_file));
            
            // Show error message
            wp_die(
                sprintf(
                    __('InterSoccer Reports & Rosters activation failed: %s', 'intersoccer-reports-rosters'),
                    $detail
                ),
                __('Plugin Activation Error', 'intersoccer-reports-rosters'),
                ['back_link' => true]
            );
        }
    }
    
    /**
     * Plugin deactivation handler
     * 
     * @return void
     */
    public function deactivate() {
        try {
            $this->logger->info('InterSoccer Plugin: Deactivation started');
            
            $deactivator = new Deactivator($this->database, $this->logger);
            $deactivator->deactivate();
            
            // Clear any cached data
            $this->cache->clear_all();

            $this->load_daily_bf_sales_email();
            DailyBfSalesEmail::unschedule();
            
            $this->logger->info('InterSoccer Plugin: Deactivation completed');
            
        } catch (\Exception $e) {
            $this->logger->error('InterSoccer Plugin: Deactivation error', ['error' => $e->getMessage()]);
        }
    }
    
    /**
     * Initialize plugin
     * 
     * @return void
     */
    public function init() {
        if ($this->initialized) {
            return;
        }
        
        try {
            $this->logger->info('InterSoccer Plugin: Main initialization started');
            
            // Load text domain for translations
            $this->load_textdomain();

            CampaignModule::boot();

            $this->load_daily_bf_sales_email();
            DailyBfSalesEmail::register();
            
            $this->initialized = true;
            $this->logger->info('InterSoccer Plugin: Main initialization completed');
            
        } catch (\Exception $e) {
            $this->logger->error('InterSoccer Plugin: Initialization failed', ['error' => $e->getMessage()]);
        }
    }
    
    /**
     * Check plugin dependencies
     * 
     * @return void
     */
    public function check_dependencies() {
        try {
            if (!$this->dependencies->check_all()) {
                $this->logger->warning('InterSoccer Plugin: Missing dependencies detected');
                
                add_action('admin_notices', [$this, 'show_dependency_notices']);
                return;
            }
            
            $this->logger->debug('InterSoccer Plugin: All dependencies satisfied');
            
        } catch (\Exception $e) {
            $this->logger->error('InterSoccer Plugin: Dependency check failed', ['error' => $e->getMessage()]);
        }
    }
    
    /**
     * Register admin menu (must run on admin_menu hook, which fires before admin_init)
     *
     * @return void
     */
    public function register_admin_menu(): void {
        if (!is_admin()) {
            return;
        }
        // Load rosters.php early (before admin_head) when on a roster page so card CSS is registered
        // intersoccer-all-rosters redirects to Rosters (no early includes needed).
        $roster_pages = ['intersoccer-rosters', 'intersoccer-camps', 'intersoccer-courses', 'intersoccer-girls-only', 'intersoccer-tournaments', 'intersoccer-other-events', 'intersoccer-birthdays'];
        $page = isset($_GET['page']) ? sanitize_text_field(wp_unslash($_GET['page'])) : '';
        if (in_array($page, $roster_pages, true)) {
            $includes_to_load = [$this->plugin_path . 'includes/rosters.php'];
            if ($page === 'intersoccer-birthdays') {
                $includes_to_load[] = $this->plugin_path . 'includes/birthdays.php';
            }

            foreach ($includes_to_load as $include_file) {
                if (file_exists($include_file)) {
                    require_once $include_file;
                }
            }
        }
        $services = [
            'logger' => $this->logger,
            'database' => $this->database,
            'cache' => $this->cache,
        ];
        $menu_manager = new MenuManager($this->plugin_file, $this->logger, $services);
        $menu_manager->register_menus();
    }

    /**
     * Initialize admin area
     *
     * @return void
     */
    public function init_admin() {
        if (!is_admin()) {
            return;
        }
        
        try {
            $this->logger->debug('InterSoccer Plugin: Admin initialization started');
            
            $persist_file = $this->plugin_path . 'includes/roster-list-filter-persistence.php';
            if (file_exists($persist_file)) {
                require_once $persist_file;
            }

            $roster_export_file = $this->plugin_path . 'includes/roster-export.php';
            if (file_exists($roster_export_file)) {
                require_once $roster_export_file;
            }
            
            $asset_manager = new AssetManager($this->plugin_url, self::VERSION, $this->logger);
            $asset_manager->init();

            $ajax_handler = new AjaxHandler($this->logger);
            $ajax_handler->init();
            
            $this->logger->debug('InterSoccer Plugin: Admin initialization completed');
            
        } catch (\Exception $e) {
            $this->logger->error('InterSoccer Plugin: Admin initialization failed', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Initialize WooCommerce hooks.
     *
     * @return void
     */
    public function init_woocommerce() {
        try {
            if (!class_exists('WooCommerce')) {
                return;
            }

            $hooks_manager = new HooksManager($this->logger);
            $hooks_manager->init();
        } catch (\Throwable $e) {
            $this->logger->error('InterSoccer Plugin: WooCommerce initialization failed', [
                'error' => $e->getMessage(),
            ]);
        }
    }
    
    /**
     * Check system requirements
     * 
     * @throws \Exception If requirements not met
     * @return void
     */
    private function check_system_requirements() {
        global $wp_version;
        
        // Check WordPress version
        if (version_compare($wp_version, self::MIN_WP_VERSION, '<')) {
            throw new \Exception(sprintf(
                __('WordPress %s or higher is required (current: %s)', 'intersoccer-reports-rosters'),
                self::MIN_WP_VERSION,
                $wp_version
            ));
        }
        
        // Check PHP version
        if (version_compare(PHP_VERSION, self::MIN_PHP_VERSION, '<')) {
            throw new \Exception(sprintf(
                __('PHP %s or higher is required (current: %s)', 'intersoccer-reports-rosters'),
                self::MIN_PHP_VERSION,
                PHP_VERSION
            ));
        }
    }
    
    /**
     * Load plugin text domain
     * 
     * @return void
     */
    private function load_textdomain() {
        $locale = function_exists('determine_locale') ? determine_locale() : get_locale();
        $dir = $this->plugin_path . 'languages/';
        $mo_file = $dir . self::TEXT_DOMAIN . '-' . $locale . '.mo';
        if (!is_readable($mo_file)) {
            if (preg_match('/^fr(_|$)/i', (string) $locale)) {
                $mo_file = $dir . self::TEXT_DOMAIN . '-fr_CH.mo';
            } elseif (preg_match('/^de(_|$)/i', (string) $locale)) {
                $mo_file = $dir . self::TEXT_DOMAIN . '-de_CH.mo';
            }
        }
        if (is_readable($mo_file)) {
            load_textdomain(self::TEXT_DOMAIN, $mo_file);
        }
        load_plugin_textdomain(self::TEXT_DOMAIN, false, dirname(plugin_basename($this->plugin_file)) . '/languages');
    }
    
    /**
     * Show dependency notices
     * 
     * @return void
     */
    public function show_dependency_notices() {
        $missing = $this->dependencies->get_missing_dependencies();
        
        if (empty($missing)) {
            return;
        }
        
        $message = sprintf(
            __('InterSoccer Reports & Rosters requires the following plugins to be active: %s', 'intersoccer-reports-rosters'),
            '<strong>' . implode(', ', $missing) . '</strong>'
        );
        
        printf('<div class="notice notice-error"><p>%s</p></div>', $message);
    }
    
    /**
     * Get plugin file path
     * 
     * @return string
     */
    public function get_plugin_file() {
        return $this->plugin_file;
    }
    
    /**
     * Get plugin directory path
     * 
     * @return string
     */
    public function get_plugin_path() {
        return $this->plugin_path;
    }
    
    /**
     * Get plugin URL
     * 
     * @return string
     */
    public function get_plugin_url() {
        return $this->plugin_url;
    }
    
    /**
     * Get logger instance
     * 
     * @return Logger
     */
    public function get_logger() {
        return $this->logger;
    }
    
    /**
     * Get database instance
     * 
     * @return Database
     */
    public function get_database() {
        return $this->database;
    }
    
    /**
     * Get cache manager instance
     * 
     * @return CacheManager
     */
    public function get_cache() {
        return $this->cache;
    }
    
    /**
     * Get plugin version
     * 
     * @return string
     */
    public function get_version() {
        return self::VERSION;
    }
    
    /**
     * Check if plugin is properly initialized
     * 
     * @return bool
     */
    public function is_initialized() {
        return $this->initialized;
    }

    /**
     * Load the daily sales email class.
     *
     * The file lives under includes/ so it is required explicitly. A new class
     * under classes/ would have to be added to the committed Composer classmap.
     *
     * @return void
     */
    private function load_daily_bf_sales_email() {
        $file = $this->plugin_path . 'includes/daily-bf-sales-email.php';
        if (is_readable($file)) {
            require_once $file;
        }
    }
    
    /**
     * Prevent cloning
     */
    private function __clone() {}
    
    /**
     * Prevent unserialization
     */
    public function __wakeup() {
        throw new \Error('Cannot unserialize singleton');
    }
}

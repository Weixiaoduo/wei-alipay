<?php
/**
 * Opt-in zero-PII weekly usage telemetry beacon (WordPress.org Guideline #7 compliant).
 *
 * Strict zero-UI, default OFF. Dispatches only via WP-Cron when EcoServiceGuard allows
 * `telemetry_usage`, white-label suppression is inactive, and explicit opt-in is enabled.
 *
 * @package WenPai\PluginCore\Telemetry
 * @since   0.1.0
 */

namespace WenPai\PluginCore\Telemetry;

use WenPai\PluginCore\Ecosystem\EcoServiceGuard;
use WenPai\PluginCore\Http\SafeHttpClient;
use WenPai\PluginCore\Passport\PassportClient;

if ( ! defined( 'ABSPATH' ) && ! defined( 'WENPAI_CORE_UNIT_TEST' ) ) {
	exit;
}

/**
 * Weekly zero-PII usage telemetry beacon.
 */
final class UsageBeacon {

	const SERVICE_ID            = 'telemetry_usage';
	const SCHEMA_VERSION        = 1;
	const DEFAULT_ENDPOINT      = 'https://stats.wenpai.net/v1/beacon';
	const DEFAULT_OPT_IN_OPTION = 'wenpai_telemetry_usage_opt_in';
	const WEEKLY_INTERVAL       = 604800;

	private const RENDER_HOOKS = array(
		'admin_init',
		'admin_menu',
		'admin_head',
		'admin_notices',
		'all_admin_notices',
		'admin_footer',
		'template_redirect',
		'wp_head',
		'the_content',
		'wp_footer',
	);

	private const KNOWN_WENPAI_SLUGS = array(
		'wp-china-yes',
		'bisheng',
		'wpmind',
		'wpbee',
		'wpbridge',
		'wpsss',
		'wpslug',
		'wpavatar',
		'wp-chinese-converter',
		'wpcomments',
		'wpdocs',
		'wpcaptcha',
		'wpdate',
		'wpmaps',
		'wpicp',
		'wenpai-ambient',
		'feimail-smtp',
		'cyberforums-connect',
		'wordyeah',
	);

	/** @var string */
	private string $plugin_slug;
	/** @var string */
	private string $plugin_version;
	/** @var string */
	private string $endpoint;
	/** @var string */
	private string $opt_in_option;
	/** @var string */
	private string $cron_hook;
	/** @var EcoServiceGuard */
	private EcoServiceGuard $eco_guard;
	/** @var SafeHttpClient */
	private SafeHttpClient $http;
	/** @var callable|null */
	private $opt_in_callback = null;
	/** @var callable|null */
	private $features_callback = null;
	/** @var callable|null */
	private $active_plugins_callback = null;
	/** @var array<string, mixed> */
	private array $overrides;

	/**
	 * Construct a usage beacon for one plugin.
	 *
	 * @param string               $plugin_slug    Plugin slug.
	 * @param string               $plugin_version Plugin version.
	 * @param array<string, mixed> $options        Optional dependencies, overrides, and test seams.
	 */
	public function __construct( string $plugin_slug, string $plugin_version, array $options = array() ) {
		$clean_slug                    = (string) preg_replace( '/[^a-z0-9_-]/', '', strtolower( trim( $plugin_slug ) ) );
		$this->plugin_slug             = '' !== $clean_slug ? $clean_slug : 'wenpai-plugin';
		$this->plugin_version          = trim( $plugin_version );
		$ep                            = isset( $options['endpoint'] ) && is_string( $options['endpoint'] ) ? trim( $options['endpoint'] ) : self::DEFAULT_ENDPOINT;
		$this->endpoint                = 0 === stripos( $ep, 'https://' ) ? $ep : self::DEFAULT_ENDPOINT;
		$opt_key                       = isset( $options['opt_in_option'] ) && is_string( $options['opt_in_option'] ) ? trim( $options['opt_in_option'] ) : self::DEFAULT_OPT_IN_OPTION;
		$this->opt_in_option           = '' !== $opt_key ? $opt_key : self::DEFAULT_OPT_IN_OPTION;
		$default_hook                  = 'wenpai_core_usage_beacon_' . str_replace( '-', '_', $this->plugin_slug );
		$hook                          = isset( $options['cron_hook'] ) && is_string( $options['cron_hook'] ) ? trim( $options['cron_hook'] ) : $default_hook;
		$this->cron_hook               = '' !== $hook ? $hook : $default_hook;
		$this->eco_guard               = isset( $options['eco_guard'] ) && $options['eco_guard'] instanceof EcoServiceGuard ? $options['eco_guard'] : new EcoServiceGuard( $this->plugin_slug, array( self::SERVICE_ID ) );
		$http_opts                     = array( 'strict_render_guard' => true );
		if ( isset( $options['transport'] ) && is_callable( $options['transport'] ) ) {
			$http_opts['transport'] = $options['transport'];
		}
		$this->http                    = isset( $options['http_client'] ) && $options['http_client'] instanceof SafeHttpClient ? $options['http_client'] : new SafeHttpClient( $http_opts );
		$this->opt_in_callback         = isset( $options['opt_in_callback'] ) && is_callable( $options['opt_in_callback'] ) ? $options['opt_in_callback'] : null;
		$this->features_callback       = isset( $options['features_callback'] ) && is_callable( $options['features_callback'] ) ? $options['features_callback'] : null;
		$this->active_plugins_callback = isset( $options['active_plugins_callback'] ) && is_callable( $options['active_plugins_callback'] ) ? $options['active_plugins_callback'] : null;
		$this->overrides               = $options;
	}

	/** @return string */
	public function cron_hook(): string {
		return $this->cron_hook;
	}

	/**
	 * Whether explicit user opt-in is enabled (default OFF).
	 *
	 * @return bool
	 */
	public function is_opted_in(): bool {
		if ( null !== $this->opt_in_callback ) {
			return (bool) call_user_func( $this->opt_in_callback );
		}
		$val = function_exists( 'get_option' ) ? get_option( $this->opt_in_option, false ) : false;
		if ( is_bool( $val ) ) {
			return $val;
		}
		if ( is_int( $val ) ) {
			return 1 === $val;
		}
		return is_string( $val ) && in_array( strtolower( trim( $val ) ), array( '1', 'true', 'yes', 'on' ), true );
	}

	/**
	 * Whether white-label mode suppresses usage telemetry.
	 *
	 * @return bool
	 */
	public function is_whitelabel_suppressed(): bool {
		if ( PassportClient::is_whitelabel_hidden( $this->plugin_slug ) ) {
			return true;
		}
		if ( defined( 'WPCY_WHITELABEL_HIDE_LINKS' ) && (bool) constant( 'WPCY_WHITELABEL_HIDE_LINKS' ) ) {
			return true;
		}
		if ( function_exists( 'apply_filters' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Shared suite-wide white-label contract.
			$wl = apply_filters( 'wenpai_admin_ui_whitelabel_config', array(), $this->plugin_slug );
			if ( is_array( $wl ) && ( ! empty( $wl['active'] ) || ! empty( $wl['hide_links'] ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether EcoServiceGuard, white-label, offline mode, and explicit opt-in all allow sending.
	 *
	 * @return bool
	 */
	public function can_send(): bool {
		if ( EcoServiceGuard::is_offline_mode() || $this->is_whitelabel_suppressed() ) {
			return false;
		}
		return $this->eco_guard->is_enabled( self::SERVICE_ID ) && $this->is_opted_in();
	}

	/**
	 * Compute non-reversible HMAC-SHA256 site hash (never transmits raw URL/domain).
	 *
	 * @return string
	 */
	public function site_hash(): string {
		$raw_url = isset( $this->overrides['site_url'] ) && is_string( $this->overrides['site_url'] ) ? $this->overrides['site_url'] : ( function_exists( 'home_url' ) ? (string) home_url() : '' );
		$salt    = isset( $this->overrides['salt'] ) && is_string( $this->overrides['salt'] ) && '' !== $this->overrides['salt'] ? $this->overrides['salt'] : ( function_exists( 'wp_salt' ) ? (string) wp_salt( 'auth' ) : 'wenpai-core-telemetry-fallback' );
		return hash_hmac( 'sha256', strtolower( trim( $raw_url ) ), $salt );
	}

	/**
	 * Build the strict zero-PII telemetry payload.
	 *
	 * @return array<string, mixed>
	 */
	public function build_payload(): array {
		$wp_ver = isset( $this->overrides['wp_version'] ) && is_string( $this->overrides['wp_version'] ) ? $this->overrides['wp_version'] : ( function_exists( 'get_bloginfo' ) ? (string) get_bloginfo( 'version' ) : '0.0' );
		$locale = isset( $this->overrides['locale'] ) && is_string( $this->overrides['locale'] ) ? $this->overrides['locale'] : ( function_exists( 'get_locale' ) ? (string) get_locale() : 'en_US' );
		$ms     = array_key_exists( 'is_multisite', $this->overrides ) ? (bool) $this->overrides['is_multisite'] : ( function_exists( 'is_multisite' ) && is_multisite() );
		return array(
			'schema_version'        => self::SCHEMA_VERSION,
			'site_hash'             => $this->site_hash(),
			'plugin_slug'           => $this->plugin_slug,
			'plugin_version'        => $this->plugin_version,
			'active_wenpai_plugins' => $this->collect_active_wenpai_plugins(),
			'enabled_features'      => $this->collect_enabled_features(),
			'wp_version'            => trim( $wp_ver ),
			'php_minor'             => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION,
			'locale'                => trim( $locale ),
			'is_multisite'          => $ms,
		);
	}

	/**
	 * Register weekly WP-Cron schedule and reconcile event state with can_send().
	 *
	 * @return bool True when weekly event is active/scheduled, false when unscheduled.
	 */
	public function register_cron(): bool {
		if ( function_exists( 'add_filter' ) ) {
			add_filter( 'cron_schedules', array( $this, 'ensure_weekly_schedule' ) );
		}
		if ( function_exists( 'add_action' ) ) {
			add_action( $this->cron_hook, array( $this, 'handle_cron' ) );
		}
		if ( ! $this->can_send() ) {
			$this->unschedule_cron();
			return false;
		}
		if ( function_exists( 'wp_next_scheduled' ) && function_exists( 'wp_schedule_event' ) && ! wp_next_scheduled( $this->cron_hook ) ) {
			wp_schedule_event( time() + 3600, 'weekly', $this->cron_hook );
		}
		return true;
	}

	/** @return void */
	public function unschedule_cron(): void {
		if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
			wp_clear_scheduled_hook( $this->cron_hook );
		}
	}

	/**
	 * Ensure a `weekly` interval exists in WP-Cron schedules.
	 *
	 * @param array<string, mixed> $schedules Registered schedules.
	 * @return array<string, mixed>
	 */
	public function ensure_weekly_schedule( array $schedules ): array {
		if ( ! isset( $schedules['weekly'] ) ) {
			$schedules['weekly'] = array(
				'interval' => self::WEEKLY_INTERVAL,
				'display'  => 'Once Weekly',
			);
		}
		return $schedules;
	}

	/** @return void */
	public function handle_cron(): void {
		$this->send();
	}

	/**
	 * Send the zero-PII beacon via SafeHttpClient::post_json().
	 *
	 * @return array<string, mixed>|\WP_Error
	 */
	public function send() {
		if ( ! $this->can_send() ) {
			return new \WP_Error( 'wenpai_telemetry_disabled', '匿名使用情况统计未开启或受白标/离线策略抑制。' );
		}
		if ( $this->is_render_phase() ) {
			return new \WP_Error( 'wenpai_telemetry_render_blocked', '禁止在页面渲染阶段同步发送使用情况统计。' );
		}
		return $this->http->post_json( $this->endpoint, $this->build_payload(), array( 'timeout' => 5 ) );
	}

	/** @return bool */
	private function is_render_phase(): bool {
		if ( ! function_exists( 'doing_action' ) ) {
			return false;
		}
		if ( ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return false;
		}
		foreach ( self::RENDER_HOOKS as $hook ) {
			if ( doing_action( $hook ) ) {
				return true;
			}
		}
		return false;
	}

	/** @return array<int, string> */
	private function collect_active_wenpai_plugins(): array {
		$raw = array();
		if ( null !== $this->active_plugins_callback ) {
			$res = call_user_func( $this->active_plugins_callback );
			$raw = is_array( $res ) ? $res : array();
		} else {
			$site_active = function_exists( 'get_option' ) ? get_option( 'active_plugins', array() ) : array();
			foreach ( is_array( $site_active ) ? $site_active : array() as $plugin_file ) {
				if ( is_string( $plugin_file ) ) {
					$raw[] = dirname( $plugin_file );
				}
			}
			if ( function_exists( 'is_multisite' ) && is_multisite() && function_exists( 'get_site_option' ) ) {
				$net_active = get_site_option( 'active_sitewide_plugins', array() );
				foreach ( is_array( $net_active ) ? array_keys( $net_active ) : array() as $plugin_file ) {
					if ( is_string( $plugin_file ) ) {
						$raw[] = dirname( $plugin_file );
					}
				}
			}
		}
		$out = array();
		foreach ( $raw as $item ) {
			$slug = is_scalar( $item ) ? (string) preg_replace( '/[^a-z0-9_-]/', '', strtolower( trim( (string) $item ) ) ) : '';
			if ( '' !== $slug && in_array( $slug, self::KNOWN_WENPAI_SLUGS, true ) && ! in_array( $slug, $out, true ) ) {
				$out[] = $slug;
			}
		}
		sort( $out );
		return $out;
	}

	/** @return array<int, string> */
	private function collect_enabled_features(): array {
		$raw = null !== $this->features_callback ? call_user_func( $this->features_callback ) : array();
		$out = array();
		foreach ( is_array( $raw ) ? $raw : array() as $item ) {
			$flag = is_scalar( $item ) ? (string) preg_replace( '/[^a-z0-9_.-]/', '', strtolower( trim( (string) $item ) ) ) : '';
			if ( '' !== $flag && ! in_array( $flag, $out, true ) ) {
				$out[] = $flag;
				if ( count( $out ) >= 50 ) {
					break;
				}
			}
		}
		sort( $out );
		return $out;
	}
}

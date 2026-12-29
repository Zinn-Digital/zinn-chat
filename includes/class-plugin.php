<?php
/**
 * Starts everything, and the plugin's life cycle.
 *
 * @package ZinnDigital\ZinnChat
 */

declare( strict_types = 1 );

namespace ZinnDigital\ZinnChat;

use ZinnDigital\ZinnChat\Index\Queue;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Boot, activation, deactivation, uninstall, and the Pro seam.
 *
 * ⭐ THE PRO SEAM, for the Pro edition (lane CHAT-PRO): premium code lives only under
 * `includes/pro__premium_only/` and is loaded by `load_pro()` when Freemius says the site may use
 * it. Freemius strips that directory (and every `__premium_only` call) from the free package, so
 * the free edition never contains Pro code — WordPress.org's "no locked features" rule.
 * Pro extends the free plugin through hooks only (see docs/655 §"Extension points").
 */
final class Plugin {

	/**
	 * Hooks for every request.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'plugins_loaded', array( self::class, 'boot' ), 5 );
	}

	/**
	 * Is the Pro edition licensed (or trialling) on this site?
	 *
	 * @return bool
	 */
	public static function is_pro(): bool {
		if ( ! function_exists( 'zinn_chat_fs' ) ) {
			return false;
		}
		$fs = zinn_chat_fs();
		/**
		 * Filters whether the Pro features run (a bought licence or a trial, from Freemius). The Pro
		 * code ships only in the premium package, so this cannot add what the free one lacks.
		 *
		 * @param bool $pro What Freemius says.
		 */
		return (bool) apply_filters( 'zinn_chat_is_pro', is_object( $fs ) && method_exists( $fs, 'can_use_premium_code' ) && (bool) $fs->can_use_premium_code() );
	}

	/**
	 * Start.
	 *
	 * @return void
	 */
	public static function boot(): void {
		load_plugin_textdomain( 'zinn-chat', false, dirname( plugin_basename( ZINN_CHAT_FILE ) ) . '/languages' );
		Schema::maybe_upgrade();
		// A new version may read content differently (a new builder, a new exclusion): re-read the
		// site once. Unchanged text is not embedded again. ⛔ Only where the index may run
		// (`Queue::allowed()`, checked in start_sweep): reading renders every page through its
		// builder, and 2.3.0 doing it with the chat OFF ran hosted sites out of memory. Marking is
		// one UPDATE, so a site that turns the chat on later still re-reads with this version.
		if ( get_option( 'zinn_chat_version' ) !== ZINN_CHAT_VERSION ) {
			update_option( 'zinn_chat_version', ZINN_CHAT_VERSION, true );
			\ZinnDigital\ZinnChat\Index\Index::mark_all_stale();
			Queue::upgraded();
			add_action( 'init', array( Queue::class, 'start_sweep' ), 30 );
		}

		Capabilities::init();
		Site_Strings::init();
		Mailer::init();
		Rest::init();
		Agent_Rest::init();
		Discuss_Rest::init();
		Widget::init();
		Connect::init();
		Front_Tickets::init();
		Blocks::init();
		Privacy::init();
		Queue::init();
		add_action( 'init', array( Woo::class, 'init' ), 0 );
		Freemius_I18n::register();

		if ( is_admin() ) {
			Admin\Admin::init();
		}

		// The Zinn® updater serves the free house build to Zinn-hosted sites until WordPress.org
		// lists the plugin. It is inert in the premium package (installed as zinn-chat-premium,
		// which our channel does not publish; Freemius updates it) and absent from the
		// WordPress.org build, which removes these lines.
		( new \Zinn_Chat_Updater( ZINN_CHAT_FILE, ZINN_CHAT_VERSION ) )->register();

		// dotorg-omit:begin
		// Zinn Chat Pro is its own package and starts here. The WordPress.org build removes this
		// region: that package has no Pro code and nothing that looks for any.
		self::load_pro();
		// dotorg-omit:end

		/**
		 * Zinn Chat has loaded (the extension point for add-ons).
		 */
		do_action( 'zinn_chat_loaded' );
	}

	// dotorg-omit:begin

	/**
	 * Load the Pro layer when licensed.
	 *
	 * @return void
	 */
	private static function load_pro(): void {
		$dir = __DIR__ . '/pro__premium_only';
		if ( ! is_readable( $dir . '/class-pro.php' ) ) {
			return;
		}
		// The Pro package says when Pro stopped (a trial ended unpaid) instead of going quiet.
		require_once $dir . '/class-lapse.php';
		$on = self::is_pro();
		Pro\Lapse::boot( $on );
		if ( $on ) {
			require_once $dir . '/class-pro.php';
			Pro\Pro::init();
		}
	}
	// dotorg-omit:end

	/**
	 * Activation.
	 *
	 * @return void
	 */
	public static function activate(): void {
		Schema::maybe_upgrade();
		Capabilities::grant();
		if ( Settings::connected() ) {
			Connect::schedule();
		}
		set_transient( 'zinn_chat_activated', 1, MINUTE_IN_SECONDS );
	}

	/**
	 * Deactivation: stop background work, keep data.
	 *
	 * @return void
	 */
	public static function deactivate(): void {
		Connect::unschedule();
		Queue::unschedule();
		delete_transient( 'zinn_chat_sweep_scheduled' );
		delete_transient( 'zinn_chat_retention_scheduled' );
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( 'zinn_chat_retention', null, 'zinn-chat' );
			as_unschedule_all_actions( 'zinn_chat_waiting_ping', null, 'zinn-chat' );
		}
		delete_option( 'zinn_chat_rewrite' );
	}

	/**
	 * Whether another edition (free or Pro) is still installed next to this one, switched on or not.
	 * The editions share their settings and content, so only the last one removed may clean up.
	 *
	 * The folder name does not matter, and the files are read from disk: WordPress caches its list
	 * of plugins while it deletes several at once.
	 *
	 * @param string $plugins_dir The site's plugin directory.
	 * @return bool
	 */
	public static function other_edition_installed( string $plugins_dir ): bool {
		return count( (array) glob( $plugins_dir . '/*/zinn-chat.php' ) ) > 1;
	}

	/**
	 * Uninstall: remove everything this plugin stored — its tables, options, capabilities and
	 * scheduled work. (WordPress calls this only when the owner deletes the plugin.)
	 *
	 * @return void
	 */
	public static function uninstall(): void {
		if ( self::other_edition_installed( WP_PLUGIN_DIR ) ) {
			return;
		}
		self::deactivate();
		Schema::drop();
		Capabilities::revoke();
		foreach ( array( Settings::OPTION, 'zinn_chat_version', 'zinn_chat_presence', 'zinn_chat_licence', 'zinn_chat_caps', 'zinn_chat_rewrite', 'zinn_chat_index_cursor' ) as $option ) {
			delete_option( $option );
		}
		foreach ( array( 'zinn_chat_embed_blocked', 'zinn_chat_last_ai_failure', 'zinn_chat_activated', 'zinn_chat_sweep_scheduled', 'zinn_chat_retention_scheduled', 'zinn_chat_db_error' ) as $transient ) {
			delete_transient( $transient );
		}
		wp_clear_scheduled_hook( 'zinn_chat_licence_check' );
		/**
		 * Zinn Chat is being uninstalled (Pro removes its own data here).
		 */
		do_action( 'zinn_chat_uninstall' );
	}
}

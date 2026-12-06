<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The licence: activation against wingdevs.com and the plugin updates it unlocks.
 *
 * Wing Suite Pro is sold through wingdevs.com, where Easy Digital Downloads +
 * Software Licensing issue the keys, count site activations and host the
 * release files. This class is the plugin's side of that: a Wing Suite →
 * License screen where the key is entered and activated, a daily background
 * check that keeps the stored status fresh, and EDD's standard updater
 * (includes/libs/EDD_SL_Plugin_Updater.php, unmodified) which asks the store
 * for new versions and lets WordPress install them like any other update.
 *
 * A licence never gates features: an expired or missing key only stops updates
 * and support ("keep features after expiry" is the product policy). Nothing
 * here is sent anywhere but the store URL, and the only data that leaves the
 * site is the key, the site URL and the environment type, which EDD needs to
 * count activations.
 *
 * The store is WINGSUITE_PRO_STORE_URL (wing-suite-pro.php; overridable in
 * wp-config.php for a staging store). Certificate checks stay on for the real
 * store and are relaxed only for an override, which is how a local copy of the
 * store with a self-signed certificate can be tested against.
 */
class Wing_Suite_Pro_License {

	/** Option holding the key and the last known status. */
	const OPTION = 'wingsuite_pro_license';

	/** Admin page slug under the Wing Suite menu. */
	const SLUG = 'wingsuite_license';

	/** The download's title in the store; item_name is what EDD matches on. */
	const ITEM_NAME = 'Wing Suite Pro';

	/** How old a stored status may get before it is refreshed in the background. */
	const CHECK_INTERVAL = DAY_IN_SECONDS;

	const NONCE = 'wingsuite_license';

	public function __construct() {
		// The updater has to exist during wp_version_check (cron) for auto-updates.
		add_action( 'init', array( $this, 'init_updater' ) );
		// The updater verifies the store's certificate; a staging override may be self-signed.
		add_filter( 'edd_sl_api_request_verify_ssl', array( __CLASS__, 'ssl_verify' ) );

		if ( is_admin() ) {
			add_filter( 'wingsuite_submenu_pages', array( $this, 'add_page' ) );
			add_action( 'admin_init', array( $this, 'handle_actions' ) );
			add_action( 'admin_init', array( $this, 'maybe_refresh' ) );
			add_action( 'admin_notices', array( $this, 'notices' ) );
		}
	}

	/* Store --------------------------------------------------------------- */

	public static function store_url() {
		return untrailingslashit( (string) WINGSUITE_PRO_STORE_URL );
	}

	/** The default store needs a valid certificate; an override is a staging copy. */
	public static function ssl_verify() {
		return 'https://wingdevs.com' === self::store_url();
	}

	/** Where the customer manages the key, the sites it is active on and the download. */
	public static function account_url() {
		return 'https://wingdevs.com/order-history/';
	}

	/**
	 * One licensing call to the store.
	 *
	 * @param string $action activate_license | deactivate_license | check_license.
	 * @param string $key    The licence key.
	 * @return object|WP_Error Decoded JSON answer or a transport error.
	 */
	private static function api( $action, $key ) {
		$response = wp_remote_post(
			self::store_url(),
			array(
				'timeout'   => 15,
				'sslverify' => self::ssl_verify(),
				'body'      => array(
					'edd_action'  => $action,
					'license'     => $key,
					'item_name'   => rawurlencode( self::ITEM_NAME ),
					'url'         => home_url(),
					'environment' => function_exists( 'wp_get_environment_type' ) ? wp_get_environment_type() : 'production',
				),
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		if ( 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return new WP_Error( 'wingsuite_license_http', sprintf( /* translators: %d: HTTP status */ __( 'The licence server answered with HTTP %d. Please try again in a minute.', 'wing-suite-pro' ), (int) wp_remote_retrieve_response_code( $response ) ) );
		}
		$data = json_decode( wp_remote_retrieve_body( $response ) );
		if ( ! is_object( $data ) ) {
			return new WP_Error( 'wingsuite_license_bad', __( 'The licence server gave an unexpected answer. Please try again in a minute.', 'wing-suite-pro' ) );
		}
		return $data;
	}

	/* State ---------------------------------------------------------------- */

	/**
	 * The stored licence record.
	 *
	 * @return array {key, status, expires, limit, site_count, checked, message}
	 */
	public static function get() {
		$defaults = array(
			'key'        => '',
			'status'     => '',      // valid | expired | disabled | invalid | inactive | site_inactive | item_name_mismatch | no_activations_left | missing | ''
			'expires'    => '',      // 'lifetime' or 'Y-m-d H:i:s'
			'limit'      => 0,
			'site_count' => 0,
			'checked'    => 0,
			'message'    => '',
		);
		return wp_parse_args( (array) get_option( self::OPTION, array() ), $defaults );
	}

	private static function save( array $record ) {
		update_option( self::OPTION, array_merge( self::get(), $record ), false );
	}

	public static function key() {
		return (string) self::get()['key'];
	}

	public static function is_valid() {
		return 'valid' === self::get()['status'];
	}

	/** Folds an EDD answer into the record; also used for check_license, whose shape is the same. */
	private static function store_answer( $data ) {
		$status = isset( $data->license ) ? sanitize_key( (string) $data->license ) : '';
		if ( empty( $data->success ) && ! empty( $data->error ) ) {
			$status = sanitize_key( (string) $data->error );
		}
		self::save( array(
			'status'     => $status,
			'expires'    => isset( $data->expires ) ? sanitize_text_field( (string) $data->expires ) : '',
			'limit'      => isset( $data->license_limit ) ? (int) $data->license_limit : 0,
			'site_count' => isset( $data->site_count ) ? (int) $data->site_count : 0,
			'checked'    => time(),
			'message'    => self::describe( $status, isset( $data->expires ) ? (string) $data->expires : '' ),
		) );
		return $status;
	}

	/** A sentence for a status code. */
	public static function describe( $status, $expires = '' ) {
		switch ( $status ) {
			case 'valid':
				return __( 'Your licence is active on this site. Updates and support are on.', 'wing-suite-pro' );
			case 'expired':
				$date = ( '' !== $expires && 'lifetime' !== $expires ) ? date_i18n( get_option( 'date_format' ), strtotime( $expires ) ) : '';
				return $date
					? sprintf( /* translators: %s: date */ __( 'Your licence expired on %s. Pro keeps working; renew it to receive updates and support again.', 'wing-suite-pro' ), $date )
					: __( 'Your licence has expired. Pro keeps working; renew it to receive updates and support again.', 'wing-suite-pro' );
			case 'disabled':
			case 'revoked':
				return __( 'This licence key has been disabled.', 'wing-suite-pro' );
			case 'missing':
			case 'invalid':
			case 'key_mismatch':
				return __( 'This licence key is not valid. Copy it exactly as it appears in your purchase e-mail.', 'wing-suite-pro' );
			case 'inactive':
			case 'site_inactive':
			case 'deactivated':
				return __( 'The licence is not active on this site.', 'wing-suite-pro' );
			case 'item_name_mismatch':
				return __( 'This key belongs to a different product.', 'wing-suite-pro' );
			case 'no_activations_left':
				return __( 'This licence is already active on as many sites as it allows. Deactivate another site under Order History on wingdevs.com, or upgrade the licence.', 'wing-suite-pro' );
			case '':
				return '';
			default:
				return __( 'The licence could not be checked. Please try again in a minute.', 'wing-suite-pro' );
		}
	}

	/* Updater ------------------------------------------------------------- */

	public function init_updater() {
		// Needed for auto-updates during the wp_version_check cron as well as for admins.
		$doing_cron = defined( 'DOING_CRON' ) && DOING_CRON;
		if ( ! $doing_cron && ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( ! class_exists( 'EDD_SL_Plugin_Updater' ) ) {
			require_once plugin_dir_path( __FILE__ ) . 'libs/EDD_SL_Plugin_Updater.php';
		}
		new EDD_SL_Plugin_Updater(
			self::store_url(),
			WING_SUITE_PRO_FILE,
			array(
				'version'   => Wing_Suite_Pro::VERSION,
				'license'   => self::key(),
				'item_name' => self::ITEM_NAME,
				'author'    => 'WingDevs',
				'beta'      => false,
			)
		);
	}

	/* Background refresh --------------------------------------------------- */

	/** Re-checks a stored key about once a day so the screen and the notices stay true. */
	public function maybe_refresh() {
		$record = self::get();
		if ( '' === $record['key'] || ( time() - (int) $record['checked'] ) < self::CHECK_INTERVAL || wp_doing_ajax() ) {
			return;
		}
		self::save( array( 'checked' => time() ) ); // first, so a slow or failing store is not asked on every request
		$data = self::api( 'check_license', $record['key'] );
		if ( ! is_wp_error( $data ) ) {
			self::store_answer( $data );
		}
	}

	/* Admin screen --------------------------------------------------------- */

	public function add_page( $pages ) {
		$pages[] = array(
			'parent_slug' => 'wingsuite_welcome',
			'page_title'  => __( 'License', 'wing-suite-pro' ),
			'menu_title'  => __( 'License', 'wing-suite-pro' ),
			'capability'  => 'manage_options',
			'menu_slug'   => self::SLUG,
			'function'    => array( $this, 'render' ),
		);
		return $pages;
	}

	public static function page_url() {
		return admin_url( 'admin.php?page=' . self::SLUG );
	}

	/** Activate / deactivate / check, posted from the screen. */
	public function handle_actions() {
		if ( empty( $_POST['wingsuite_license_action'] ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		check_admin_referer( self::NONCE, self::NONCE );

		$action = sanitize_key( wp_unslash( $_POST['wingsuite_license_action'] ) );
		$key    = isset( $_POST['wingsuite_license_key'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['wingsuite_license_key'] ) ) ) : self::key();
		$notice = '';
		$type   = 'success';

		if ( 'deactivate' === $action ) {
			$stored = self::key();
			if ( '' !== $stored ) {
				$data = self::api( 'deactivate_license', $stored );
				if ( is_wp_error( $data ) ) {
					$notice = $data->get_error_message();
					$type   = 'error';
				}
			}
			// The key is kept so it can be activated again with one click; only the activation goes.
			self::save( array( 'status' => 'inactive', 'site_count' => 0, 'checked' => time(), 'message' => '' ) );
			if ( '' === $notice ) {
				$notice = __( 'The licence was deactivated for this site.', 'wing-suite-pro' );
			}
		} elseif ( 'remove' === $action ) {
			$stored = self::key();
			if ( '' !== $stored && self::is_valid() ) {
				self::api( 'deactivate_license', $stored ); // free the activation on the way out; the answer does not matter
			}
			delete_option( self::OPTION );
			$notice = __( 'The licence key was removed from this site.', 'wing-suite-pro' );
		} elseif ( '' === $key ) {
			$notice = __( 'Please enter your licence key.', 'wing-suite-pro' );
			$type   = 'error';
		} else {
			if ( $key !== self::key() ) {
				self::save( array( 'key' => $key, 'status' => '', 'expires' => '', 'limit' => 0, 'site_count' => 0, 'message' => '' ) );
			}
			$data = self::api( 'check' === $action ? 'check_license' : 'activate_license', $key );
			if ( is_wp_error( $data ) ) {
				$notice = $data->get_error_message();
				$type   = 'error';
			} else {
				$status = self::store_answer( $data );
				$notice = self::describe( $status, isset( $data->expires ) ? (string) $data->expires : '' );
				$type   = 'valid' === $status ? 'success' : 'error';
			}
		}

		set_transient( 'wingsuite_license_notice_' . get_current_user_id(), array( 'type' => $type, 'text' => $notice ), 60 );
		wp_safe_redirect( self::page_url() );
		exit;
	}

	/** The screen's own result message (one shot) and the standing reminder on Wing Suite screens. */
	public function notices() {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		if ( self::SLUG === $page ) {
			$flash = get_transient( 'wingsuite_license_notice_' . get_current_user_id() );
			if ( is_array( $flash ) && '' !== $flash['text'] ) {
				delete_transient( 'wingsuite_license_notice_' . get_current_user_id() );
				printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', 'success' === $flash['type'] ? 'success' : 'error', esc_html( $flash['text'] ) );
			}
			return;
		}

		// A reminder on the plugin's other screens and the Plugins list only, never site-wide.
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$on_plugins = $screen && 'plugins' === $screen->id;
		if ( ! $on_plugins && ( '' === $page || 0 !== strpos( $page, 'wingsuite_' ) ) ) {
			return;
		}
		if ( ! current_user_can( 'manage_options' ) || self::is_valid() ) {
			return;
		}
		$record = self::get();
		$text   = '' === $record['key']
			? __( 'Wing Suite Pro: enter your licence key to receive updates and support.', 'wing-suite-pro' )
			: sprintf( /* translators: %s: status sentence */ __( 'Wing Suite Pro licence: %s', 'wing-suite-pro' ), self::describe( $record['status'], $record['expires'] ) );
		printf(
			'<div class="notice notice-warning"><p>%s <a href="%s">%s</a></p></div>',
			esc_html( $text ),
			esc_url( self::page_url() ),
			esc_html__( 'Open the License screen', 'wing-suite-pro' )
		);
	}

	/** The License screen. */
	public function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$record  = self::get();
		$valid   = 'valid' === $record['status'];
		$has_key = '' !== $record['key'];
		$expires = $record['expires'];
		if ( 'lifetime' === $expires ) {
			$expires_text = __( 'Never (lifetime licence)', 'wing-suite-pro' );
		} elseif ( '' !== $expires && strtotime( $expires ) ) {
			$expires_text = date_i18n( get_option( 'date_format' ), strtotime( $expires ) );
		} else {
			$expires_text = '';
		}
		$pill = $valid ? 'green' : ( $has_key ? 'amber' : '' );
		$label = $valid ? __( 'Active', 'wing-suite-pro' ) : ( $has_key ? ( 'expired' === $record['status'] ? __( 'Expired', 'wing-suite-pro' ) : __( 'Not active', 'wing-suite-pro' ) ) : __( 'No key yet', 'wing-suite-pro' ) );
		?>
		<div class="wrap wingsuite-license">
			<h1><?php esc_html_e( 'Wing Suite Pro License', 'wing-suite-pro' ); ?></h1>
			<p class="wingsuite-license__lead"><?php esc_html_e( 'Your licence key switches on plugin updates and support. Every Pro feature works with or without it.', 'wing-suite-pro' ); ?></p>

			<div class="wingsuite-license__grid">
				<div class="wsp-card wingsuite-license__card">
					<form method="post" action="<?php echo esc_url( self::page_url() ); ?>">
						<?php wp_nonce_field( self::NONCE, self::NONCE ); ?>
						<label for="wingsuite_license_key" class="wingsuite-license__label"><?php esc_html_e( 'Licence key', 'wing-suite-pro' ); ?></label>
						<div class="wingsuite-license__row">
							<input type="text" id="wingsuite_license_key" name="wingsuite_license_key" class="regular-text code" value="<?php echo esc_attr( $record['key'] ); ?>" autocomplete="off" spellcheck="false" <?php echo $valid ? 'readonly' : ''; ?> placeholder="<?php esc_attr_e( 'Paste the key from your purchase e-mail', 'wing-suite-pro' ); ?>">
							<?php if ( $pill ) : ?>
								<span class="wsp-pill wsp-pill--<?php echo esc_attr( $pill ? $pill : 'none' ); ?>"><?php echo esc_html( $label ); ?></span>
							<?php endif; ?>
						</div>
						<?php if ( '' !== $record['message'] ) : ?>
							<p class="wingsuite-license__status <?php echo $valid ? 'is-good' : 'is-bad'; ?>"><?php echo esc_html( $record['message'] ); ?></p>
						<?php endif; ?>
						<p class="wingsuite-license__actions">
							<?php if ( $valid ) : ?>
								<button type="submit" class="button" name="wingsuite_license_action" value="deactivate"><?php esc_html_e( 'Deactivate on this site', 'wing-suite-pro' ); ?></button>
								<button type="submit" class="button" name="wingsuite_license_action" value="check"><?php esc_html_e( 'Check again', 'wing-suite-pro' ); ?></button>
							<?php else : ?>
								<button type="submit" class="button button-primary" name="wingsuite_license_action" value="activate"><?php esc_html_e( 'Activate licence', 'wing-suite-pro' ); ?></button>
								<?php if ( $has_key ) : ?>
									<button type="submit" class="button-link wingsuite-license__remove" name="wingsuite_license_action" value="remove"><?php esc_html_e( 'Remove key', 'wing-suite-pro' ); ?></button>
								<?php endif; ?>
							<?php endif; ?>
						</p>
					</form>

					<?php if ( $has_key && ( $valid || 'expired' === $record['status'] ) ) : ?>
						<dl class="wingsuite-license__facts">
							<?php if ( '' !== $expires_text ) : ?>
								<dt><?php esc_html_e( 'Updates and support until', 'wing-suite-pro' ); ?></dt>
								<dd><?php echo esc_html( $expires_text ); ?></dd>
							<?php endif; ?>
							<dt><?php esc_html_e( 'Sites', 'wing-suite-pro' ); ?></dt>
							<dd>
								<?php
								if ( (int) $record['limit'] > 0 ) {
									/* translators: 1: sites in use, 2: sites allowed */
									echo esc_html( sprintf( __( '%1$d of %2$d in use', 'wing-suite-pro' ), (int) $record['site_count'], (int) $record['limit'] ) );
								} else {
									/* translators: %d: sites in use */
									echo esc_html( sprintf( __( '%d in use, unlimited', 'wing-suite-pro' ), (int) $record['site_count'] ) );
								}
								?>
							</dd>
						</dl>
					<?php endif; ?>
				</div>

				<div class="wsp-card wingsuite-license__help">
					<h2><?php esc_html_e( 'Where is my key?', 'wing-suite-pro' ); ?></h2>
					<p><?php esc_html_e( 'In the purchase e-mail from WingDevs, and any time under Order History on wingdevs.com with the e-mail address you bought with. That page also lists the sites the licence is active on and holds the latest download.', 'wing-suite-pro' ); ?></p>
					<p><a class="button" href="<?php echo esc_url( self::account_url() ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Open Order History', 'wing-suite-pro' ); ?></a></p>
					<h2><?php esc_html_e( 'Renewals and billing', 'wing-suite-pro' ); ?></h2>
					<p><?php esc_html_e( 'Yearly licences renew automatically through our payment partner, Freemius. Invoices, the payment method and cancellation are under "Billing, invoices and renewals" on the same Order History page.', 'wing-suite-pro' ); ?></p>
					<h2><?php esc_html_e( 'Moving to a new site', 'wing-suite-pro' ); ?></h2>
					<p><?php esc_html_e( 'Deactivate the licence here first, then activate it on the new site. A site that is gone can also be removed under Order History.', 'wing-suite-pro' ); ?></p>
				</div>
			</div>
		</div>
		<?php
	}
}

<?php

// If this file is called directly, abort.
defined( 'WPINC' ) || die( 'Process terminated.' );

/**
 * Class WP_Persistent_login
 *
 * @since 2.0.0
 */
class WP_Persistent_Login {


	public int $expiration;
	public ?string $device_id = NULL;
	public ?int $device_id_expiration = NULL;

	/**
	 * The device ID used for this request.
	 *
	 * Shared by every instance of this class, so the cookie, the session data and
	 * the login history table always store the same ID.
	 *
	 * @var string|null
	 */
	private static $request_device_id = NULL;

	/**
	 * The "remember me" choice submitted with the login that is being processed.
	 *
	 * NULL means that no login form has been submitted in this request.
	 *
	 * @var bool|null
	 */
	private static $pending_remember = NULL;

	/**
	 * The user and "remember me" choice of the login cookie that is being created.
	 *
	 * WordPress works out how long a login lasts just before it creates the session, so the
	 * choice is kept here until the session is there to store it with.
	 *
	 * @var array|null
	 */
	private static $new_session_remember = NULL;

	/**
	 * The user who logged in with a form in this request, and the "remember me" choice they made on it.
	 *
	 * @var array|null
	 */
	private static $login_choice = NULL;

	/**
	 * The user whose login cookie was sent with this request, and if that login is remembered.
	 *
	 * @var array|null
	 */
	private static $request_choice = NULL;

	/**
	 * The session token of the last login cookie that was created in this request.
	 *
	 * @var string|null
	 */
	private static $new_cookie_token = NULL;


    /**
	 * Initialize the class and set its properties.
	 *
	 * We register all our common hooks here.
	 *
	 * @since  2.0.0
	 * @access public
	 *
	 * @return void
	 */
	public function __construct() {

		// set the default expiration time and read the device cookie
		$this->init_device_cookie();

		// Check if persistent login feature is enabled
		if( !$this->is_persistent_login_enabled() ) {
			return; // stop processing if persistent login is not enabled
		}

		// set a cookie with a unique identifier for the device when a user logs in.
		add_action( 'wp_login', array( $this, 'set_device_uuid_cookie' ), 10, 2 );
		
		// set the expiration time when a user logs in
		add_filter( 'auth_cookie_expiration', array( $this, 'set_login_expiration' ), 10, 3 );

		// note if the visitor is remembered, before anything can end their session
		add_action( 'set_current_user', array( $this, 'note_request_choice' ), 5, 0 );
		add_action( 'wp_logout', array( $this, 'clear_request_choice' ), 10, 0 );

		// note when the browser is given another login
		add_action( 'set_logged_in_cookie', array( $this, 'note_new_cookie' ), 10, 6 );

		// increase the cookie time when a user revisits
		add_action( 'set_current_user', array( $this, 'update_auth_cookie' ), 10, 0 );

		// update the device UUID cookie expiration time when a user logs in again to keep the cookie alive
		add_action( 'set_current_user', array( $this, 'update_device_uuid_cookie_expiration' ), 20, 0 );

		// add device_id to the session tokens when a user logs in
		add_filter( 'attach_session_information', array( $this, 'update_session_tokens_with_device_id' ), 10, 2 );

		// store the remember me choice with each new session, so devices don't affect each other
		add_filter( 'auth_cookie_expiration', array( $this, 'note_new_session_remember' ), 10, 3 );
		add_filter( 'attach_session_information', array( $this, 'add_remember_to_session' ), 10, 2 );

		// note the choice made on the login form, some logins are paused or given a second session
		add_filter( 'secure_signon_cookie', array( $this, 'remember_me_meta' ), 20, 2 ); 
		add_action( 'wp_login', array( $this, 'keep_remember_me_choice' ), 1, 2 );
		add_action( 'wp_login_failed', array( $this, 'clear_remember_me_choice' ), 10, 0 );

		// pre-check the remember me box
		add_action( 'wp_footer', array( $this, 'precheck_remember_me' ) );
		add_filter( 'login_footer', array( $this, 'precheck_remember_me' ) );
		
		// logout management
		add_action( 'clear_auth_cookie', array( $this, 'logout' ) );

		// woocommerce auto remember users on register
		add_filter( 'woocommerce_login_credentials', array( $this, 'woocommerce_remember_on_login' ), 20, 1 );

		// add support for persistent login with WP Web WooCommerce Social Login
		add_action('woo_slg_login_user_authenticated', array( $this, 'wpweb_woocommerce_remember_on_login' ), 20, 2 );

	}



	/**
	 * is_persistent_login_enabled
	 *
	 * Checks if the persistent login feature is switched on.
	 *
	 * @since 3.1.7
	 * @return bool
	 */
	protected function is_persistent_login_enabled() {

		$feature_options = get_option( 'persistent_login_feature_flags', array() );

		return isset($feature_options['enablePersistentLogin']) && $feature_options['enablePersistentLogin'] === '1';

	}


	/**
	 * init_device_cookie
	 *
	 * Sets the default expiration time and reads the device ID from the visitor's cookie.
	 * The cookie can be edited by the visitor, so each value is validated before it's used.
	 *
	 * @since 3.1.7
	 * @return void
	 */
	protected function init_device_cookie() {

		// set the default expiration time to 1 year
		$this->expiration = YEAR_IN_SECONDS;

		// defaults for visitors without a usable cookie, the device ID is generated when it's first needed
		$this->device_id = NULL;
		$this->device_id_expiration = time() + $this->expiration;

		if( !isset($_COOKIE['wppl_device_id']) || !is_string($_COOKIE['wppl_device_id']) ) {
			return;
		}

		$cookie = json_decode( wp_unslash( $_COOKIE['wppl_device_id'] ) );
		$device_id = $cookie->data->wppl_device_id ?? NULL;

		// device IDs are always created with wp_generate_uuid4(), so ignore anything else
		if( !is_string($device_id) || !wp_is_uuid( $device_id, 4 ) ) {
			return;
		}

		$this->device_id = $device_id;

		// an unknown expiration is stored as NULL, which causes the cookie to be refreshed
		$cookie_expiration = $cookie->expiry ?? NULL;
		$this->device_id_expiration = is_numeric($cookie_expiration) ? (int) $cookie_expiration : NULL;

	}


	/**
	 * ensure_device_id
	 *
	 * Returns the device ID for this request and creates one if the visitor doesn't have one yet.
	 *
	 * @since 3.1.7
	 * @return string
	 */
	protected function ensure_device_id() {

		if( self::$request_device_id === NULL ) {
			self::$request_device_id = $this->device_id !== NULL ? $this->device_id : wp_generate_uuid4();
		}

		$this->device_id = self::$request_device_id;

		return $this->device_id;

	}


	/**
	 * is_session_owner
	 *
	 * Checks that the login cookie sent with this request is genuine and belongs to the given user.
	 *
	 * The current user isn't always the person who sent the request. Other plugins can switch
	 * users temporarily, and API requests can be authenticated without a cookie. Cookies and
	 * sessions must only be renewed when this check passes.
	 *
	 * @since 3.1.7
	 * @param  int $user_id
	 * @return bool
	 */
	protected function is_session_owner( $user_id ) {

		$user_id = (int) $user_id;

		if( $user_id < 1 ) {
			return false;
		}

		return (int) wp_validate_auth_cookie( '', 'logged_in' ) === $user_id;

	}


	/**
	 * get_request_ip
	 *
	 * @since 3.1.7
	 * @return string The visitor's IP address, or an empty string if it isn't valid.
	 */
	protected function get_request_ip() {

		$ip = isset($_SERVER['REMOTE_ADDR']) ? wp_unslash( $_SERVER['REMOTE_ADDR'] ) : '';

		return filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';

	}


	/**
	 * get_request_user_agent
	 *
	 * The database refuses values that are too long or badly encoded, which would leave the
	 * login out of the login history. Keep printable ASCII only and trim to the column length.
	 *
	 * @since 3.1.7
	 * @return string
	 */
	protected function get_request_user_agent() {

		$user_agent = isset($_SERVER['HTTP_USER_AGENT']) ? wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) : '';
		$user_agent = (string) preg_replace( '/[^\x20-\x7E]/', '', $user_agent );

		return substr( $user_agent, 0, 255 );

	}


	/**
	 * create_device_uuid_cookie
	 * 
	 * Either creates a new device UUID cookie or updates the existing one with a new expiration time.
	 */
	public function create_device_uuid_cookie() {

		// make sure there's a device ID to store and move its expiration forward
		$device_id = $this->ensure_device_id();
		$this->device_id_expiration = time() + $this->expiration;

		$data = (object) array( "wppl_device_id" => $device_id );
		$cookieData = (object) array( "data" => $data, "expiry" => $this->device_id_expiration );

		// cookies can't be sent once the page has started to output
		if( !headers_sent() ) {
			setcookie(
				'wppl_device_id',
				wp_json_encode( $cookieData ),
				$this->device_id_expiration,
				COOKIEPATH,
				COOKIE_DOMAIN,
				is_ssl(),
				true
			);
		}

		return $device_id;

	}


	/**
	 * set_device_uuid_cookie
	 */
	public function set_device_uuid_cookie($user_login, $user) {

		// update existing cookie or create a new cookie if the device ID is not set
		$this->create_device_uuid_cookie();
		
	}

	/**
	 * update_device_uuid_cookie_expiration
	 */
	public function update_device_uuid_cookie_expiration() {

		// 1. Handle logged-in users who do NOT have a valid device_id cookie yet
		if ( $this->device_id === NULL && is_user_logged_in() ) {

			$user_id = get_current_user_id();

			// Only backfill an existing session that belongs to this user. New logins are handled
			// by the wp_login hook, so that users are still told about logins from new devices.
			if ( ! $this->is_session_owner( $user_id ) ) {
				return;
			}

			// Concurrency Lock: Prevent multiple background requests from running this simultaneously
			// if ( get_transient( 'wppl_backfill_lock_' . $user_id ) ) {
			// 	return;
			// }
			// set_transient( 'wppl_backfill_lock_' . $user_id, 'locked', 10 ); // Lock for 10 seconds

			// Runtime Loop Lock: Stop recursion loops or multiple hooks in the same request thread
			static $is_processing = false;
			if ( $is_processing ) {
				return;
			}
			$is_processing = true;

			// Generate a fresh cookie, this also generates the device_id
			$this->create_device_uuid_cookie();
			
			// Update their active session data in the DB so it includes this new device_id
			$manager = WP_Session_Tokens::get_instance( $user_id );
			$cookie  = wp_parse_auth_cookie( '', 'logged_in' );
			
			if ( $cookie && ! empty( $cookie['token'] ) ) {
				$session = $manager->get( $cookie['token'] );
				if ( $session ) {
					$session['wppl_device_id'] = $this->device_id;
					$manager->update( $cookie['token'], static::add_site_to_session( $session ) );
				}
			}

			// Backfill the custom login history table so history features don't break
			global $wpdb;
			$history_table = $wpdb->prefix . 'wppl_login_history';

			// Verify table exists before inserting to avoid crashes during updates
			$table_exists = $wpdb->get_var( $wpdb->prepare( "SHOW TABLES LIKE %s", $wpdb->esc_like( $history_table ) ) );

			if ( $table_exists ) {
				// Check if a record already exists to prevent duplicate rows on page refreshes
				$record_exists = $wpdb->get_var( $wpdb->prepare(
					"SELECT COUNT(*) FROM $history_table WHERE user_id = %d AND device_id = %s",
					$user_id,
					$this->device_id
				) );

				if ( ! $record_exists ) {
					$wpdb->insert(
						$history_table,
						array(
							'user_id'    => $user_id,
							'device_id'  => $this->device_id,
							'user_agent' => $this->get_request_user_agent(),
							'ip'         => $this->get_request_ip(),
							'created_at' => current_time( 'mysql' )
						),
						array( '%d', '%s', '%s', '%s', '%s' )
					);
				}
			}

			// Release the lock
			// delete_transient( 'wppl_backfill_lock_' . $user_id );
			
			return;
		}

		// 2. Handle users who already have a valid device_id cookie
		if ( $this->device_id !== NULL ) {

			$does_cookie_need_updating = $this->does_cookie_need_updating( $this->device_id_expiration );

			if( $does_cookie_need_updating == true ) {
				$this->create_device_uuid_cookie();
			}

		}

	}


	/**
	 * update_session_tokens_with_device_id
	 *  
	 * Sets a cookie with a unique identifier for the device. This is used to identify the device for active login management and login history features.
	 * 
	 * @param array $session_data The session data array that will be stored in the database for the current session.
	 * @param int $user_id The ID of the user who is logging in.
	 */
	public function update_session_tokens_with_device_id($session_data, $user_id) {

		$session_data['wppl_device_id'] = $this->ensure_device_id(); // add the device ID to the session data
		$session_data['wppl_site'] = self::get_site_id(); // the site whose login cookie uses this session, as sites can share their users

		return $session_data;

	}


	/**
	 * get_site_id
	 *
	 * Identifies the login cookie of this site. The sites of a network have the same COOKIEHASH, and
	 * only share a login if the cookie has the same domain and path as well.
	 *
	 * @since 3.1.7
	 * @return string
	 */
	protected static function get_site_id() {
		return hash( 'sha256', COOKIEHASH . '|' . COOKIE_DOMAIN . '|' . COOKIEPATH );
	}


	/**
	 * add_site_to_session
	 *
	 * Notes that this site is giving the browser a cookie for a session that already exists.
	 *
	 * Sessions from before 3.1.7 don't have a site yet. If sites can share their users, another one may
	 * have created the session, so the site has to stay unknown.
	 *
	 * The site is emptied if the session belongs to another one. Both then have a cookie for it, so a new
	 * login on one of them doesn't replace it.
	 *
	 * @since 3.1.7
	 * @param  array $session
	 * @return array
	 */
	protected static function add_site_to_session( $session ) {

		if( !isset($session['wppl_site']) ) {
			if( !static::can_sites_share_users() ) {
				$session['wppl_site'] = self::get_site_id();
			}
		} elseif( $session['wppl_site'] !== self::get_site_id() ) {
			$session['wppl_site'] = '';
		}

		return $session;

	}


	/**
	 * is_from_another_site
	 *
	 * Checks if two sessions of a user belong to sites that each have their own login cookie.
	 *
	 * The site isn't known for sessions from before 3.1.7. Those are only treated as another site's
	 * if that's possible, so that updating the plugin doesn't log anybody out.
	 *
	 * @since 3.1.7
	 * @param  array $session
	 * @param  array $other_session
	 * @return bool
	 */
	public static function is_from_another_site( $session, $other_session ) {

		if( isset($session['wppl_site'], $other_session['wppl_site']) ) {
			// an empty site means that several sites use the session, see add_site_to_session()
			return $session['wppl_site'] === '' || $session['wppl_site'] !== $other_session['wppl_site'];
		}

		return static::can_sites_share_users();

	}


	/**
	 * can_sites_share_users
	 *
	 * @since 3.1.7
	 * @return bool
	 */
	protected static function can_sites_share_users() {
		return is_multisite() || defined( 'CUSTOM_USER_TABLE' ) || defined( 'CUSTOM_USER_META_TABLE' );
	}


	/**
	 * Get the login expiration time for a specific user based on their role and persistent login settings.
	 *
	 * @since  2.0.0
	 * @access protected
	 *
	 * @param int $user_id The ID of the user.
	 *
	 * @return int The login expiration time in seconds.
	 */
	protected function get_user_login_expiration($user_id) {

		return $this->expiration;

	}


	/**
	 * set_login_expiration
	 * 
	 * Adjust the login expiration time if the user selected to be remembered.
	 *
	 * @param  int $expiration
	 * @param  int $user_id
	 * @param  bool $remember
	 * @return int $expiration
	 */
	public function set_login_expiration( $expiration, $user_id, $remember ) {
			
		// the the user wants to be remembered, set the expiration time to 1 year
		if( $remember ) :
						
			// default expiration time to 1 year
			$expiration = $this->expiration;
												
		endif;
	  
		/**
		 * Filter hook to change the expiration time manually
		 *
		 * @param int $expiration Expiration time in seconds.
		 * @param int $user_id The current Users ID.
		 * @param bool $remember Boolean value for if the user selected to be remembered.
		 *
		 * @since 1.4.0
		 */
		return apply_filters( 'wp_persistent_login_auth_cookie_expiration', $expiration, $user_id, $remember );
	  
	}



	
	/**
	 * remember_me_meta
	 * 
	 * Notes if the user has asked to be remembered.
	 *
	 * This filter runs before the password has been checked, so nothing can be saved here.
	 * The choice is only needed in this request, to resume a login that has to be paused or for
	 * plugins that create another session for the user who has just logged in.
	 *
	 * @param  bool $secure_cookie
	 * @param  array $credentials
	 * @return bool
	 */
	public function remember_me_meta( $secure_cookie, $credentials ) { 

		if( !empty($credentials['user_login']) ) {
			self::$pending_remember = !empty( $credentials['remember'] );
			self::$login_choice = NULL; // a new login has its own choice
		}

		return $secure_cookie;

	} 


	/**
	 * note_new_session_remember
	 *
	 * Notes if the login cookie that is being created should be remembered.
	 * The duration isn't changed, this filter is only used to find out what WordPress was asked to do.
	 *
	 * @since 3.1.7
	 * @param  int $expiration
	 * @param  int $user_id
	 * @param  bool $remember
	 * @return int
	 */
	public function note_new_session_remember( $expiration, $user_id = 0, $remember = false ) {

		self::$new_session_remember = array(
			'user_id'  => (int) $user_id,
			'remember' => (bool) $remember
		);

		return $expiration;

	}


	/**
	 * add_remember_to_session
	 *
	 * Stores the remember me choice with the session it was made for.
	 *
	 * @since 3.1.7
	 * @param  array $session_data The data that will be stored for the new session.
	 * @param  int $user_id
	 * @return array
	 */
	public function add_remember_to_session( $session_data, $user_id ) {

		// this runs again if another copy of this class has been created, when the choice has already been used
		if( isset($session_data['wppl_remember']) ) {
			return $session_data;
		}

		$choice = self::$new_session_remember;
		self::$new_session_remember = NULL;

		// sessions can be created without a login cookie, those are not remembered
		$session_data['wppl_remember'] = is_array($choice) && $choice['user_id'] === (int) $user_id
			&& ( $choice['remember'] || $this->is_user_already_remembered( $user_id ) );

		return $session_data;

	}


	/**
	 * is_user_already_remembered
	 *
	 * Checks if a new session replaces one that is remembered in the same browser.
	 *
	 * WordPress creates a new session without "remember me" when a logged in user opens the login page of a
	 * network. Some plugins do the same straight after a login. The user hasn't changed their mind, so they
	 * must not stop being remembered.
	 *
	 * @since 3.1.7
	 * @param  int $user_id
	 * @return bool
	 */
	protected function is_user_already_remembered( $user_id ) {

		// a login form is being processed, so the choice made on it counts
		if( self::$pending_remember !== NULL ) {
			return self::$pending_remember;
		}

		// the user logged in with a form earlier in this request
		if( is_array(self::$login_choice) && self::$login_choice['user_id'] === (int) $user_id ) {
			return self::$login_choice['remember'];
		}

		// Nobody used a form, so look at the session the browser had when it sent this request.
		// The token is secret, so it only finds a session if it's one of this user's own.
		$cookie = wp_parse_auth_cookie( '', 'logged_in' );
		if( $cookie && $this->is_session_remembered( $user_id, $cookie['token'] ) ) {
			return true;
		}

		// the session may have been ended earlier in this request, for example after changing a password
		return is_array(self::$request_choice) && self::$request_choice['user_id'] === (int) $user_id
			&& self::$request_choice['remember'];

	}


	/**
	 * note_request_choice
	 *
	 * Notes if the login that was sent with this request is remembered.
	 *
	 * The cookie isn't verified here. The token in it is secret, and the note is only used for users
	 * that something else logs in.
	 *
	 * @since 3.1.7
	 * @return void
	 */
	public function note_request_choice() {

		$user_id = get_current_user_id();
		$cookie = wp_parse_auth_cookie( '', 'logged_in' );

		if( self::$request_choice !== NULL || !$user_id || !$cookie ) {
			return;
		}

		// other plugins can switch users, so only note the user that this session belongs to
		if( WP_Session_Tokens::get_instance( $user_id )->get( $cookie['token'] ) ) {
			self::$request_choice = array(
				'user_id'  => $user_id,
				'remember' => $this->is_session_remembered( $user_id, $cookie['token'] )
			);
		}

	}


	/**
	 * clear_request_choice
	 *
	 * Forgets the choice when a user logs out, as the next login has its own.
	 *
	 * @since 3.1.7
	 * @return void
	 */
	public function clear_request_choice() {
		self::$request_choice = NULL;
	}


	/**
	 * note_new_cookie
	 *
	 * Remembers which session the browser was last given a login cookie for.
	 *
	 * @since 3.1.7
	 * @param  string $cookie
	 * @param  int $expire
	 * @param  int $expiration
	 * @param  int $user_id
	 * @param  string $scheme
	 * @param  string $token
	 * @return void
	 */
	public function note_new_cookie( $cookie, $expire, $expiration, $user_id, $scheme, $token = '' ) {
		self::$new_cookie_token = $token;
	}


	/**
	 * is_session_remembered
	 *
	 * Checks if the user asked to be remembered when they started this session.
	 *
	 * @since 3.1.7
	 * @param  int $user_id
	 * @param  string $session_token
	 * @return bool
	 */
	protected function is_session_remembered( $user_id, $session_token ) {

		$session = WP_Session_Tokens::get_instance( $user_id )->get( $session_token );

		if( !is_array($session) ) {
			return false;
		}

		if( isset($session['wppl_remember']) ) {
			return $session['wppl_remember'] === true;
		}

		return $this->is_older_session_remembered( $user_id, $session );

	}


	/**
	 * is_older_session_remembered
	 *
	 * Works out if a session is remembered when that wasn't stored with it. These sessions are from
	 * before 3.1.7, or were created while persistent login was switched off.
	 *
	 * Logins last longer when "remember me" is ticked, so the length of the session shows what was
	 * chosen. WordPress does the same when a user changes their password.
	 *
	 * @since 3.1.7
	 * @param  int $user_id
	 * @param  array $session
	 * @return bool
	 */
	protected function is_older_session_remembered( $user_id, $session ) {

		// how long logins last with and without "remember me", these are the same calls WordPress makes
		$not_remembered = (int) apply_filters( 'auth_cookie_expiration', 2 * DAY_IN_SECONDS, $user_id, false );
		$remembered = (int) apply_filters( 'auth_cookie_expiration', 14 * DAY_IN_SECONDS, $user_id, true );
		self::$new_session_remember = NULL; // these weren't for a new session

		if( isset($session['login'], $session['expiration']) ) {

			// the two times are set one after the other, so allow for a slow server
			// a session that has been replaced ends early, so use the time it had before
			$length = (int) ( $session['wppl_original_expiration'] ?? $session['expiration'] ) - (int) $session['login'];

			if( $length > $not_remembered + MINUTE_IN_SECONDS ) {
				return true;
			}

			if( $remembered > $not_remembered + MINUTE_IN_SECONDS ) {
				return false;
			}

		}

		// every login has the same length, so use the choice that was stored for the user before 3.1.7
		return get_user_meta( $user_id, 'persistent_login_remember_me', true ) === 'true';

	}


	/**
	 * keep_remember_me_choice
	 *
	 * Keeps the choice made on the login form with the user who logged in, for the rest of the request.
	 *
	 * @since 3.1.7
	 * @param  string $user_login
	 * @param  WP_User|null $user
	 * @return void
	 */
	public function keep_remember_me_choice( $user_login, $user = NULL ) {

		// the login didn't come from a login form, so there is no choice to keep
		if( self::$pending_remember === NULL ) {
			return;
		}

		$remember = self::$pending_remember;
		self::$pending_remember = NULL;

		// some plugins only pass the username to the wp_login hook
		if( !( $user instanceof WP_User ) ) {
			$user = get_user_by( 'login', $user_login );
		}

		if( $user ) {
			self::$login_choice = array(
				'user_id'  => (int) $user->ID,
				'remember' => $remember
			);
		}

	}


	/**
	 * clear_remember_me_choice
	 *
	 * Forgets the choice when a login fails, so it can't be applied to another user.
	 *
	 * @since 3.1.7
	 * @return void
	 */
	public function clear_remember_me_choice() {
		self::$pending_remember = NULL;
	}


	/**
	 * get_pending_remember
	 *
	 * @since 3.1.7
	 * @return bool|null
	 */
	public static function get_pending_remember() {
		return self::$pending_remember;
	}


	/**
	 * set_pending_remember
	 *
	 * Used to resume a login that was paused to let the user end another session.
	 *
	 * @since 3.1.7
	 * @param  bool|null $remember
	 * @return void
	 */
	public static function set_pending_remember( $remember ) {
		self::$pending_remember = is_bool( $remember ) ? $remember : NULL;
	}


	/**
	 * can_user_be_remembered
	 *
	 * Allows the premium version to limit persistent login to certain roles.
	 *
	 * @since 3.1.7
	 * @param  WP_User $user
	 * @return bool
	 */
	protected function can_user_be_remembered( $user ) {
		return true;
	}


	/**
	 * update_auth_cookie
	 * 
	 * Reset authentication cookie expiry to keep the user logged in
	 *
	 * @since  1.0.0
	 * @return void
	 */
	public function update_auth_cookie() {

		$user = wp_get_current_user();

		// stop processing if nobody is logged in, or their role isn't allowed to be remembered
		if( !$user || !$user->exists() || !$this->can_user_be_remembered( $user ) ) {
			return;
		}

		// if there's no cookie, or it was set less than a day ago, stop processing
		$cookie = wp_parse_auth_cookie( '', 'logged_in' );
		if( !$cookie || !$this->does_cookie_need_updating( $cookie['expiration'] ) ) {
			return;
		}

		// The browser has been given another login in this request, which this one must not overwrite.
		if( self::$new_cookie_token !== NULL && self::$new_cookie_token !== $cookie['token'] ) {
			return;
		}

		// only extend this login if the user asked to be remembered on this device
		if( !$this->is_session_remembered( $user->ID, $cookie['token'] ) ) {
			return;
		}

		// wp_parse_auth_cookie() only reads the cookie, it doesn't verify it.
		// Never issue a new cookie unless the current one is genuine and belongs to this user.
		if( !$this->is_session_owner( $user->ID ) ) {
			return;
		}

		// get the session verifier from the token
		$session_token = $cookie['token'];
		$verifier = $this->get_session_verifier_from_token( $session_token );

		// get the current users sessions
		$sessions = get_user_meta( $user->ID, 'session_tokens', true );

		// Another request has replaced this login, and the browser has a newer cookie or is about to get one.
		if( !empty($sessions[$verifier]['wppl_replaced']) ) {
			return;
		}

		if( is_array($sessions) && isset($sessions[$verifier]) ) {

			// get the expiration time for the current user
			$expiration = $this->get_user_login_expiration( $user->ID );

			// update the login time, expires time if the user has sessions
			$this->update_cookie_expiry( $sessions, $session_token, $user->ID, $verifier, $expiration );

			// remove any exact matches to this session, unless duplicate sessions are allowed
			$currentOptions = get_option( 'persistent_login_options' );
			$allowDuplicateSessions = isset($currentOptions['duplicateSessions']) ? $currentOptions['duplicateSessions'] : '0';

			if( $allowDuplicateSessions === '0' ) {
				$this->remove_duplicate_sessions( $sessions, $verifier, $user->ID );
			}

		}

		// reset the cookie so the cookie time is reset
		wp_set_auth_cookie( $user->ID, true, is_ssl(), $session_token );

	}





	/**
	 * precheck_remember_me
	 * 
	 * Pre-check the Remember me checkbox on login forms
	 *
	 * @since  1.0.0
	 * @access public
	 *
	 * @return void
	 */
	public function precheck_remember_me() {
			
		// Default remember me input names that can be filtered
		$remember_me_input_names = array('rememberme', 'remember', 'rcp_user_remember');
		
		/**
		 * Filter to allow adding custom remember me input names for pre-checking
		 *
		 * @param array $remember_me_input_names Array of input names to pre-check
		 * @since 1.0.0
		 */
		$remember_me_input_names = apply_filters( 'wppl_precheck_remember_me_names', $remember_me_input_names );

		?>
		<script id="wppl-precheck-remember-me">
		(function() {
			'use strict';
			
			var wppl_precheck_remember_me = function() {
				var rememberMeNames = <?php echo wp_json_encode( array_values( (array) $remember_me_input_names ), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ); // encoded for use inside a script tag ?>;
				var processedElements = new Set(); // Track processed elements to avoid duplicates
				
				/**
				 * Check/enable a checkbox element
				 */
				function checkElement(element) {
					if (processedElements.has(element)) return;
					processedElements.add(element);
					
					if (element.type === 'checkbox' && !element.checked) {
						element.checked = true;
					}
				}
				
				/**
				 * Process standard remember me inputs
				 */
				function processRememberMeElements() {
					rememberMeNames.forEach(function(inputName) {
						// Find inputs by exact name match
						var inputs = document.querySelectorAll('input[name="' + inputName + '"]');
						inputs.forEach(function(input) {
							checkElement(input);
						});
						
						// Also find inputs where name contains the input name (partial match)
						var partialInputs = document.querySelectorAll('input[type="checkbox"]');
						partialInputs.forEach(function(input) {
							if (input.name && input.name.includes(inputName)) {
								checkElement(input);
							}
						});
					});
				}
				
				/**
				 * Handle WooCommerce specific elements
				 */
				function processWooCommerce() {
					var wooInputs = document.querySelectorAll('.woocommerce-form-login__rememberme input[type="checkbox"]');
					wooInputs.forEach(function(input) {
						checkElement(input);
					});
				}
				
				/**
				 * Handle Ultimate Member Plugin
				 */
				function processUltimateMember() {
					var umCheckboxLabels = document.querySelectorAll('.um-field-checkbox');
					
					umCheckboxLabels.forEach(function(label) {
						var input = label.querySelector('input');
						if (input && rememberMeNames.includes(input.name)) {
							// Set as active and checked
							checkElement(input);
							label.classList.add('active');
							
							// Update icon classes
							var icon = label.querySelector('.um-icon-android-checkbox-outline-blank');
							if (icon) {
								icon.classList.add('um-icon-android-checkbox-outline');
								icon.classList.remove('um-icon-android-checkbox-outline-blank');
							}
						}
					});
				}
				
				/**
				 * Handle ARMember Forms
				 */
				function processARMember() {
					var armContainers = document.querySelectorAll('.arm_form_input_container_rememberme');
					
					armContainers.forEach(function(container) {
						var checkboxes = container.querySelectorAll('md-checkbox');
						
						checkboxes.forEach(function(checkbox) {
							if (checkbox.classList.contains('ng-empty')) {
								checkbox.click(); // Activate the checkbox
							}
						});
					});
				}
				
				// Execute all processing functions
				processRememberMeElements();
				processWooCommerce();
				processUltimateMember();
				processARMember();
			};
			
			// Run when DOM is ready
			if (document.readyState === 'loading') {
				document.addEventListener('DOMContentLoaded', wppl_precheck_remember_me);
			} else {
				wppl_precheck_remember_me();
			}
			
			// Also run after a short delay to catch dynamically loaded forms
			setTimeout(wppl_precheck_remember_me, 500);
			
		})();
		</script>
		<?php
	}

	
	/**
	 * logout
	 *
	 * Deletes the remember me choice that was stored for the user before 3.1.7.
	 *
	 * Newer sessions have their own choice, which is deleted with the session. Older ones on the
	 * user's other devices still rely on this, so it's only deleted when they have all ended.
	 * WordPress also clears the cookies when a password is changed, without ending the session.
	 * 
	 * @return void
	 */
	public function logout() {

		$user_id = get_current_user_id();

		// WordPress has already ended the current session when a user logs out
		if( $user_id > 0 && !WP_Session_Tokens::get_instance( $user_id )->get_all() ) {
			delete_user_meta( $user_id, 'persistent_login_remember_me', 'true' );
		}

	}
	
	
	
	/**
	 * woocommerce_remember_on_login
	 *
	 * @param  array $credentials
	 * @return array
	 */
	public function woocommerce_remember_on_login( $credentials ) {

		$credentials['remember'] = true;
		return $credentials;

	}


	/**
	 * wpweb_woocommerce_remember_on_login
	 *
	 * @param  int $user_id
	 * @param  string $type
	 * @return void
	 */
	public function wpweb_woocommerce_remember_on_login( $user_id, $type ) {

		// get the users latest session from the database
		$sessions = get_user_meta( $user_id, 'session_tokens', true );
		if( is_array($sessions) ) {

			// fetch the login time column from the array
			$login_times = array_column($sessions, 'login');

			// sort the sessions by login times (newest first)
			array_multisort( $login_times, SORT_DESC, $sessions );

			// get the key (verifier) of the first session
			$session_verifier = array_key_first($sessions);
		
			//remove the session from the database
			$wp_login_manage_sessions = new WP_Persistent_Login_Manage_Sessions( $user_id );
			$wp_login_manage_sessions->persistent_login_update_session( $session_verifier, null );

			// set a new cookie with remember me checked
			wp_set_auth_cookie( $user_id, true );

		}

	}


	/**
	 * does_cookie_need_updating
	 * 
	 * Checks to see if the cookies was set less than a day ago
	 * If it was, the cookie does not need to be updated.
	 *
	 * @param  array $cookieElements
	 * @return bool
	 * 
	 * @since 2.0.11
	 */
	protected function does_cookie_need_updating( $cookie_expiration = NULL ) {

		if( !$cookie_expiration ) {
			return true; // update the cookie if we don't know the expirtaion
		}

		$expiration_minus_one_day = time() + $this->expiration - DAY_IN_SECONDS;
		if( $cookie_expiration < $expiration_minus_one_day ) {
			return true; // update the cookie if it was set more than a day ago
		}

		// otherwise, don't update the cookie
		return false;

	}

	
	/**
	 * get_session_verifier_from_token
	 *
	 * @param  string $session_token
	 * @return string
	 */
	protected function get_session_verifier_from_token( $session_token ) {
						
		if ( function_exists( 'hash' ) ) :
			$verifier = hash( 'sha256', $session_token );
		else :
			$verifier = sha1( $session_token );
		endif;		

		return $verifier;

	}

	
	/**
	 * update_cookie_expiry
	 *
	 * @param  array $sessions
	 * @param  string $session_token
	 * @param  int $user_id
	 * @param  string $verifier
	 * @param  int $expiration The new expiration time for the session cookie.
	 * @return void
	 */
	protected function update_cookie_expiry($sessions, $session_token, $user_id, $verifier, $expiration) {

		// update the login time, expires time
		$sessions[$verifier]['login'] = time();
		$sessions[$verifier]['expiration'] = time()+$expiration;
		$sessions[$verifier]['wppl_extended_to'] = $sessions[$verifier]['expiration']; // shows which cookie the browser has
		$sessions[$verifier]['ip'] = $this->get_request_ip();

		// only remembered sessions are extended, sessions from before 3.1.7 don't have these yet
		$sessions[$verifier]['wppl_remember'] = true;

		// update the token with new data
		$wp_session_token = WP_Session_Tokens::get_instance( $user_id );
		$wp_session_token->update( $session_token, static::add_site_to_session( $sessions[$verifier] ) );

	}

	
	/**
	 * remove_duplicate_sessions
	 *
	 * Ends the older sessions that were started on the same device as the given session.
	 *
	 * Sessions that started at the same time or later are kept. If the login form is sent twice,
	 * the browser uses the last session it was given, so the first request must not end that one.
	 *
	 * WordPress sites can share their users, and still have a login cookie each. A browser uses all of
	 * those logins, so sessions from other sites are kept too.
	 *
	 * @param  array $sessions
	 * @param  string $verifier
	 * @param  int $user_id
	 * @return void
	 */
	public static function remove_duplicate_sessions( $sessions, $verifier, $user_id ) {

		// if the session doesn't exist or its device isn't known, stop processing
		if( empty( $sessions[$verifier]['wppl_device_id'] ) ) {
			return;
		}

		$device_id = $sessions[$verifier]['wppl_device_id'];
		$login = isset($sessions[$verifier]['login']) ? (int) $sessions[$verifier]['login'] : 0;

		foreach( $sessions as $key => $session ) {

			// excludes the current session, and sessions on other or unknown devices
			if( $key === $verifier || !isset($session['wppl_device_id']) || $session['wppl_device_id'] !== $device_id ) {
				continue;
			}

			if( static::is_from_another_site( $session, $sessions[$verifier] ) ) {
				continue;
			}

			$session_login = isset($session['login']) ? (int) $session['login'] : 0;

			// a newer login that still hasn't been used never reached the browser
			$is_unused = isset($session['wppl_replaces']) && $session_login < time() - HOUR_IN_SECONDS;

			if( $session_login < $login || $is_unused ) {

				// end the duplicate session, once any pages that are still loading with it have finished
				$updateSession = new WP_Persistent_Login_Manage_Sessions( $user_id );
				$updateSession->persistent_login_replace_session( $key );

			}

		}

	}


}

?>
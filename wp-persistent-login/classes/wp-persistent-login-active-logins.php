<?php

// If this file is called directly, abort.
defined( 'ABSPATH' ) || exit;

/**
 * Class WP_Persistent_Login_Active_Logins
 *
 * @since 2.0.0
 */
class WP_Persistent_Login_Active_Logins {

    protected $limit;

    /**
     * The user and session verifier of the login cookie that was created in this request.
     *
     * @var array|null
     */
    private $new_session = NULL;

	/**
	 * __construct
	 *
     * @since  2.0.0
	 * @return void
	 */
	public function __construct() {

        // Check if the active logins feature is enabled.
        $featureOptions = get_option( 'persistent_login_feature_flags', array() );

        // Compatibility shim: migrate legacy underscore keys to camelCase in memory only.
        // (Do not write to DB here to avoid unexpected writes during page load.)
        if( isset($featureOptions['enable_active_logins']) && !isset($featureOptions['enableActiveLogins']) ) {
            $featureOptions['enableActiveLogins'] = $featureOptions['enable_active_logins'];
        }
        if( isset($featureOptions['enable_persistent_login']) && !isset($featureOptions['enablePersistentLogin']) ) {
            $featureOptions['enablePersistentLogin'] = $featureOptions['enable_persistent_login'];
        }

        // Use camelCase going forward.
        if( !isset($featureOptions['enableActiveLogins']) || $featureOptions['enableActiveLogins'] !== '1' ) {
            return; // stop processing if active logins is not enabled
        }

        if( !isset($this->limit) ) {
            $this->limit = 1;
        }
        
		// Check the limit last, once every other check (password, two factor, lockout, spam) has
		// passed. Sessions must not be ended or displayed for a login that's about to be refused.
		add_filter( 'authenticate', array( $this, 'validate_block_logic' ), PHP_INT_MAX, 3 );

        // Note which session is the new one, as another session can have the same login time.
        add_action( 'set_logged_in_cookie', array( $this, 'note_new_session' ), 10, 6 );

        // Clean up duplicate sessions after a successful login so cookie resets do not leave stale rows behind.
        add_action( 'wp_login', array( $this, 'cleanup_duplicate_sessions_on_login' ), 20, 2 );

        // Most of those are only ended once the browser uses its new login. This runs before that login can be extended.
        add_action( 'set_current_user', array( $this, 'end_replaced_sessions' ), 8, 0 );

	}



	/**
     * get_human_readable_login_duration
     * 
     * Gets the amount of time since a session was last active.
     *
     * @param  int $seconds_ago
     * @return string
     */
    protected function get_human_readable_login_duration($login_time) {

        $seconds_ago = (time() - $login_time);

        $time_breaks = array(
            31536000 => __(' years ago', 'wp-persistent-login' ),
            2419200 => __(' months ago', 'wp-persistent-login' ),
            86400 => __(' days ago', 'wp-persistent-login' ),
            3600 => __(' hours ago', 'wp-persistent-login' ),
            60 => __(' mins ago', 'wp-persistent-login' ),
            0 => __('Active now', 'wp-persistent-login' )
        );

        foreach( $time_breaks as $key => $value ) {

            if( $key === 0 ) {

                return $value;
            
            } elseif( $seconds_ago >= $key ) {
            
                $login_duration = intval( $seconds_ago / $key ) . $value;
                return $login_duration;
            
            }
        
        }

    }
    


    /**
     * get_user_device
     * 
     * Takes the user agent and returns the device type and a description of the device.
     *
     * @param  string $user_agent
     * @return string
     */
    protected function get_user_device($user_agent) {

        $device = new WhichBrowser\Parser($user_agent);
        $device_type = ucfirst($device->device->type);
        $browser = $device->browser->name;
        $os = $device->os->toString();
        $the_device = $device->device->toString().' ';

        return $browser .' '. __('on', 'wp-persistent-login' ) .' ' . $the_device . $os .' ('. $device_type .')';

    }




	/**
     * is_valid_session_verifier
     *
     * Session verifiers are always a sha256 (or sha1) hash.
     *
     * @since  3.1.7
     * @param  mixed $verifier
     * @return bool
     */
    protected function is_valid_session_verifier($verifier) {

        return is_string($verifier) && preg_match( '/\A[a-f0-9]{40}(?:[a-f0-9]{24})?\z/', $verifier ) === 1;

    }


    /**
     * is_existing_login
     *
     * Checks if WordPress recognised the user from their login cookie, rather than from a new login.
     * This happens when somebody who is already logged in visits the login page.
     *
     * @since  3.1.7
     * @param  WP_User $user
     * @param  string $username
     * @param  string $password
     * @return bool
     */
    protected function is_existing_login($user, $username, $password) {

        if( !empty($username) || !empty($password) ) {
            return false;
        }

        return (int) wp_validate_auth_cookie() === (int) $user->ID;

    }


	/**
     * get_session_verifier
     *
     * @return string
     */
    private function get_session_verifier() {

        $sessionToken = wp_get_session_token();
        
        if ( function_exists( 'hash' ) ) {
            $verifier = hash('sha256', $sessionToken);
        } else {
            $verifier = sha1( $sessionToken);
        }

        return $verifier;
    
    }


       
    /**
     * get_user_sessions
     *
     * @since  2.0.0
     * @param  object $user
     * @param  mixed $sort_order
     * @return array|bool
     */
    protected function get_user_sessions($user, $sort_order = SORT_DESC) {

        $sessions = get_user_meta($user->ID, 'session_tokens', true);

        if( is_array($sessions) ) {

            $sessions = WP_Persistent_Login_Manage_Sessions::without_replaced_sessions( $sessions );

            // fetch the login time column from the array
            $login_times = array_column($sessions, 'login');

            // sort the sessions by login times (newest first)
            array_multisort( $login_times, $sort_order, $sessions );

            return $sessions;

        } else {

            return false;
        
        }

    }


    /**
     * note_new_session
     *
     * Remembers which session the login cookie was created for.
     *
     * @since  3.1.7
     * @param  string $cookie
     * @param  int $expire
     * @param  int $expiration
     * @param  int $user_id
     * @param  string $scheme
     * @param  string $token
     * @return void
     */
    public function note_new_session( $cookie, $expire, $expiration, $user_id, $scheme, $token = '' ) {

        $this->new_session = array(
            'user_id'  => (int) $user_id,
            'verifier' => hash( 'sha256', $token ),
        );

    }


    /**
     * cleanup_duplicate_sessions_on_login
     *
     * Removes any stale sessions from the same device after a successful login.
     *
     * The new cookie doesn't always reach the browser, for example if the visitor leaves before the page
     * has loaded. The browser then carries on with its old login, so that one is only ended when the new
     * one is used for the first time, see end_replaced_sessions().
     *
     * @param  string  $user_login Username.
     * @param  WP_User $user       User object.
     * @return void
     */
    public function cleanup_duplicate_sessions_on_login( $user_login, $user ) {

        $current_options = get_option( 'persistent_login_options', array() );
        $allow_duplicate_sessions = isset( $current_options['duplicateSessions'] ) ? $current_options['duplicateSessions'] : '0';

        if( $allow_duplicate_sessions === '1' ) {
            return;
        }

        // Other plugins can take a while during a login. Read the sessions again, so that saving them below
        // doesn't remove a login that another request has added in the meantime.
        wp_cache_delete( $user->ID, 'user_meta' );
        $sessions = $this->get_user_sessions( $user );

        if( $sessions === false || empty( $sessions ) ) {
            return;
        }

        // Keep the current login and remove older sessions from the same device.
        // If no login cookie has been created in this request, the newest session is the best match.
        if( $this->new_session !== NULL && $this->new_session['user_id'] === (int) $user->ID ) {

            $current_session = $this->new_session['verifier'];

            if( isset( $sessions[$current_session] ) ) {
                // The new cookie replaces the one that was sent with this request. That session may have been
                // extended in this request, so its login time doesn't show that it's older.
                $replaced_session = $this->get_session_verifier();
                $sessions[$current_session]['wppl_replaces'] = $replaced_session !== $current_session ? $replaced_session : '';

                $manage_sessions = new WP_Persistent_Login_Manage_Sessions( $user->ID );
                $manage_sessions->persistent_login_update_session( $current_session, $sessions[$current_session] );
            }

            return;

        }

        WP_Persistent_Login::remove_duplicate_sessions( $sessions, array_key_first( $sessions ), $user->ID );

    }


    /**
     * end_replaced_sessions
     *
     * Ends the older sessions of a device when its browser uses a new login for the first time.
     *
     * @since  3.1.7
     * @return void
     */
    public function end_replaced_sessions() {

        // the browser doesn't have a cookie yet if it was created in this request
        $user = wp_get_current_user();
        if( $this->new_session !== NULL || !$user->exists() ) {
            return;
        }

        $manage_sessions = new WP_Persistent_Login_Manage_Sessions( $user->ID );
        $current_session = $this->get_session_verifier();
        $session = $manage_sessions->persistent_login_get_session( $current_session );

        // this is only set until the session has been used
        if( !isset( $session['wppl_replaces'] ) && !$this->is_replaced_session_back( $session ) ) {
            return;
        }

        // the token has only been read from the cookie, so make sure that the cookie is genuine
        if( (int) wp_validate_auth_cookie( '', 'logged_in' ) !== (int) $user->ID ) {
            return;
        }

        $manage_sessions->persistent_login_confirm_session( $current_session );

        $replaced_session = $session['wppl_replaces'] ?? '';
        $sessions = $this->get_user_sessions( $user );

        // sites can share their users, and still have a login cookie each
        if( isset( $sessions[$replaced_session] )
            && !WP_Persistent_Login::is_from_another_site( $sessions[$replaced_session], $sessions[$current_session] ) ) {
            $manage_sessions->persistent_login_replace_session( $replaced_session );
            unset( $sessions[$replaced_session] );
        }

        WP_Persistent_Login::remove_duplicate_sessions( $sessions, $current_session, $user->ID );

    }


    /**
     * is_replaced_session_back
     *
     * Checks if the browser has gone back to a session that was replaced.
     *
     * A page that was still loading during a login can extend the old session, and its answer puts that
     * cookie back in the browser. The time in the cookie tells it apart from pages that were requested
     * with the cookie from before.
     *
     * @since  3.1.7
     * @param  array|null $session The session of the login cookie that was sent with this request.
     * @return bool
     */
    protected function is_replaced_session_back( $session ) {

        if( empty( $session['wppl_replaced'] ) || empty( $session['wppl_extended_to'] ) ) {
            return false;
        }

        // the answer to a page doesn't take longer than this
        if( !isset( $session['login'] ) || $session['login'] < time() - 5 * MINUTE_IN_SECONDS ) {
            return false;
        }

        // the two times are set one after the other, so allow for a slow server
        $cookie = wp_parse_auth_cookie( '', 'logged_in' );
        return $cookie && (int) $cookie['expiration'] >= (int) $session['wppl_extended_to'] - MINUTE_IN_SECONDS;

    }


	/**
     * get_session_data
     * 
     * Takes a users sessions and outputs the required data for the session management table.
     *
     * @param  array $sessions
     * @return array
     */
    public function get_session_data($user) {

        $sessions = $this->get_user_sessions($user);
        
        if( $sessions !== false ) {

            $data = array();

            foreach( $sessions as $key => $session ) {

                if( isset($session['ua']) ) {
                    $device = $this->get_user_device($session['ua']);
                } else {
                    $device = __('Unknown device', 'wp-persistent-login');
                }
                // these are raw values, they must be escaped wherever they're displayed
                $ip_address = isset($session['ip']) ? $session['ip'] : '';
                $login_time = $this->get_human_readable_login_duration( isset($session['login']) ? $session['login'] : 0 );
                $session_key = $key;

                if ( $session_key === $this->get_session_verifier() )  :
                    $current_device = true;
                else :
                    $current_device = false;
                endif;

                $data[] = array(
                    'device' => $device,
                    'ip' => $ip_address,
                    'login_time' => $login_time,
                    'session_key' => $session_key,
                    'current_device' => $current_device
                );

            }

            return $data;

        } else {

            return false;

        }
        

    }


	/**
	 * Validate if the maximum active logins limit reached.
	 *
	 * This check happens only after authentication happens
	 *
	 * @param WP_User|WP_Error|null $user     The authenticated user, or an error.
	 * @param string                $username Submitted username.
	 * @param string                $password Submitted password.
	 *
	 * @since  2.0.0
	 * @access public
	 *
	 * @return WP_User|WP_Error|null
	 */
	public function validate_block_logic( $user, $username, $password ) {

        if( $user instanceof WP_User && !$this->is_existing_login( $user, $username, $password ) ) {

            $user_id = $user->ID;
            $settings = new WP_Persistent_Login_Settings();
            $limit_active_logins = $settings->get_limit_active_logins();
            
            // if we should limit the number of active logins, 
            if( $limit_active_logins === '1' ) {

                // if the limit is exceeded, start ending sessions
                if ( $this->reached_limit( $user_id ) === true ) {
                    
                    // check the limit reached logic
                    $limit_reached_logic = $settings->get_limit_reached_logic();

                    switch($limit_reached_logic) {

                        // automatically end excess login sessions
                        case 'automatic' :

                            $this->end_excess_logins( $user );
                            break;

                        // block the login if users have reached the login limit 
                        case 'block' :

                            $error = new WP_Error( '401', __( 'You have reached the maximum number of logins allowed at one time. Please log out of another device and try again.', 'wp-persistent-login' ) );

                            return $error;

                    }

                }
            }

        }

        return $user;

        
	}

    
    /**
     * end_excess_logins
     *
     * @param  mixed $user_id
     * @return void
     */
    protected function end_excess_logins($user) {

        $user_id = $user->ID;

        // invalid sessions = current sessions, plus this login, minus the limit
        $invalid_sessions = $this->get_invalid_session_count( $user_id );

        // if there are invalid sessions remove them
        if( $invalid_sessions > 0 ) {

            // setup a session manager
            $session_manager = new WP_Persistent_Login_Manage_Sessions( $user_id );

            // get all users sessions, oldest first
            $sessions = $this->get_user_sessions( $user, SORT_ASC );

            // foreach session, check if the expiration has passed, if it has, remove the session from the db and the array
            foreach( $sessions as $key => $session ) {

                if( isset($session['expiration']) && $session['expiration'] < time() ) {
                    // remove the session by verifier, exclude session data to remove the session from db
                    $session_manager->persistent_login_update_session( $key );
                    unset($sessions[$key]);
                }

            }

            $session_tokens = array_keys( $sessions );
            
            // remove all invalid sessions, leaving only the limit
            for( $i = 0; $i < $invalid_sessions; $i++ ) {

                // stop if there are no sessions left to remove
                if( !isset($session_tokens[$i]) ) {
                    break;
                }

                $session_token = $session_tokens[$i];
                // remove the session by verifier, exclude session data to remove the session from db
                $session_manager->persistent_login_update_session( $session_token );
            }
        
        }   

    }

    
    protected function get_login_count($user_id) {

        // Sessions token instance.
		$manager = WP_Session_Tokens::get_instance( (int) $user_id );

		// Count sessions.
		$login_count = count( WP_Persistent_Login_Manage_Sessions::without_replaced_sessions( $manager->get_all() ) );

        return $login_count;

    }


    /**
     * get_invalid_session_count
     *
     * @param  int $user_id
     * @return int
     */
    protected function get_invalid_session_count($user_id) {

        // count the current sessions
        $session_count = $this->get_login_count( $user_id );
        
        $this->limit = apply_filters('wppl_invalid_sessions_count', $this->limit, $user_id, $session_count);

        // invalid sessions = current sessions, plus this login, minus the limit
        $invalid_sessions = ($session_count+1) - $this->limit;

        return $invalid_sessions;

    }


	/**
	 * Check if the current user is allowed for another login.
	 *
	 * Count all the active logins for the current user annd
	 * check if that exceeds the maximum login limit set.
	 *
	 * @param int $user_id User ID.
	 *
	 * @since  2.0.0
	 * @access public
	 *
	 * @return boolean Limit reached or not
	 */
	protected function reached_limit( $user_id ) {

		// Count sessions.
		$login_count = $this->get_login_count( $user_id );

		// Check if limit reached.
		$limit_reached = $login_count >= $this->limit;

		/**
		 * Filter hook to change the limit condition.
		 *
		 * @param bool $limit_reached
		 * @param int  $user_id
		 * @param int  $login_count
		 *
		 * @since 2.0.0
		 */
		return apply_filters( 'wppl_loggedin_limit_reached', $limit_reached, $user_id, $login_count );
	}



}


?>
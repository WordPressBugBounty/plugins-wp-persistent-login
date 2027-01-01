<?php

// If this file is called directly, abort.
defined( 'ABSPATH' ) || exit;


class WP_Persistent_Login_Manage_Sessions extends WP_User_Meta_Session_Tokens {

    /**
     * How many seconds a session keeps working after another one has replaced it.
     */
    const REPLACED_SESSION_LIFETIME = MINUTE_IN_SECONDS;
				
    // rebuild constructor
    public function __construct($user_id) {
        $this->user_id = $user_id;
    }
    
    // allow us to update sessions by verifier instead of unhashed token
    public function persistent_login_update_session($verifier, $session = null) {
        // leaving $session null will remove the session from the database
        $this->update_session($verifier, $session);
    }
    
    // allow us to get a session by verifier instead of unhashed token
    public function persistent_login_get_session($verifier) {
        return $this->get_session($verifier);
    }


    /**
     * persistent_login_replace_session
     *
     * Ends a session that has been replaced by a new login in the same browser.
     *
     * The browser can still be loading other pages with the old login cookie. If the session ended
     * straight away, WordPress would answer those with the login page, which also deletes the new
     * cookie. So the session is only marked as replaced, and ends by itself a moment later.
     *
     * @since  3.1.7
     * @param  string $verifier
     * @return void
     */
    public function persistent_login_replace_session($verifier) {

        $session = $this->get_session($verifier);

        if( is_array($session) ) {
            // the original time shows if the session is remembered, and is needed if the browser turns out to use it
            $session['wppl_original_expiration'] = $session['wppl_original_expiration'] ?? (int) $session['expiration'];
            $session['expiration'] = min( (int) $session['expiration'], time() + self::REPLACED_SESSION_LIFETIME );
            $session['wppl_replaced'] = true;
        }

        // a session that has already expired isn't found, and is removed from the database
        $this->update_session($verifier, $session);

    }


    /**
     * persistent_login_confirm_session
     *
     * Notes that the browser has started to use a new session.
     *
     * If two logins cross each other, the browser can end up with the one that was replaced by the
     * other. That session gets its original time back.
     *
     * @since  3.1.7
     * @param  string $verifier
     * @return void
     */
    public function persistent_login_confirm_session($verifier) {

        $session = $this->get_session($verifier);

        if( !is_array($session) ) {
            return;
        }

        $session['expiration'] = $session['wppl_original_expiration'] ?? $session['expiration'];
        unset( $session['wppl_replaces'], $session['wppl_replaced'], $session['wppl_original_expiration'] );

        $this->update_session($verifier, $session);

    }


    /**
     * without_replaced_sessions
     *
     * Leaves out the sessions that are about to end, as the user no longer sees those as a login.
     *
     * @since  3.1.7
     * @param  array $sessions
     * @return array
     */
    public static function without_replaced_sessions($sessions) {

        return array_filter( $sessions, function( $session ) {
            return empty( $session['wppl_replaced'] );
        } );

    }
    
    
}

?>
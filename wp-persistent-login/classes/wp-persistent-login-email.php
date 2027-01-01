<?php

// If this file is called directly, abort.
defined( 'WPINC' ) || die( 'Well, get lost.' );

/**
 * Class WP_Persistent_Login_Email
 *
 * @since 2.0.14
 */
class WP_Persistent_Login_Email {

    public function __construct() {

        // send a test new login email. administrators only, so no nopriv hook.
        add_action( 'wp_ajax_wppl_send_test_email', array($this, 'send_test_email') );

        // send a test account inactivity email. administrators only, so no nopriv hook.
        add_action( 'wp_ajax_wppl_send_inactivity_test_email', array($this, 'send_inactivity_test_email') );

    }


    /**
     * send_test_email
     *
     * @return bool
     */
    public function send_test_email() {

        // sending a test email can email any address, so limit it to administrators
        if( !current_user_can('manage_options') ) {
            wp_send_json_error( __('You are not allowed to do that.', 'wp-persistent-login'), 403 );
        }

        // check the nonce after the capability, and make sure it's actually present
        $nonce = isset($_REQUEST['nonce']) ? sanitize_text_field( wp_unslash( $_REQUEST['nonce'] ) ) : '';
        if( !wp_verify_nonce( $nonce, 'update_login_history_settings_action') ) {
            wp_send_json_error( __('Nonce not verified', 'wp-persistent-login'), 400 );
        }

        // the address is typed in by the admin, so make sure it's a valid email
        $recipient = ( isset($_REQUEST['email']) && is_string($_REQUEST['email']) ) ? sanitize_email( wp_unslash( $_REQUEST['email'] ) ) : '';
        if( !is_email( $recipient ) ) {
            wp_send_json_error( __('Please enter a valid email address.', 'wp-persistent-login'), 400 );
        }

        $dummy_login_data = array(
            'user_id' => get_current_user_id(),
            'ip' => '0.0.0.0',
            'user_agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/116.0.0.0 Safari/537.36',
            'created_at' => current_time('mysql'),
        );

        // send email to $recipient
        $email_sent = $this->send_new_login_email($recipient, $dummy_login_data);

        if( $email_sent ) {
            $message = __('Test email sent!', 'wp-persistent-login');
            wp_send_json_success($message, 200);
        } else {
            $message = __('Test email failed to send', 'wp-persistent-login');
            wp_send_json_error($message, 400);
        }

        wp_die();

    }

    
    /**
     * send_new_login_email
     * 
     * @param string $recipient
     * @param object $login_data
     * @return bool
     */
    public function send_new_login_email($recipient, $login_data) {

        // set subject and headers
        $headers = array(
            'Content-Type: text/html; charset=UTF-8',
            'From: ' . get_bloginfo('name') . ' <' . get_bloginfo('admin_email') . '>',
        );

        // get the device details from the user agent string
        $device = new WhichBrowser\Parser( $login_data['user_agent'] );
        $device_type = ucwords( str_replace( ':', ' ', $device->getType() ) );
        $device_name = $device->toString();
        $device_details = $device_type .' - '. $device_name;

        // get user details from the user_id inside $login_data
        $user = get_user_by('id', $login_data['user_id']);
        if( !$user ) {
            return false;
        }

        // the device details come from the request user agent, and the IP and user profile
        // fields can hold anything, so these values are untrusted
        $raw_variables = array(
            '{{SITE_NAME}}' => get_bloginfo('name'),
            '{{IP_ADDRESS}}' => isset($login_data['ip']) ? $login_data['ip'] : '',
            '{{DEVICE_DETAILS}}' => $device_details,
            '{{TIMESTAMP}}' => isset($login_data['created_at']) ? $login_data['created_at'] : '',
            '{{USER_EMAIL}}' => $user->user_email,
            '{{USERNAME}}' => $user->user_login,
            '{{USER_DISPLAY_NAME}}' => $user->display_name,
            '{{USER_FIRST_NAME}}' => $user->first_name,
            '{{USER_LAST_NAME}}' => $user->last_name,
        );

        $settings = new WP_Persistent_Login_Settings();

        // the subject is a mail header, so strip tags and line breaks from the values
        $subject_variables = array();
        foreach( $raw_variables as $key => $value ) {
            $subject_variables[ $key ] = sanitize_text_field( $value );
        }

        // the body is HTML, so escape the values before they go into it
        $body_variables = array();
        foreach( $raw_variables as $key => $value ) {
            $body_variables[ $key ] = esc_html( $value );
        }

        // strtr replaces every placeholder in a single pass, so a replaced value can't be re-processed
        $subject = strtr( $settings->get_notification_email_subject(), $subject_variables );
        $email_template = strtr( $settings->get_notification_email_template(), $body_variables );

        $sent = wp_mail( $recipient, $subject, $email_template, $headers );

        return $sent;

    }



    /**
     * send_inactivity_test_email
     *
     * @return bool
     */
    public function send_inactivity_test_email() {

        // sending a test email can email the current user, so limit it to administrators
        if( !current_user_can('manage_options') ) {
            wp_send_json_error( __('You are not allowed to do that.', 'wp-persistent-login'), 403 );
        }

        // check the nonce after the capability, and make sure it's actually present
        $nonce = isset($_REQUEST['nonce']) ? sanitize_text_field( wp_unslash( $_REQUEST['nonce'] ) ) : '';
        if( !wp_verify_nonce( $nonce, 'update_login_history_settings_action') ) {
            wp_send_json_error( __('Nonce not verified', 'wp-persistent-login'), 400 );
        }

        // the inactivity email is a premium feature, its settings class only exists then.
        // without this the free version fatals when the method instantiates it below.
        if( !class_exists('WP_Persistent_Login_Settings_Premium') ) {
            wp_send_json_error( __('This feature is not available.', 'wp-persistent-login'), 400 );
        }

        $dummy_user_data = array(
            'user_id' => get_current_user_id(),
            'last_login' => gmdate('Y-m-d H:i:s', strtotime('-3 days')),
        );

        // setup dummy user data as an object
        $dummy_user_data = (object) $dummy_user_data;

        // send email to $recipient
        $email_sent = $this->send_account_inactivity_email($dummy_user_data);

        if( $email_sent ) {
            $message = __('Test email sent!', 'wp-persistent-login');
            wp_send_json_success($message, 200);
        } else {
            $message = __('Test email failed to send', 'wp-persistent-login');
            wp_send_json_error($message, 400);
        }

        wp_die();

    }


    /**
     * send_account_inactivity_email
     * 
     * @param object $user
     * @return bool
     * @since 2.1.2
     */
    public function send_account_inactivity_email($user) {

        // set subject and headers
        $headers = array(
            'Content-Type: text/html; charset=UTF-8',
            'From: ' . get_bloginfo('name') . ' <' . get_bloginfo('admin_email') . '>',
        );

        // get user details from the user_id inside $login_data
        $last_login = $user->last_login;
        $user = get_user_by('id', $user->user_id);
        if( !$user ) {
            return false;
        }
        $user_email = $user->user_email;

        // calculate the number of days since the last login
        $inactivity_days = floor( ( time() - strtotime($last_login) ) / 86400 );

        // user profile fields can hold anything, so these values are untrusted
        $raw_variables = array(
            '{{SITE_NAME}}' => get_bloginfo('name'),
            '{{USER_EMAIL}}' => $user_email,
            '{{USERNAME}}' => $user->user_login,
            '{{USER_DISPLAY_NAME}}' => $user->display_name,
            '{{USER_FIRST_NAME}}' => $user->first_name,
            '{{USER_LAST_NAME}}' => $user->last_name,
            '{{INACTIVITY_DAYS}}' => $inactivity_days,
        );

        $settings = new WP_Persistent_Login_Settings_Premium();

        // the subject is a mail header, so strip tags and line breaks from the values
        $subject_variables = array();
        foreach( $raw_variables as $key => $value ) {
            $subject_variables[ $key ] = sanitize_text_field( $value );
        }

        // the body is HTML, so escape the values before they go into it
        $body_variables = array();
        foreach( $raw_variables as $key => $value ) {
            $body_variables[ $key ] = esc_html( $value );
        }

        // strtr replaces every placeholder in a single pass, so a replaced value can't be re-processed
        $subject = strtr( $settings->get_inactivity_email_subject(), $subject_variables );
        $email_template = strtr( $settings->get_inactivity_email_template(), $body_variables );

        $sent = wp_mail( $user_email, $subject, $email_template, $headers );

        return $sent;

    }

}
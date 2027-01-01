<?php

// If this file is called directly, abort.
defined( 'WPINC' ) || die( 'Well, get lost.' );

/**
 * Class WP_Persistent_Login_Login_History
 *
 * @since 2.0.0
 */
class WP_Persistent_Login_Login_History extends WP_Persistent_Login {

    protected $history_enabled;
    protected $has_table;
    protected $table_name = 'wppl_login_history';

    /**
	 * __construct
	 *
     * @since  2.0.9
	 * @return void
	 */
	public function __construct() {

        // Read the device cookie. The parent constructor isn't called here because it registers
        // the persistent login hooks, which are already registered by the core class. Registering
        // the free versions again would bypass the role and duration settings in premium.
        $this->init_device_cookie();

        // check if the login history feature is enabled
        $featureOptions = get_option( 'persistent_login_feature_flags', array() );
        if( !isset($featureOptions['enableLoginHistory']) || $featureOptions['enableLoginHistory'] !== '1' ) {
            return; // stop processing if login history is not enabled
        }

        $this->history_enabled = $this->is_login_history_enabled();

        // empty the login history table if requested
        add_action( 'admin_post_wppl_empty_login_history_table', array($this, 'empty_login_history_table'));

        if( $this->history_enabled === true ) {

            // the core class sets the device cookie at login, unless persistent login is switched off
            if( !isset($featureOptions['enablePersistentLogin']) || $featureOptions['enablePersistentLogin'] !== '1' ) {
                add_action( 'wp_login', array($this, 'set_device_uuid_cookie'), 10, 2 );
            }

            // after login check if they user is using a known device
            add_action( 'wp_login', array($this, 'check_login_history'), 99, 2 );
        }

        // Hook into profile page to display login history (available for all users)
        if( $this->is_user_login_history_display_enabled() ) {
            add_action( 'show_user_profile', array($this, 'display_user_login_history_on_profile') );
            add_action( 'edit_user_profile', array($this, 'display_user_login_history_on_profile') );
        }

	}

    /**
     * check_login_history
     * 
     * @param string $user_login
     * @param WP_User $user
     */
    public function check_login_history($user_login, $user) {

        // check if the user is logging in and if so, check if they are using a known device
        $is_known_device = $this->is_known_device($user->ID);

        // if the user is not using a known device, add a new entry to the login history table
        if( $is_known_device === false ) {
            
            $login_history_id = $this->add_device_to_login_history($user->ID);

            if( $this->is_notify_new_logins_enabled() === true ) {
                $this->notify_user_of_new_login($user->ID, $login_history_id);
            }
        
        // if the user is using a known device, update the last login date and the IP address in the login history table
        } else {

            // include the user ID so that other users of a shared device aren't updated too
            global $wpdb;
            $table_name = $wpdb->prefix . $this->table_name;
            $wpdb->update( 
                $table_name, 
                array(
                    'created_at' => current_time('mysql'), 
                    'ip' => $this->get_request_ip()
                ), 
                array(
                    'device_id' => $this->ensure_device_id(),
                    'user_id' => $user->ID
                ),
                array('%s', '%s'),
                array('%s', '%d')
            );

        }

    }

    
    /**
     * is_login_history_enabled
     *
     * @return bool
     */
    private function is_login_history_enabled() {

        // check if login history is enabled
        $options = get_option('persistent_login_options');

        if( isset($options['enableLoginHistory']) ) {
            $is_login_history_enabled = $options['enableLoginHistory'];
        } else {
            $is_login_history_enabled = '0';
        }

        return (bool) $is_login_history_enabled;

    }


    /**
     * is_notify_new_logins_enabled
     */
    private function is_notify_new_logins_enabled() {

        // check if login history is enabled
        $options = get_option('persistent_login_options');

        if( isset($options['notifyNewLogins']) ) {
            $is_notify_new_logins_enabled = $options['notifyNewLogins'];
        } else {
            $is_notify_new_logins_enabled = '0';
        }

        return (bool) $is_notify_new_logins_enabled;

    }



    
    /**
     * has_login_history_table
     *
     * @return bool
     */
    public function has_login_history_table() {

        global $wpdb;

        $table_name = $wpdb->prefix . $this->table_name;

        // Get the result of the query
        $result = $wpdb->get_var( 
            $wpdb->prepare( 
                "SHOW TABLES LIKE %s", 
                $wpdb->esc_like( $table_name )
            )
        );

        // Return true if the table exists, false otherwise
        return (bool) $result;

    }

    
    /**
     * create_login_history_table
     *
     * @return bool
     */
    public function create_login_history_table() {

        global $wpdb;
    
        $table_name = $wpdb->prefix . $this->table_name;
        $charset_collate = $wpdb->get_charset_collate();
    
        // table names can't be prepared, this one is only made from the db prefix and a fixed string
        $wpdb->query( "CREATE TABLE IF NOT EXISTS $table_name (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            device_id VARCHAR(255) NOT NULL,
            user_agent VARCHAR(255) NOT NULL,
            ip VARCHAR(45) NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) $charset_collate;" );

        return true;
    }

    
    /**
     * empty_login_history_table
     *
     * @return void
     */
    public function empty_login_history_table() {

        // only administrators can clear the login history
        if( !current_user_can('manage_options') ) {
            wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'wp-persistent-login' ), '', array( 'response' => 403 ) );
        }

        $nonce = isset($_POST['_wpnonce']) && is_string($_POST['_wpnonce']) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';
        if( !wp_verify_nonce( $nonce, 'wppl_empty_login_history_table' ) ) {
            wp_die( esc_html__( 'Error 980: Sorry, there was an error, please try again.', 'wp-persistent-login' ), '', array( 'response' => 403 ) );
        }

        // empty the login history table
        global $wpdb;
        $table_name = $wpdb->prefix . $this->table_name;
        $result = $wpdb->query( "TRUNCATE TABLE $table_name" );

        // only the message key is passed in the URL, the text is looked up when it's displayed
        if( $result === false ) {
            $message = 'history-clear-failed';
            $type = 'error';
        } else {
            $message = 'history-cleared';
            $type = 'updated';
        }

        // send the user back to the settings page they came from
        $referer = isset($_POST['_wp_http_referer']) && is_string($_POST['_wp_http_referer']) ? wp_unslash( $_POST['_wp_http_referer'] ) : '';
        $redirect_url = wp_validate_redirect( $referer, WPPL_SETTINGS_PAGE );

        // Add query parameters for message and type
        $redirect_url = add_query_arg(
            array(
                'wppl-msg' => $message,
                'type' => $type
            ),
            $redirect_url
        );
        
        // Perform the redirect, this only allows redirects within this site
        wp_safe_redirect( $redirect_url, 302 );
        exit;

    }

    
    /**
     * add_device_to_login_history
     *
     * @param  int $user_id
     * @return bool
     */
    public function add_device_to_login_history($user_id) {

        global $wpdb;
        $table_name = $wpdb->prefix . $this->table_name;
        $data = array(
            'user_id' => $user_id,
            'device_id' => $this->ensure_device_id(),
            'user_agent' => $this->get_request_user_agent(),
            'ip' => $this->get_request_ip()
        );
        $format = array('%d', '%s', '%s','%s');
        $wpdb->insert($table_name, $data, $format);
        $item_id = $wpdb->insert_id;

        return $item_id;

    }

    /**
     * fetch_login_history
     *
     * @param int $id
     */
    private function fetch_login_history( $id ) {
        global $wpdb;
        $table_name = $wpdb->prefix . $this->table_name;

        // Ensure $id is treated as an integer
        $id = absint( $id );

        // Safe, prepared query
        $result = $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM $table_name WHERE id = %d LIMIT 1",
            $id
        ), ARRAY_A );

        if ( $result ) {
            return $result[0];
        } else {
            return false;
        }
    }

    
    /**
     * is_known_device
     *
     * @param  int $user_id
     * @return bool
     */
    public function is_known_device($user_id) {
    
        // check if the device_id exists in the login history table
        global $wpdb;
        $table_name = $wpdb->prefix . $this->table_name;

        $result = $wpdb->get_results( $wpdb->prepare( 
            "SELECT * FROM $table_name WHERE device_id = %s AND user_id = %d LIMIT 1;", 
            $this->ensure_device_id(), $user_id 
        ) );

        if( count($result) > 0 ) {
            return true;
        } else {
            return false;
        }

    }

    
    /**
     * notify_user_of_new_login
     *
     * @param  int $user_id
     * @param  int $login_history_id
     * @return bool
     */
    private function notify_user_of_new_login($user_id, $login_history_id) {

        // get the users email
        $user = get_user_by( 'id', $user_id );
        if( !$user ) {
            return false;
        }
        $user_email = $user->user_email;

        // $subject = __('New Login Detected', 'wp-persistent-login');
        $subject = get_option('persistent_login_notification_email_subject') ?: __('New Login Detected on your account', 'wp-persistent-login');

        // fetch the login history data
        $login_data = $this->fetch_login_history($login_history_id);

        if( $login_data === false ) {
            return false;
        }

        // email the user about a new login so they are aware.
        $email = new WP_Persistent_Login_Email();
        return $email->send_new_login_email($user_email, $login_data);

    }


    /**
     * get_user_count_with_login_history
     * 
     * @return int
     */
    public function get_user_count_with_login_history() {

        global $wpdb;
        $table_name = $wpdb->prefix . $this->table_name;
        $result = $wpdb->get_var( "SELECT COUNT(DISTINCT user_id) FROM $table_name;" );

        return $result;

    }


    /**
     * get_logged_in_users_count
     * 
     * @return int
     */
    public function get_logged_in_users_count() {

        $user_count = new WP_Persistent_Login_User_Count();
        $total_logged_in_users = $user_count->get_user_count();

        return $total_logged_in_users;

    }


    /**
     * is_user_login_history_display_enabled
     * 
     * Check if the user login history display feature is enabled
     * 
     * @since 2.1.3
     * @return bool
     */
    protected function is_user_login_history_display_enabled() {

        // check if login history display is enabled
        $options = get_option('persistent_login_options');

        if( isset($options['displayUserLoginHistory']) ) {
            $display_user_login_history = $options['displayUserLoginHistory'];
        } else {
            $display_user_login_history = '0';
        }

        return (bool) $display_user_login_history;

    }


    /**
     * get_user_login_history_data
     * 
     * Get login history data for a specific user and return formatted table HTML
     * 
     * @since 2.1.3
     * @param int $user_id User ID to get login history for
     * @param int $limit Optional limit for number of records (default: 50)
     * @return string HTML table or empty string if feature disabled
     */
    public function get_user_login_history_data($user_id, $limit = 50) {

        // Check if the feature is enabled
        if( !$this->is_user_login_history_display_enabled() ) {
            return '';
        }

        // Validate user ID
        if( !is_numeric($user_id) || $user_id <= 0 ) {
            return '<p>' . esc_html__('Invalid user ID.', 'wp-persistent-login') . '</p>';
        }

        $user_id = (int) $user_id;

        global $wpdb;

        // Get login history for the specific user
        $table_name = $wpdb->prefix . $this->table_name;
        $results = $wpdb->get_results( $wpdb->prepare(
            "SELECT * FROM {$table_name} WHERE user_id = %d ORDER BY created_at DESC LIMIT %d",
            $user_id,
            $limit
        ) );

        if( empty($results) ) {
            return '<p>' . esc_html__('No login history found for this user.', 'wp-persistent-login') . '</p>';
        }

        // Generate HTML table with unified wppl-table class and WordPress core classes
        $html = '<div class="wppl-table-container">';
        $html .= '<table class="wppl-table wp-list-table widefat fixed striped">';
        $html .= '<thead>';
        $html .= '<tr>';
        $html .= '<th>' . esc_html__('Last login on device', 'wp-persistent-login') . '</th>';
        $html .= '<th>' . esc_html__('Last IP Address', 'wp-persistent-login') . '</th>';
        $html .= '<th>' . esc_html__('Browser/Device', 'wp-persistent-login') . '</th>';
        $html .= '</tr>';
        $html .= '</thead>';
        $html .= '<tbody>';

        foreach( $results as $record ) {
            // Parse user agent for better display
            $user_agent_info = $this->parse_user_agent($record->user_agent);
            
            // Format the date
            $formatted_date = date_i18n(
                get_option('date_format') . ' ' . get_option('time_format'),
                strtotime($record->created_at)
            );

            $html .= '<tr>';
            $html .= '<td data-label="' . esc_attr__('Last login on device', 'wp-persistent-login') . '">' . esc_html($formatted_date) . '</td>';
            $html .= '<td data-label="' . esc_attr__('Last IP Address', 'wp-persistent-login') . '">' . esc_html($record->ip) . '</td>';
            $html .= '<td data-label="' . esc_attr__('Browser/Device', 'wp-persistent-login') . '">' . esc_html($user_agent_info) . '</td>';
            $html .= '</tr>';
        }

        $html .= '</tbody>';
        $html .= '</table>';
        /* translators: %d: number of logins in the table */
        $html .= '<p class="wppl-table-description">' . esc_html( sprintf(__('Showing last %d login attempts.', 'wp-persistent-login'), count($results)) ) . '</p>';
        $html .= '</div>';

        return $html;

    }


    /**
     * parse_user_agent
     * 
     * Parse user agent string to extract browser and device information
     * 
     * @since 2.1.3
     * @param string $user_agent
     * @return string Formatted browser/device info
     */
    protected function parse_user_agent($user_agent) {

        if( empty($user_agent) ) {
            return __('Unknown Browser', 'wp-persistent-login');
        }

        // Check if WhichBrowser is available (premium feature)
        if( class_exists('WhichBrowser\Parser') ) {
            // Use WhichBrowser library for accurate device detection
            $device = new WhichBrowser\Parser($user_agent);
            $device_type = ucfirst($device->device->type);
            $browser = $device->browser->name;
            $os = $device->os->toString();
            $the_device = $device->device->toString().' ';

            return $browser .' '. __('on', 'wp-persistent-login' ) .' ' . $the_device . $os .' ('. $device_type .')';
        }

        // Fallback to basic user agent parsing for non-premium
        if( preg_match('/MSIE/i', $user_agent) && !preg_match('/Opera/i', $user_agent) ) {
            $browser = 'Internet Explorer';
        } elseif( preg_match('/Firefox/i', $user_agent) ) {
            $browser = 'Firefox';
        } elseif( preg_match('/Chrome/i', $user_agent) ) {
            $browser = 'Chrome';
        } elseif( preg_match('/Safari/i', $user_agent) ) {
            $browser = 'Safari';
        } elseif( preg_match('/Opera/i', $user_agent) ) {
            $browser = 'Opera';
        } elseif( preg_match('/Netscape/i', $user_agent) ) {
            $browser = 'Netscape';
        } else {
            $browser = __('Unknown Browser', 'wp-persistent-login');
        }

        // Basic OS detection
        if( preg_match('/linux/i', $user_agent) ) {
            $os = 'Linux';
        } elseif( preg_match('/macintosh|mac os x/i', $user_agent) ) {
            $os = 'Mac';
        } elseif( preg_match('/windows|win32/i', $user_agent) ) {
            $os = 'Windows';
        } else {
            $os = __('Unknown OS', 'wp-persistent-login');
        }

        return $browser . ' ' . __('on', 'wp-persistent-login') . ' ' . $os;

    }


    /**
     * display_user_login_history_on_profile
     * 
     * Display login history on user profile page
     * 
     * @since 2.1.3
     * @param WP_User $user User object
     * @return void
     */
    public function display_user_login_history_on_profile($user) {

        // Check if feature is enabled
        if( !$this->is_user_login_history_display_enabled() ) {
            return;
        }

        // Check permissions - only show to the user themselves or administrators
        $current_user_id = get_current_user_id();
        if( $current_user_id !== $user->ID && !current_user_can('manage_options') ) {
            return;
        }

        echo '<h2>' . esc_html__('Login History', 'wp-persistent-login') . '</h2>';
        echo wp_kses_post( $this->get_user_login_history_data($user->ID, 25) );

    }


}

?>
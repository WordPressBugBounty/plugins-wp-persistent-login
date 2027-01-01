<?php


// If this file is called directly, abort.
defined( 'WPINC' ) || die( 'Well, get lost.' );

/**
 * Class WP_Persistent_Login_Settings
 *
 * @since 2.0.0
 */
class WP_Persistent_Login_Settings {

    public $post;
    public $message;
    public $type;
    public $message_key;
    public $type_key;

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

        // update settings if a form has been submitted, settings are only ever accepted via POST
        $this->post = $_POST;
        
        // if the request has a method set, attempt to run the method
        if( !empty($this->post) && isset($this->post['wppl_method']) ) {
            add_action('admin_init', array($this, 'handle_settings'));
        }

        // display messages to the user if a message is set
        // the query arg holds a notice key, it's only turned into text when the notice is shown (after translations load)
        if( isset($_GET['wppl-msg']) && is_string($_GET['wppl-msg']) ) {
            $this->message = sanitize_key($_GET['wppl-msg']);
            $this->message_key = 'wppl-msg';
        }
        if( isset($_GET['type']) ) {
            $this->type = self::get_notice_type($_GET['type']);
            $this->type_key = 'type';
        }        

        if( isset($this->message) && isset($this->type) ) {
            add_action('admin_init', array($this, 'show_message'));
        }
		// enqueue admin js if on the settings page
		add_action( 'admin_enqueue_scripts', array($this, 'enqueue_admin_js') );
        
        // Register AJAX handlers for feature toggles
        add_action( 'wp_ajax_wppl_toggle_feature', array( $this, 'ajax_toggle_feature' ) );
        add_action( 'wp_ajax_wppl_get_user_count_status', array( $this, 'ajax_get_user_count_status' ) );
        
	}

	/**
	 * enqueue_admin_js
	 * 
	 * Enqueue a script in the WordPress admin on users.php?page=wp-persistent-login
	 *
	 * @return void
	 */	public function enqueue_admin_js( $hook ) {

		if( $hook !== 'users_page_wp-persistent-login' ) {
			return;
		}
		wp_enqueue_script( 'wppl_admin_controls', WPPL_PLUGIN_URL . '/js/admin-controls.js', array('jquery'), '1.2' );
		wp_enqueue_style( 'wppl_dashboard_font', 'https://fonts.googleapis.com/css2?family=Poppins:wght@700&display=swap', array(), null );
		// the time the file was changed, so that browsers fetch it again after an update
		wp_enqueue_style( 'wppl_dashboard_styles', WPPL_PLUGIN_URL . 'css/dashboard.css', array(), (string) filemtime( WPPL_PLUGIN_PATH . 'css/dashboard.css' ) );
        
        // Add nonce for AJAX requests
        wp_localize_script( 'wppl_admin_controls', 'wppl_nonce', array( 'nonce' => wp_create_nonce('wppl_feature_toggle_nonce') ) );
	}
    
    /**
     * AJAX handler for toggling features on/off
     */
    public function ajax_toggle_feature() {
        // Check nonce for security
        if ( ! isset( $_POST['nonce'] ) || ! is_string( $_POST['nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ) ), 'wppl_feature_toggle_nonce' ) ) {
            wp_send_json_error( array( 'message' => 'Security check failed' ) );
        }

        // Only administrators can turn features on or off
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( array( 'message' => __( 'You do not have sufficient permissions to perform this action.', 'wp-persistent-login' ) ) );
        }
        
		// Get POST data
		$feature = isset( $_POST['feature'] ) ? sanitize_text_field( wp_unslash( $_POST['feature'] ) ) : '';
		$option_name = isset( $_POST['option_name'] ) ? sanitize_text_field( wp_unslash( $_POST['option_name'] ) ) : '';
		// Always store as the string '1' or '0'
		$enabled = ( isset( $_POST['enabled'] ) && in_array( $_POST['enabled'], array( '1', 'true' ), true ) ) ? '1' : '0';

		// Only these feature flags can be changed
		$allowed_options = array( 'enablePersistentLogin', 'enableActiveLogins', 'enableLoginHistory' );
        
		if ( empty( $feature ) || ! in_array( $option_name, $allowed_options, true ) ) {
			wp_send_json_error( array( 'message' => 'Invalid feature data' ) );
		}
        
		// Get current options
		$options = get_option( 'persistent_login_feature_flags', array() );
		if ( ! is_array( $options ) ) {
			$options = array();
		}
        
		// Debug logging removed (previously wrote to wppl-debug.log)
        
		// Update option, always as string
		$options[$option_name] = $enabled;
        
		// Save updated options
		$updated = update_option( 'persistent_login_feature_flags', $options );
        
        if ( $updated ) {
            wp_send_json_success( array( 
                /* translators: 1: name of the feature, 2: "enabled" or "disabled" */
                'message' => sprintf( __( '%1$s has been %2$s', 'wp-persistent-login' ), 
                    ucfirst( str_replace( '_', ' ', $feature ) ),
                    $enabled ? __( 'enabled', 'wp-persistent-login' ) : __( 'disabled', 'wp-persistent-login' )
                ) 
            ) );
        } else {
            wp_send_json_error( array( 'message' => __( 'Failed to update settings', 'wp-persistent-login' ) ) );
        }
    }

    /**
	 * show_message
	 *
	 * @param  string $message
	 * @param  string $type
	 * @return void
	 */
	public function show_message() {
 
		if ( isset($this->message) && isset($this->type) ) {

			// only known keys have a message, anything else in the query arg is ignored
			$message = self::get_notice_message($this->message);
			if( $message === '' ) {
				return;
			}

			// WordPress prints settings errors without escaping them
			add_settings_error(
				uniqid('wppl'),
				esc_attr( 'wp_persistent_login_message' ),
				esc_html($message),
				self::get_notice_type($this->type)
			);

		}
	 
	}


	/**
	 * get_notice_message
	 *
	 * Admin notices are passed between requests as a key in the wppl-msg query arg,
	 * so the text shown is always one of the fixed strings below.
	 *
	 * @param  string $key
	 * @return string The plain text message, or an empty string if the key isn't known. Escape on output.
	 */
	public static function get_notice_message( $key ) {

		if( !is_string($key) ) {
			return '';
		}

		$messages = array(
			'settings-saved'       => __('Settings saved successfully!', 'wp-persistent-login'),
			'active-logins-saved'  => __('Active login settings saved successfully!', 'wp-persistent-login'),
			'login-history-saved'  => __('Login history settings saved successfully!', 'wp-persistent-login'),
			'nonce-failed'         => __('Failed to update settings, your security nonce was invalid.', 'wp-persistent-login'),
			'users-logged-out'     => __('All users have been logged out! You will have to log back in now.', 'wp-persistent-login'),
			'history-cleared'      => __('All login history has been cleared.', 'wp-persistent-login'),
			'history-clear-failed' => __('Error 981: Sorry, there was an error emptying the login history table. Please try again later.', 'wp-persistent-login'),
			'page-unavailable'     => __('Sorry, that page is not available for this website at the moment. Please use one of the buttons at the top of this page instead.', 'wp-persistent-login'),
		);

		return isset($messages[$key]) ? $messages[$key] : '';

	}


	/**
	 * get_notice_type
	 *
	 * @param  string $type
	 * @return string Either 'error' or 'updated'.
	 */
	public static function get_notice_type( $type ) {

		return ( $type === 'error' ) ? 'error' : 'updated';

	}

    
    /**
     * handle_settings
     *
     * @return void
     */
    public function handle_settings() {

        // admin_init also runs for logged out requests to admin-ajax.php and admin-post.php,
        // so check the user can manage settings before doing anything else
        if( !current_user_can('manage_options') ) {
            return;
        }

        // Read the form again rather than using $this->post. That was stored while plugins were loading, before
        // WordPress adds slashes to $_POST, so removing slashes from it would remove backslashes the user typed.
        $post_data = $_POST;

        // the only methods that can be run by submitting a form
        $allowed_methods = array(
            'update_general_settings',
            'update_active_login_settings',
            'update_login_history_settings',
            'end_sessions',
        );

        if( !isset($post_data['wppl_method']) || !in_array($post_data['wppl_method'], $allowed_methods, true) ) {
            return;
        }

        $method = $post_data['wppl_method'];
        $nonce = ( isset($post_data[$method.'_nonce']) && is_string($post_data[$method.'_nonce']) ) ? $post_data[$method.'_nonce'] : '';

        if( wp_verify_nonce($nonce, $method.'_action') ) {

            $this->$method($post_data);

        } else {

            // redirect the user and notify an error
            $this->redirect_with_message($this->get_redirect_url($post_data), 302, 'nonce-failed', 'error');

        }

    }


    /**
     * get_redirect_url
     *
     * Gets the page a form was submitted from, so the user can be sent back to it.
     *
     * @param  array  $post_data Slashed form data.
     * @param  string $fallback  URL to use when the form didn't include a referer.
     * @return string
     */
    protected function get_redirect_url($post_data, $fallback = WPPL_SETTINGS_PAGE) {

        if( empty($post_data['_wp_http_referer']) || !is_string($post_data['_wp_http_referer']) ) {
            return $fallback;
        }

        return esc_url_raw( wp_unslash($post_data['_wp_http_referer']) );

    }


    /**
     * get_posted_toggle
     *
     * Checkboxes post '1' when they are ticked, and nothing when they aren't.
     *
     * @param  array  $post_data
     * @param  string $key
     * @return string '1' or '0'
     */
    protected function get_posted_toggle($post_data, $key) {

        return ( isset($post_data[$key]) && $post_data[$key] === '1' ) ? '1' : '0';

    }


    /**
     * get_posted_integer
     *
     * @param  array  $post_data
     * @param  string $key
     * @return int A whole number, 0 or higher.
     */
    protected function get_posted_integer($post_data, $key) {

        return ( isset($post_data[$key]) && is_scalar($post_data[$key]) ) ? absint($post_data[$key]) : 0;

    }


    /**
     * get_posted_text
     *
     * @param  array  $post_data Slashed form data.
     * @param  string $key
     * @return string A single line of plain text.
     */
    protected function get_posted_text($post_data, $key) {

        if( !isset($post_data[$key]) || !is_string($post_data[$key]) ) {
            return '';
        }

        return sanitize_text_field( wp_unslash($post_data[$key]) );

    }


    /**
     * get_posted_roles
     *
     * @param  array  $post_data Slashed form data.
     * @param  string $key
     * @return array The submitted roles that exist on this website.
     */
    protected function get_posted_roles($post_data, $key) {

        if( !isset($post_data[$key]) || !is_array($post_data[$key]) ) {
            return array();
        }

        $roles = array_filter( wp_unslash($post_data[$key]), 'is_string' );
        $available_roles = array_keys( wp_roles()->get_names() );

        // role names that are numeric are integer array keys, so compare them as strings
        return array_values( array_unique( array_intersect( $roles, array_map('strval', $available_roles) ) ) );

    }

	
	/**
	 * end_sessions
	 *
	 * @param  array $post_data
	 * @return void
	 */
	protected function end_sessions($post_data) {
			
        if( isset($post_data['value']) && $post_data['value'] === 'true' ) {

            // end all sessions
            $wp_session_token = WP_Session_Tokens::get_instance(get_current_user_id());
            $wp_session_token->destroy_all_for_all_users();

			// clear the login user count
			$user_count = get_option('persistent_login_user_count');
			if( is_array($user_count) ) {
				foreach( $user_count as $key => $value ) {
					$user_count[$key] = 0;
				}
				update_option('persistent_login_user_count', $user_count);
			}

			// redirect the user and notify that everyone was logged out
			$this->redirect_with_message($this->get_redirect_url($post_data), 302, 'users-logged-out');

        }
     

	}

    
    /**
     * update_general_settings
     *
     * @return void
     */    
	protected function update_general_settings($post_data) {

        // update control for hiding dashboard stats
        $this->update_dashboard_stats($post_data);

        // update control for plugin specific logic
        $this->update_duplicate_sessions($post_data);
        
        // Redirect with success message
        $redirect_url = $this->get_redirect_url($post_data, admin_url('users.php?page=wp-persistent-login&tab=persistent-login'));
        $this->redirect_with_message($redirect_url, 302, 'settings-saved', 'updated');
    }

		/**
	 * update_active_login_settings
	 *
	 * @param  mixed $post_data
	 * @return void
	 */
	protected function update_active_login_settings($post_data) {

		// Verify nonce
        check_admin_referer('update_active_login_settings_action', 'update_active_login_settings_nonce');

		// update user preferences for active logins
		$this->update_limit_active_logins($post_data);
		
		// update the profile page visibility for the active logins section
		$this->update_hide_active_logins_profile($post_data);

		// update the logic when login limit is reached
        $this->update_limit_reached_logic($post_data);
		
		// Redirect with success message
        $redirect_url = $this->get_redirect_url($post_data, admin_url('users.php?page=wp-persistent-login&tab=active_logins'));
        $this->redirect_with_message($redirect_url, 302, 'active-logins-saved', 'updated');
	}

	
	/**
	 * update_login_history_settings
	 *
	 * @param  mixed $post_data
	 * @return void
	 */
	protected function update_login_history_settings($post_data) {
		// Verify nonce
        check_admin_referer('update_login_history_settings_action', 'update_login_history_settings_nonce');

		$this->update_login_history($post_data);

		$this->update_display_user_login_history($post_data);

		$this->update_notify_new_logins($post_data);

		$this->update_notification_email_subject($post_data);

		$this->update_notification_email_template($post_data);

		// Redirect with success message
        $redirect_url = $this->get_redirect_url($post_data, admin_url('users.php?page=wp-persistent-login&tab=login_history'));
        $this->redirect_with_message($redirect_url, 302, 'login-history-saved', 'updated');
	}

    
    /**
     * update_dashboard_stats
     *
     * @param  string $setting
     * @return bool
     */
    protected function update_dashboard_stats($post_data) {

        update_option('persistent_login_dashboard_stats', $this->get_posted_toggle($post_data, 'hidedashboardstats'));

        return true;

    }

    
    /**
     * get_dashboard_stats
     *
     * @return string
     */
    public function get_dashboard_stats() {

        $dashboard_stats = get_option('persistent_login_dashboard_stats');
        return $dashboard_stats;

    }


	/**
     * get_persistent_login_options
     *
     * @return array
     */
    protected function get_persistent_login_options() {

        $options = get_option('persistent_login_options');

		// check if options is empty, if it is, return an empty array
		if( empty($options) ) {
			return array();
		}

        return $options;

    }


    
    /**
     * update_duplicate_sessions
     *
     * @param  array $post_data
     * @return void
     */
    protected function update_duplicate_sessions($post_data) {

        $options = $this->get_persistent_login_options();

        // duplicate sessions
        $options['duplicateSessions'] = $this->get_posted_toggle($post_data, 'duplicateSessions');
                
        return update_option('persistent_login_options', $options);

    }

    
    
    /**
     * get_duplicate_sessions
     *
     * @return string
     */
    public function get_duplicate_sessions() {

        $options = $this->get_persistent_login_options();
        if( isset($options['duplicateSessions']) ) {
            return $options['duplicateSessions'];
        } else {
            return '0';
        }

    }



	/**
     * update_limit_active_logins
     *
     * @param  array $post_data
     * @return bool
     */
    protected function update_limit_active_logins($post_data) {

        $options = $this->get_persistent_login_options();

        // limit active logins
        $options['limitActiveLogins'] = $this->get_posted_toggle($post_data, 'limitActiveLogins');
                
        return update_option('persistent_login_options', $options);

    }


	    
    /**
     * get_limit_active_logins
     *
     * @return string
     */
    public function get_limit_active_logins() {

        $options = $this->get_persistent_login_options();
        if( isset($options['limitActiveLogins']) ) {
            return $options['limitActiveLogins'];
        } else {
            return '0';
        }

    }
	
	/**
     * get_hide_active_logins_profile
     *
     * @return string
     */
	public function get_hide_active_logins_profile() {

	    $options = $this->get_persistent_login_options();
	    if( isset($options['hideActiveLoginsProfile']) ) {
	        return $options['hideActiveLoginsProfile'];
	    } else {
	        return '0';
	    }

	}

	/**
     * update_hide_active_logins_profile
     *
     * @param  array $post_data
     * @return bool
     */
	protected function update_hide_active_logins_profile($post_data) {

	    $options = $this->get_persistent_login_options();

	    // Store the profile visibility toggle alongside the other active login settings.
	    $options['hideActiveLoginsProfile'] = $this->get_posted_toggle($post_data, 'hideActiveLoginsProfile');

	    return update_option('persistent_login_options', $options);

	}



	/**
     * get_limit_reached_logic
     *
     * @return string
     */
    public function get_limit_reached_logic() {
        
        $options = $this->get_persistent_login_options();
		if( isset( $options['activeLoginLogic'] ) ) {
			$active_login_logic = sanitize_text_field( $options['activeLoginLogic'] );
		} else {
			$active_login_logic = 'automatic';
		}

		// Backward compatibility for historical values that map to current logic names.
		if ( 'oldest' === $active_login_logic ) {
			$active_login_logic = 'automatic';
		} elseif ( 'reject' === $active_login_logic ) {
			$active_login_logic = 'block';
		}

		$valid_logic_values = array(
			'automatic',
			'manual',
			'block',
		);

		if ( ! in_array( $active_login_logic, $valid_logic_values, true ) ) {
			$active_login_logic = 'automatic';
		}

        return $active_login_logic;

    }

    /**
     * update_limit_reached_logic
     *
     * @param  array $post_data
     * @return bool
     */
    protected function update_limit_reached_logic($post_data) {

        if( isset($post_data['activeLoginLogic']) ) : 
							    
            $logic = sanitize_text_field($post_data['activeLoginLogic']);

			// Allow legacy aliases while persisting canonical values.
			if ( 'oldest' === $logic ) {
				$logic = 'automatic';
			} elseif ( 'reject' === $logic ) {
				$logic = 'block';
			}

			$valid_logic_values = array(
				'automatic',
				'manual',
				'block',
			);

			if ( ! in_array( $logic, $valid_logic_values, true ) ) {
				$logic = 'automatic';
			}

            $options = $this->get_persistent_login_options();
            $options['activeLoginLogic'] = $logic;

			return update_option('persistent_login_options', $options);

        endif;

        return false;
    }

	
	/**
	 * get_login_history
	 *
	 * @return string
	 */
	public function get_login_history() {

		$options = $this->get_persistent_login_options();
        if( isset( $options['enableLoginHistory'] ) ) {
            $login_history = $options['enableLoginHistory'];
        } else {
            $login_history = '0';
        }

        return $login_history;

	}


	/**
     * update_login_history
     *
     * @param  array $post_data
     * @return bool
     */
    protected function update_login_history($post_data) {

		$options = $this->get_persistent_login_options();

        $login_history = $this->get_posted_toggle($post_data, 'enableLoginHistory');

		// update the option
		$options['enableLoginHistory'] = $login_history;

		// if login history is enabled, create the table if it doesn't exist
		if( $login_history === '1' ) {
			$login_history = new WP_Persistent_Login_Login_History();
			$has_table = $login_history->has_login_history_table();
			if( !$has_table ) {
				$create_table = $login_history->create_login_history_table();
			}
		}

		return update_option('persistent_login_options', $options);

    }


	/**
	 * get_display_user_login_history
	 *
	 * @return string
	 */
	public function get_display_user_login_history() {

		$options = $this->get_persistent_login_options();
        if( isset( $options['displayUserLoginHistory'] ) ) {
            $display_user_login_history = $options['displayUserLoginHistory'];
        } else {
            $display_user_login_history = '0';
        }

        return $display_user_login_history;

	}


	/**
     * update_display_user_login_history
     *
     * @param  array $post_data
     * @return bool
     */
    protected function update_display_user_login_history($post_data) {

		$options = $this->get_persistent_login_options();

		// update the option
		$options['displayUserLoginHistory'] = $this->get_posted_toggle($post_data, 'displayUserLoginHistory');

		return update_option('persistent_login_options', $options);

    }


	
	/**
	 * get_notify_new_logins
	 *
	 * @return void
	 */
	protected function get_notify_new_logins() {

		$options = $this->get_persistent_login_options();
        if( isset( $options['notifyNewLogins'] ) ) {
            $notify_new_logins = $options['notifyNewLogins'];
        } else {
            $notify_new_logins = '0';
        }

        return $notify_new_logins;

	}

	
	/**
	 * update_notify_new_logins
	 *
	 * @return void
	 */
	protected function update_notify_new_logins($post_data) {

		$options = $this->get_persistent_login_options();
		
        $options['notifyNewLogins'] = $this->get_posted_toggle($post_data, 'notifyNewLogins');
        
        return update_option('persistent_login_options', $options);

	}


	/**
	 * get_notification_email_subject
	 * 
	 * @return string
	 * @since 2.1.2
	 */
	public function get_notification_email_subject() {
		
		$notification_email_subject = get_option('persistent_login_notification_email_subject');
		if( $notification_email_subject === false || $notification_email_subject === '' ) {
			$notification_email_subject = __('New login detected to your account', 'wp-persistent-login');
		}

		return $notification_email_subject;

	}


	/**
	 * get_notification_email_template
	 *
	 * @return string
	 */
	public function get_notification_email_template($wpautop = true) {

		$notification_email_template = get_option('persistent_login_notification_email_template');
        if( $notification_email_template === false || $notification_email_template === '' ) {
            $notification_email_template = __('
Hi,

This is an email notification to let you know that you have been logged in from a new device, browser or location on your {{SITE_NAME}} account. 
			
If you have just logged in, you can safely ignore this email. 
			
If you did not login, we recommend that you login and review your active logins and update your password. 
			
New Login Details:
Device: {{DEVICE_DETAILS}}
IP Address: {{IP_ADDRESS}}
Date & Time: {{TIMESTAMP}}

Thanks,
{{SITE_NAME}}
', 'wp-persistent-login');
        }

		// wpautop $notification_email_template
		if( $wpautop === true ) {
			$notification_email_template = wpautop($notification_email_template);
		}

        return $notification_email_template;

	}


	/**
	 * update_notification_email_subject
	 * 
	 * @param  array $post_data
	 * @return void
	 */
	protected function update_notification_email_subject($post_data) {

		$notification_email_subject = $this->get_posted_text($post_data, 'notification_email_subject');

		return update_option('persistent_login_notification_email_subject', $notification_email_subject);

	}

	
	/**
	 * update_notification_email_template
	 *
	 * @return void
	 */
	protected function update_notification_email_template($post_data) {

        if( isset($post_data['notification_email_template']) && is_string($post_data['notification_email_template']) ) {

            $notification_email_template = wp_unslash($post_data['notification_email_template']);

            // users who can't post unfiltered HTML are limited to the HTML allowed in posts
            if( !current_user_can('unfiltered_html') ) {
                $notification_email_template = wp_kses_post($notification_email_template);
            }

		} else {
			$notification_email_template = '';
        }

		return update_option('persistent_login_notification_email_template', $notification_email_template);

	}



    /**
	 * output_login_count_meta_box
	 *
	 * @param  bool $premium
	 * @return string
	 */
	public function output_login_count_meta_box() {

		?>

		<div class="postbox-container" style="max-width: 500px;">
			<div class="metabox-holder"> 
						
				<div class="postbox" style="margin-bottom: 1rem;">
					<div class="inside">
						
						<h3><?php esc_html_e('Usage', 'wp-persistent-login' ); ?></h3>

						<?php
							// check if WP_CRON is enabled and running
							if( defined('DISABLE_WP_CRON') ) {
								if( DISABLE_WP_CRON == true ) {
									echo sprintf(
										'<p style="background: #ffadad; padding: 0.75rem 1rem; font-weight: 600; color: black; border: 2px solid #cf8181;">%s</p>', 
										esc_html__('Notice: WP Cron is disabled. The user count below will not work without it. Persistent Login will still function normally. Please enable WP Cron to view logged in user metrics.', 'wp-persistent-login' )
									);
								}
							}	
						?>

						<?php
							$count = new WP_Persistent_Login_User_Count();
							if( $count->is_user_count_running() ) {
								echo sprintf('<p>%s</p>', wp_kses( (string) $count->output_current_counting_role(), array( 'br' => array() ) ));
							}
							echo sprintf('<p>%s</p>', esc_html( $count->output_loggedin_user_count() ));
						?>
						
						<strong style="margin-bottom: 5px; display: block;">
							<?php esc_html_e('Usage Breakdown:', 'wp-persistent-login' ); ?>
						</strong>
						<?php $count->output_user_count_breakdown(); // prints its own HTML ?>
						
						<?php if( WPPL_PR === false ) : ?>
							<p style="clear: both; display: block;">
								<small>
									<?php 
										esc_html_e(
											'Did you know you can control which user roles are kept logged in by upgrading?', 'wp-persistent-login' ); 
									?>
								</small>
							</p>
						<?php endif; ?>
						
						<?php $count->output_next_count(); // prints its own HTML ?>
																								
					</div>
				</div>

				<!-- end all sessions -->
				<form method="POST">

					<?php wp_nonce_field( 'end_sessions_action', 'end_sessions_nonce' ); ?>
					<input type="hidden" name="wppl_method" value="end_sessions" />
					<input type="hidden" name="value" value="true" />

					<input type="submit" name="sessions" id="sessions" value="End all sessions" class="button"><br/>
					<p style="margin-top: 0;">
						<small>
							<?php 
								esc_html_e(
									'If you end all sessions, all users will be logged out of the website (including you).', 
									 'wp-persistent-login' ); 
							?>
						</small>
					</p>

				</form>
				<!-- END end all sessions -->
				
			</div>
		</div>
		
		<div style="display: block; clear: both;"></div>

		<?php

	}


	

		
	/**
	 * persistent_login_options_display
	 *
	 * @since 2.0.0
	 * @return string
	 */
	public function persistent_login_options_display() {

		$default_tab = NULL;
		$tab = ( isset($_GET['tab']) && is_string($_GET['tab']) ) ? sanitize_key($_GET['tab']) : $default_tab;

		if( isset($_GET['view']) ) {
			
			// updated db version
			if( $_GET['view'] === 'update' ) {
				$message = __('Persistent Login has been updated to the latest database version!', 'wp-persistent-login' );
				$class = 'notice updated';
				printf( '<div class="%1$s"><p>%2$s</p></div>', esc_attr( $class ), esc_html( $message ) ); 
			}
		
		}


		?>

	
		<div class="wrap">
			
			<h1><?php esc_html_e('Persistent Login', 'wp-persistent-login' ); ?></h1>
			<h2 style="float: left; margin-top: 0;"><?php esc_html_e('Free Forever Plan', 'wp-persistent-login' ); ?></h2>
			
			<div style="float: right;">
				<p>
					<?php foreach( WP_Persistent_Login_Links::get_header_links() as $link ) : ?>
						<a href="<?php echo esc_url( $link['url'] ); ?>" class="wppl-button">
							<?php echo esc_html( $link['label'] ); ?>
						</a>
					<?php endforeach; ?>
				</p>
			</div>
			<div class="clear"></div>	
			
			<div class="main-content" style="width: calc(100% - 270px); float: left;">
						
				<nav class="nav-tab-wrapper">
					<a 
						href="<?php echo esc_url( WPPL_SETTINGS_PAGE ); ?>" 
						class="nav-tab <?php echo ( $tab === NULL ) ? 'nav-tab-active' : ''; ?>"
					>
						<?php esc_html_e('Dashboard', 'wp-persistent-login' ); ?>
					</a>
					<a 
						href="<?php echo esc_url( WPPL_SETTINGS_PAGE . '&tab=persistent-login' ); ?>" 
						class="nav-tab <?php echo ( $tab === 'persistent-login' ) ? 'nav-tab-active' : ''; ?>"
					>
						<?php esc_html_e('Persistent Login', 'wp-persistent-login' ); ?>
					</a>
					<a 
						href="<?php echo esc_url( WPPL_SETTINGS_PAGE . '&tab=active-logins' ); ?>" 
						class="nav-tab <?php echo ( $tab === 'active-logins' ) ? 'nav-tab-active' : ''; ?>"
					>
						<?php esc_html_e('Active Logins', 'wp-persistent-login' ); ?>
					</a>
					<a 
						href="<?php echo esc_url( WPPL_SETTINGS_PAGE . '&tab=login-history' ); ?>" 
						class="nav-tab <?php echo ( $tab === 'login-history' ) ? 'nav-tab-active' : ''; ?>"
					>
						<?php esc_html_e('Login History', 'wp-persistent-login' ); ?>
					</a>
				</nav>

				<div class="tab-content">
					<?php if( !isset($tab) ) : ?>

						<h1>Dashboard</h1>
						<p>
							<?php 
								esc_html_e(
									'Persistent login will keep all users logged in automatically. For free. Forever.', 
									 'wp-persistent-login' ); 
							?>
						</p>
						<?php $this->output_login_count_meta_box(); ?>							<?php elseif( $tab === 'persistent-login' ) : ?>
					
						<?php 
							$dashboard = new WP_Persistent_Login_Dashboard();
							$dashboard->display_persistent_login_settings(); 
						?>
					
					<?php elseif( $tab === 'active-logins' ) : ?>
					
						<h1>
							<?php 
								esc_html_e(
									'Active Login Settings', 
									 'wp-persistent-login' ); 
							?>
						</h1>
						<p>
							<?php 
								esc_html_e(
									'Control how many active logins users can have at any one time.', 
									 'wp-persistent-login' ); 
							?>
						</p>

						<form method="POST">
					
							<input type="hidden" name="wppl_method" value="update_active_login_settings" />
							<?php wp_nonce_field( 'update_active_login_settings_action', 'update_active_login_settings_nonce' ); ?>
						
							<table class="form-table">
								<tbody>

									<!-- enable active login limit -->
									<?php $limit_active_logins = $this->get_limit_active_logins(); ?> 
									<tr style="border-bottom: 1px solid #dfdfdf;">
										<th>
											<?php esc_html_e('Limit active logins', 'wp-persistent-login' ); ?><br/>
										</th>
										<td>
											<label style="width: auto; display: inline-block;">
												<input 
													name="limitActiveLogins" id="limitActiveLogins" type="checkbox" value="1" 
													class="regular-checkbox" <?php echo ($limit_active_logins === '0' || $limit_active_logins === NULL ) ? '' : 'checked'; ?>
												/>
												<?php echo wp_kses( __('Limit users to <strong>1 active login</strong>', 'wp-persistent-login' ), array( 'strong' => array() ) ); ?>
											</label><br/>
											<p style="padding-top: 0.5rem;">
												<?php esc_html_e('When a user reaches the active login limit, they will automatically be logged out from their oldest session.', 'wp-persistent-login' ); ?>
											</p>
											<br/>
											<p class="description">
												<small>
													<?php esc_html_e('To change the active logins limit, which roles it applies to and let users select which session to end, please consider upgrading.', 'wp-persistent-login' ); ?>
												</small>
											</p>
											
										</td>
									</tr>
									<!-- END enable active login limit -->

									<!-- limit reached -->
                                    <?php 
                                        $limit_reached_logic = $this->get_limit_reached_logic(); 
                                        $limit_reached_options = array(
                                            array(
                                                'label' => __('Automatically end the oldest active login for the user.', 'wp-persistent-login' ),
                                                'value' => 'automatic'
                                            ),
                                            array(
                                                'label' => __( 'Block new logins if active login limit reached.', 'wp-persistent-login' ),
                                                'value' => 'block'
                                            )
                                        );
                                    ?>
                                    <tr style="border-bottom: 1px solid #dfdfdf;">
                                        <th>
                                            <?php esc_html_e('Limit reached logic', 'wp-persistent-login' ); ?><br/>
                                        </th>
                                        <td>
                                            <?php foreach( $limit_reached_options as $option ) : ?>
                                                <label style="width: auto; display: inline-block; margin-bottom: 10px;">
                                                    <input 
                                                        name="activeLoginLogic" 
                                                        id="<?php echo esc_attr( $option['value'] ); ?>" 
                                                        type="radio" 
                                                        value="<?php echo esc_attr( $option['value'] ); ?>" 
                                                        class="regular-radio js-maximum-logins-logic" 
                                                        <?php echo ( $limit_reached_logic === $option['value'] ) ? ' checked' : ''; ?>
                                                    /> 
                                                    <?php echo esc_html( $option['label'] ); ?>
                                                </label><br/>
                                            <?php endforeach; ?>
                                        </td>
                                    </tr>
                                    <!-- END limit reached -->

									<!-- manage active logins -->
									<tr style="border-bottom: 1px solid #dfdfdf;">
										<th>
											<?php esc_html_e('Manage Active Logins', 'wp-persistent-login' ); ?><br/>
										</th>
										<td>
											<p>
												<?php esc_html_e('You can manage your own active logins from your profile page in the dashboard.', 'wp-persistent-login' ); ?>
											</p>
											<br/>
											<p>
												<a href="<?php echo esc_url( admin_url('profile.php#sessions') ); ?>" class="button button-primary">
													<?php esc_html_e('Manage your active logins', 'wp-persistent-login' ); ?>
												</a>
												&nbsp;<?php esc_html_e('or', 'wp-persistent-login' ); ?>&nbsp;
												<a href="<?php echo esc_url( WP_Persistent_Login_Links::get_upgrade_url( true ) ); ?>" class="button ">
													<?php esc_html_e('Upgrade', 'wp-persistent-login' ); ?>
												</a>
											</p>
											<br/>
											<p class="description">
												<small>
													<?php esc_html_e('To manage all active logins & allow users to manage their own active logins from the front-end, please consider upgrading.', 'wp-persistent-login' ); ?>
												</small>
											</p>
										</td>
									</tr>
									<!-- END manage sessions -->

								</tbody>
							</table>
							<p class="submit">
								<input 
									type="submit" name="submit" id="submit" class="button button-primary" 
									value="<?php esc_attr_e('Save Active Login Settings', 'wp-persistent-login' ); ?>"
								>
							</p>
						</form>
					
					<?php elseif( $tab === 'login-history' ) : ?>

						<h1>
							<?php 
								esc_html_e(
									'Login History Settings', 
									 'wp-persistent-login' ); 
							?>
						</h1>
						<p>
							<?php 
								esc_html_e(
									'Store login history and notify users of logins from new devices for improved security.', 
									 'wp-persistent-login' ); 
							?>
						</p>

						<form method="POST">
					
							<input type="hidden" name="wppl_method" value="update_login_history_settings" />
							<?php wp_nonce_field( 'update_login_history_settings_action', 'update_login_history_settings_nonce' ); ?>
						
							<table class="form-table">
								<tbody>

									<!-- enable login history -->
									<?php  $login_history = $this->get_login_history(); ?> 
									<tr style="border-bottom: 1px solid #dfdfdf;">
										<th>
											<?php esc_html_e('Collect login history', 'wp-persistent-login' ); ?><br/>
										</th>
										<td>
											<label style="width: auto; display: inline-block;">
												<input 
													name="enableLoginHistory" id="enableLoginHistory" type="checkbox" value="1" 
													class="regular-checkbox" <?php echo ($login_history === '0' || $login_history === NULL ) ? '' : 'checked'; ?>
												/>
												<?php esc_html_e('Collect login history', 'wp-persistent-login' ); ?>
											</label><br/>
											<p class="description">
												<small>
													<?php esc_html_e('When enabled, your website will start collecting login history data.', 'wp-persistent-login' ); ?><br/>
												</small>
											
											</p>	
											
										</td>
									</tr>
									<!-- END enable login history -->

									<?php if( $login_history === '1' ) : ?>

										<!-- notify users of new logins -->
										<?php $notify_new_logins = $this->get_notify_new_logins(); ?> 
										<tr style="border-bottom: 1px solid #dfdfdf;">
											<th>
												<?php esc_html_e('Notify users of new logins', 'wp-persistent-login' ); ?><br/>
											</th>
											<td>
												<label style="width: auto; display: inline-block;">
													<input 
														name="notifyNewLogins" id="notifyNewLogins" type="checkbox" value="1" 
														class="regular-checkbox" <?php echo ($notify_new_logins === '0' || $notify_new_logins === NULL ) ? '' : 'checked'; ?>
													/>
													<?php esc_html_e('Send users an email when they login from a new device or browser.', 'wp-persistent-login' ); ?>
												</label><br/>
												<p class="description">
													<small>
														<?php esc_html_e('When selected, the email template below will be sent to users when a login from a new device is detected. If unchecked, no email will be sent.', 'wp-persistent-login' ); ?>
													</small>
												</p>								
											</td>
										</tr>
										<!-- END notify users of new logins -->


										<!-- email notificaton to users -->
										
										<tr style="border-bottom: 1px solid #dfdfdf;">
											<th>
												<?php esc_html_e('New login detected email notification template', 'wp-persistent-login' ); ?><br/>
											</th>
											<td>

												<!-- subject input -->
												<?php $email_notification_subject = $this->get_notification_email_subject(); ?>
												<label>
													Subject
													<input 
														type="text" name="notificationEmailSubject" id="notificationEmailSubject" 
														placeholder="<?php esc_attr_e('New login detected on {{SITE_NAME}}', 'wp-persistent-login' ); ?>" 
														style="width: 100%; margin-bottom: 1rem;" 
														value="<?php echo esc_attr( $email_notification_subject ); ?>"
													/>
												</label>

												<?php $email_notification_email_template = $this->get_notification_email_template(false); ?> 
												<label>
													Email
													<textarea name="notificatioinEmailTemplate" id="notificatioinEmailTemplate" cols="1" rows="17" style="width: 100%;"><?php echo esc_textarea( $email_notification_email_template ); ?></textarea>
												</label>

												<h4 style="margin-bottom: 0;">
													<?php esc_html_e('Shortcodes', 'wp-persistent-login' ); ?>:
												</h4>
												<ul style="display: grid; grid-template-columns: 1fr 1fr; grid-gap: 0 1rem; font-size: 0.85em;">
													<li><strong>{{TIMESTAMP}}</strong> - <?php esc_html_e('The date and time of the new login.', 'wp-persistent-login' ); ?></li>
													<li><strong>{{DEVICE_DETAILS}}</strong> - <?php esc_html_e('The browser and device details of the new login.', 'wp-persistent-login' ); ?></li></li>
													<li><strong>{{IP_ADDRESS}}</strong> - <?php esc_html_e('The IP address of the new login.', 'wp-persistent-login' ); ?></li>
													<li><strong>{{SITE_NAME}}</strong> - <?php esc_html_e('The title of the website from Settings > General.', 'wp-persistent-login' ); ?></li>
													<li><strong>{{USER_EMAIL}}</strong> - <?php esc_html_e('The email address of the user.', 'wp-persistent-login' ); ?></li>
													<li><strong>{{USERNAME}}</strong> - <?php esc_html_e('The username of the user.', 'wp-persistent-login' ); ?></li>
													<li><strong>{{USER_DISPLAY_NAME}}</strong> - <?php esc_html_e('The display name of the user.', 'wp-persistent-login' ); ?></li>
													<li><strong>{{USER_FIRST_NAME}}</strong> - <?php esc_html_e('The first name of the user.', 'wp-persistent-login' ); ?></li>
													<li><strong>{{USER_LAST_NAME}}</strong> - <?php esc_html_e('The last name of the user.', 'wp-persistent-login' ); ?></li>
												</ul>
												<div style="display: flex; align-items: center; gap: 1rem; margin-top: 2rem;">
													<h4 style="margin: 0;">
														<?php esc_html_e('Test email notification template', 'wp-persistent-login' ); ?>
													</h4>
													<div class="test-email-container">
														<input type="email" id="testEmail" name="testEmail" placeholder="test@email.com" class="js-test-email" />
														<button class="button button-primary js-send-test-email">
															<?php esc_html_e('Send Test Email', 'wp-persistent-login' ); ?>
														</button>
													</div>
												</div>
												<span class="js-test-email-response" style="text-align: center; display: block; padding: 0.5rem;"></span>
												<p class="description">
													<small>
														<?php esc_html_e('Sends a test email using the data from your current login session.', 'wp-persistent-login' ); ?>
													</small>
												</p>	
											</td>
										</tr>
										<!-- END email notification to users -->

									<?php endif; ?>

								</tbody>
							</table>
							<p class="submit">
								<input 
									type="submit" name="submit" id="submit" class="button button-primary" 
									value="<?php esc_attr_e('Save Login History Settings', 'wp-persistent-login' ); ?>"
								>
							</p>
						</form>


					<?php endif; ?>	
				</div>

			</div>

			<div class="postbox-container sidebar" style="max-width: 250px; float: right;">
				<div class="metabox-holder"> 
					<div class="postbox">
						<div class="inside">
							<h3 style="margin-top: 1rem; cursor: auto;">Want a new feature?</h3>
							<p>If you'd like to see a new feature on Persistent Login, just request it by clicking the button below and <strong>choose the Feature Request option</strong>.</p>
							<a href="<?php echo esc_url( WP_Persistent_Login_Links::get_support_url() ); ?>" class="button">
								Request a Feature
							</a>
						</div>
					</div>
					<div class="postbox">
						<div class="inside">
							<h3>Try premium for 7 days, free</h3>
							<p>Persistent Login is great, but we've made it even better!</p>
							<p>If you love Persistent Login, but want more control, have a look at the <a href="<?php echo esc_url( WP_Persistent_Login_Links::get_upgrade_url() ); ?>">features in our premium version</a>. </p>
							<p style="line-height: 40px;">	    	
								<a href="<?php echo esc_url( WP_Persistent_Login_Links::get_upgrade_url( true ) ); ?>" class="button button-primary">
									7 Day Free Trial
								</a>
								&nbsp; or &nbsp;
								<a href="<?php echo esc_url( WP_Persistent_Login_Links::get_upgrade_url() ); ?>" class="button">
									Purchase Premium
								</a>
							</p>
						</div>
					</div>
				</div>
			</div>

			<div style="clear:both; display: block;"></div>
							
		</div>

		<style>
			.tab-content {
				padding: 2.5%;
			}
			@media all and ( max-width: 1100px ) {
				.main-content {
					width: 100%;
					float: none;
				}
				.sidebar {
					float: none;
				}
			}
		</style>
		<?php
	
		
	} // end persistent_login_options_display	 
	
	/**
     * AJAX handler for getting user count status
     */    
	public function ajax_get_user_count_status() {
        // Check nonce for security
        if ( ! isset( $_POST['nonce'] ) || ! is_string( $_POST['nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ) ), 'wppl_feature_toggle_nonce' ) ) {
            wp_send_json_error( array( 'message' => 'Security check failed' ) );
        }

        // Only administrators can see the user count
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( array( 'message' => __( 'You do not have sufficient permissions to perform this action.', 'wp-persistent-login' ) ) );
        }
        
        $user_count = new WP_Persistent_Login_User_Count();
        $is_counting = $user_count->is_user_count_running();
        
        if (!$is_counting) {
            wp_send_json_success(array(
                'is_counting' => false
            ));
            return;
        }
        
        // Get current role being counted
        $current_role = $user_count->get_current_counting_role();
        // The message is added to the page as HTML, and only needs a line break
        $current_role_message = wp_kses( (string) $user_count->output_current_counting_role(), array( 'br' => array() ) );
        
        // Get current temporary count data
        $temp_counts = get_transient('persistent_login_user_count_temporary') ?: NULL;
        $final_counts = get_option('persistent_login_user_count');
        
        // Merge temporary counts with the final counts
        $role_counts = $final_counts;
        if (is_array($temp_counts)) {
            foreach ($temp_counts as $role => $count) {
                if (isset($role_counts[$role])) {
                    $role_counts[$role] = $count;
                }
            }
        }

		// check if there is a persistent_login_user_count_warning transient
		$warning_transient = get_transient('persistent_login_user_count_warning') ?: false;

        
        wp_send_json_success(array(
            'is_counting' => true,
            'current_role' => $current_role,
            'current_role_message' => $current_role_message,
            'role_counts' => $role_counts,
			'temp_counts' => $temp_counts,
            'warning' => $warning_transient
        ));
    }
	
	/**
     * redirect_with_message
     *
     * Redirects the user with a message
     * 
     * @param string $redirect_url The URL to redirect to
     * @param int $code The HTTP code to use for the redirect
     * @param string $message The key of the message to display, see get_notice_message()
     * @param string $type The message type (error or updated)
     * @return void
     */
    protected function redirect_with_message($redirect_url, $code = 302, $message = '', $type = 'updated') {

        // Only redirect within this website, and use the settings page if the URL isn't allowed
        if( !empty($redirect_url) ) {
            $redirect_url = wp_validate_redirect($redirect_url, WPPL_SETTINGS_PAGE);
        } else {
            $redirect_url = WPPL_SETTINGS_PAGE;
        }

        // Replace any previous message in the URL
        $redirect_url = remove_query_arg( array( 'wppl-msg', 'type' ), $redirect_url );
        if( self::get_notice_message($message) !== '' ) {
            $redirect_url = add_query_arg(
                array(
                    'wppl-msg' => $message,
                    'type' => self::get_notice_type($type)
                ),
                $redirect_url
            );
        }
        
        // Perform the redirect
        wp_safe_redirect($redirect_url, $code);
        exit;
    }
}

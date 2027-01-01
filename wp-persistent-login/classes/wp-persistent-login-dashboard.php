<?php

// If this file is called directly, abort.
defined( 'WPINC' ) || die( 'Well, get lost.' );


/**
 * Class WP_Persistent_Login_Settings
 *
 * @since 2.2.0
 */
class WP_Persistent_Login_Dashboard {

    /**
     * Initialize the class and set its properties.
     *
     * @since  2.3.0
     * @access public
     *
     * @return void
     */
    public function __construct() {
        
        // constructor code here if needed in the future

    }

    /**
     * Renders the common page header used across all plugin pages
     * 
     * @since 2.3.0
     * @param string $title Optional page title to display in the breadcrumb
     * @return void
     */
    private function render_page_header($title = '') {
        wp_enqueue_style('dashicons');
        wp_enqueue_script('jquery'); // Ensure jQuery is loaded
        ?>
        
        <script type="text/javascript">
            var ajaxurl = <?php echo wp_json_encode( admin_url('admin-ajax.php'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ); ?>;
        </script>

        <div class="wppl-container">
            <div class="header">
                <div>
                    <h1><?php esc_html_e( 'Persistent Login', 'wp-persistent-login' ); ?></h1>
                    <p class="text-black">
                        <?php esc_html_e('Keeping users logged into WordPress since 2014', 'wp-persistent-login'); ?>
                    </p>
                </div>
                <div>
                    <?php foreach( WP_Persistent_Login_Links::get_header_links() as $link ) : ?>
                        <a href="<?php echo esc_url( $link['url'] ); ?>" class="button"<?php echo $link['new_tab'] ? ' target="_blank"' : ''; ?>>
                            <?php echo esc_html( $link['label'] ); ?>
                        </a>
                    <?php endforeach; ?>
                </div>
            </div>


            <div class="wppl-wrap">

                 <?php
                    // The query arg only carries a message key. The text comes from a fixed list, so request data is never printed.
                    $notice_message = isset($_GET['wppl-msg']) ? WP_Persistent_Login_Settings::get_notice_message( wp_unslash( $_GET['wppl-msg'] ) ) : '';
                    $notice_type = isset($_GET['type']) ? WP_Persistent_Login_Settings::get_notice_type( wp_unslash( $_GET['type'] ) ) : 'updated';
                    $notice_class = ( $notice_type === 'error' ) ? 'notice-error' : 'notice-success';
                 ?>
                 <?php if( $notice_message !== '' ) : ?>
                    <div class="notice <?php echo esc_attr( $notice_class ); ?> is-dismissible" style="margin-bottom: 2rem;">
                        <p><strong><?php echo esc_html( $notice_message ); ?></strong></p>
                    </div>
                <?php endif; ?>

                <?php if (!empty($title)) : ?>
                    <div class="breadcrumb">
                        <a href="<?php echo esc_url( admin_url('users.php?page=wp-persistent-login') ); ?>" class="breadcrumb-link">
                            <span class="dashicons dashicons-dashboard"></span>
                            <?php esc_html_e('Dashboard', 'wp-persistent-login'); ?>
                        </a>
                        <span class="breadcrumb-separator">›</span>
                        <span class="breadcrumb-current"><?php echo esc_html( $title ); ?></span>
                    </div>
                <?php endif; ?>

        <?php    
    }    
    
    public function display_dashboard() {
        $this->render_page_header();
        ?>
            <h2><?php esc_html_e('Dashboard', 'wp-persistent-login'); ?></h2>
            <p><?php esc_html_e( 'Persistent login will keep all users logged in automatically. For free. Forever.', 'wp-persistent-login' ); ?></p>
            <?php 
                $support_page_url = WP_Persistent_Login_Links::get_support_url(); // empty if there is no support page
                $review_page_url = WPPL_REVIEW_PAGE;
            ?>
            <p>
                <?php if( $support_page_url !== '' ) : ?>
                    <?php
                        printf(
                            /* translators: %s: Support page URL */
                            esc_html__( 'If you have any questions or need help, please visit our support page:', 'wp-persistent-login' ) . ' <a href="%s" target="_blank">' . esc_html__( 'Support', 'wp-persistent-login' ) . '</a>',
                            esc_url( $support_page_url )
                        );
                    ?>
                    <br/>
                <?php endif; ?>
                <?php
                    printf(
                        /* translators: %s: Review page URL */
                        esc_html__( 'If you like this plugin, please consider leaving a review:', 'wp-persistent-login' ) . ' <a href="%s" target="_blank">' . esc_html__( 'Leave a review', 'wp-persistent-login' ) . '</a>',
                        esc_url( $review_page_url )
                    );
                ?>
            </p>   

            <?php
                // check if WP_CRON is enabled and running
                if( defined('DISABLE_WP_CRON') ) {
                    if( DISABLE_WP_CRON == true ) {
                        echo sprintf(
                            '<p class="wppl-cron-check--warning notice notice-warning is-dismissible">%s %s</p>', 
                            // this string contains a line break, so allow that tag only
                            wp_kses( __('Notice: WP Cron is disabled. The user count below will not work without it. Persistent Login will still function normally. <br/>', 'wp-persistent-login' ), array( 'br' => array() ) ),
                            esc_html__('Please enable WP Cron to view logged in user metrics.', 'wp-persistent-login' )
                        );
                    }
                }

                // Check user count cron job status
                $count = new WP_Persistent_Login_User_Count();
                $cron_status = $count->get_cron_status();
                
                // Check if main cron job is missing or overdue
                if ( !$cron_status['main_cron_scheduled'] || $count->is_main_cron_overdue() ) {
                    // Attempt to fix the cron schedule
                    $fixed = $count->fix_cron_schedule();
                    
                    // If WP Cron isn't running the schedule stays overdue, so only start the count once.
                    if ( $fixed && !$count->is_overdue_count_postponed() ) {
                        // Also start the count immediately instead of waiting for the next scheduled time
                        $count_started = $count->force_start_count();
                        
                        if ( $count_started ) {
                            echo sprintf(
                                '<div class="notice notice-success is-dismissible"><p>%s</p></div>',
                                esc_html__('Notice: The user count cron job was missing or overdue and has been automatically rescheduled. The user count is now starting immediately and will be updated shortly.', 'wp-persistent-login')
                            );
                        } else {
                            echo sprintf(
                                '<div class="notice notice-warning is-dismissible"><p>%s</p></div>',
                                esc_html__('Notice: The user count cron job was missing or overdue and has been automatically rescheduled. The user count should start running again within 12 hours.', 'wp-persistent-login')
                            );
                        }
                    } elseif ( !$fixed ) {
                        echo sprintf(
                            '<div class="notice notice-error is-dismissible"><p>%s</p></div>',
                            esc_html__('Warning: The user count cron job appears to be missing and could not be automatically rescheduled. User count statistics may not update. Please contact support if this persists.', 'wp-persistent-login')
                        );
                    }
                }
                
                // Check if count is running but update cron is missing
                if ( $cron_status['is_count_running'] && !$cron_status['update_cron_scheduled'] ) {
                    echo sprintf(
                        '<div class="notice notice-warning is-dismissible"><p>%s</p></div>',
                        esc_html__('Notice: User count is running but the update process appears to be stuck. The count may restart automatically at the next scheduled time.', 'wp-persistent-login')
                    );
                }
            ?>  

            <div class="wppl-transient-messages-container" style="margin-block: 1rem;">
                <?php
                     // Check for any persistent_login_user_count_warning transient and display it
                    $warning_message = get_transient('persistent_login_user_count_warning');
                    if ( $warning_message ) {
                        echo sprintf(
                            '<div class="notice notice-warning is-dismissible"><p>%s</p></div>',
                            esc_html( $warning_message )
                        );
                        // Delete the transient after displaying the message
                        delete_transient('persistent_login_user_count_warning');
                    }
                ?>
            </div>

            <div class="dashboard-main-content">
                <div class="wppl-box-outline bg-light-green usage-breakdown">
                    <div class="usage-breakdown-header">
                        <h3><?php esc_html_e('Usage Breakdown', 'wp-persistent-login'); ?></h3>
                            <div class="count-actions-container">
                            <!-- <div class="start-count-container"> -->
                                <button id="wppl-start-count-btn" class="button button-secondary" type="button">
                                    <span class="dashicons dashicons-controls-play"></span>
                                    <?php esc_html_e('Start Count', 'wp-persistent-login'); ?>
                                </button>
                                <span id="start-count-spinner" class="spinner" style="display: none; visibility: visible; float: none; margin-left: 10px;"></span>
                            <!-- </div> -->
                            <!-- <div class="stop-count-container"> -->
                                <button id="wppl-stop-count-btn" class="button button-secondary" type="button" style="display: none;">
                                    <span class="dashicons dashicons-no"></span>
                                    <?php esc_html_e('Stop Count', 'wp-persistent-login'); ?>
                                </button>
                                <span id="stop-count-spinner" class="spinner" style="display: none; visibility: visible; float: none; margin-left: 10px;"></span>
                            <!-- </div> -->
                            </div>
                    </div>
                    
                    <div id="stop-count-messages" style="display: none; margin-top: 10px;"></div>
                    
                    <?php
                        // Use the existing $count variable from the cron status check above
                        if( $count->is_user_count_running() ) {
                            echo sprintf('<p class="wppl-user-count-status">%s</p>', wp_kses( (string) $count->output_current_counting_role(), array( 'br' => array() ) ));
                        } else {
                            $logged_in_user_count = $count->output_loggedin_user_count();
                            $next_count_in = $count->get_next_count_time_difference();
                            echo sprintf('<p class="wppl-user-count-status">%s <br/>The next logged in user count will start in approximately %s hours.</p>', esc_html( $logged_in_user_count ), esc_html( $next_count_in ));
                        }

                    ?>

                    <h4><?php esc_html_e('User Roles', 'wp-persistent-login'); ?></h4>
                    <div class="user-roles-breakdown">
                        <?php $count->output_user_count_breakdown(); ?>
                    </div> 
                    
                    <div class="login-types-legend">
                        <h5><?php esc_html_e('Login Types', 'wp-persistent-login'); ?></h5>
                        <div class="legend-items">
                            <div class="legend-item persistent">
                                <span class="legend-icon">🔒</span>
                                <span class="legend-text">
                                    <?php esc_html_e('Persistent Login:', 'wp-persistent-login'); ?><br/>
                                    <?php esc_html_e('Users stay logged in automatically', 'wp-persistent-login'); ?>
                            </span>
                            </div>
                            <div class="legend-item normal">
                                <span class="legend-icon">⏱️</span>
                                <span class="legend-text">
                                    <?php esc_html_e('Standard Login:', 'wp-persistent-login'); ?><br/>
                                    <?php esc_html_e('Users must log in again after 14 days', 'wp-persistent-login'); ?>
                                </span>
                            </div>
                        </div>
                        <?php if( WPPL_PR === false ) : ?>
                            <p class="legend-note"><?php esc_html_e('Note: All user roles have persistent login in the free version. Upgrade to premium to configure which roles have persistent login.', 'wp-persistent-login'); ?></p>
                        <?php endif; ?>
                    </div> 
                                        
                </div>
                
                <?php $upgrade_page_url = WP_Persistent_Login_Links::get_upgrade_url(); // empty if premium can't be bought from here ?>
                <?php if( WPPL_PR === false && $upgrade_page_url !== '' ) : ?>
                    <div class="wppl-box-outline premium-advert">
                        <h3><?php esc_html_e('Try premium for 7 days, free', 'wp-persistent-login'); ?></h3>
                        <p><strong><?php esc_html_e('Persistent Login is great, but we\'ve made it even better!', 'wp-persistent-login'); ?></strong></p>
                        
                        <p><?php esc_html_e('If you love Persistent Login, but want more control, have a look at the features in our premium version.', 'wp-persistent-login'); ?></p>
                        
                        <div class="action-buttons">
                            <a href="<?php echo esc_url( WP_Persistent_Login_Links::get_upgrade_url( true ) ); ?>" class="button try-free-button">
                                <span class="dashicons dashicons-backup"></span>
                                <?php esc_html_e('7 Day Free Trial', 'wp-persistent-login'); ?>
                            </a>
                            
                            <span class="button-separator">or</span>
                            
                            <a href="<?php echo esc_url( $upgrade_page_url ); ?>" class="button button-primary upgrade-button">
                                <span class="dashicons dashicons-star-filled"></span>
                                <?php esc_html_e('Purchase Premium', 'wp-persistent-login'); ?>
                            </a>
                        </div>
                    </div>
                    <p style="margin-top: 0.5rem;">
                        <?php 
                            // the translated string contains a link, so allow that tag only
                            echo wp_kses(
                                sprintf( 
                                    /* translators: %s: address of the upgrade page */
                                    __('Control which user roles are kept logged in, run login counts on demand and access advanced Active Login and Login History settings by <a href="%s">upgrading to premium</a>.', 'wp-persistent-login'),
                                    esc_url( $upgrade_page_url )
                                ),
                                array( 'a' => array( 'href' => array() ) )
                            ); 
                        ?>
                    </p>
                <?php endif; ?>
            </div>

                <h2><?php esc_html_e('Features', 'wp-persistent-login'); ?></h2>
                <p><?php esc_html_e('Quickly enable or disable persistent login features using the settings below.', 'wp-persistent-login'); ?></p>
                
                <div class="features-grid">
                    <?php
                    // Get plugin options - should be initialized by database upgrade
                    $options = get_option('persistent_login_feature_flags', array());
                    
                    // These should be set by the database upgrade, but provide safe defaults
                    $persistent_login_enabled = isset($options['enablePersistentLogin']) ? $options['enablePersistentLogin'] : '1';
                    $active_logins_enabled = isset($options['enableActiveLogins']) ? $options['enableActiveLogins'] : '0';
                    $login_history_enabled = isset($options['enableLoginHistory']) ? $options['enableLoginHistory'] : '0';
                    
                    // Persistent Login Feature Box
                    ?>                    
                    <div class="feature-box<?php echo $persistent_login_enabled ? '' : ' feature-disabled'; ?>">
                        <h4><?php esc_html_e('Persistent Login', 'wp-persistent-login'); ?></h4>
                        <p><?php esc_html_e('Keep users logged in automatically. The core functionality of this plugin.', 'wp-persistent-login'); ?></p>
                        <div class="feature-controls">
                            <div class="toggle-switch-container">
                                <span id="persistent-login-label" class="screen-reader-text">
                                    <?php echo $persistent_login_enabled ? 
                                        esc_html__('Persistent Login is enabled. Click to disable.', 'wp-persistent-login') : 
                                        esc_html__('Persistent Login is disabled. Click to enable.', 'wp-persistent-login'); ?>
                                </span>
                                <label class="toggle-switch" for="persistent-login-toggle">
                                    <input type="checkbox" 
                                        id="persistent-login-toggle"
                                        class="feature-toggle" 
                                        data-feature="persistent_login" 
                                        data-option-name="enablePersistentLogin" 
                                        aria-labelledby="persistent-login-label"
                                        <?php checked($persistent_login_enabled, 1); ?>>
                                    <span class="slider" aria-hidden="true"></span>
                                    <span class="toggle-text toggle-text-on"><?php esc_html_e('On', 'wp-persistent-login'); ?></span>
                                    <span class="toggle-text toggle-text-off"><?php esc_html_e('Off', 'wp-persistent-login'); ?></span>
                                </label>                            </div>                            <a href="<?php echo esc_url( admin_url('users.php?page=wp-persistent-login&tab=persistent-login') ); ?>" 
                                class="settings-btn"
                                aria-label="<?php esc_attr_e('Persistent Login Settings', 'wp-persistent-login'); ?>">
                                <span class="dashicons dashicons-admin-generic" aria-hidden="true"></span>
                                <?php esc_html_e('Settings', 'wp-persistent-login'); ?>
                            </a>
                        </div>
                    </div>
                    
                    <?php // Active Logins Feature Box ?>                    
                    <div class="feature-box<?php echo $active_logins_enabled ? '' : ' feature-disabled'; ?>">
                        <h4><?php esc_html_e('Active Logins', 'wp-persistent-login'); ?></h4>
                        <p><?php esc_html_e('Control the number of active logins users are allowed at one time.', 'wp-persistent-login'); ?></p>
                        <div class="feature-controls">
                            <div class="toggle-switch-container">
                                <span id="active-logins-label" class="screen-reader-text">
                                    <?php echo $active_logins_enabled ? 
                                        esc_html__('Active Logins is enabled. Click to disable.', 'wp-persistent-login') : 
                                        esc_html__('Active Logins is disabled. Click to enable.', 'wp-persistent-login'); ?>
                                </span>
                                <label class="toggle-switch" for="active-logins-toggle">
                                    <input type="checkbox" 
                                        id="active-logins-toggle"
                                        class="feature-toggle" 
                                        data-feature="active_logins" 
                                        data-option-name="enableActiveLogins" 
                                        aria-labelledby="active-logins-label"
                                        <?php checked($active_logins_enabled, 1); ?>>
                                    <span class="slider" aria-hidden="true"></span>
                                    <span class="toggle-text toggle-text-on"><?php esc_html_e('On', 'wp-persistent-login'); ?></span>
                                    <span class="toggle-text toggle-text-off"><?php esc_html_e('Off', 'wp-persistent-login'); ?></span>
                                </label>
                            </div>                            <a href="<?php echo esc_url( admin_url('users.php?page=wp-persistent-login&tab=active_logins') ); ?>" 
                                class="settings-btn"
                                aria-label="<?php esc_attr_e('Active Logins Settings', 'wp-persistent-login'); ?>">
                                <span class="dashicons dashicons-admin-generic" aria-hidden="true"></span>
                                <?php esc_html_e('Settings', 'wp-persistent-login'); ?>
                            </a>
                        </div>
                    </div>
                    
                    <?php // Login History Feature Box ?>                    <div class="feature-box<?php echo $login_history_enabled ? '' : ' feature-disabled'; ?>">
                        <h4><?php esc_html_e('Login History', 'wp-persistent-login'); ?></h4>
                        <p><?php esc_html_e('Track login activity and notify users of new devices using their account.', 'wp-persistent-login'); ?></p>
                        <div class="feature-controls">
                            <div class="toggle-switch-container">
                                <span id="login-history-label" class="screen-reader-text">
                                    <?php echo $login_history_enabled ? 
                                        esc_html__('Login History is enabled. Click to disable.', 'wp-persistent-login') : 
                                        esc_html__('Login History is disabled. Click to enable.', 'wp-persistent-login'); ?>
                                </span>
                                <label class="toggle-switch" for="login-history-toggle">
                                    <input type="checkbox" 
                                        id="login-history-toggle"
                                        class="feature-toggle" 
                                        data-feature="login_history" 
                                        data-option-name="enableLoginHistory" 
                                        aria-labelledby="login-history-label"
                                        <?php checked($login_history_enabled, 1); ?>>
                                    <span class="slider" aria-hidden="true"></span>
                                    <span class="toggle-text toggle-text-on"><?php esc_html_e('On', 'wp-persistent-login'); ?></span>
                                    <span class="toggle-text toggle-text-off"><?php esc_html_e('Off', 'wp-persistent-login'); ?></span>
                                </label>
                            </div>                            
                            
                            <a href="<?php echo esc_url( admin_url('users.php?page=wp-persistent-login&tab=login_history') ); ?>" 
                                class="settings-btn"
                                aria-label="<?php esc_attr_e('Login History Settings', 'wp-persistent-login'); ?>">
                                <span class="dashicons dashicons-admin-generic" aria-hidden="true"></span>
                                <?php esc_html_e('Settings', 'wp-persistent-login'); ?>
                            </a>
                        </div>
                    </div>
                </div>
                

            </div>
        </div>


        <script>
            
            jQuery(document).ready(function($) {

                var startCountButton = $('#wppl-start-count-btn');
                var stopCountButton = $('#wppl-stop-count-btn');

                if( checkIfUserCountIsRunning() ) {
                    startCountButton.hide();
                    stopCountButton.show();
                } else {
                    startCountButton.show();
                    stopCountButton.hide();
                }

                // Handle Stop Count button click
                $('#wppl-stop-count-btn').on('click', function(e) {
                    e.preventDefault();
                    
                    var button = $(this);
                    var spinner = $('#stop-count-spinner');
                    var messageContainer = $('#stop-count-messages');
                    
                    // Confirm the action
                    if (!confirm('<?php echo esc_js( __("Are you sure you want to stop the current user count? The count data will be saved.", "wp-persistent-login") ); ?>')) {
                        return;
                    }
                    
                    // Disable button and show spinner
                    button.prop('disabled', true);
                    spinner.show();
                    messageContainer.hide().empty();
                    
                    // Make AJAX request to stop the count
                    $.ajax({
                        url: ajaxurl,
                        type: 'POST',
                        data: {
                            action: 'wppl_stop_user_count',
                            nonce: <?php echo wp_json_encode( wp_create_nonce('wppl_stop_user_count'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ); ?>
                        },
                        success: function(response) {
                            if (response.success) {
                                messageContainer
                                    .removeClass('notice-error')
                                    .addClass('notice notice-success')
                                    .empty().append($('<p>').text(response.data.message))
                                    .show();
                                
                                // Reload the page after 2 seconds to show updated count
                                setTimeout(function() {
                                    location.reload();
                                }, 1000);
                            } else {
                                messageContainer
                                    .removeClass('notice-success')
                                    .addClass('notice notice-error')
                                    .empty().append($('<p>').text(response.data.message))
                                    .show();
                                button.prop('disabled', false);
                            }
                        },
                        error: function(xhr, status, error) {

                            messageContainer
                                .removeClass('notice-success')
                                .addClass('notice notice-error')
                                .empty().append($('<p>').text(<?php echo wp_json_encode( __("An error occurred while trying to stop the count. Please try again.", "wp-persistent-login"), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ); ?>))
                                .show();
                            button.prop('disabled', false);
                        },
                        complete: function() {
                            spinner.hide();
                        }
                    });
                });


                // Handle Start Count button click
                $('#wppl-start-count-btn').on('click', function(e) {
                    e.preventDefault();
                    
                    var button = $(this);
                    var spinner = $('#start-count-spinner');
                    var messageContainer = $('#stop-count-messages');
                    
                    // Disable button and show spinner
                    button.prop('disabled', true);
                    spinner.show();
                    messageContainer.hide().empty();
                    
                    // Make AJAX request to start the count
                    $.ajax({
                        url: ajaxurl,
                        type: 'POST',
                        data: {
                            action: 'wppl_start_user_count',
                            nonce: <?php echo wp_json_encode( wp_create_nonce('wppl_start_user_count'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ); ?>
                        },
                        success: function(response) {
                            if (response.success) {
                                startUserCountPolling(); // Start polling for count updates
                                messageContainer
                                    .removeClass('notice-error')
                                    .addClass('notice notice-success')
                                    .empty().append($('<p>').text(response.data.message))
                                    .show()
                                    .delay(2000)
                                    .hide();

                                button.hide();
                                stopCountButton.show();

                            } else {
                                messageContainer
                                    .removeClass('notice-success')
                                    .addClass('notice notice-error')
                                    .empty().append($('<p>').text(response.data.message))
                                    .show();
                                button.prop('disabled', false);
                            }
                        },
                        error: function(xhr, status, error) {
                            messageContainer
                                .removeClass('notice-success')
                                .addClass('notice notice-error')
                                .empty().append($('<p>').text(<?php echo wp_json_encode( __("An error occurred while trying to start the count. Please try again.", "wp-persistent-login"), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ); ?>))
                                .show();
                            button.prop('disabled', false);
                        },
                        complete: function() {
                            spinner.hide();
                        }
                    });
                });
            });
        </script>
        <?php
    }

    /**
     * Display Persistent Login settings page
     * 
     * @since 2.2.0
     * @return void
     */
    public function display_persistent_login_settings() {
        // Get plugin options
        $settings = new WP_Persistent_Login_Settings();
        $options = get_option('persistent_login_options', array());
        $duplicate_sessions = isset($options['duplicateSessions']) ? $options['duplicateSessions'] : '0';
        $dashboard_stats = $settings->get_dashboard_stats();

        $persistent_login_features = get_option('persistent_login_feature_flags', array());
        
        $this->render_page_header( __( 'Persistent Login Settings', 'wp-persistent-login' ) );
        ?>

                <h2><?php esc_html_e('Persistent Login Settings', 'wp-persistent-login'); ?></h2>
                <p><?php esc_html_e('Configure how the persistent login functionality works across your site. By default, when the persistent login feature is enabled users sessions will last for 1 year.', 'wp-persistent-login'); ?></p>

                <!-- Warning to use if Persistent Login is not enabled -->
                <?php if( !isset($persistent_login_features['enablePersistentLogin']) || $persistent_login_features['enablePersistentLogin'] !== '1' ) : ?>
                    <div class="notice notice-warning is-dismissible" style="margin-bottom: 2rem;">
                        <p><?php esc_html_e('Persistent Login is currently disabled. Please enable it on the Dashboard for the settings below to take effect.', 'wp-persistent-login'); ?></p>
                    </div>
                <?php endif; ?>
                
                <form method="POST" action="<?php echo esc_url( admin_url('users.php?page=wp-persistent-login&tab=persistent-login') ); ?>" class="settings-grid">
                    <input type="hidden" name="wppl_method" value="update_general_settings" />
                    <?php wp_nonce_field('update_general_settings_action', 'update_general_settings_nonce'); ?>
                    <?php wp_referer_field(); ?>
                    
                    <div class="wppl-box-outline">
                        <h3><?php esc_html_e('General Settings', 'wp-persistent-login'); ?></h3>
                        
                        <div class="setting-row">
                            
                            <div class="setting-label">
                                <label for="duplicate-sessions"><?php esc_html_e('Persistent Login Duration (days)', 'wp-persistent-login'); ?></label>
                                <p class="setting-description"><?php esc_html_e('This setting is fixed to 1 year for all user roles.', 'wp-persistent-login'); ?></p>
                            </div>
                            <div class="setting-control">
                                <input type="number" value="365" min="365" max="365" readonly>
                            </div>
                        </div>

                        <div class="setting-row">
                            <div class="setting-label">
                                <label for="duplicate-sessions"><?php esc_html_e('Allow Duplicate Sessions', 'wp-persistent-login'); ?></label>
                                <p class="setting-description"><?php esc_html_e('When enabled, users can have multiple persistent logins across different devices.', 'wp-persistent-login'); ?></p>
                            </div>
                            <div class="setting-control">
                                <div class="toggle-switch-container">
                                    <span id="duplicate-sessions-label" class="screen-reader-text">
                                        <?php echo $duplicate_sessions == '1' ? 
                                            esc_html__('Duplicate Sessions is enabled. Click to disable.', 'wp-persistent-login') : 
                                            esc_html__('Duplicate Sessions is disabled. Click to enable.', 'wp-persistent-login'); ?>
                                    </span>
                                    <label class="toggle-switch" for="duplicate-sessions-toggle" title="<?php echo $duplicate_sessions == '1' ? 
                                            esc_attr__('Duplicate Sessions is enabled. Click to disable.', 'wp-persistent-login') : 
                                            esc_attr__('Duplicate Sessions is disabled. Click to enable.', 'wp-persistent-login'); ?>">
                                        <input type="checkbox" 
                                            id="duplicate-sessions-toggle"
                                            name="duplicateSessions"
                                            value="1"
                                            aria-labelledby="duplicate-sessions-label"
                                            <?php checked($duplicate_sessions, '1'); ?>>
                                        <span class="slider" aria-hidden="true"></span>
                                        <span class="toggle-text toggle-text-on"><?php esc_html_e('On', 'wp-persistent-login'); ?></span>
                                        <span class="toggle-text toggle-text-off"><?php esc_html_e('Off', 'wp-persistent-login'); ?></span>
                                    </label>

                                </div>
                            </div>
                        </div>
                        
                        <div class="setting-row">
                            <div class="setting-label">
                                <label for="hide-dashboard-stats"><?php esc_html_e('Hide Dashboard Stats', 'wp-persistent-login'); ?></label>
                                <p class="setting-description"><?php esc_html_e('When enabled, user count statistics will be hidden from the WordPress dashboard.', 'wp-persistent-login'); ?></p>
                            </div>
                            <div class="setting-control">
                                <div class="toggle-switch-container">
                                    <span id="hide-dashboard-stats-label" class="screen-reader-text">
                                        <?php echo $dashboard_stats == '1' ? 
                                            esc_html__('Dashboard Stats are hidden. Click to show.', 'wp-persistent-login') : 
                                            esc_html__('Dashboard Stats are visible. Click to hide.', 'wp-persistent-login'); ?>
                                    </span>
                                    <label class="toggle-switch" for="hide-dashboard-stats-toggle" title="<?php echo $dashboard_stats == '1' ? 
                                            esc_attr__('Dashboard Stats are hidden. Click to show.', 'wp-persistent-login') : 
                                            esc_attr__('Dashboard Stats are visible. Click to hide.', 'wp-persistent-login'); ?>">
                                        <input type="checkbox" 
                                            id="hide-dashboard-stats-toggle"
                                            name="hidedashboardstats"
                                            value="1"
                                            aria-labelledby="hide-dashboard-stats-label"
                                            <?php checked($dashboard_stats, '1'); ?>>
                                        <span class="slider" aria-hidden="true"></span>
                                        <span class="toggle-text toggle-text-on"><?php esc_html_e('On', 'wp-persistent-login'); ?></span>
                                        <span class="toggle-text toggle-text-off"><?php esc_html_e('Off', 'wp-persistent-login'); ?></span>
                                    </label>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="wppl-box-outline bg-light-green">
                        <h3><?php esc_html_e('Session Management', 'wp-persistent-login'); ?></h3>
                        
                        <div class="session-management-controls">
                            <p><?php esc_html_e('Need to log everyone out? Use this button to end all active sessions across your site.', 'wp-persistent-login'); ?></p>
                            
                            <div class="warning-box">
                                <div class="warning-icon">
                                    <span class="dashicons dashicons-warning"></span>
                                </div>
                                <div class="warning-content">
                                    <p><strong><?php esc_html_e('Warning:', 'wp-persistent-login'); ?></strong> <?php esc_html_e('This will log out ALL users, including yourself. You will need to log back in afterward.', 'wp-persistent-login'); ?></p>
                                </div>
                            </div>
                            
                            <button type="button" id="end-all-sessions-btn" class="button button-secondary">
                                <span class="dashicons dashicons-exit"></span>
                                <?php esc_html_e('End All Sessions', 'wp-persistent-login'); ?>
                            </button>
                        </div>
                    </div>
                    
                    <?php $upgrade_page_url = WP_Persistent_Login_Links::get_upgrade_url(); // empty if premium can't be bought from here ?>
                    <?php if (WPPL_PR === false && $upgrade_page_url !== '') : ?>
                        <div class="wppl-box-outline premium-feature">
                            
                            <h3><?php esc_html_e('Premium Options', 'wp-persistent-login'); ?></h3>
                            
                            <div class="premium-feature-content">
                                <p><?php esc_html_e('Upgrade to Premium to customise how persistent login cookies work:', 'wp-persistent-login'); ?></p>
                                <ul class="premium-feature-list">
                                    <li><?php esc_html_e('Control which user roles get persistent login cookies and which don\'t', 'wp-persistent-login'); ?></li>
                                    <li><?php esc_html_e('Customise the cookie expiration time, up to 400 days', 'wp-persistent-login'); ?></li>
                                    <li><?php esc_html_e('Set different cookie durations for different user roles', 'wp-persistent-login'); ?></li>
                                </ul>
                                
                                <a href="<?php echo esc_url( $upgrade_page_url ); ?>" class="button button-primary upgrade-button">
                                    <span class="dashicons dashicons-unlock"></span>
                                    <?php esc_html_e('Upgrade to Premium', 'wp-persistent-login'); ?>
                                </a>
                            </div>
                            <div class="premium-badge">
                                <span class="dashicons dashicons-star-filled"></span>
                                <?php esc_html_e('Premium', 'wp-persistent-login'); ?>
                            </div>
                        </div>                   
                    <?php endif; ?>
                    
                    <div class="form-footer">
                        <button type="submit" class="button button-primary">
                            <span class="dashicons dashicons-saved"></span>
                            <?php esc_html_e('Save Settings', 'wp-persistent-login'); ?>
                        </button>
                    </div>
                </form>

                <!-- Hidden form for the end sessions action -->
                <div id="end-sessions-form-container">
                    <form id="end-sessions-form" method="POST" action="<?php echo esc_url( admin_url('users.php?page=wp-persistent-login&tab=persistent-login') ); ?>">
                        <?php wp_nonce_field('end_sessions_action', 'end_sessions_nonce'); ?>
                        <input type="hidden" name="wppl_method" value="end_sessions" />
                        <input type="hidden" name="value" value="true" />
                        <?php wp_referer_field(); ?>
                    </form>
                </div>
                
                <script>
                    jQuery(document).ready(function($) {
                        // Handle End All Sessions button click
                        $('#end-all-sessions-btn').on('click', function(e) {
                            e.preventDefault();
                            if (confirm('<?php echo esc_js( __("Are you sure you want to end all sessions? This will log out ALL users including yourself.", "wp-persistent-login") ); ?>')) {
                                $('#end-sessions-form').submit();
                            }
                        });
                    });
                </script>
            </div>
        </div>
        <style>
                    #end-sessions-form-container {
                        position: absolute;
                        left: -9999px;
                        height: 1px;
                        width: 1px;
                        overflow: hidden;
                    }
                </style>
        <?php
    }
    
    /**
     * Display Active Logins settings page
     * 
     * @since 2.2.0
     * @return void
     */
    public function display_active_logins_settings() {
        $settings = new WP_Persistent_Login_Settings();
        $limit_active_logins = $settings->get_limit_active_logins();
        $hide_active_logins_profile = $settings->get_hide_active_logins_profile();
        $limit_reached_logic = $settings->get_limit_reached_logic();
        $active_logins_features = get_option('persistent_login_feature_flags', array());
        
        $this->render_page_header( __( 'Active Login Settings', 'wp-persistent-login' ) );
        ?>

                <?php if( !isset($active_logins_features['enableActiveLogins']) || $active_logins_features['enableActiveLogins'] !== '1' ) : ?>
                    <div class="notice notice-warning is-dismissible" style="margin-bottom: 2rem;">
                        <p><?php esc_html_e('Active Logins is currently disabled. Please enable it on the Dashboard for the settings below to take effect.', 'wp-persistent-login'); ?></p>
                    </div>
                <?php endif; ?>
                                
                <form method="POST" action="<?php echo esc_url( admin_url('users.php?page=wp-persistent-login&tab=active_logins') ); ?>" class="settings-grid">
                    <input type="hidden" name="wppl_method" value="update_active_login_settings" />
                    <?php wp_nonce_field('update_active_login_settings_action', 'update_active_login_settings_nonce'); ?>
                    <?php wp_referer_field(); ?>
                    
                    <div class="wppl-box-outline">
                        <h3><?php esc_html_e('Login Limits', 'wp-persistent-login'); ?></h3>
                        
                        <div class="setting-row">
                            <div class="setting-label">
                                <label for="limit-active-logins"><?php esc_html_e('Limit users to 1 active login', 'wp-persistent-login'); ?></label>
                                <p class="setting-description"><?php esc_html_e('When enabled, users will be limited to 1 active login session at a time.', 'wp-persistent-login'); ?></p>
                            </div>
                            <div class="setting-control">
                                <div class="toggle-switch-container">
                                    <span id="limit-active-logins-label" class="screen-reader-text">
                                        <?php echo $limit_active_logins == '1' ? 
                                            esc_html__('Limit Active Logins is enabled. Click to disable.', 'wp-persistent-login') : 
                                            esc_html__('Limit Active Logins is disabled. Click to enable.', 'wp-persistent-login'); ?>
                                    </span>
                                    <label class="toggle-switch" for="limit-active-logins-toggle" title="<?php echo $limit_active_logins == '1' ? 
                                            esc_attr__('Limit Active Logins is enabled. Click to disable.', 'wp-persistent-login') : 
                                            esc_attr__('Limit Active Logins is disabled. Click to enable.', 'wp-persistent-login'); ?>">
                                        <input type="checkbox" 
                                            id="limit-active-logins-toggle"
                                            name="limitActiveLogins"
                                            value="1"
                                            aria-labelledby="limit-active-logins-label"
                                            <?php checked($limit_active_logins, '1'); ?>>
                                        <span class="slider" aria-hidden="true"></span>
                                        <span class="toggle-text toggle-text-on"><?php esc_html_e('On', 'wp-persistent-login'); ?></span>
                                        <span class="toggle-text toggle-text-off"><?php esc_html_e('Off', 'wp-persistent-login'); ?></span>
                                    </label>
                                </div>
                            </div>
                        </div>

                        <div class="setting-row">
                            <div class="setting-label">
                                <label for="hide-active-logins-profile-toggle"><?php esc_html_e('Hide Active Logins on Profile Page', 'wp-persistent-login'); ?></label>
                                <p class="setting-description"><?php esc_html_e('Hide the Active Logins heading and table from the WP Admin profile page.', 'wp-persistent-login'); ?></p>
                            </div>
                            <div class="setting-control">
                                <div class="toggle-switch-container">
                                    <span id="hide-active-logins-profile-label" class="screen-reader-text">
                                        <?php esc_html_e('Hide Active Logins on Profile Page', 'wp-persistent-login'); ?>
                                    </span>
                                    <label class="toggle-switch" for="hide-active-logins-profile-toggle" title="<?php echo $hide_active_logins_profile == '1' ? esc_attr__('Hidden', 'wp-persistent-login') : esc_attr__('Visible', 'wp-persistent-login'); ?>">
                                        <input type="checkbox"
                                            id="hide-active-logins-profile-toggle"
                                            name="hideActiveLoginsProfile"
                                            value="1"
                                            class="toggle-switch-input"
                                            <?php checked($hide_active_logins_profile, '1'); ?>>
                                        <span class="slider" aria-hidden="true"></span>
                                        <span class="toggle-text toggle-text-on"><?php esc_html_e('Hidden', 'wp-persistent-login'); ?></span>
                                        <span class="toggle-text toggle-text-off"><?php esc_html_e('Visible', 'wp-persistent-login'); ?></span>
                                    </label>
                                </div>
                            </div>
                        </div>
                    </div>
                    
                    <div class="wppl-box-outline bg-light-green">
                        <h3><?php esc_html_e('When Login Limit is Reached', 'wp-persistent-login'); ?></h3>
                        
                        <div class="setting-row">
                            <div class="setting-label">
                                <label><?php esc_html_e('Login Limit Action', 'wp-persistent-login'); ?></label>
                                <p class="setting-description"><?php esc_html_e('Choose what happens when a user tries to log in and already has an active session.', 'wp-persistent-login'); ?></p>
                            </div>
                            <div class="setting-control setting-control--stack">
                                <p>
                                    <label>
                                        <input type="radio" name="activeLoginLogic" value="automatic" <?php checked($limit_reached_logic, 'automatic'); ?>>
                                        <?php esc_html_e('Automatically end the oldest active login for the user.', 'wp-persistent-login'); ?>
                                    </label>
                                </p>
                                <p>
                                    <label>
                                        <input type="radio" name="activeLoginLogic" value="block" <?php checked($limit_reached_logic, 'block'); ?>>
                                        <?php esc_html_e('Block new logins if active login limit reached.', 'wp-persistent-login'); ?>
                                    </label>
                                </p>
                            </div>
                        </div>
                    </div>                    
                    <div class="wppl-box-outline bg-light-green">
                        <h3><?php esc_html_e('Manage Active Logins', 'wp-persistent-login'); ?></h3>
                        
                        <div class="session-management-controls">
                            <p><?php esc_html_e('You can manage your own active logins from your profile page in the dashboard.', 'wp-persistent-login'); ?></p>
                            
                            <div class="action-buttons">
                                <a href="<?php echo esc_url( admin_url('profile.php') ); ?>" class="button button-secondary manage-button">
                                    <span class="dashicons dashicons-admin-users"></span>
                                    <?php esc_html_e('Manage your active logins', 'wp-persistent-login'); ?>
                                </a>
                                
                                <?php $upgrade_page_url = WP_Persistent_Login_Links::get_upgrade_url(); // empty if premium can't be bought from here ?>
                                <?php if (WPPL_PR === false && $upgrade_page_url !== '') : ?>
                                <span class="button-separator">or</span>
                                <a href="<?php echo esc_url( $upgrade_page_url ); ?>" class="button upgrade-button">
                                    <span class="dashicons dashicons-unlock"></span>
                                    <?php esc_html_e('Upgrade', 'wp-persistent-login'); ?>
                                </a>
                                <?php endif; ?>
                            </div>
                            
                            <?php if (WPPL_PR === false && $upgrade_page_url !== '') : ?>
                            <p class="upgrade-note">
                                <?php esc_html_e('To manage all active logins & allow users to manage their own active logins from the front-end, please consider upgrading.', 'wp-persistent-login'); ?>
                            </p>
                            <?php endif; ?>
                        </div>
                    </div>
                    
                    <?php if (defined('WPPL_PR') && WPPL_PR === false && $upgrade_page_url !== '') : ?>
                        <div class="wppl-box-outline premium-feature">
                            
                            <h3><?php esc_html_e('Advanced Active Login Control', 'wp-persistent-login'); ?></h3>
                            
                            <div class="premium-feature-content">
                                <p><?php esc_html_e('Upgrade to Premium for advanced active login controls:', 'wp-persistent-login'); ?></p>
                                <ul class="premium-feature-list">
                                    <li><?php esc_html_e('Select how many active logins users can have', 'wp-persistent-login'); ?></li>
                                    <li><?php esc_html_e('Allow users to select which login session to end when limit is reached', 'wp-persistent-login'); ?></li>
                                    <li><?php esc_html_e('Allow users to view their login history on the front-end', 'wp-persistent-login'); ?></li>
                                    <li><?php esc_html_e('Allow users to manage their own sessions on the front-end with blocks and shortcodes', 'wp-persistent-login'); ?></li>
                                </ul>
                                  <a href="<?php echo esc_url( $upgrade_page_url ); ?>" class="button button-primary upgrade-button">
                                    <span class="dashicons dashicons-star-filled"></span>
                                    <?php esc_html_e('Upgrade to Premium', 'wp-persistent-login'); ?>
                                </a>
                            </div>
                            <span class="premium-badge"><?php esc_html_e('Premium', 'wp-persistent-login'); ?></span>
                        </div>                   
                    <?php endif; ?>
                    
                    <div class="form-footer">
                        <button type="submit" class="button button-primary">
                            <span class="dashicons dashicons-saved"></span>
                            <?php esc_html_e('Save Changes', 'wp-persistent-login'); ?>
                        </button>
                    </div>
                </form>
            </div>
        </div>
        <?php
    }
    
    /**
     * Display Login History settings page
     * 
     * @since 2.3.0
     * @return void
     */    
    public function display_login_history_settings() {
        $settings = new WP_Persistent_Login_Settings();
        $login_history_enabled = $settings->get_login_history();
        
        // Get options directly
        $options = get_option('persistent_login_options', array());
        $notify_new_logins = isset($options['notifyNewLogins']) ? $options['notifyNewLogins'] : '0';
        $display_user_login_history = $settings->get_display_user_login_history();
        
        $notification_email_subject = $settings->get_notification_email_subject();
        $notification_email_template = $settings->get_notification_email_template(false);

        $login_history_features = get_option('persistent_login_feature_flags', array());
        
        $this->render_page_header( __( 'Login History Settings', 'wp-persistent-login' ) );
        ?>

        <?php if( !isset($login_history_features['enableLoginHistory']) || $login_history_features['enableLoginHistory'] !== '1' ) : ?>
            <div class="notice notice-warning is-dismissible" style="margin-bottom: 2rem;">
                <p><?php esc_html_e('Login History is currently disabled. Please enable it on the Dashboard for the settings below to take effect.', 'wp-persistent-login'); ?></p>
            </div>
        <?php endif; ?>
                                
                <form method="POST" action="<?php echo esc_url( admin_url('users.php?page=wp-persistent-login&tab=login_history') ); ?>" class="settings-grid">
                    <input type="hidden" name="wppl_method" value="update_login_history_settings" />
                    <?php wp_nonce_field('update_login_history_settings_action', 'update_login_history_settings_nonce'); ?>
                    <?php wp_referer_field(); ?>
                    
                    <div class="wppl-box-outline">
                        <h3><?php esc_html_e('Login History Settings', 'wp-persistent-login'); ?></h3>
                        
                        <div class="setting-row">
                            <div class="setting-label">
                                <label for="enable-login-history"><?php esc_html_e('Enable Login History', 'wp-persistent-login'); ?></label>
                                <p class="setting-description"><?php esc_html_e('When enabled, the plugin will track login activity across different devices for each user.', 'wp-persistent-login'); ?></p>
                            </div>
                            <div class="setting-control">
                                <div class="toggle-switch-container">
                                    <span id="enable-login-history-label" class="screen-reader-text">
                                        <?php esc_html_e('Enable Login History', 'wp-persistent-login'); ?>
                                    </span>
                                    <label class="toggle-switch" for="enable-login-history-toggle" title="<?php echo $login_history_enabled == '1' ? esc_attr__('Enabled', 'wp-persistent-login') : esc_attr__('Disabled', 'wp-persistent-login'); ?>">
                                        <input type="checkbox" id="enable-login-history-toggle" name="enableLoginHistory" value="1" class="toggle-switch-input" <?php checked('1', $login_history_enabled); ?> />
                                        <span class="slider"></span>
                                        <span class="toggle-text toggle-text-on"><?php esc_html_e('ON', 'wp-persistent-login'); ?></span>
                                        <span class="toggle-text toggle-text-off"><?php esc_html_e('OFF', 'wp-persistent-login'); ?></span>
                                    </label>
                                </div>
                            </div>
                        </div>
                        
                        <div class="setting-row">
                            <div class="setting-label">
                                <label for="notify-new-logins"><?php esc_html_e('Notify Users of New Logins', 'wp-persistent-login'); ?></label>
                                <p class="setting-description"><?php esc_html_e('When enabled, users will receive an email notification when their account is accessed from a new device.', 'wp-persistent-login'); ?></p>
                            </div>
                            <div class="setting-control">
                                <div class="toggle-switch-container">
                                    <span id="notify-new-logins-label" class="screen-reader-text">
                                        <?php esc_html_e('Notify Users of New Logins', 'wp-persistent-login'); ?>
                                    </span>
                                    <label class="toggle-switch" for="notify-new-logins-toggle" title="<?php echo $notify_new_logins == '1' ? esc_attr__('Enabled', 'wp-persistent-login') : esc_attr__('Disabled', 'wp-persistent-login'); ?>">
                                        <input type="checkbox" id="notify-new-logins-toggle" name="notifyNewLogins" value="1" class="toggle-switch-input" <?php checked('1', $notify_new_logins); ?> />
                                        <span class="slider"></span>
                                        <span class="toggle-text toggle-text-on"><?php esc_html_e('ON', 'wp-persistent-login'); ?></span>
                                        <span class="toggle-text toggle-text-off"><?php esc_html_e('OFF', 'wp-persistent-login'); ?></span>
                                    </label>
                                </div>
                            </div>
                        </div>
                        
                        <div class="setting-row">
                            <div class="setting-label">
                                <label for="display-user-login-history"><?php esc_html_e('Allow users to see their Login History', 'wp-persistent-login'); ?></label>
                                <p class="setting-description">
                                    <?php esc_html_e('Users can view their login history on their WP Admin Profile page.', 'wp-persistent-login'); ?>
                                </p>
                            </div>
                            <div class="setting-control">
                                <div class="toggle-switch-container">
                                    <span id="display-user-login-history-label" class="screen-reader-text">
                                        <?php esc_html_e('Enable User Login History Display', 'wp-persistent-login'); ?>
                                    </span>
                                    <label class="toggle-switch" for="display-user-login-history-toggle" title="<?php echo $display_user_login_history == '1' ? esc_attr__('Enabled', 'wp-persistent-login') : esc_attr__('Disabled', 'wp-persistent-login'); ?>">
                                        <input type="checkbox" id="display-user-login-history-toggle" name="displayUserLoginHistory" value="1" class="toggle-switch-input" <?php checked('1', $display_user_login_history); ?> />
                                        <span class="slider"></span>
                                        <span class="toggle-text toggle-text-on"><?php esc_html_e('ON', 'wp-persistent-login'); ?></span>
                                        <span class="toggle-text toggle-text-off"><?php esc_html_e('OFF', 'wp-persistent-login'); ?></span>
                                    </label>
                                </div>
                            </div>
                        </div>
                    </div>
                    
                    <div class="wppl-box-outline bg-light-green">
                        <h3><?php esc_html_e('Email Notification Settings', 'wp-persistent-login'); ?></h3>
                        
                        <div class="setting-row equal-columns">
                            <div class="setting-label">
                                <label for="notification-email-subject"><?php esc_html_e('Email Subject', 'wp-persistent-login'); ?></label>
                                <p class="setting-description"><?php esc_html_e('The subject line for login notification emails.', 'wp-persistent-login'); ?></p>
                            </div>
                            <div class="setting-control setting-control--stack">
                                <input type="text" id="notification-email-subject" name="notification_email_subject" value="<?php echo esc_attr($notification_email_subject); ?>" class="regular-text" style="width: 100%" />
                            </div>
                        </div>
                        
                        <div class="setting-row equal-columns">
                            <div class="setting-label">
                                <label for="notification-email-template"><?php esc_html_e('Email Template', 'wp-persistent-login'); ?></label>
                                <p class="setting-description">
                                    <?php esc_html_e('Customize the email template sent to users when a new device login is detected.', 'wp-persistent-login'); ?>
                                    <br>
                                    <?php esc_html_e('Available variables:', 'wp-persistent-login'); ?> 
                                    <div class="grid grid-cols-2">
                                        <code>{{SITE_NAME}}</code>
                                        <code>{{IP_ADDRESS}}</code>
                                        <code>{{DEVICE_DETAILS}}</code>
                                        <code>{{TIMESTAMP}}</code>
                                        <code>{{USER_EMAIL}}</code>
                                        <code>{{USERNAME}}</code>
                                        <code>{{USER_DISPLAY_NAME}}</code>
                                        <code>{{USER_FIRST_NAME}}</code>
                                        <code>{{USER_LAST_NAME}}</code>
                                    </div>
                                </p>
                            </div>
                            <div class="setting-control setting-control--stack">
                                <textarea id="notification-email-template" name="notification_email_template" rows="18" class="large-text code" style="width: 100%"><?php echo esc_textarea($notification_email_template); ?></textarea>
                            </div>
                        </div>
                    </div>
                    
                    <div class="wppl-box-outline bg-light-green">
                        <h3><?php esc_html_e('Login History Management', 'wp-persistent-login'); ?></h3>
                        
                        <div class="session-management-controls">
                            <p><?php esc_html_e('Need to clear all login history data? Use this button to empty the login history table.', 'wp-persistent-login'); ?></p>
                            
                            <div class="warning-box">
                                <div class="warning-icon">
                                    <span class="dashicons dashicons-warning"></span>
                                </div>
                                <div class="warning-content">
                                    <p><?php esc_html_e('This action cannot be undone. All login history data will be permanently deleted.', 'wp-persistent-login'); ?></p>
                                </div>
                            </div>

                            <span class="button button-primary" id="empty-login-history-btn">
                                <span class="dashicons dashicons-trash"></span>
                                <?php esc_html_e('Empty Login History', 'wp-persistent-login'); ?>
                            </span>                            
                            
                        </div>                    
                    </div>
                    
                    <?php $upgrade_page_url = WP_Persistent_Login_Links::get_upgrade_url(); // empty if premium can't be bought from here ?>
                    <?php if (defined('WPPL_PR') && WPPL_PR === false && $upgrade_page_url !== '') : ?>
                        <div class="wppl-box-outline premium-feature">
                            
                            <h3><?php esc_html_e('Premium Login History Features', 'wp-persistent-login'); ?></h3>
                            
                            <div class="premium-feature-content">
                                <p><?php esc_html_e('Upgrade to Premium to unlock advanced login history features:', 'wp-persistent-login'); ?></p>
                                <ul class="premium-feature-list">
                                    <li><?php esc_html_e('Account Inactivity Emails: Notify users if they haven\'t loggged into your website for X days', 'wp-persistent-login'); ?></li>
                                    <li><?php esc_html_e('Allow users to view their login history on the front-end with shortcodes', 'wp-persistent-login'); ?></li>
                                    <li><?php esc_html_e('Block to display users login history on any page', 'wp-persistent-login'); ?></li>
                                    <li><?php esc_html_e('Enhanced profile page integration with detailed login information', 'wp-persistent-login'); ?></li>
                                </ul>
                                
                                <a href="<?php echo esc_url( $upgrade_page_url ); ?>" class="button button-primary upgrade-button">
                                    <span class="dashicons dashicons-star-filled"></span>
                                    <?php esc_html_e('Upgrade to Premium', 'wp-persistent-login'); ?>
                                </a>
                            </div>
                            <div class="premium-badge">
                                <span class="dashicons dashicons-star-filled"></span>
                                <?php esc_html_e('Premium', 'wp-persistent-login'); ?>
                            </div>
                        </div>                   
                    <?php endif; ?>
                    
                    <div class="form-footer">
                        <button type="submit" class="button button-primary">
                            <span class="dashicons dashicons-saved"></span>
                            <?php esc_html_e('Save Settings', 'wp-persistent-login'); ?>
                        </button>
                    </div>
                </form>

                <form method="post" action="<?php echo esc_url( admin_url('admin-post.php') ); ?>" class="clear-login-history-form" id="empty-login-history-form">
                    <input type="hidden" name="action" value="wppl_empty_login_history_table" />
                    <?php wp_nonce_field('wppl_empty_login_history_table'); ?>
                </form>
                
                <script>
                    jQuery(document).ready(function($) {
                        // Handle Empty Login History button click
                        $('#empty-login-history-btn').on('click', function(e) {
                            e.preventDefault();
                            if (confirm('<?php echo esc_js( __("Are you sure you want to clear all login history data? This action cannot be undone.", "wp-persistent-login") ); ?>')) {
                                $('#empty-login-history-form').submit();
                            }
                        });
                    });
                </script>
            </div>
        </div>
        <?php
    }

}
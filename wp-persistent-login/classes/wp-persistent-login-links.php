<?php

// If this file is called directly, abort.
defined( 'ABSPATH' ) || exit;


/**
 * Class WP_Persistent_Login_Links
 *
 * Finds the addresses of the account, pricing and support pages.
 *
 * Freemius adds those pages, but only when they apply to the site. For example, there is no account page until
 * the owner has connected the site, and no pricing or support page if the licence is white-labelled. WordPress
 * shows an error for a page that hasn't been added, so always ask this class for a link, and leave the link out
 * if it's empty.
 *
 * Freemius adds its pages at the end of the admin_menu action, so there are no links before that.
 *
 * @since 3.1.7
 */
class WP_Persistent_Login_Links {

    /**
     * The pages that Freemius may add, without the plugin's name in front.
     */
    const PAGES = array( 'account', 'pricing', 'contact' );

    /**
     * What the names of those pages start with.
     */
    const PAGE_PREFIX = 'wp-persistent-login-';


    /**
     * Initialize the class and set its properties.
     *
     * @since 3.1.7
     * @return void
     */
    public function __construct() {

        // Freemius adds its pages at priority 999999999, so this has to be later
        add_action( 'admin_menu', array( $this, 'redirect_missing_page' ), PHP_INT_MAX );

    }


    /**
     * redirect_missing_page
     *
     * Sends admins to the plugin's dashboard if they open one of the pages when it isn't there, for example from
     * a bookmark. WordPress would only say that the page doesn't exist, or that they aren't allowed to see it.
     *
     * @since 3.1.7
     * @return void
     */
    public function redirect_missing_page() {

        $page = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';

        foreach( self::PAGES as $name ) {

            if( $page !== self::PAGE_PREFIX . $name ) {
                continue;
            }

            // WordPress doesn't add pages for people who can't use them, and should answer those itself
            if( !current_user_can( 'manage_options' ) || self::get_page_url( $name ) !== '' ) {
                return;
            }

            wp_safe_redirect( add_query_arg( array( 'wppl-msg' => 'page-unavailable', 'type' => 'error' ), WPPL_SETTINGS_PAGE ) );
            exit;

        }

    }


    /**
     * get_page_url
     *
     * Gets the address of a page that Freemius may have added.
     *
     * @since 3.1.7
     * @param  string $name One of the PAGES.
     * @return string Empty if the page isn't there.
     */
    private static function get_page_url( $name ) {

        // this is only loaded in the admin area, which is also the only place with these pages
        return function_exists( 'menu_page_url' ) ? menu_page_url( self::PAGE_PREFIX . $name, false ) : '';

    }


    /**
     * get_account_url
     *
     * @since 3.1.7
     * @return string The page with the owner's licence, plan and payments, or empty if there isn't one.
     */
    public static function get_account_url() {
        return self::get_page_url( 'account' );
    }


    /**
     * get_upgrade_url
     *
     * @since 3.1.7
     * @param  bool $is_trial Start with a free trial.
     * @return string The page to buy the premium plugin on, or empty if there isn't one.
     */
    public static function get_upgrade_url( $is_trial = false ) {

        $url = self::get_page_url( 'pricing' );

        if( $url === '' ) {
            return '';
        }

        $options = array( 'billing_cycle' => 'annual' );
        if( $is_trial ) {
            $options['trial'] = 'true';
        }

        return add_query_arg( $options, $url );

    }


    /**
     * get_support_url
     *
     * @since 3.1.7
     * @return string The contact form for customers, the public forum for everybody else, or empty if there is neither.
     */
    public static function get_support_url() {

        if( WPPL_PR === true ) {
            return self::get_page_url( 'contact' );
        }

        // somebody else looks after a white-labelled site, so its admins shouldn't be sent to us
        return persistent_login()->is_whitelabeled() ? '' : WPPL_SUPPORT_FORUM;

    }


    /**
     * get_connect_url
     *
     * Gets the address that shows the Freemius opt-in screen again. The owner can connect the site there, or ask
     * for another confirmation email.
     *
     * @since 3.1.7
     * @return string Empty if the site is already connected.
     */
    public static function get_connect_url() {

        $freemius = persistent_login();

        if( self::get_account_url() !== '' ) {
            return '';
        }

        if( $freemius->is_pending_activation() ) {
            // Freemius only has a function for the address below, this is the one in its own notices
            return (string) $freemius->get_activation_url( array(
                'fs_action'       => 'reset_pending_activation_mode',
                'fs_unique_affix' => $freemius->get_unique_affix()
            ) );
        }

        return $freemius->is_anonymous() ? (string) $freemius->get_reconnect_url() : '';

    }


    /**
     * get_header_links
     *
     * Lists the buttons at the top of the plugin's screens. Only pages that can be opened are included.
     *
     * @since 3.1.7
     * @return array[] Each has a label, a url, and new_tab, which is true if it should open in a new tab.
     */
    public static function get_header_links() {

        $freemius = persistent_login();
        $is_customer = WPPL_PR === true || $freemius->is_paying();
        $links = array();

        $links[] = array(
            'label'   => __( 'My account', 'wp-persistent-login' ),
            'url'     => self::get_account_url(),
            'new_tab' => false
        );

        // takes the place of the account until there is one
        $links[] = array(
            'label'   => $freemius->is_pending_activation() ? __( 'Confirm your email', 'wp-persistent-login' ) : __( 'Connect account', 'wp-persistent-login' ),
            'url'     => self::get_connect_url(),
            'new_tab' => false
        );

        if( !$is_customer ) {
            $links[] = array(
                'label'   => __( 'Upgrade', 'wp-persistent-login' ),
                'url'     => self::get_upgrade_url(),
                'new_tab' => false
            );
        } elseif( !$freemius->is_whitelabeled() ) {
            // customers change, renew and cancel their plan on the account page, the pricing page only sells new ones
            $links[] = array(
                'label'   => __( 'Manage my plan', 'wp-persistent-login' ),
                'url'     => self::get_account_url(),
                'new_tab' => false
            );
        }

        $links[] = array(
            'label'   => __( 'Support', 'wp-persistent-login' ),
            'url'     => self::get_support_url(),
            'new_tab' => true
        );

        return array_values( array_filter( $links, function( $link ) {
            return $link['url'] !== '';
        } ) );

    }


}

?>

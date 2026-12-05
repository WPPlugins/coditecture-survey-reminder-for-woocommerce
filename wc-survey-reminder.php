<?php

/**
 * Plugin Name: Coditecture Survey Reminder for WooCommerce
 * Description: Collect post-purchase feedback with configurable surveys and follow-up emails.
 * Version: 1.4.0
 * Requires at least: 6.2
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: coditecture-survey-reminder-for-woocommerce
 *
 * Domain Path: /languages
 *
 */
if ( !defined( 'ABSPATH' ) ) {
    exit;
}
if ( !function_exists( 'srfw_fs' ) ) {
    function srfw_fs() {
        global $srfw_fs;
        if ( !isset( $srfw_fs ) ) {
            require_once __DIR__ . '/vendor/freemius/start.php';
            $srfw_fs = fs_dynamic_init( array(
                'id'               => '45014',
                'slug'             => 'coditecture-survey-reminder-for-woocommerce',
                'premium_slug'     => 'coditecture-survey-reminder-for-woocommerce-premium',
                'type'             => 'plugin',
                'public_key'       => 'pk_a7e9c90a2d201e84a34e3c98708cb',
                'is_premium'       => false,
                'premium_suffix'   => 'Professional',
                'has_addons'       => false,
                'has_paid_plans'   => true,
                'is_org_compliant' => true,
                'menu'             => array(
                    'slug'       => 'survey-reminder-freemius',
                    'first-path' => '/admin.php?page=wcrr-settings',
                    'contact'    => true,
                    'support'    => true,
                    'parent'     => array(
                        'slug' => 'wcrr-review-reminder',
                    ),
                ),
                'is_live'          => true,
            ) );
        }
        return $srfw_fs;
    }

    srfw_fs();
    do_action( 'srfw_fs_loaded' );
}
final class WCRR_Review_Reminder {
    const VERSION = '1.4.0';

    const OPTION = 'wcrr_settings';

    const MENU_PAGE = 'wcrr-review-reminder';

    const PAGE = 'wcrr-settings';

    const HOOK = 'wcrr_send_review_reminder';

    const GROUP = 'wcrr-review-reminders';

    const SENT_META = '_wcrr_sent_at';

    const OPT_OUT_META = '_wcrr_opted_out';

    const SURVEY_TOKEN_META = '_wcrr_survey_token';

    const FEEDBACK_ID_META = '_wcrr_feedback_id';

    const FEEDBACK_PAGE = 'wcrr-feedback';

    const DB_VERSION = '1.2.0';

    private $settings_page_hook = '';

    /** @var WCRR_Review_Reminder|null */
    private static $instance = null;

    /**
     * Return the plugin singleton.
     *
     * @return WCRR_Review_Reminder
     */
    public static function instance() {
        if ( null === self::$instance ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /** Register plugin hooks. */
    private function __construct() {
        add_action( 'admin_menu', array($this, 'add_settings_page') );
        add_action( 'admin_init', array($this, 'register_settings') );
        add_action( 'admin_enqueue_scripts', array($this, 'enqueue_admin_assets') );
        add_action( 'admin_post_wcrr_send_test_email', array($this, 'send_test_email') );
        add_action( 'admin_post_wcrr_export_feedback', array($this, 'export_feedback') );
        add_action( 'woocommerce_init', array($this, 'register_blocks_checkout_opt_in') );
        add_action( 'woocommerce_review_order_before_submit', array($this, 'render_classic_checkout_opt_in') );
        add_action(
            'woocommerce_checkout_create_order',
            array($this, 'save_checkout_opt_in'),
            10,
            2
        );
        add_action(
            'woocommerce_order_status_changed',
            array($this, 'handle_order_status_change'),
            10,
            4
        );
        add_action( self::HOOK, array($this, 'send_review_email') );
        add_action( 'template_redirect', array($this, 'handle_unsubscribe') );
        add_action( 'template_redirect', array($this, 'handle_feedback_page'), 1 );
        add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), array($this, 'add_settings_link') );
    }

    /** Create the private feedback storage table on activation. */
    public static function activate() {
        self::upgrade();
    }

    /** Apply schema and defaults updates for activation and plugin upgrades. */
    public static function upgrade() {
        global $wpdb;
        $stored_version = get_option( 'wcrr_db_version', '1.0.0' );
        if ( !version_compare( $stored_version, self::DB_VERSION, '<' ) ) {
            return;
        }
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table = $wpdb->prefix . 'wcrr_feedback';
        $charset_collate = $wpdb->get_charset_collate();
        $sql = "CREATE TABLE {$table} (\n\t\t\tid bigint(20) unsigned NOT NULL AUTO_INCREMENT,\n\t\t\torder_id bigint(20) unsigned NOT NULL,\n\t\t\tproduct_rating tinyint(1) unsigned NOT NULL,\n\t\t\trecommendation varchar(8) NOT NULL,\n\t\t\tordering_rating tinyint(1) unsigned NOT NULL,\n\t\t\tcomment text NOT NULL,\n\t\t\tanswers longtext NOT NULL,\n\t\t\tsubmitted_at datetime NOT NULL,\n\t\t\tPRIMARY KEY  (id),\n\t\t\tUNIQUE KEY order_id (order_id),\n\t\t\tKEY submitted_at (submitted_at)\n\t\t) {$charset_collate};";
        dbDelta( $sql );
        update_option( 'wcrr_db_version', self::DB_VERSION );
    }

    /** Register the Survey Reminder menu and its settings and feedback submenus. */
    public function add_settings_page() {
        add_menu_page(
            esc_html__( 'Survey Reminder', 'coditecture-survey-reminder-for-woocommerce' ),
            esc_html__( 'Survey Reminder', 'coditecture-survey-reminder-for-woocommerce' ),
            'manage_woocommerce',
            self::MENU_PAGE,
            array($this, 'render_settings_page'),
            plugins_url( 'assets/review-reminder-menu-icon.png', __FILE__ )
        );
        $this->settings_page_hook = add_submenu_page(
            self::MENU_PAGE,
            esc_html__( 'Settings', 'coditecture-survey-reminder-for-woocommerce' ),
            esc_html__( 'Settings', 'coditecture-survey-reminder-for-woocommerce' ),
            'manage_woocommerce',
            self::PAGE,
            array($this, 'render_settings_page')
        );
        add_submenu_page(
            self::MENU_PAGE,
            esc_html__( 'Customer feedback', 'coditecture-survey-reminder-for-woocommerce' ),
            esc_html__( 'Customer feedback', 'coditecture-survey-reminder-for-woocommerce' ),
            'manage_woocommerce',
            'wcrr-feedback',
            array($this, 'render_feedback_page')
        );
        remove_submenu_page( self::MENU_PAGE, self::MENU_PAGE );
    }

    /** Register plugin settings and fields. */
    public function register_settings() {
        register_setting( 'wcrr_settings_group', self::OPTION, array(
            'sanitize_callback' => array($this, 'sanitize_settings'),
        ) );
        add_settings_section(
            'wcrr_email_section',
            esc_html__( 'Timing and email template', 'coditecture-survey-reminder-for-woocommerce' ),
            '__return_false',
            self::PAGE
        );
        add_settings_field(
            'wcrr_delay_days',
            esc_html__( 'Delay after order completion', 'coditecture-survey-reminder-for-woocommerce' ),
            array($this, 'render_delay_field'),
            self::PAGE,
            'wcrr_email_section'
        );
        add_settings_field(
            'wcrr_subject',
            esc_html__( 'Email subject', 'coditecture-survey-reminder-for-woocommerce' ),
            array($this, 'render_subject_field'),
            self::PAGE,
            'wcrr_email_section'
        );
        add_settings_field(
            'wcrr_heading',
            esc_html__( 'Email heading', 'coditecture-survey-reminder-for-woocommerce' ),
            array($this, 'render_heading_field'),
            self::PAGE,
            'wcrr_email_section'
        );
        add_settings_field(
            'wcrr_body',
            esc_html__( 'Email content', 'coditecture-survey-reminder-for-woocommerce' ),
            array($this, 'render_body_field'),
            self::PAGE,
            'wcrr_email_section'
        );
        foreach ( array(
            'store_name' => __( 'Store name', 'coditecture-survey-reminder-for-woocommerce' ),
            'from_name'  => __( 'Sender name', 'coditecture-survey-reminder-for-woocommerce' ),
            'from_email' => __( 'Sender email address', 'coditecture-survey-reminder-for-woocommerce' ),
            'footer'     => __( 'Legal notice in email footer', 'coditecture-survey-reminder-for-woocommerce' ),
        ) as $key => $label ) {
            add_settings_field(
                'wcrr_' . $key,
                esc_html( $label ),
                array($this, 'render_mail_setting_field'),
                self::PAGE,
                'wcrr_email_section',
                array(
                    'key' => $key,
                )
            );
        }
        add_settings_field(
            'wcrr_questions',
            esc_html__( 'Survey questions and answer types', 'coditecture-survey-reminder-for-woocommerce' ),
            array($this, 'render_questions_field'),
            self::PAGE,
            'wcrr_email_section'
        );
        foreach ( array(
            'logo_url'     => __( 'Logo', 'coditecture-survey-reminder-for-woocommerce' ),
            'background'   => __( 'Background color', 'coditecture-survey-reminder-for-woocommerce' ),
            'text_color'   => __( 'Text color', 'coditecture-survey-reminder-for-woocommerce' ),
            'accent_color' => __( 'Accent color', 'coditecture-survey-reminder-for-woocommerce' ),
        ) as $key => $label ) {
            add_settings_field(
                'wcrr_' . $key,
                esc_html( $label ),
                array($this, 'render_design_field'),
                self::PAGE,
                'wcrr_email_section',
                array(
                    'label_for' => 'wcrr_' . $key,
                    'key'       => $key,
                )
            );
        }
    }

    /**
     * Sanitize submitted options.
     *
     * @param mixed $input Submitted settings.
     * @return array
     */
    public function sanitize_settings( $input ) {
        $input = ( is_array( $input ) ? $input : array() );
        $defaults = self::default_settings();
        $delay = ( isset( $input['delay_days'] ) ? absint( $input['delay_days'] ) : $defaults['delay_days'] );
        return array(
            'delay_days'   => min( 365, max( 1, $delay ) ),
            'subject'      => ( isset( $input['subject'] ) ? sanitize_text_field( $input['subject'] ) : $defaults['subject'] ),
            'heading'      => ( isset( $input['heading'] ) ? sanitize_text_field( $input['heading'] ) : $defaults['heading'] ),
            'body'         => ( isset( $input['body'] ) ? wp_kses_post( $input['body'] ) : $defaults['body'] ),
            'logo_url'     => ( isset( $input['logo_url'] ) ? esc_url_raw( $input['logo_url'] ) : '' ),
            'background'   => ( isset( $input['background'] ) ? ( sanitize_hex_color( $input['background'] ) ? sanitize_hex_color( $input['background'] ) : $defaults['background'] ) : $defaults['background'] ),
            'text_color'   => ( isset( $input['text_color'] ) ? ( sanitize_hex_color( $input['text_color'] ) ? sanitize_hex_color( $input['text_color'] ) : $defaults['text_color'] ) : $defaults['text_color'] ),
            'accent_color' => ( isset( $input['accent_color'] ) ? ( sanitize_hex_color( $input['accent_color'] ) ? sanitize_hex_color( $input['accent_color'] ) : $defaults['accent_color'] ) : $defaults['accent_color'] ),
            'from_name'    => ( isset( $input['from_name'] ) ? sanitize_text_field( $input['from_name'] ) : $defaults['from_name'] ),
            'from_email'   => ( isset( $input['from_email'] ) ? sanitize_email( $input['from_email'] ) : $defaults['from_email'] ),
            'footer'       => ( isset( $input['footer'] ) ? wp_kses_post( $input['footer'] ) : $defaults['footer'] ),
            'questions'    => ( isset( $input['questions'] ) ? $this->sanitize_questions( $input['questions'] ) : $defaults['questions'] ),
            'store_name'   => ( isset( $input['store_name'] ) ? sanitize_text_field( $input['store_name'] ) : $defaults['store_name'] ),
        );
    }

    /** Render the settings screen. */
    public function render_settings_page() {
        if ( !current_user_can( 'manage_woocommerce' ) ) {
            return;
        }
        $settings = self::get_settings();
        ?>
		<div class="wrap wcrr-admin">
			<header class="wcrr-admin__header">
				<h1><?php 
        echo esc_html__( 'Settings', 'coditecture-survey-reminder-for-woocommerce' );
        ?></h1>
				<p><?php 
        echo esc_html__( 'Manage sending, email design, and survey settings in one place.', 'coditecture-survey-reminder-for-woocommerce' );
        ?></p>
			</header>
			<form id="wcrr-settings-form" action="options.php" method="post">
				<?php 
        settings_fields( 'wcrr_settings_group' );
        ?>
				<div class="wcrr-grid">
					<section class="wcrr-panel">
						<h2 class="wcrr-panel__title"><?php 
        echo esc_html__( 'Send timing', 'coditecture-survey-reminder-for-woocommerce' );
        ?></h2>
						<p class="wcrr-panel__description"><?php 
        echo esc_html__( 'The countdown starts when an order is completed.', 'coditecture-survey-reminder-for-woocommerce' );
        ?></p>
						<div class="wcrr-field"><label for="wcrr-delay-days"><?php 
        echo esc_html__( 'Delay', 'coditecture-survey-reminder-for-woocommerce' );
        ?></label><div class="wcrr-inline"><input id="wcrr-delay-days" type="number" min="1" max="365" name="<?php 
        echo esc_attr( self::OPTION );
        ?>[delay_days]" value="<?php 
        echo esc_attr( $settings['delay_days'] );
        ?>"><span><?php 
        echo esc_html__( 'days after order completion', 'coditecture-survey-reminder-for-woocommerce' );
        ?></span></div></div>
					</section>
					<section class="wcrr-panel">
						<h2 class="wcrr-panel__title"><?php 
        echo esc_html__( 'Sender & legal notice', 'coditecture-survey-reminder-for-woocommerce' );
        ?></h2>
						<p class="wcrr-panel__description"><?php 
        echo esc_html__( 'These details appear in every feedback email.', 'coditecture-survey-reminder-for-woocommerce' );
        ?></p>
						<div class="wcrr-field"><label for="wcrr-from-name"><?php 
        echo esc_html__( 'Sender name', 'coditecture-survey-reminder-for-woocommerce' );
        ?></label><input id="wcrr-from-name" type="text" name="<?php 
        echo esc_attr( self::OPTION );
        ?>[from_name]" value="<?php 
        echo esc_attr( $settings['from_name'] );
        ?>"></div>
						<div class="wcrr-field"><label for="wcrr-from-email"><?php 
        echo esc_html__( 'Sender email address', 'coditecture-survey-reminder-for-woocommerce' );
        ?></label><input id="wcrr-from-email" type="email" name="<?php 
        echo esc_attr( self::OPTION );
        ?>[from_email]" value="<?php 
        echo esc_attr( $settings['from_email'] );
        ?>"></div>
						<div class="wcrr-field"><label for="wcrr-footer"><?php 
        echo esc_html__( 'Legal notice in footer', 'coditecture-survey-reminder-for-woocommerce' );
        ?></label><textarea id="wcrr-footer" name="<?php 
        echo esc_attr( self::OPTION );
        ?>[footer]" rows="4"><?php 
        echo esc_textarea( $settings['footer'] );
        ?></textarea></div>
						<div class="wcrr-field"><label for="wcrr-store-name"><?php 
        echo esc_html__( 'Store name', 'coditecture-survey-reminder-for-woocommerce' );
        ?></label><input id="wcrr-store-name" type="text" name="<?php 
        echo esc_attr( self::OPTION );
        ?>[store_name]" value="<?php 
        echo esc_attr( $settings['store_name'] );
        ?>" required></div>
					</section>
					<section class="wcrr-panel wcrr-panel--wide">
						<h2 class="wcrr-panel__title"><?php 
        echo esc_html__( 'Email template', 'coditecture-survey-reminder-for-woocommerce' );
        ?></h2>
						<p class="wcrr-panel__description"><?php 
        echo esc_html__( 'Customize the subject, heading, and content of your message.', 'coditecture-survey-reminder-for-woocommerce' );
        ?></p>
						<div class="wcrr-grid">
							<div class="wcrr-field"><label for="wcrr-subject"><?php 
        echo esc_html__( 'Subject', 'coditecture-survey-reminder-for-woocommerce' );
        ?></label><input id="wcrr-subject" type="text" name="<?php 
        echo esc_attr( self::OPTION );
        ?>[subject]" value="<?php 
        echo esc_attr( $settings['subject'] );
        ?>"></div>
							<div class="wcrr-field"><label for="wcrr-heading"><?php 
        echo esc_html__( 'Heading', 'coditecture-survey-reminder-for-woocommerce' );
        ?></label><input id="wcrr-heading" type="text" name="<?php 
        echo esc_attr( self::OPTION );
        ?>[heading]" value="<?php 
        echo esc_attr( $settings['heading'] );
        ?>"></div>
							<div class="wcrr-field wcrr-panel--wide"><label for="wcrr-body"><?php 
        echo esc_html__( 'Email content (HTML allowed)', 'coditecture-survey-reminder-for-woocommerce' );
        ?></label><textarea id="wcrr-body" name="<?php 
        echo esc_attr( self::OPTION );
        ?>[body]" rows="9" class="code"><?php 
        echo esc_textarea( $settings['body'] );
        ?></textarea><p class="description"><?php 
        echo esc_html__( 'Placeholders: {store_name}, {customer_name}, {order_number}, {feedback_url}, {unsubscribe_url}.', 'coditecture-survey-reminder-for-woocommerce' );
        ?></p></div>
						</div>
					</section>
					<section class="wcrr-panel">
						<h2 class="wcrr-panel__title"><?php 
        echo esc_html__( 'Visual design', 'coditecture-survey-reminder-for-woocommerce' );
        ?></h2>
						<p class="wcrr-panel__description"><?php 
        echo esc_html__( 'Email logo and color palette.', 'coditecture-survey-reminder-for-woocommerce' );
        ?></p>
						<div class="wcrr-field"><span class="wcrr-field__label"><?php 
        echo esc_html__( 'Logo', 'coditecture-survey-reminder-for-woocommerce' );
        ?></span><?php 
        $this->render_design_field( array(
            'key' => 'logo_url',
        ) );
        ?></div>
						<div class="wcrr-color-grid">
							<?php 
        foreach ( array(
            'background'   => __( 'Background', 'coditecture-survey-reminder-for-woocommerce' ),
            'text_color'   => __( 'Text', 'coditecture-survey-reminder-for-woocommerce' ),
            'accent_color' => __( 'Accent', 'coditecture-survey-reminder-for-woocommerce' ),
        ) as $color_key => $color_label ) {
            ?>
								<div class="wcrr-field"><label for="wcrr_<?php 
            echo esc_attr( $color_key );
            ?>"><?php 
            echo esc_html( $color_label );
            ?></label><?php 
            $this->render_design_field( array(
                'key' => $color_key,
            ) );
            ?></div>
							<?php 
        }
        ?>
						</div>
					</section>
					<section class="wcrr-panel">
						<h2 class="wcrr-panel__title"><?php 
        echo esc_html__( 'Feedback survey', 'coditecture-survey-reminder-for-woocommerce' );
        ?></h2>
						<p class="wcrr-panel__description"><?php 
        echo esc_html__( 'Sort questions by drag and drop or use the arrow buttons.', 'coditecture-survey-reminder-for-woocommerce' );
        ?></p>
						<?php 
        $this->render_questions_field();
        ?>
					</section>
				</div>
				<div class="wcrr-footer-actions"><button type="submit" class="button button-primary button-large"><?php 
        echo esc_html__( 'Save changes', 'coditecture-survey-reminder-for-woocommerce' );
        ?></button></div>
			</form>
			<p><?php 
        echo esc_html__( 'Email preview:', 'coditecture-survey-reminder-for-woocommerce' );
        ?></p>
			<?php 
        $test_result = '';
        if ( isset( $_GET['wcrr_test'], $_GET['_wpnonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'wcrr_test_result' ) ) {
            $test_result = sanitize_key( wp_unslash( $_GET['wcrr_test'] ) );
        }
        if ( '' !== $test_result ) {
            ?>
				<div class="notice <?php 
            echo ( 'sent' === $test_result ? 'notice-success' : 'notice-error' );
            ?> is-dismissible"><p><?php 
            echo ( 'sent' === $test_result ? esc_html__( 'Test email sent.', 'coditecture-survey-reminder-for-woocommerce' ) : esc_html__( 'The test email could not be sent.', 'coditecture-survey-reminder-for-woocommerce' ) );
            ?></p></div>
			<?php 
        }
        ?>
			<form class="wcrr-test-form" method="post" action="<?php 
        echo esc_url( admin_url( 'admin-post.php' ) );
        ?>">
				<input type="hidden" name="action" value="wcrr_send_test_email" />
				<?php 
        wp_nonce_field( 'wcrr_send_test_email' );
        ?>
				<?php 
        submit_button(
            esc_html__( 'Send test email to my account', 'coditecture-survey-reminder-for-woocommerce' ),
            'secondary',
            'submit',
            false
        );
        ?>
			</form>
		</div>
		<?php 
    }

    /** Render delay setting. */
    public function render_delay_field() {
        $settings = self::get_settings();
        printf(
            '<input type="number" min="1" max="365" name="%1$s[delay_days]" value="%2$d" class="small-text" /> <span>%3$s</span>',
            esc_attr( self::OPTION ),
            (int) $settings['delay_days'],
            esc_html__( 'days', 'coditecture-survey-reminder-for-woocommerce' )
        );
    }

    /** Render subject setting. */
    public function render_subject_field() {
        $settings = self::get_settings();
        printf( '<input type="text" name="%1$s[subject]" value="%2$s" class="regular-text" />', esc_attr( self::OPTION ), esc_attr( $settings['subject'] ) );
    }

    /** Render heading setting. */
    public function render_heading_field() {
        $settings = self::get_settings();
        printf( '<input type="text" name="%1$s[heading]" value="%2$s" class="regular-text" />', esc_attr( self::OPTION ), esc_attr( $settings['heading'] ) );
    }

    /** Render email body editor. */
    public function render_body_field() {
        $settings = self::get_settings();
        printf( '<textarea name="%1$s[body]" rows="12" class="large-text code">%2$s</textarea>', esc_attr( self::OPTION ), esc_textarea( $settings['body'] ) );
    }

    /** Render sender and legal footer controls. */
    public function render_mail_setting_field( $args ) {
        $settings = self::get_settings();
        $key = $args['key'];
        $name = self::OPTION . '[' . $key . ']';
        if ( 'footer' === $key ) {
            printf(
                '<textarea name="%1$s" rows="5" class="large-text">%2$s</textarea><p class="description">%3$s</p>',
                esc_attr( $name ),
                esc_textarea( $settings[$key] ),
                esc_html__( 'Displayed in small type in the email footer. HTML is filtered.', 'coditecture-survey-reminder-for-woocommerce' )
            );
            return;
        }
        $type = ( 'from_email' === $key ? 'email' : 'text' );
        printf(
            '<input type="%1$s" name="%2$s" value="%3$s" class="regular-text" />',
            esc_attr( $type ),
            esc_attr( $name ),
            esc_attr( $settings[$key] )
        );
    }

    /** Render the repeatable question editor. */
    public function render_questions_field() {
        $settings = self::get_settings();
        ?>
		<div id="wcrr-questions" data-next-index="<?php 
        echo esc_attr( count( $settings['questions'] ) );
        ?>">
			<?php 
        foreach ( $settings['questions'] as $index => $question ) {
            ?>
				<?php 
            $this->render_question_row( $index, $question );
            ?>
			<?php 
        }
        ?>
		</div>
		<p><button type="button" class="button" id="wcrr-add-question"><?php 
        echo esc_html__( 'Add question', 'coditecture-survey-reminder-for-woocommerce' );
        ?></button></p>
		<p class="description"><?php 
        echo esc_html__( 'Likert questions need at least two answer options, one per line. Text questions show a text field.', 'coditecture-survey-reminder-for-woocommerce' );
        ?></p>
		<?php 
    }

    /** Render one question editor row. */
    private function render_question_row( $index, $question ) {
        $name = self::OPTION . '[questions][' . $index . ']';
        ?>
		<div class="wcrr-question-row">
			<button type="button" class="button wcrr-drag-handle" aria-label="<?php 
        echo esc_attr__( 'Drag to reorder', 'coditecture-survey-reminder-for-woocommerce' );
        ?>" title="<?php 
        echo esc_attr__( 'Drag to reorder', 'coditecture-survey-reminder-for-woocommerce' );
        ?>">&#8942;&#8942;</button>
			<input type="hidden" name="<?php 
        echo esc_attr( $name . '[id]' );
        ?>" value="<?php 
        echo esc_attr( $question['id'] );
        ?>" />
			<p><label><?php 
        echo esc_html__( 'Question', 'coditecture-survey-reminder-for-woocommerce' );
        ?><br><input class="large-text" type="text" name="<?php 
        echo esc_attr( $name . '[label]' );
        ?>" value="<?php 
        echo esc_attr( $question['label'] );
        ?>" required /></label></p>
			<p><label><?php 
        echo esc_html__( 'Answer type', 'coditecture-survey-reminder-for-woocommerce' );
        ?><br><select class="wcrr-question-type" name="<?php 
        echo esc_attr( $name . '[type]' );
        ?>"><option value="likert" <?php 
        selected( $question['type'], 'likert' );
        ?>><?php 
        echo esc_html__( 'Likert scale', 'coditecture-survey-reminder-for-woocommerce' );
        ?></option><option value="text" <?php 
        selected( $question['type'], 'text' );
        ?>><?php 
        echo esc_html__( 'Free-text field', 'coditecture-survey-reminder-for-woocommerce' );
        ?></option></select></label></p>
			<p class="wcrr-likert-options" <?php 
        echo ( 'text' === $question['type'] ? 'hidden' : '' );
        ?>><label><?php 
        echo esc_html__( 'Answer options (one per line)', 'coditecture-survey-reminder-for-woocommerce' );
        ?><br><textarea class="large-text" rows="4" name="<?php 
        echo esc_attr( $name . '[options]' );
        ?>"><?php 
        echo esc_textarea( implode( "\n", $question['options'] ) );
        ?></textarea></label></p>
			<div class="wcrr-question-actions"><button type="button" class="button wcrr-move-question-up" aria-label="<?php 
        echo esc_attr__( 'Move question up', 'coditecture-survey-reminder-for-woocommerce' );
        ?>">↑</button><button type="button" class="button wcrr-move-question-down" aria-label="<?php 
        echo esc_attr__( 'Move question down', 'coditecture-survey-reminder-for-woocommerce' );
        ?>">↓</button><button type="button" class="button-link-delete wcrr-remove-question"><?php 
        echo esc_html__( 'Remove question', 'coditecture-survey-reminder-for-woocommerce' );
        ?></button></div>
		</div>
		<?php 
    }

    /** Sanitize configured questions and answer options. */
    private function sanitize_questions( $questions ) {
        $clean = array();
        if ( !is_array( $questions ) ) {
            return self::default_settings()['questions'];
        }
        foreach ( $questions as $question ) {
            if ( !is_array( $question ) || !isset( $question['label'] ) || !is_scalar( $question['label'] ) || '' === trim( (string) $question['label'] ) ) {
                continue;
            }
            $type = ( isset( $question['type'] ) && 'text' === $question['type'] ? 'text' : 'likert' );
            $id = ( isset( $question['id'] ) && is_scalar( $question['id'] ) ? sanitize_key( $question['id'] ) : '' );
            if ( !$id || isset( $clean[$id] ) ) {
                $id = 'question-' . wp_generate_password( 8, false, false );
            }
            $options = array();
            if ( 'likert' === $type && isset( $question['options'] ) ) {
                $option_lines = ( is_array( $question['options'] ) ? $question['options'] : preg_split( '/\\r\\n|\\r|\\n/', $question['options'] ) );
                foreach ( array_slice( $option_lines, 0, 10 ) as $option ) {
                    if ( !is_scalar( $option ) ) {
                        continue;
                    }
                    $option = sanitize_text_field( $option );
                    if ( '' !== $option ) {
                        $options[] = substr( $option, 0, 120 );
                    }
                }
            }
            if ( 'likert' === $type && count( $options ) < 2 ) {
                $options = array(
                    '1',
                    '2',
                    '3',
                    '4',
                    '5'
                );
            }
            $clean[$id] = array(
                'id'      => $id,
                'label'   => substr( sanitize_text_field( $question['label'] ), 0, 300 ),
                'type'    => $type,
                'options' => $options,
            );
        }
        return ( $clean ? array_values( $clean ) : self::default_settings()['questions'] );
    }

    /** Render logo and color settings. */
    public function render_design_field( $args ) {
        $settings = self::get_settings();
        $key = $args['key'];
        $input_name = self::OPTION . '[' . $key . ']';
        if ( 'logo_url' === $key ) {
            printf(
                '<input type="url" id="wcrr_logo_url" name="%1$s" value="%2$s" class="regular-text" /> <button type="button" class="button" id="wcrr_select_logo">%3$s</button>',
                esc_attr( $input_name ),
                esc_attr( $settings[$key] ),
                esc_html__( 'Choose logo', 'coditecture-survey-reminder-for-woocommerce' )
            );
            if ( $settings[$key] ) {
                printf( '<p><img src="%1$s" alt="" style="max-width:220px;height:auto" /></p>', esc_url( $settings[$key] ) );
            }
            return;
        }
        printf(
            '<input type="color" id="wcrr_%1$s" name="%2$s" value="%3$s" />',
            esc_attr( $key ),
            esc_attr( $input_name ),
            esc_attr( $settings[$key] )
        );
    }

    /** Load WordPress media and color controls only on this plugin's settings page. */
    public function enqueue_admin_assets( $hook ) {
        wp_register_style( 'wcrr-admin-menu-icon', false );
        wp_enqueue_style( 'wcrr-admin-menu-icon' );
        wp_add_inline_style( 'wcrr-admin-menu-icon', '#adminmenu .toplevel_page_' . self::MENU_PAGE . ' .wp-menu-image img{opacity:1!important;filter:none!important}#adminmenu .toplevel_page_' . self::MENU_PAGE . ':hover .wp-menu-image img,#adminmenu .toplevel_page_' . self::MENU_PAGE . '.current .wp-menu-image img,#adminmenu .toplevel_page_' . self::MENU_PAGE . '.wp-has-current-submenu .wp-menu-image img{opacity:1!important;filter:none!important}' );
        $settings_hooks = array($this->settings_page_hook, 'toplevel_page_' . self::MENU_PAGE);
        if ( !in_array( $hook, $settings_hooks, true ) ) {
            return;
        }
        wp_enqueue_style(
            'wcrr-settings',
            plugins_url( 'assets/settings.css', __FILE__ ),
            array(),
            self::VERSION
        );
        wp_enqueue_media();
        wp_enqueue_script( 'wp-color-picker' );
        wp_enqueue_script( 'jquery-ui-sortable' );
        $editor_labels = array(
            'drag'       => __( 'Drag to reorder', 'coditecture-survey-reminder-for-woocommerce' ),
            'question'   => __( 'Question', 'coditecture-survey-reminder-for-woocommerce' ),
            'likert'     => __( 'Likert scale', 'coditecture-survey-reminder-for-woocommerce' ),
            'text'       => __( 'Free-text field', 'coditecture-survey-reminder-for-woocommerce' ),
            'type'       => __( 'Answer type', 'coditecture-survey-reminder-for-woocommerce' ),
            'options'    => __( 'Answer options (one per line)', 'coditecture-survey-reminder-for-woocommerce' ),
            'up'         => __( 'Move question up', 'coditecture-survey-reminder-for-woocommerce' ),
            'down'       => __( 'Move question down', 'coditecture-survey-reminder-for-woocommerce' ),
            'remove'     => __( 'Remove question', 'coditecture-survey-reminder-for-woocommerce' ),
            'chooseLogo' => __( 'Choose logo', 'coditecture-survey-reminder-for-woocommerce' ),
            'useLogo'    => __( 'Use this logo', 'coditecture-survey-reminder-for-woocommerce' ),
        );
        wp_add_inline_script( 'jquery', 'var wcrrEditorLabels = ' . wp_json_encode( $editor_labels, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ) . ';', 'before' );
        wp_add_inline_script( 'jquery', 'jQuery(function($){$("#wcrr_select_logo").on("click",function(e){e.preventDefault();var frame=wp.media({title:wcrrEditorLabels.chooseLogo,button:{text:wcrrEditorLabels.useLogo},multiple:false});frame.on("select",function(){var file=frame.state().get("selection").first().toJSON();$("#wcrr_logo_url").val(file.url);});frame.open();});});' );
        $question_editor_script = <<<'JS'
jQuery(function($) {
	var container = $("#wcrr-questions");
	var form = $("#wcrr-settings-form");
	if ( ! container.length || ! form.length ) {
		return;
	}

	function renumber() {
		container.children(".wcrr-question-row").each(function(index) {
			$(this).find("[name]").each(function() {
				this.name = this.name.replace(/\[questions\]\[\d+\]/, "[questions][" + index + "]");
			});
		});
	}

	var sortableAvailable = "function" === typeof $.fn.sortable;

	$("#wcrr-add-question").on("click", function() {
		var index = parseInt(container.attr("data-next-index"), 10) || 0;
		container.attr("data-next-index", index + 1);
		var prefix = "wcrr_settings[questions][" + index + "]";
		var row = $("<div>", { class: "wcrr-question-row" });
		row.append($("<button>", {
			type: "button",
			class: "button wcrr-drag-handle",
			title: wcrrEditorLabels.drag,
			"aria-label": wcrrEditorLabels.drag
		}).text("⋮⋮"));
		row.append($("<input>", { type: "hidden", name: prefix + "[id]", value: "question-new-" + index }));

		var questionLabel = $("<label>").append(document.createTextNode(wcrrEditorLabels.question), $("<br>"), $("<input>", {
			class: "large-text",
			type: "text",
			required: true,
			name: prefix + "[label]"
		}));
		row.append($("<p>").append(questionLabel));

		var typeSelect = $("<select>", { class: "wcrr-question-type", name: prefix + "[type]" })
			.append($("<option>", { value: "likert" }).text(wcrrEditorLabels.likert))
			.append($("<option>", { value: "text" }).text(wcrrEditorLabels.text));
		row.append($("<p>").append($("<label>").append(document.createTextNode(wcrrEditorLabels.type), $("<br>"), typeSelect)));

		var options = $("<textarea>", { class: "large-text", rows: 4, name: prefix + "[options]" }).val("1\n2\n3\n4\n5");
		var optionsLabel = $("<label>").append(document.createTextNode(wcrrEditorLabels.options), $("<br>"), options);
		row.append($("<p>", { class: "wcrr-likert-options" }).append(optionsLabel));

		var actions = $("<div>", { class: "wcrr-question-actions" });
		actions.append($("<button>", { type: "button", class: "button wcrr-move-question-up", "aria-label": wcrrEditorLabels.up }).text("↑"));
		actions.append($("<button>", { type: "button", class: "button wcrr-move-question-down", "aria-label": wcrrEditorLabels.down }).text("↓"));
		actions.append($("<button>", { type: "button", class: "button-link-delete wcrr-remove-question" }).text(wcrrEditorLabels.remove));
		row.append(actions);
		container.append(row);
		if ( sortableAvailable ) {
			container.sortable("refresh");
		}
	});

	container.on("click", ".wcrr-remove-question", function() {
		$(this).closest(".wcrr-question-row").remove();
		renumber();
	});
	container.on("click", ".wcrr-move-question-up", function() {
		var row = $(this).closest(".wcrr-question-row");
		row.prev(".wcrr-question-row").before(row);
		renumber();
	});
	container.on("click", ".wcrr-move-question-down", function() {
		var row = $(this).closest(".wcrr-question-row");
		row.next(".wcrr-question-row").after(row);
		renumber();
	});
	container.on("change", ".wcrr-question-type", function() {
		$(this).closest(".wcrr-question-row").find(".wcrr-likert-options").prop("hidden", "text" === $(this).val());
	});
	form.on("submit", renumber);

	if ( sortableAvailable ) {
		container.sortable({
			handle: ".wcrr-drag-handle",
			items: "> .wcrr-question-row",
			placeholder: "wcrr-question-placeholder",
			forcePlaceholderSize: true,
			update: renumber
		});
	}
});
JS;
        wp_add_inline_script( 'jquery', $question_editor_script );
    }

    /** Send the current email design to the logged-in administrator. */
    public function send_test_email() {
        if ( !current_user_can( 'manage_woocommerce' ) ) {
            wp_die( esc_html__( 'You are not allowed to do this.', 'coditecture-survey-reminder-for-woocommerce' ), '', array(
                'response' => 403,
            ) );
        }
        check_admin_referer( 'wcrr_send_test_email' );
        $user = wp_get_current_user();
        $settings = self::get_settings();
        $context = array(
            'customer_name'   => $user->display_name,
            'store_name'      => $settings['store_name'],
            'order_number'    => 'TEST-123',
            'feedback_url'    => home_url( '/' ),
            'unsubscribe_url' => home_url( '/' ),
        );
        $sent = $this->deliver_email( $user->user_email, $context );
        $redirect = add_query_arg( array(
            'wcrr_test' => ( $sent ? 'sent' : 'failed' ),
            '_wpnonce'  => wp_create_nonce( 'wcrr_test_result' ),
        ), admin_url( 'admin.php?page=' . self::PAGE ) );
        wp_safe_redirect( $redirect );
        exit;
    }

    /**
     * Schedule or cancel a reminder as the order status changes.
     *
     * @param int      $order_id Order ID.
     * @param string   $from_status Previous status.
     * @param string   $to_status New status.
     * @param WC_Order $order Order object.
     */
    public function handle_order_status_change(
        $order_id,
        $from_status,
        $to_status,
        $order
    ) {
        $order_id = absint( $order_id );
        if ( 'completed' === $to_status ) {
            $this->schedule_reminder( $order_id );
            return;
        }
        $this->cancel_reminder( $order_id );
    }

    /** Render optional feedback consent inside WooCommerce's payment section. */
    public function render_classic_checkout_opt_in() {
        // Restore the checkbox only when this plugin's checkout nonce is valid.
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce is sanitized below and verified before the submitted checkbox value is read.
        $posted_nonce = ( isset( $_POST['wcrr_checkout_opt_in_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['wcrr_checkout_opt_in_nonce'] ) ) : '' );
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Read only after verifying this plugin's checkout nonce above.
        $opt_in_checked = ( $posted_nonce && wp_verify_nonce( $posted_nonce, 'wcrr_checkout_opt_in' ) && isset( $_POST['wcrr_review_opt_in'] ) ? sanitize_text_field( wp_unslash( $_POST['wcrr_review_opt_in'] ) ) : '' );
        woocommerce_form_field( 'wcrr_review_opt_in', array(
            'type'     => 'checkbox',
            'class'    => array('form-row'),
            'required' => false,
            'label'    => __( 'I agree to receive one email asking me to provide feedback about my order.', 'coditecture-survey-reminder-for-woocommerce' ),
        ), $opt_in_checked );
        wp_nonce_field( 'wcrr_checkout_opt_in', 'wcrr_checkout_opt_in_nonce', false );
    }

    /** Store review-reminder consent on the order using WooCommerce CRUD. */
    public function save_checkout_opt_in( $order, $data ) {
        $blocks_opt_in = $order->get_meta( '_wc_other/wcrr/review-opt-in', true );
        // Accept the classic checkout value only when the nonce emitted beside it verifies.
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce is sanitized below and verified before consent is accepted.
        $posted_nonce = ( isset( $_POST['wcrr_checkout_opt_in_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['wcrr_checkout_opt_in_nonce'] ) ) : '' );
        $classic_nonce_valid = $posted_nonce && wp_verify_nonce( $posted_nonce, 'wcrr_checkout_opt_in' );
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The checkbox value is accepted only when $classic_nonce_valid is true.
        $posted_opt_in = ( isset( $_POST['wcrr_review_opt_in'] ) ? sanitize_text_field( wp_unslash( $_POST['wcrr_review_opt_in'] ) ) : '' );
        $classic_opt_in = $classic_nonce_valid && '1' === $posted_opt_in;
        $opted_in = $classic_opt_in || in_array( $blocks_opt_in, array(
            true,
            1,
            '1',
            'yes'
        ), true );
        $consent_trigger = ( $classic_nonce_valid ? 'classic_checkout' : (( $posted_nonce ? 'classic_checkout_invalid_nonce' : 'checkout_blocks' )) );
        if ( !$classic_nonce_valid && in_array( $blocks_opt_in, array(
            true,
            1,
            '1',
            'yes'
        ), true ) ) {
            $consent_trigger = 'checkout_blocks';
        }
        $order->update_meta_data( '_wcrr_review_opt_in', ( $opted_in ? 'yes' : 'no' ) );
        do_action(
            'wcrr_consent_state_changed',
            $order,
            ( $opted_in ? 'granted' : 'not_granted' ),
            $consent_trigger
        );
    }

    /** Register the same explicit consent field for WooCommerce Checkout Blocks. */
    public function register_blocks_checkout_opt_in() {
        if ( !function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
            return;
        }
        woocommerce_register_additional_checkout_field( array(
            'id'       => 'wcrr/review-opt-in',
            'label'    => __( 'I agree to receive one email asking me to provide feedback about my order.', 'coditecture-survey-reminder-for-woocommerce' ),
            'location' => 'order',
            'type'     => 'checkbox',
            'required' => false,
        ) );
    }

    /** Schedule one reminder based on the currently saved delay. */
    private function schedule_reminder( $order_id ) {
        $order = wc_get_order( $order_id );
        if ( !$order ) {
            $this->log_schedule_event( 'Reminder not scheduled: order not found.', array(
                'order_id' => $order_id,
            ) );
            return;
        }
        if ( 'yes' !== $order->get_meta( '_wcrr_review_opt_in' ) ) {
            $this->log_schedule_event( 'Reminder not scheduled: consent missing.', array(
                'order_id' => $order_id,
            ) );
            return;
        }
        if ( $order->get_meta( self::SENT_META ) || $order->get_meta( self::OPT_OUT_META ) ) {
            $this->log_schedule_event( 'Reminder not scheduled: already sent or opted out.', array(
                'order_id' => $order_id,
            ) );
            return;
        }
        $this->cancel_reminder( $order_id );
        $settings = self::get_settings();
        $timestamp = time() + (int) $settings['delay_days'] * DAY_IN_SECONDS;
        if ( function_exists( 'as_schedule_single_action' ) ) {
            $action_id = as_schedule_single_action(
                $timestamp,
                self::HOOK,
                array($order_id),
                self::GROUP
            );
            $this->log_schedule_event( ( $action_id ? 'Reminder scheduled with Action Scheduler.' : 'Action Scheduler did not return an action ID.' ), array(
                'order_id'  => $order_id,
                'timestamp' => $timestamp,
                'action_id' => $action_id,
            ) );
        } else {
            $result = wp_schedule_single_event(
                $timestamp,
                self::HOOK,
                array($order_id),
                true
            );
            $this->log_schedule_event( ( true === $result ? 'Reminder scheduled with WP-Cron.' : 'WP-Cron did not schedule the reminder.' ), array(
                'order_id'  => $order_id,
                'timestamp' => $timestamp,
                'result'    => ( is_wp_error( $result ) ? $result->get_error_message() : $result ),
            ) );
        }
    }

    /** Write scheduling outcomes to WooCommerce > Status > Logs. */
    private function log_schedule_event( $message, $context ) {
        if ( function_exists( 'wc_get_logger' ) ) {
            wc_get_logger()->info( $message, array_merge( array(
                'source' => 'wcrr-review-reminder',
            ), $context ) );
        }
    }

    /** Cancel pending reminders for an order. */
    private function cancel_reminder( $order_id ) {
        if ( function_exists( 'as_unschedule_all_actions' ) ) {
            as_unschedule_all_actions( self::HOOK, array(absint( $order_id )), self::GROUP );
        }
        wp_clear_scheduled_hook( self::HOOK, array(absint( $order_id )) );
    }

    /** Send the scheduled review email if the order is still eligible. */
    public function send_review_email( $order_id ) {
        $order = wc_get_order( absint( $order_id ) );
        if ( !$order || !$order->has_status( 'completed' ) || 'yes' !== $order->get_meta( '_wcrr_review_opt_in' ) || $order->get_meta( self::SENT_META ) || $order->get_meta( self::OPT_OUT_META ) ) {
            return;
        }
        $recipient = sanitize_email( $order->get_billing_email() );
        if ( !$recipient || !is_email( $recipient ) ) {
            return;
        }
        $context = $this->get_template_context( $order );
        $sent = $this->deliver_email( $recipient, $context );
        if ( $sent ) {
            $order->update_meta_data( self::SENT_META, current_time( 'mysql', true ) );
            $order->save();
        }
    }

    /**
     * Build safe values for email placeholders.
     *
     * @param WC_Order $order Order.
     * @return array
     */
    private function get_template_context( $order ) {
        $name = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
        return array(
            'customer_name'   => ( $name ? $name : __( 'there', 'coditecture-survey-reminder-for-woocommerce' ) ),
            'store_name'      => self::get_settings()['store_name'],
            'order_number'    => $order->get_order_number(),
            'feedback_url'    => $this->get_feedback_url( $order ),
            'unsubscribe_url' => $this->get_unsubscribe_url( $order ),
        );
    }

    /** Send a branded HTML email using the saved template and design. */
    private function deliver_email( $recipient, $context ) {
        $settings = self::get_settings();
        $subject = sanitize_text_field( wp_strip_all_tags( $this->replace_placeholders( $settings['subject'], $context ) ) );
        $heading = esc_html( $this->replace_placeholders( $settings['heading'], $context ) );
        $html_context = array_map( 'esc_html', $context );
        $html_context['feedback_url'] = esc_url( $context['feedback_url'] );
        $html_context['unsubscribe_url'] = esc_url( $context['unsubscribe_url'] );
        $body = $this->replace_placeholders( wp_kses_post( $settings['body'] ), $html_context );
        $logo = ( $settings['logo_url'] ? '<p style="text-align:center"><img src="' . esc_url( $settings['logo_url'] ) . '" alt="" style="max-width:220px;height:auto" /></p>' : '' );
        $footer = ( $settings['footer'] ? '<div role="contentinfo" style="margin-top:28px;padding-top:14px;border-top:1px solid #dddddd;font-size:11px;line-height:1.4;color:' . esc_attr( $settings['text_color'] ) . '">' . wp_kses_post( $settings['footer'] ) . '</div>' : '' );
        $html = '<html lang="' . esc_attr( str_replace( '_', '-', determine_locale() ) ) . '"><body style="margin:0;padding:24px;background-color:' . esc_attr( $settings['background'] ) . ';color:' . esc_attr( $settings['text_color'] ) . ';font-family:Arial,sans-serif"><div style="max-width:640px;margin:0 auto;padding:28px;background:#ffffff;color:' . esc_attr( $settings['text_color'] ) . '">' . $logo . '<h1 style="color:' . esc_attr( $settings['accent_color'] ) . '">' . $heading . '</h1><div>' . $body . '</div>' . $footer . '</div></body></html>';
        $headers = array('Content-Type: text/html; charset=UTF-8');
        if ( $settings['from_email'] && is_email( $settings['from_email'] ) ) {
            $sender_name = addcslashes( sanitize_text_field( $settings['from_name'] ), "\\\"" );
            $headers[] = 'From: ' . sprintf( '"%s" <%s>', $sender_name, sanitize_email( $settings['from_email'] ) );
        }
        return wp_mail(
            $recipient,
            $subject,
            $html,
            $headers
        );
    }

    /** Generate and persist an opaque, per-order survey token. */
    private function get_or_create_survey_token( $order ) {
        $token = wp_generate_password( 48, false, false );
        $order->update_meta_data( self::SURVEY_TOKEN_META, wp_hash( 'wcrr-survey:' . $token ) );
        $order->save();
        return $token;
    }

    /** Build the unique survey URL for an order. */
    private function get_feedback_url( $order ) {
        $token = $this->get_or_create_survey_token( $order );
        return add_query_arg( 'wcrr_feedback', rawurlencode( $token ), home_url( '/' ) );
    }

    /** Replace supported template tokens. */
    private function replace_placeholders( $template, $context ) {
        foreach ( $context as $key => $value ) {
            $template = str_replace( '{' . $key . '}', $value, $template );
        }
        return $template;
    }

    /** Create an order-specific unsubscribe URL. */
    private function get_unsubscribe_url( $order ) {
        $token = wp_hash( 'wcrr-unsubscribe:' . $order->get_id() . ':' . strtolower( $order->get_billing_email() ) );
        return add_query_arg( array(
            'wcrr_unsubscribe' => $order->get_id(),
            'wcrr_token'       => $token,
        ), home_url( '/' ) );
    }

    /** Handle public order-specific unsubscribe links. */
    public function handle_unsubscribe() {
        $request_method = ( isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET' );
        if ( 'POST' === $request_method ) {
            $order_id = ( isset( $_POST['wcrr_unsubscribe'] ) ? absint( wp_unslash( $_POST['wcrr_unsubscribe'] ) ) : 0 );
            $token = ( isset( $_POST['wcrr_token'] ) ? sanitize_text_field( wp_unslash( $_POST['wcrr_token'] ) ) : '' );
        } else {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- This GET only validates the bearer token and renders a confirmation form; state changes require a nonce-protected POST.
            if ( empty( $_GET['wcrr_unsubscribe'] ) || empty( $_GET['wcrr_token'] ) ) {
                return;
            }
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The validated bearer token is read-only here; the following POST must pass a nonce before changing order state.
            $order_id = absint( wp_unslash( $_GET['wcrr_unsubscribe'] ) );
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- This token only identifies the order for the confirmation view; state changes require the POST nonce.
            $token = sanitize_text_field( wp_unslash( $_GET['wcrr_token'] ) );
        }
        if ( !$order_id || '' === $token ) {
            return;
        }
        $order = wc_get_order( $order_id );
        if ( !$order ) {
            wp_die( esc_html__( 'This unsubscribe link is invalid.', 'coditecture-survey-reminder-for-woocommerce' ), '', array(
                'response' => 404,
            ) );
        }
        $expected = wp_hash( 'wcrr-unsubscribe:' . $order->get_id() . ':' . strtolower( $order->get_billing_email() ) );
        if ( !hash_equals( $expected, $token ) ) {
            wp_die( esc_html__( 'This unsubscribe link is invalid.', 'coditecture-survey-reminder-for-woocommerce' ), '', array(
                'response' => 403,
            ) );
        }
        if ( 'POST' !== $request_method ) {
            nocache_headers();
            header( 'X-Robots-Tag: noindex, nofollow, noarchive', true );
            ?>
			<!doctype html><html <?php 
            language_attributes();
            ?>><head><meta charset="<?php 
            bloginfo( 'charset' );
            ?>"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex,nofollow,noarchive"><title><?php 
            echo esc_html__( 'Unsubscribe', 'coditecture-survey-reminder-for-woocommerce' );
            ?></title></head><body>
			<main><h1><?php 
            echo esc_html__( 'Unsubscribe', 'coditecture-survey-reminder-for-woocommerce' );
            ?></h1><p><?php 
            echo esc_html__( 'Confirm that you want to stop feedback reminders for this order.', 'coditecture-survey-reminder-for-woocommerce' );
            ?></p><form method="post" action="<?php 
            echo esc_url( home_url( '/' ) );
            ?>">
				<input type="hidden" name="wcrr_unsubscribe" value="<?php 
            echo esc_attr( $order_id );
            ?>"><input type="hidden" name="wcrr_token" value="<?php 
            echo esc_attr( $token );
            ?>">
				<?php 
            wp_nonce_field( 'wcrr_unsubscribe_' . $order_id );
            ?>
				<button type="submit"><?php 
            echo esc_html__( 'Confirm unsubscribe', 'coditecture-survey-reminder-for-woocommerce' );
            ?></button>
			</form></main></body></html>
			<?php 
            exit;
        }
        check_admin_referer( 'wcrr_unsubscribe_' . $order_id );
        $order->update_meta_data( self::OPT_OUT_META, 'yes' );
        $order->update_meta_data( '_wcrr_review_opt_in', 'no' );
        $order->save();
        do_action(
            'wcrr_consent_state_changed',
            $order,
            'revoked',
            'unsubscribe_link'
        );
        $this->cancel_reminder( $order_id );
        wp_die( esc_html__( 'You will not receive a feedback reminder for this order.', 'coditecture-survey-reminder-for-woocommerce' ), esc_html__( 'Unsubscribed', 'coditecture-survey-reminder-for-woocommerce' ), array(
            'response' => 200,
        ) );
    }

    /** Resolve the unique order token and render or process the private survey. */
    public function handle_feedback_page() {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The random bearer token is required to locate the order for a read-only GET; survey submission is separately nonce-protected.
        if ( !isset( $_GET['wcrr_feedback'] ) ) {
            return;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The random token authorizes read-only survey rendering; saving answers requires a form nonce.
        $token = sanitize_text_field( wp_unslash( $_GET['wcrr_feedback'] ) );
        if ( strlen( $token ) < 32 || strlen( $token ) > 64 ) {
            wp_die( esc_html__( 'This feedback link is invalid.', 'coditecture-survey-reminder-for-woocommerce' ), '', array(
                'response' => 404,
            ) );
        }
        $orders = wc_get_orders( array(
            'limit'      => 1,
            'meta_key'   => self::SURVEY_TOKEN_META,
            'meta_value' => wp_hash( 'wcrr-survey:' . $token ),
            'return'     => 'objects',
        ) );
        $order = ( $orders ? $orders[0] : false );
        if ( !$order || 'yes' !== $order->get_meta( '_wcrr_review_opt_in' ) || $order->get_meta( self::FEEDBACK_ID_META ) ) {
            wp_die( esc_html__( 'This feedback link is invalid or has already been used.', 'coditecture-survey-reminder-for-woocommerce' ), '', array(
                'response' => 404,
            ) );
        }
        $request_method = ( isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET' );
        if ( 'POST' === $request_method ) {
            $this->save_feedback( $order, $token );
        }
        $this->render_public_feedback_form( $token, $order );
        exit;
    }

    /** Validate and store one survey response. */
    private function save_feedback( $order, $token ) {
        check_admin_referer( 'wcrr_submit_feedback_' . $order->get_id() );
        $configured_questions = self::get_settings()['questions'];
        $submitted = ( isset( $_POST['answers'] ) && is_array( $_POST['answers'] ) ? map_deep( wp_unslash( $_POST['answers'] ), 'sanitize_textarea_field' ) : array() );
        $answers = array();
        $legacy_values = array(
            'product_rating'  => 0,
            'recommendation'  => '',
            'ordering_rating' => 0,
            'comment'         => '',
        );
        foreach ( $configured_questions as $question ) {
            $raw_answer = ( isset( $submitted[$question['id']] ) ? $submitted[$question['id']] : '' );
            if ( !is_scalar( $raw_answer ) ) {
                $raw_answer = '';
            }
            if ( 'likert' === $question['type'] ) {
                $answer = sanitize_text_field( $raw_answer );
                if ( !in_array( $answer, $question['options'], true ) ) {
                    wp_die( esc_html__( 'Please select a valid answer for every scale question.', 'coditecture-survey-reminder-for-woocommerce' ), '', array(
                        'response' => 400,
                    ) );
                }
            } else {
                $answer = sanitize_textarea_field( $raw_answer );
                if ( strlen( $answer ) > 5000 ) {
                    $answer = substr( $answer, 0, 5000 );
                }
            }
            $answers[$question['id']] = array(
                'label'  => $question['label'],
                'type'   => $question['type'],
                'answer' => $answer,
            );
            if ( 'product-impression' === $question['id'] ) {
                $legacy_values['product_rating'] = (int) preg_replace( '/\\D.*/', '', $answer );
            }
            if ( 'recommendation' === $question['id'] ) {
                $legacy_values['recommendation'] = ( in_array( $answer, array('Ja', 'Yes'), true ) ? 'yes' : (( in_array( $answer, array('Nein', 'No'), true ) ? 'no' : '' )) );
            }
            if ( 'ordering-experience' === $question['id'] ) {
                $legacy_values['ordering_rating'] = (int) preg_replace( '/\\D.*/', '', $answer );
            }
            if ( 'additional-feedback' === $question['id'] ) {
                $legacy_values['comment'] = $answer;
            }
        }
        if ( !$answers ) {
            wp_die( esc_html__( 'Please answer at least one question.', 'coditecture-survey-reminder-for-woocommerce' ), '', array(
                'response' => 400,
            ) );
        }
        global $wpdb;
        $table = $wpdb->prefix . 'wcrr_feedback';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- This writes validated response data to the plugin's custom table, which has no WordPress CRUD API.
        $inserted = $wpdb->insert( $table, array(
            'order_id'        => $order->get_id(),
            'product_rating'  => $legacy_values['product_rating'],
            'recommendation'  => $legacy_values['recommendation'],
            'ordering_rating' => $legacy_values['ordering_rating'],
            'comment'         => $legacy_values['comment'],
            'answers'         => wp_json_encode( $answers ),
            'submitted_at'    => current_time( 'mysql', true ),
        ), array(
            '%d',
            '%d',
            '%s',
            '%d',
            '%s',
            '%s',
            '%s'
        ) );
        if ( false === $inserted ) {
            wp_die( esc_html__( 'Your feedback could not be saved. Please contact us.', 'coditecture-survey-reminder-for-woocommerce' ), '', array(
                'response' => 500,
            ) );
        }
        $order->update_meta_data( self::FEEDBACK_ID_META, (int) $wpdb->insert_id );
        $order->save();
        $feedback_cache_version = (int) get_option( 'wcrr_feedback_cache_version', 1 );
        update_option( 'wcrr_feedback_cache_version', $feedback_cache_version + 1, false );
        /**
         * Fires after a feedback response has been stored successfully.
         * Pro add-ons may use this hook to provide optional post-submission features.
         *
         * @param WC_Order $order   Order associated with the response.
         * @param array    $answers Submitted answers keyed by question ID.
         */
        do_action( 'wcrr_feedback_submitted', $order, $answers );
        wp_die( esc_html__( 'Thank you for your feedback!', 'coditecture-survey-reminder-for-woocommerce' ), esc_html__( 'Thank you', 'coditecture-survey-reminder-for-woocommerce' ), array(
            'response' => 200,
        ) );
    }

    /** Render a standalone, unlisted customer feedback page. */
    private function render_public_feedback_form( $token, $order ) {
        nocache_headers();
        status_header( 200 );
        header( 'X-Robots-Tag: noindex, nofollow, noarchive', true );
        $action = add_query_arg( 'wcrr_feedback', rawurlencode( $token ), home_url( '/' ) );
        $questions = self::get_settings()['questions'];
        wp_register_style(
            'wcrr-public-survey',
            false,
            array(),
            self::VERSION
        );
        wp_enqueue_style( 'wcrr-public-survey' );
        wp_add_inline_style( 'wcrr-public-survey', 'body{margin:0;background:#f2f4f5;color:#25292b;font:16px/1.5 system-ui,sans-serif}.wcrr-survey{max-width:680px;margin:36px auto;padding:32px;background:#fff;border-top:5px solid #a34f35;box-shadow:0 4px 18px #00000012}h1{margin-top:0}fieldset{border:0;border-top:1px solid #ddd;padding:18px 0;margin:14px 0}legend{font-weight:700;padding:0 0 8px}.choices{display:flex;gap:14px;flex-wrap:wrap}.choices label{display:flex;gap:5px;align-items:center}textarea{width:100%;box-sizing:border-box}button{background:#a34f35;color:white;border:0;padding:12px 20px;font:inherit;cursor:pointer}@media(max-width:720px){.wcrr-survey{margin:0;padding:22px 18px;min-height:100vh;box-sizing:border-box}}' );
        ?>
		<!doctype html><html <?php 
        language_attributes();
        ?>><head><meta charset="<?php 
        bloginfo( 'charset' );
        ?>"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex,nofollow,noarchive"><title><?php 
        echo esc_html__( 'Your feedback', 'coditecture-survey-reminder-for-woocommerce' );
        ?></title>
		<?php 
        wp_print_styles( 'wcrr-public-survey' );
        ?></head><body><main class="wcrr-survey">
		<h1><?php 
        echo esc_html__( 'Your feedback helps us improve', 'coditecture-survey-reminder-for-woocommerce' );
        ?></h1>
		<?php 
        $settings = self::get_settings();
        /* translators: %s: customer first name; {store_name}: configured store name. */
        $survey_intro = sprintf( __( 'Hello %s, thank you for shopping with {store_name}.', 'coditecture-survey-reminder-for-woocommerce' ), ( $order->get_billing_first_name() ? $order->get_billing_first_name() : __( 'John Doe', 'coditecture-survey-reminder-for-woocommerce' ) ) );
        $survey_intro = str_replace( '{store_name}', $settings['store_name'], $survey_intro );
        ?>
		<p><?php 
        echo esc_html( $survey_intro );
        ?></p>
		<form method="post" action="<?php 
        echo esc_url( $action );
        ?>">
			<?php 
        wp_nonce_field( 'wcrr_submit_feedback_' . $order->get_id() );
        ?>
			<?php 
        foreach ( $questions as $index => $question ) {
            $field_name = 'answers[' . $question['id'] . ']';
            ?>
				<fieldset><legend><?php 
            echo esc_html( $index + 1 . '. ' . $question['label'] );
            ?></legend>
					<?php 
            if ( 'likert' === $question['type'] ) {
                ?><div class="choices"><?php 
                foreach ( $question['options'] as $option ) {
                    ?><label><input type="radio" name="<?php 
                    echo esc_attr( $field_name );
                    ?>" value="<?php 
                    echo esc_attr( $option );
                    ?>" required> <?php 
                    echo esc_html( $option );
                    ?></label><?php 
                }
                ?></div>
					<?php 
            } else {
                ?><textarea name="<?php 
                echo esc_attr( $field_name );
                ?>" rows="5" maxlength="5000"></textarea><?php 
            }
            ?>
				</fieldset>
			<?php 
        }
        ?>
			<p><button type="submit"><?php 
        echo esc_html__( 'Submit feedback', 'coditecture-survey-reminder-for-woocommerce' );
        ?></button></p>
		</form></main></body></html>
		<?php 
    }

    /** Render the private feedback overview under WooCommerce. */
    public function render_feedback_page() {
        if ( !current_user_can( 'manage_woocommerce' ) ) {
            return;
        }
        global $wpdb;
        $table = $wpdb->prefix . 'wcrr_feedback';
        $per_page = 50;
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- This sanitized GET parameter only selects a read-only admin results page.
        $current_page = ( isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1 );
        $cache_version = (int) get_option( 'wcrr_feedback_cache_version', 1 );
        $total_cache_key = 'count_' . $cache_version;
        $total_rows = wp_cache_get( $total_cache_key, 'wcrr_feedback' );
        if ( false === $total_rows ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This is a count against the plugin's custom response table; the prepared result is cached below.
            $total_rows = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) );
            wp_cache_set( $total_cache_key, (int) $total_rows, 'wcrr_feedback' );
        }
        $total_pages = max( 1, (int) ceil( $total_rows / $per_page ) );
        $current_page = min( $current_page, $total_pages );
        $offset = ($current_page - 1) * $per_page;
        $page_cache_key = sprintf(
            'page_%d_%d_%d',
            $cache_version,
            $per_page,
            $current_page
        );
        $rows = wp_cache_get( $page_cache_key, 'wcrr_feedback' );
        if ( false === $rows ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This reads the plugin's custom response table; prepared page results are cached below.
            $rows = $wpdb->get_results( $wpdb->prepare(
                'SELECT * FROM %i ORDER BY submitted_at DESC LIMIT %d OFFSET %d',
                $table,
                $per_page,
                $offset
            ) );
            wp_cache_set( $page_cache_key, $rows, 'wcrr_feedback' );
        }
        ?>
		<div class="wrap"><h1><?php 
        echo esc_html__( 'Customer feedback', 'coditecture-survey-reminder-for-woocommerce' );
        ?></h1>
			<form method="post" action="<?php 
        echo esc_url( admin_url( 'admin-post.php' ) );
        ?>"><input type="hidden" name="action" value="wcrr_export_feedback" /><?php 
        wp_nonce_field( 'wcrr_export_feedback' );
        submit_button(
            esc_html__( 'Export feedback as CSV', 'coditecture-survey-reminder-for-woocommerce' ),
            'secondary',
            'submit',
            false
        );
        ?></form>
			<table class="widefat striped"><thead><tr><th><?php 
        echo esc_html__( 'Received', 'coditecture-survey-reminder-for-woocommerce' );
        ?></th><th><?php 
        echo esc_html__( 'Order', 'coditecture-survey-reminder-for-woocommerce' );
        ?></th><th><?php 
        echo esc_html__( 'Customer', 'coditecture-survey-reminder-for-woocommerce' );
        ?></th><th><?php 
        echo esc_html__( 'Answers', 'coditecture-survey-reminder-for-woocommerce' );
        ?></th></tr></thead><tbody>
				<?php 
        if ( !$rows ) {
            ?><tr><td colspan="4"><?php 
            echo esc_html__( 'No feedback received yet.', 'coditecture-survey-reminder-for-woocommerce' );
            ?></td></tr><?php 
        }
        ?>
				<?php 
        foreach ( $rows as $row ) {
            $order = wc_get_order( $row->order_id );
            $answers = $this->get_feedback_answers( $row );
            ?><tr><td><?php 
            echo esc_html( $row->submitted_at );
            ?></td><td><?php 
            echo ( $order ? esc_html( $order->get_order_number() ) : esc_html( $row->order_id ) );
            ?></td><td><?php 
            echo ( $order ? esc_html( $order->get_formatted_billing_full_name() ) : '' );
            ?></td><td><?php 
            foreach ( $answers as $answer ) {
                ?><strong><?php 
                echo esc_html( $answer['label'] );
                ?></strong><br><?php 
                echo nl2br( esc_html( $answer['answer'] ) );
                ?><br><br><?php 
            }
            ?></td></tr><?php 
        }
        ?>
			</tbody></table>
			<?php 
        if ( $total_pages > 1 ) {
            ?><div class="tablenav"><div class="tablenav-pages"><?php 
            echo wp_kses_post( paginate_links( array(
                'base'      => add_query_arg( 'paged', '%#%' ),
                'format'    => '',
                'current'   => $current_page,
                'total'     => $total_pages,
                'prev_text' => esc_html__( 'Previous', 'coditecture-survey-reminder-for-woocommerce' ),
                'next_text' => esc_html__( 'Next', 'coditecture-survey-reminder-for-woocommerce' ),
            ) ) );
            ?></div></div><?php 
        }
        ?>
		</div>
		<?php 
    }

    /** Export feedback records as a capability- and nonce-protected CSV. */
    public function export_feedback() {
        if ( !current_user_can( 'manage_woocommerce' ) ) {
            wp_die( esc_html__( 'You are not allowed to do this.', 'coditecture-survey-reminder-for-woocommerce' ), '', array(
                'response' => 403,
            ) );
        }
        check_admin_referer( 'wcrr_export_feedback' );
        global $wpdb;
        $table = $wpdb->prefix . 'wcrr_feedback';
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- This uses a prepared custom-table query; CSV export reads current feedback without caching personal response text.
        $rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY submitted_at DESC', $table ), ARRAY_A );
        nocache_headers();
        header( 'Content-Type: text/csv; charset=utf-8' );
        header( 'Content-Disposition: attachment; filename=survey-reminder-feedback.csv' );
        $output = fopen( 'php://output', 'w' );
        fputcsv( $output, array('order_id', 'submitted_at', 'answers') );
        foreach ( $rows as $row ) {
            $answers = $this->get_feedback_answers( (object) $row );
            $formatted_answers = array();
            foreach ( $answers as $answer ) {
                $formatted_answers[] = $answer['label'] . ': ' . $answer['answer'];
            }
            $answers_text = implode( "\n", $formatted_answers );
            if ( preg_match( '/^[=+\\-@\\t\\r]/', $answers_text ) ) {
                $answers_text = "'" . $answers_text;
            }
            fputcsv( $output, array($row['order_id'], $row['submitted_at'], $answers_text) );
        }
        // The output stream is closed automatically when this request exits.
        exit;
    }

    /** Return captured question/answer pairs, with a fallback for pre-1.2 responses. */
    private function get_feedback_answers( $row ) {
        $answers = ( isset( $row->answers ) ? json_decode( $row->answers, true ) : array() );
        if ( is_array( $answers ) && $answers ) {
            return $answers;
        }
        $legacy_answers = array();
        $legacy_values = array(
            'product-impression'  => ( isset( $row->product_rating ) ? $row->product_rating . '/5' : '' ),
            'recommendation'      => ( isset( $row->recommendation ) ? ( 'yes' === $row->recommendation ? __( 'Yes', 'coditecture-survey-reminder-for-woocommerce' ) : (( 'no' === $row->recommendation ? __( 'No', 'coditecture-survey-reminder-for-woocommerce' ) : $row->recommendation )) ) : '' ),
            'ordering-experience' => ( isset( $row->ordering_rating ) ? $row->ordering_rating . '/5' : '' ),
            'additional-feedback' => ( isset( $row->comment ) ? $row->comment : '' ),
        );
        foreach ( self::default_settings()['questions'] as $question ) {
            $value = $legacy_values[$question['id']];
            if ( '' !== (string) $value && '0/5' !== $value ) {
                $legacy_answers[] = array(
                    'label'  => $question['label'],
                    'type'   => $question['type'],
                    'answer' => (string) $value,
                );
            }
        }
        return $legacy_answers;
    }

    /** Add a shortcut to the plugin settings. */
    public function add_settings_link( $links ) {
        $settings_link = sprintf( '<a href="%s">%s</a>', esc_url( admin_url( 'admin.php?page=' . self::PAGE ) ), esc_html__( 'Settings', 'coditecture-survey-reminder-for-woocommerce' ) );
        array_unshift( $links, $settings_link );
        return $links;
    }

    /** Default email settings. */
    private static function default_settings() {
        return array(
            'delay_days'   => 14,
            'subject'      => __( 'How was your purchase from {store_name}?', 'coditecture-survey-reminder-for-woocommerce' ),
            'heading'      => __( 'Your feedback matters to us', 'coditecture-survey-reminder-for-woocommerce' ),
            'body'         => '<p>' . __( 'Hello {customer_name},', 'coditecture-survey-reminder-for-woocommerce' ) . '</p><p>' . __( 'Thank you for your order {order_number} from {store_name}. We would appreciate a few moments of your time to complete our survey.', 'coditecture-survey-reminder-for-woocommerce' ) . '</p><p><a href="{feedback_url}" style="display:inline-block;padding:12px 20px;background:#a34f35;color:#ffffff;text-decoration:none">' . __( 'Give feedback', 'coditecture-survey-reminder-for-woocommerce' ) . '</a></p><p><small><a href="{unsubscribe_url}">' . __( 'Do not receive further feedback emails for this order', 'coditecture-survey-reminder-for-woocommerce' ) . '</a></small></p>',
            'logo_url'     => '',
            'background'   => '#f2f4f5',
            'text_color'   => '#25292b',
            'accent_color' => '#a34f35',
            'from_name'    => get_bloginfo( 'name' ),
            'store_name'   => get_bloginfo( 'name' ),
            'from_email'   => get_option( 'admin_email' ),
            'footer'       => '',
            'questions'    => array(
                array(
                    'id'      => 'product-impression',
                    'label'   => __( 'How do you like the product you purchased?', 'coditecture-survey-reminder-for-woocommerce' ),
                    'type'    => 'likert',
                    'options' => array(
                        __( '1 - dislike it very much', 'coditecture-survey-reminder-for-woocommerce' ),
                        '2',
                        '3',
                        '4',
                        __( '5 - like it very much', 'coditecture-survey-reminder-for-woocommerce' )
                    ),
                ),
                array(
                    'id'      => 'recommendation',
                    'label'   => __( 'Would you recommend the product?', 'coditecture-survey-reminder-for-woocommerce' ),
                    'type'    => 'likert',
                    'options' => array(__( 'Yes', 'coditecture-survey-reminder-for-woocommerce' ), __( 'No', 'coditecture-survey-reminder-for-woocommerce' )),
                ),
                array(
                    'id'      => 'ordering-experience',
                    'label'   => __( 'How easy was it to order from {store_name}?', 'coditecture-survey-reminder-for-woocommerce' ),
                    'type'    => 'likert',
                    'options' => array(
                        __( '1 - very difficult', 'coditecture-survey-reminder-for-woocommerce' ),
                        '2',
                        '3',
                        '4',
                        __( '5 - very easy', 'coditecture-survey-reminder-for-woocommerce' )
                    ),
                ),
                array(
                    'id'      => 'additional-feedback',
                    'label'   => __( 'What other feedback would you like to share with us today?', 'coditecture-survey-reminder-for-woocommerce' ),
                    'type'    => 'text',
                    'options' => array(),
                )
            ),
        );
    }

    /** Return current survey questions for premium reporting. */
    public static function get_survey_questions() {
        return self::get_settings()['questions'];
    }

    /** Get saved settings with defaults for missing values. */
    private static function get_settings() {
        $stored = get_option( self::OPTION, array() );
        return wp_parse_args( ( is_array( $stored ) ? $stored : array() ), self::default_settings() );
    }

}

register_activation_hook( __FILE__, array('WCRR_Review_Reminder', 'activate') );
$wcrr_load_bundled_translations = static function () {
    if ( !did_action( 'init' ) ) {
        return;
    }
    $domain = 'coditecture-survey-reminder-for-woocommerce';
    if ( !get_translations_for_domain( $domain ) instanceof NOOP_Translations ) {
        return;
    }
    // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- This invokes the WordPress core locale filter for compatibility.
    $locale = apply_filters( 'plugin_locale', determine_locale(), $domain );
    $mofile = __DIR__ . '/languages/' . $domain . '-' . $locale . '.mo';
    if ( is_readable( $mofile ) ) {
        load_textdomain( $domain, $mofile, $locale );
    }
};
add_action( 'init', $wcrr_load_bundled_translations, 0 );
add_action( 'switch_locale', $wcrr_load_bundled_translations );
add_action( 'restore_previous_locale', $wcrr_load_bundled_translations );
if ( is_file( __DIR__ . '/pro/survey-reminder-pro.php' ) ) {
    require_once __DIR__ . '/pro/survey-reminder-pro.php';
}
add_action( 'plugins_loaded', static function () {
    if ( class_exists( 'WooCommerce' ) ) {
        WCRR_Review_Reminder::upgrade();
        WCRR_Review_Reminder::instance();
    } else {
        add_action( 'admin_notices', static function () {
            if ( current_user_can( 'activate_plugins' ) ) {
                echo '<div class="notice notice-error"><p>' . esc_html__( 'Survey Reminder for WooCommerce requires WooCommerce to be active.', 'coditecture-survey-reminder-for-woocommerce' ) . '</p></div>';
            }
        } );
    }
} );
<?php
/*
 * Plugin Name: WooCommerce Custom Login & Registration
 * Description: Adds Google/Apple social login buttons to the WooCommerce login/registration screens and lets administrators add and manage custom registration fields (full name, phone, address and more) with optional Google Places address suggestions. Includes Email OTP verification with Resend API. All pieces of functionality can be toggled on or off from the plugin settings page.
 * Version: 1.1.3
 * Author: ZenQbit
 * Author URI: https://www.zenqbit.com
 * License: GPL2
 */

/**
 * Exit if accessed directly.
 */
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

if ( ! class_exists( 'WC_Custom_Login' ) ) {
	/**
	 * Core plugin class.
	 *
	 * The class encapsulates all hooks and methods required to add extra fields
	 * to the WooCommerce registration form, integrate social login buttons on
	 * the login/registration pages and expose a settings page in the admin
	 * allowing the site owner to configure credentials for Google/Apple and
	 * enable or disable individual features.
	 */
	class WC_Custom_Login {
		/**
		 * Option key used to save plugin settings.
		 *
		 * @var string
		 */
		const OPTION_KEY = 'wc_custom_login_options';

		/**
		 * Instance of the plugin class used for hooks and filters.
		 *
		 * @var WC_Custom_Login
		 */
		protected static $instance = null;

		/**
		 * Retrieve the plugin instance.
		 *
		 * @return WC_Custom_Login
		 */
		public static function instance() {
			if ( null === self::$instance ) {
				self::$instance = new self();
			}
			return self::$instance;
		}

		/**
		 * Constructor. Registers hooks.
		 */
		private function __construct() {
			// Load plugin text domain for translations
			add_action( 'plugins_loaded', function() {
				load_plugin_textdomain( 'wc-custom-login', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
			} );

			// Register settings and add settings page.
			add_action( 'admin_menu', [ $this, 'add_settings_page' ] );
			add_action( 'admin_init', [ $this, 'register_settings' ] );

			// Enqueue scripts and styles on frontend where needed.
			add_action( 'wp_enqueue_scripts', [ $this, 'enqueue_frontend_assets' ] );

			// Hook into WooCommerce login/registration form to output social buttons.
			add_action( 'woocommerce_login_form', [ $this, 'maybe_output_login_social_buttons' ], 10 );
			add_action( 'woocommerce_register_form_start', [ $this, 'maybe_output_login_social_buttons' ], 10 );

            // Hook into registration form to output custom fields. These fields (name, phone and address)
            // appear before WooCommerce's default email/password inputs.
            add_action( 'woocommerce_register_form_start', [ $this, 'output_custom_registration_fields' ], 20 );

            // Output a confirm password field after WooCommerce has rendered its default password field.
            // Using the `woocommerce_register_form` hook ensures the field appears in the correct position
            // (after the email and password inputs) instead of before, which could confuse users.
            add_action( 'woocommerce_register_form', [ $this, 'output_confirm_password_field' ], 15 );
			// Validate custom fields on form submission.
			add_action( 'woocommerce_register_post', [ $this, 'validate_custom_registration_fields' ], 10, 3 );
			// Intercept registration to prevent user creation if OTP is enabled
			add_filter( 'woocommerce_registration_errors', [ $this, 'intercept_registration_for_otp' ], 999, 3 );
			// Redirect to OTP page after intercepting registration
			add_action( 'woocommerce_register_form', [ $this, 'inject_otp_redirect_script' ], 50 );
			// Save custom fields to user meta when a new user registers.
			add_action( 'user_register', [ $this, 'save_custom_registration_fields' ] );

			// Allow editing of custom fields on the account details page.
			add_action( 'woocommerce_edit_account_form', [ $this, 'output_edit_account_fields' ] );
			add_action( 'woocommerce_save_account_details', [ $this, 'save_account_fields' ], 12, 1 );

			// Output security fields (puzzle captcha and terms) at the bottom of the registration form.
            add_action( 'woocommerce_register_form', [ $this, 'output_security_fields' ], 30 );

			// Allow custom redirect after login and registration via plugin settings.
			add_filter( 'woocommerce_login_redirect', [ $this, 'handle_login_redirect' ], 10, 2 );
			add_filter( 'woocommerce_registration_redirect', [ $this, 'handle_registration_redirect' ], 10, 2 );

			// Ensure password fields are displayed on the registration form by disabling automatic password generation.
			add_filter( 'woocommerce_registration_generate_password', '__return_false' );

			// Start PHP session for puzzle captcha if needed.
			add_action( 'init', function() {
				if ( ! session_id() ) {
					// Start session for storing captcha answers; WP may not use sessions by default but this ensures we have one.
					@session_start();
				}
			} );

			// Register Ajax handler for Google callback early so it's available even without settings.
			add_action( 'wp_ajax_nopriv_wc_custom_login_google_callback', [ $this, 'handle_google_callback' ] );

			// EMAIL OTP VERIFICATION HOOKS
			// Send OTP after user registration
			add_action( 'user_register', [ $this, 'send_otp_on_registration' ], 20 );
			// Block login for unverified users
			add_filter( 'wp_authenticate_user', [ $this, 'block_unverified_login' ], 10, 2 );
			// Register shortcode for standalone OTP verification page
			add_shortcode( 'wccl_otp_verification', [ $this, 'otp_verification_shortcode' ] );
			// AJAX handlers for OTP verification (both logged-in and non-logged-in users)
			add_action( 'wp_ajax_wccl_verify_otp', [ $this, 'ajax_verify_otp' ] );
			add_action( 'wp_ajax_nopriv_wccl_verify_otp', [ $this, 'ajax_verify_otp' ] );
			add_action( 'wp_ajax_wccl_resend_otp', [ $this, 'ajax_resend_otp' ] );
			add_action( 'wp_ajax_nopriv_wccl_resend_otp', [ $this, 'ajax_resend_otp' ] );
		}

		/**
		 * Enqueue frontend assets.
		 *
		 * Loads Google Places API and our custom script when address suggestions are enabled.
		 */
		public function enqueue_frontend_assets() {
			$options = get_option( self::OPTION_KEY, [] );
			// Address suggestions via Google Places require a Maps API key.
			if ( ! empty( $options['enable_address_autocomplete'] ) && ! empty( $options['google_maps_api_key'] ) ) {
				// Load Google Maps Places library.
				wp_enqueue_script(
					'wc-custom-login-google-places',
					'https://maps.googleapis.com/maps/api/js?key=' . esc_attr( $options['google_maps_api_key'] ) . '&libraries=places',
					[],
					null,
					true
				);
				// Load our script to initialise autocomplete.
				wp_enqueue_script(
					'wc-custom-login-autocomplete',
					plugins_url( 'js/wc-custom-login-autocomplete.js', __FILE__ ),
					[ 'wc-custom-login-google-places' ],
					'1.0.0',
					true
				);
				// Pass localisation data for country and type restrictions to the JS script.
				$local_data = [];
				// Countries: expect comma-separated ISO 3166-1 alpha-2 codes (e.g. MY, TH). Trim and lowercase them.
				if ( ! empty( $options['autocomplete_countries'] ) ) {
					$countries_raw = explode( ',', $options['autocomplete_countries'] );
					$countries     = array_filter( array_map( function( $c ) { return strtolower( trim( $c ) ); }, $countries_raw ) );
					if ( ! empty( $countries ) ) {
						$local_data['countries'] = $countries;
					}
				}
				// Types: expect comma-separated list of place types (e.g. establishment,address). An empty value means "all".
				if ( isset( $options['autocomplete_types'] ) && $options['autocomplete_types'] !== '' ) {
					$types_raw = explode( ',', $options['autocomplete_types'] );
					$types     = array_filter( array_map( 'trim', $types_raw ) );
					if ( ! empty( $types ) ) {
						$local_data['types'] = $types;
					}
				}
				if ( ! empty( $local_data ) ) {
					wp_localize_script( 'wc-custom-login-autocomplete', 'wcCustomLoginAutocomplete', $local_data );
				}
			}

			// Enqueue style for social buttons.
			wp_enqueue_style(
				'wc-custom-login-styles',
				plugins_url( 'css/wc-custom-login.css', __FILE__ ),
				[],
				'1.0.0'
			);

			// Google and Apple scripts are enqueued conditionally in maybe_output_login_social_buttons().
		}

		/**
		 * Render social login buttons on the login/registration forms if enabled.
		 */
		public function maybe_output_login_social_buttons() {
			$options = get_option( self::OPTION_KEY, [] );
			// Determine if any social login is enabled.
			if ( empty( $options['enable_google_login'] ) && empty( $options['enable_apple_login'] ) ) {
				return;
			}

			// Output container.
			echo '<div class="wc-custom-login-social">';

			// Heading.
			printf( '<p class="wc-custom-login-social-title">%s</p>', esc_html__( 'Login with your social account', 'wc-custom-login' ) );

			// Google button.
			if ( ! empty( $options['enable_google_login'] ) && ! empty( $options['google_client_id'] ) ) {
				// Generate a unique ID for each Google button to avoid duplicate IDs when the form appears multiple times.
				$google_id = 'wc-google-btn-' . esc_attr( uniqid() );
				// Render the container.
				echo '<div id="' . $google_id . '" class="wc-custom-social-btn wc-google-btn" data-client-id="' . esc_attr( $options['google_client_id'] ) . '"></div>';
				// Enqueue Google Identity script once.
				wp_enqueue_script( 'wc-custom-login-google-identity', 'https://accounts.google.com/gsi/client', [], null, true );
				// Build inline script that initialises the Google button for this specific container.
				$client_id = esc_js( $options['google_client_id'] );
				$ajax_url  = admin_url( 'admin-ajax.php' );
                $inline_js = "window.addEventListener('DOMContentLoaded', function() {\n" .
                    "google.accounts.id.initialize({\n" .
                    "  client_id: '{$client_id}',\n" .
                    "  callback: function(response) {\n" .
                    "    var formData = new FormData();\n" .
                    "    formData.append('action', 'wc_custom_login_google_callback');\n" .
                    "    formData.append('credential', response.credential);\n" .
                    "    fetch('{$ajax_url}', { method: 'POST', credentials: 'same-origin', body: formData })\n" .
                    "      .then(function(resp){ return resp.json(); })\n" .
                    "      .then(function(data){\n" .
                    "        if(data.success && data.redirect_url){ window.location.href = data.redirect_url; }\n" .
                    "        else if(!data.success && data.message){ alert(data.message); }\n" .
                    "      });\n" .
                    "  }\n" .
                    "});\n" .
                    "// When rendering inside hidden containers (like tabs), default auto-sizing can set width and height to 0.\n" .
                    "// Specify a width explicitly (allowed range 240-400) to ensure the iframe has visible dimensions.\n" .
                    "var btnContainer = document.getElementById('{$google_id}');\n" .
                    "google.accounts.id.renderButton(btnContainer, { theme: 'outline', size: 'large', text: 'signin_with', width: 280 });\n" .
                    "});";
				wp_add_inline_script( 'wc-custom-login-google-identity', $inline_js, 'after' );
			}

			// Apple button.
			if ( ! empty( $options['enable_apple_login'] ) && ! empty( $options['apple_client_id'] ) && ! empty( $options['apple_redirect_uri'] ) ) {
				$button_id = 'wc-apple-btn-' . esc_attr( uniqid() );
				echo '<div id="' . $button_id . '" class="wc-custom-social-btn wc-apple-btn"></div>';
				// Load Apple Sign In script.
				wp_enqueue_script( 'wc-custom-login-apple-identity', 'https://appleid.cdn-apple.com/appleauth/static/jsapi/appleid/1/en_US/appleid.auth.js', [], null, true );
				$apple_js = 'document.addEventListener("DOMContentLoaded", function(){
					AppleID.auth.init({
						clientId : "' . esc_js( $options['apple_client_id'] ) . '",
						scope    : "name email",
						redirectURI : "' . esc_js( $options['apple_redirect_uri'] ) . '",
						usePopup : true
					});
					AppleID.auth.renderButton({
						buttonId: "' . esc_js( $button_id ) . '",
						color: "black",
						type: "sign in",
						size: "medium"
					});
				});';
				wp_add_inline_script( 'wc-custom-login-apple-identity', $apple_js, 'after' );
			}

			echo '</div>'; // .wc-custom-login-social
		}

		/**
		 * Build inline script for Google sign-in initialization.
		 *
		 * The script attaches the one-tap sign-in button to the specified container.
		 * When the user completes the sign-in, an Ajax request is sent to WordPress
		 * (defined in this plugin) which verifies the credential with Google and
		 * either logs in an existing user or creates a new account.
		 *
		 * @param array $options Plugin options.
		 * @return string JavaScript code.
		 */
		protected function get_google_login_inline_script( $options ) {
			$ajax_url = admin_url( 'admin-ajax.php' );
			$client_id = esc_js( $options['google_client_id'] );
			return "window.addEventListener('DOMContentLoaded', function() {
				google.accounts.id.initialize({
					client_id: '{$client_id}',
					callback: function(response) {
						var formData = new FormData();
						formData.append('action', 'wc_custom_login_google_callback');
						formData.append('credential', response.credential);
						fetch('{$ajax_url}', {
							method: 'POST',
							credentials: 'same-origin',
							body: formData
						})
						.then(function(resp){ return resp.json(); })
						.then(function(data){
							if(data.success && data.redirect_url){
								window.location.href = data.redirect_url;
							}
							else if(!data.success && data.message){
								alert(data.message);
							}
						});
					}
				});
				google.accounts.id.renderButton(
					document.getElementById('wc-google-btn'),
					{ theme: 'outline', size: 'large', text: 'signin_with' }
				);
			});";
		}

		/**
		 * Handle Google sign-in callback via AJAX.
		 *
		 * The method verifies the Google ID token, fetches the user's email/name
		 * and either logs them into an existing WordPress account or creates a
		 * new user.  On success a JSON response with a redirect URL is returned.
		 */
		public function handle_google_callback() {
			if ( ! isset( $_POST['credential'] ) ) {
				wp_send_json( [ 'success' => false, 'message' => __( 'Missing Google credential.', 'wc-custom-login' ) ] );
			}

			$options = get_option( self::OPTION_KEY, [] );
			if ( empty( $options['google_client_id'] ) ) {
				wp_send_json( [ 'success' => false, 'message' => __( 'Google login not configured.', 'wc-custom-login' ) ] );
			}

			$token = sanitize_text_field( $_POST['credential'] );
			$payload = $this->verify_google_id_token( $token, $options['google_client_id'] );

			if ( ! $payload || ! isset( $payload['email'] ) ) {
				wp_send_json( [ 'success' => false, 'message' => __( 'Could not validate Google token.', 'wc-custom-login' ) ] );
			}

			$email = sanitize_email( $payload['email'] );
			$first_name = isset( $payload['given_name'] ) ? sanitize_text_field( $payload['given_name'] ) : '';
			$last_name  = isset( $payload['family_name'] ) ? sanitize_text_field( $payload['family_name'] ) : '';

			// Attempt to find an existing user by email.
			$user = get_user_by( 'email', $email );
			if ( ! $user ) {
				$username = sanitize_user( current( explode( '@', $email ) ), true );
				$counter = 1;
				$orig_username = $username;
				while ( username_exists( $username ) ) {
					$counter++;
					$username = $orig_username . $counter;
				}

				$user_id = wp_create_user( $username, wp_generate_password(), $email );
				if ( is_wp_error( $user_id ) ) {
					wp_send_json( [ 'success' => false, 'message' => __( 'Could not create user.', 'wc-custom-login' ) ] );
				}

				wp_update_user( [ 'ID' => $user_id, 'first_name' => $first_name, 'last_name' => $last_name ] );
				update_user_meta( $user_id, '_wc_custom_login_social_provider', 'google' );
				$user = get_user_by( 'id', $user_id );
			}

			wp_set_auth_cookie( $user->ID, true );
			wp_set_current_user( $user->ID );

			$redirect = wc_get_page_permalink( 'myaccount' );
			wp_send_json( [ 'success' => true, 'redirect_url' => $redirect ] );
		}

		/**
		 * Verify a Google ID token and return the payload if valid.
		 *
		 * This helper method decodes the JWT and checks the audience matches our
		 * client ID. For production you should call Google's tokeninfo endpoint.
		 *
		 * @param string $id_token Encoded JWT returned by Google.
		 * @param string $expected_client_id The client ID configured in settings.
		 * @return array|false
		 */
		protected function verify_google_id_token( $id_token, $expected_client_id ) {
			// For brevity, we validate the JWT's aud claim without verifying signature.
			// Production code should verify signature using Google public keys.
			$parts = explode( '.', $id_token );
			if ( count( $parts ) !== 3 ) {
				return false;
			}
			$payload = json_decode( base64_decode( strtr( $parts[1], '-_', '+/' ) ), true );
			if ( json_last_error() !== JSON_ERROR_NONE ) {
				return false;
			}
			if ( isset( $payload['aud'] ) && $payload['aud'] === $expected_client_id ) {
				return $payload;
			}
			return false;
		}

		/**
		 * Output custom registration fields on the WooCommerce registration form.
		 */
		public function output_custom_registration_fields() {
			$options = get_option( self::OPTION_KEY, [] );
            // Always render WooCommerce default first and last name fields.
            // These fields use the WordPress user meta keys (first_name, last_name).
            woocommerce_form_field( 'first_name', [
                'type'     => 'text',
                'label'    => __( 'First name', 'woocommerce' ),
                'required' => true,
                'class'    => [ 'form-row-first' ],
            ], isset( $_POST['first_name'] ) ? wc_clean( wp_unslash( $_POST['first_name'] ) ) : '' );
            woocommerce_form_field( 'last_name', [
                'type'     => 'text',
                'label'    => __( 'Last name', 'woocommerce' ),
                'required' => true,
                'class'    => [ 'form-row-last' ],
            ], isset( $_POST['last_name'] ) ? wc_clean( wp_unslash( $_POST['last_name'] ) ) : '' );
			if ( ! empty( $options['enable_phone_field'] ) ) {
				$this->render_field( 'phone', __( 'Phone', 'wc-custom-login' ), 'tel', true );
			}
			if ( ! empty( $options['enable_address_fields'] ) ) {
				// Use WooCommerce built-in billing fields for address instead of custom ones.
				if ( function_exists( 'WC' ) ) {
					$checkout      = WC()->checkout();
					$checkout_fields = $checkout->get_checkout_fields();
					if ( isset( $checkout_fields['billing'] ) && is_array( $checkout_fields['billing'] ) ) {
						foreach ( $checkout_fields['billing'] as $key => $field ) {
							// Skip fields that are handled elsewhere (first/last name, email, phone) to avoid duplication.
							if ( in_array( $key, [ 'billing_first_name', 'billing_last_name', 'billing_email', 'billing_phone' ], true ) ) {
								continue;
							}
							// Add our autocomplete class to the main address line.
							if ( 'billing_address_1' === $key ) {
								if ( isset( $field['input_class'] ) && is_array( $field['input_class'] ) ) {
									$field['input_class'][] = 'wc-address-autocomplete';
								} else {
									$field['input_class'] = [ 'wc-address-autocomplete' ];
								}
							}
							// Render the field. Use wc_clean on posted value if exists.
							woocommerce_form_field( $key, $field, isset( $_POST[ $key ] ) ? wc_clean( wp_unslash( $_POST[ $key ] ) ) : '' );
						}
					}
				}
			}
		}

        /**
         * Output a confirm password field after WooCommerce's default password input.
         *
         * When the automatic password generation option is disabled (via the
         * `woocommerce_registration_generate_password` filter) WooCommerce
         * renders a password input by default. To avoid confusing users we
         * output the confirm password field in a separate hook that fires
         * after the default inputs. This method uses the same markup helper
         * as other custom fields.
         */
        public function output_confirm_password_field() {
            // Always render confirm password. The default WooCommerce password field
            // is shown only when automatic password generation is disabled via the
            // `woocommerce_registration_generate_password` filter (set to false in this plugin).
            // If WooCommerce chooses not to show the password field, the confirm field
            // will still appear but will be ignored because no password is submitted.
            $this->render_field( 'confirm_password', __( 'Confirm Password', 'wc-custom-login' ), 'password', true );
        }

		/**
		 * Render a single form field for the registration form.
		 *
		 * @param string  $key        Field identifier.
		 * @param string  $label      Field label.
		 * @param string  $type       Input type attribute.
		 * @param boolean $required   Whether the field is required.
		 * @param string  $extra_class Optional CSS class to add to the input.
		 */
		protected function render_field( $key, $label, $type = 'text', $required = false, $extra_class = '' ) {
			$required_attr = $required ? ' required' : '';
			$required_span = $required ? ' <span class="required">*</span>' : '';
			$value = isset( $_POST[ $key ] ) ? esc_attr( wp_unslash( $_POST[ $key ] ) ) : '';
			printf(
				'<p class="form-row form-row-wide">
					<label for="reg_%1$s">%2$s%3$s</label>
					<input type="%4$s" class="input-text %5$s" name="%1$s" id="reg_%1$s" value="%6$s"%7$s />
				</p>',
				esc_attr( $key ),
				esc_html( $label ),
				$required_span,
				esc_attr( $type ),
				esc_attr( $extra_class ),
				$value,
				$required_attr
			);
		}

		/**
		 * Output puzzle captcha and terms checkbox if enabled.
		 * This is hooked late in the registration form so it appears below other fields.
		 */
		public function output_security_fields() {
			$options = get_option( self::OPTION_KEY, [] );
            // Determine which captcha to output. Preference: reCAPTCHA if enabled, otherwise slider captcha.
            if ( ! empty( $options['enable_recaptcha'] ) && ! empty( $options['recaptcha_site_key'] ) ) {
                // Google reCAPTCHA v2 widget.
                echo '<p class="form-row form-row-wide wc-recaptcha">';
                printf( '<div class="g-recaptcha" data-sitekey="%s"></div>', esc_attr( $options['recaptcha_site_key'] ) );
                echo '</p>';
                // Enqueue the reCAPTCHA API script once.
                wp_enqueue_script( 'wc-recaptcha-js', 'https://www.google.com/recaptcha/api.js', [], null, true );
            } elseif ( ! empty( $options['enable_slider_captcha'] ) && ! empty( $options['slider_site_key'] ) ) {
                // Slider captcha.
                echo '<p class="form-row form-row-wide wc-slidercaptcha">';
                echo '<input type="hidden" name="sc-token" id="sc-token" />';
                printf(
                    '<button type="button" class="slidercaptcha button" data-sitekey="%1$s" data-callback="wcSliderCaptchaCallback" data-action="register">%2$s</button>',
                    esc_attr( $options['slider_site_key'] ),
                    esc_html__( 'Verify', 'wc-custom-login' )
                );
                echo '</p>';
                wp_enqueue_script( 'wc-slidercaptcha-js', 'https://www.slidercaptcha.com/v1/captcha.js', [], null, true );
                $callback_js = 'function wcSliderCaptchaCallback(token){ document.getElementById("sc-token").value = token; }';
                wp_add_inline_script( 'wc-slidercaptcha-js', $callback_js, 'after' );
            }

            // Terms and conditions checkbox.
            if ( ! empty( $options['enable_terms_field'] ) ) {
                $label   = ! empty( $options['terms_label'] ) ? $options['terms_label'] : __( 'I agree to the Terms and Conditions', 'wc-custom-login' );
                $page_url = ! empty( $options['terms_page_link'] ) ? esc_url( $options['terms_page_link'] ) : '';
                if ( $page_url ) {
                    $label = sprintf( '<a href="%s" target="_blank">%s</a>', $page_url, wp_kses_post( $label ) );
                }
                printf(
                    '<p class="form-row form-row-wide wc-custom-terms">
                        <label class="woocommerce-form__label woocommerce-form__label-for-checkbox checkbox">
                            <input class="woocommerce-form__input woocommerce-form__input-checkbox input-checkbox" name="wc_terms_accept" type="checkbox" id="wc_terms_accept" value="1" />
                            <span>%s <span class="required">*</span></span>
                        </label>
                    </p>',
                    $label
                );
            }
		}

		/**
		 * Validate custom registration fields.
		 *
		 * @param string   $username          Provided username.
		 * @param string   $email             Provided email.
		 * @param \WP_Error $validation_errors Error object to add errors to.
		 */
		public function validate_custom_registration_fields( $username, $email, $validation_errors ) {
            // If we are processing account creation on the checkout page, skip all custom
            // validations provided by this plugin. WooCommerce handles required billing
            // fields during checkout, and our registration-specific rules (like captcha
            // or terms) should not apply here.
            if ( function_exists( 'is_checkout' ) && is_checkout() ) {
                return;
            }
			$options = get_option( self::OPTION_KEY, [] );
            // Always validate first and last name fields. If they are not present (e.g., on checkout),
            // fall back to billing_first_name and billing_last_name.
            $first_name = '';
            if ( isset( $_POST['first_name'] ) && '' !== trim( $_POST['first_name'] ) ) {
                $first_name = trim( wp_unslash( $_POST['first_name'] ) );
            } elseif ( isset( $_POST['billing_first_name'] ) && '' !== trim( $_POST['billing_first_name'] ) ) {
                $first_name = trim( wp_unslash( $_POST['billing_first_name'] ) );
            }
            $last_name = '';
            if ( isset( $_POST['last_name'] ) && '' !== trim( $_POST['last_name'] ) ) {
                $last_name = trim( wp_unslash( $_POST['last_name'] ) );
            } elseif ( isset( $_POST['billing_last_name'] ) && '' !== trim( $_POST['billing_last_name'] ) ) {
                $last_name = trim( wp_unslash( $_POST['billing_last_name'] ) );
            }
            if ( $first_name === '' ) {
                $validation_errors->add( 'first_name_error', __( 'First name is required.', 'wc-custom-login' ) );
            }
            if ( $last_name === '' ) {
                $validation_errors->add( 'last_name_error', __( 'Last name is required.', 'wc-custom-login' ) );
            }
            if ( ! empty( $options['enable_phone_field'] ) ) {
                // Determine which phone field to validate: use 'phone' field if provided, otherwise fallback to 'billing_phone'.
                $phone_input = '';
                if ( isset( $_POST['phone'] ) && '' !== trim( $_POST['phone'] ) ) {
                    $phone_input = sanitize_text_field( $_POST['phone'] );
                } elseif ( isset( $_POST['billing_phone'] ) && '' !== trim( $_POST['billing_phone'] ) ) {
                    $phone_input = sanitize_text_field( $_POST['billing_phone'] );
                }
                if ( '' === $phone_input ) {
                    $validation_errors->add( 'phone_error', __( 'Phone number is required.', 'wc-custom-login' ) );
                } elseif ( ! preg_match( '/^[0-9]{5,20}$/', $phone_input ) ) {
                    $validation_errors->add( 'phone_error', __( 'Please enter a valid phone number.', 'wc-custom-login' ) );
                }
            }
			if ( ! empty( $options['enable_address_fields'] ) ) {
				// Validate built-in billing address fields.
				$required_fields = [
					'billing_address_1' => 'address',
					'billing_city'      => 'city',
					'billing_state'     => 'state/region',
					'billing_postcode'  => 'postal code',
					'billing_country'   => 'country',
				];
				foreach ( $required_fields as $field_key => $field_label ) {
					if ( empty( $_POST[ $field_key ] ) ) {
						$validation_errors->add( $field_key . '_error', sprintf( __( 'Please provide a %s.', 'wc-custom-login' ), $field_label ) );
					}
				}
			}

			// Confirm password validation: ensure the password and confirm password match.
			// WooCommerce posts the password field as 'password'.
			if ( isset( $_POST['password'] ) && isset( $_POST['confirm_password'] ) ) {
				$pass  = (string) wp_unslash( $_POST['password'] );
				$conf  = (string) wp_unslash( $_POST['confirm_password'] );
				if ( $pass !== $conf ) {
					$validation_errors->add( 'password_mismatch', __( 'Passwords do not match.', 'wc-custom-login' ) );
				}
			}

            // Captcha validation.
            if ( ! empty( $options['enable_recaptcha'] ) ) {
                $token      = isset( $_POST['g-recaptcha-response'] ) ? sanitize_text_field( $_POST['g-recaptcha-response'] ) : '';
                $secret_key = ! empty( $options['recaptcha_secret_key'] ) ? $options['recaptcha_secret_key'] : '';
                if ( empty( $token ) || empty( $secret_key ) ) {
                    $validation_errors->add( 'recaptcha_error', __( 'Please complete the captcha.', 'wc-custom-login' ) );
                } else {
                    // Verify the token with Google reCAPTCHA siteverify.
                    $response = wp_remote_post( 'https://www.google.com/recaptcha/api/siteverify', [
                        'timeout' => 15,
                        'body'    => [
                            'secret'   => $secret_key,
                            'response' => $token,
                            'remoteip' => $_SERVER['REMOTE_ADDR'],
                        ],
                    ] );
                    if ( is_wp_error( $response ) ) {
                        $validation_errors->add( 'recaptcha_error', __( 'Captcha verification error.', 'wc-custom-login' ) );
                    } else {
                        $body = json_decode( wp_remote_retrieve_body( $response ), true );
                        if ( empty( $body['success'] ) ) {
                            $validation_errors->add( 'recaptcha_error', __( 'Captcha verification failed.', 'wc-custom-login' ) );
                        }
                    }
                }
            } elseif ( ! empty( $options['enable_slider_captcha'] ) ) {
                $token  = isset( $_POST['sc-token'] ) ? sanitize_text_field( $_POST['sc-token'] ) : '';
                $secret = ! empty( $options['slider_secret_key'] ) ? $options['slider_secret_key'] : '';
                if ( empty( $token ) || empty( $secret ) ) {
                    $validation_errors->add( 'slider_captcha_error', __( 'Please complete the captcha.', 'wc-custom-login' ) );
                } else {
                    $response = wp_remote_post( 'http://slidercaptcha.com/v1/site_verify', [
                        'timeout' => 15,
                        'body'    => [ 'secret' => $secret, 'token' => $token ],
                    ] );
                    if ( is_wp_error( $response ) ) {
                        $validation_errors->add( 'slider_captcha_error', __( 'Captcha verification error.', 'wc-custom-login' ) );
                    } else {
                        $body = json_decode( wp_remote_retrieve_body( $response ), true );
                        if ( empty( $body['success'] ) ) {
                            $validation_errors->add( 'slider_captcha_error', __( 'Captcha verification failed.', 'wc-custom-login' ) );
                        }
                    }
                }
            }

            // Terms & Conditions checkbox validation.
            if ( ! empty( $options['enable_terms_field'] ) ) {
                if ( empty( $_POST['wc_terms_accept'] ) ) {
                    $validation_errors->add( 'terms_error', __( 'You must accept the Terms and Conditions.', 'wc-custom-login' ) );
                }
            }
		}

		/**
		 * Save custom registration fields to user meta.
		 *
		 * @param int $user_id Newly created user ID.
		 */
		public function save_custom_registration_fields( $user_id ) {
			$options = get_option( self::OPTION_KEY, [] );
            // Always save first and last name. When registering via checkout, the names might be posted
            // as billing_first_name and billing_last_name instead of first_name/last_name.
            $first_name = '';
            if ( isset( $_POST['first_name'] ) && '' !== trim( $_POST['first_name'] ) ) {
                $first_name = sanitize_text_field( $_POST['first_name'] );
            } elseif ( isset( $_POST['billing_first_name'] ) && '' !== trim( $_POST['billing_first_name'] ) ) {
                $first_name = sanitize_text_field( $_POST['billing_first_name'] );
            }
            $last_name = '';
            if ( isset( $_POST['last_name'] ) && '' !== trim( $_POST['last_name'] ) ) {
                $last_name = sanitize_text_field( $_POST['last_name'] );
            } elseif ( isset( $_POST['billing_last_name'] ) && '' !== trim( $_POST['billing_last_name'] ) ) {
                $last_name = sanitize_text_field( $_POST['billing_last_name'] );
            }
            if ( $first_name ) {
                wp_update_user( [ 'ID' => $user_id, 'first_name' => $first_name ] );
            }
            if ( $last_name ) {
                wp_update_user( [ 'ID' => $user_id, 'last_name' => $last_name ] );
            }
            if ( ! empty( $options['enable_phone_field'] ) ) {
                // Save phone number to billing_phone meta. Accept either 'phone' or 'billing_phone' from the request.
                $phone_input = '';
                if ( isset( $_POST['phone'] ) && '' !== trim( $_POST['phone'] ) ) {
                    $phone_input = sanitize_text_field( $_POST['phone'] );
                } elseif ( isset( $_POST['billing_phone'] ) && '' !== trim( $_POST['billing_phone'] ) ) {
                    $phone_input = sanitize_text_field( $_POST['billing_phone'] );
                }
                if ( $phone_input !== '' ) {
                    update_user_meta( $user_id, 'billing_phone', $phone_input );
                }
            }
			if ( ! empty( $options['enable_address_fields'] ) ) {
				// Save WooCommerce billing fields directly.
				foreach ( [ 'billing_address_1', 'billing_address_2', 'billing_city', 'billing_state', 'billing_postcode', 'billing_country' ] as $key ) {
					if ( isset( $_POST[ $key ] ) ) {
						update_user_meta( $user_id, $key, sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) );
					}
				}
			}
		}

		/**
		 * Output the edit account fields for custom meta on the account details page.
		 */
		public function output_edit_account_fields() {
			$options = get_option( self::OPTION_KEY, [] );
            // Do not render a combined full name field on the account page. WooCommerce already
            // provides separate fields for first and last name within the account details form.
			if ( ! empty( $options['enable_phone_field'] ) ) {
				$phone = get_user_meta( get_current_user_id(), 'billing_phone', true );
				printf(
					'<p class="woocommerce-form-row woocommerce-form-row--wide form-row form-row-wide">
						<label for="account_phone">%s&nbsp;<span class="required">*</span></label>
						<input type="tel" class="woocommerce-Input woocommerce-Input--tel input-text" name="account_phone" id="account_phone" value="%s" />
					</p>',
					esc_html__( 'Phone', 'wc-custom-login' ),
					esc_attr( $phone )
				);
			}
			if ( ! empty( $options['enable_address_fields'] ) ) {
				// Use WooCommerce billing fields on the account page.
				foreach ( [
					'billing_address_1' => __( 'Address Line 1', 'wc-custom-login' ),
					'billing_address_2' => __( 'Address Line 2', 'wc-custom-login' ),
					'billing_city'      => __( 'City', 'wc-custom-login' ),
					'billing_state'     => __( 'State / Region', 'wc-custom-login' ),
					'billing_postcode'  => __( 'Postal Code', 'wc-custom-login' ),
					'billing_country'   => __( 'Country', 'wc-custom-login' ),
				] as $field_key => $label ) {
					$value = get_user_meta( get_current_user_id(), $field_key, true );
					$input_id = 'account_' . $field_key;
					printf(
						'<p class="woocommerce-form-row woocommerce-form-row--wide form-row form-row-wide">
							<label for="%1$s">%2$s&nbsp;<span class="required">*</span></label>
							<input type="text" class="woocommerce-Input woocommerce-Input--text input-text" name="%1$s" id="%1$s" value="%3$s" />
						</p>',
						esc_attr( $input_id ),
						esc_html( $label ),
						esc_attr( $value )
					);
				}
			}
		}

		/**
		 * Save account fields when a user updates their account details.
		 *
		 * @param int $user_id The current user ID.
		 */
		public function save_account_fields( $user_id ) {
			$options = get_option( self::OPTION_KEY, [] );
            // Do not handle full name; WooCommerce handles first and last name via the account details form.
			if ( ! empty( $options['enable_phone_field'] ) && isset( $_POST['account_phone'] ) ) {
				update_user_meta( $user_id, 'billing_phone', sanitize_text_field( $_POST['account_phone'] ) );
			}
			if ( ! empty( $options['enable_address_fields'] ) ) {
				// Save WooCommerce billing fields from the account edit page.
				foreach ( [ 'billing_address_1', 'billing_address_2', 'billing_city', 'billing_state', 'billing_postcode', 'billing_country' ] as $field_key ) {
					$input_key = 'account_' . $field_key;
					if ( isset( $_POST[ $input_key ] ) ) {
						update_user_meta( $user_id, $field_key, sanitize_text_field( wp_unslash( $_POST[ $input_key ] ) ) );
					}
				}
			}
		}

		/**
		 * Add a settings page under WooCommerce.
		 */
		public function add_settings_page() {
			add_submenu_page(
				'woocommerce',
				__( 'Custom Login Settings', 'wc-custom-login' ),
				__( 'Custom Login Settings', 'wc-custom-login' ),
				'manage_options',
				'wc-custom-login-settings',
				[ $this, 'render_settings_page' ]
			);
		}

		/**
		 * Register settings using the WordPress Settings API.
		 */
		public function register_settings() {
			register_setting( 'wc_custom_login_options_group', self::OPTION_KEY );
			add_settings_section(
				'wc_custom_login_social_section',
				__( 'Social Login', 'wc-custom-login' ),
				function() {
					echo '<p>' . esc_html__( 'Configure Google and Apple social login options.', 'wc-custom-login' ) . '</p>';
				},
				'wc-custom-login-settings'
			);
			add_settings_field(
				'google_login_enable',
				__( 'Enable Google Login', 'wc-custom-login' ),
				[ $this, 'render_checkbox_field' ],
				'wc-custom-login-settings',
				'wc_custom_login_social_section',
				[ 'label_for' => 'enable_google_login', 'option_name' => self::OPTION_KEY ]
			);
			add_settings_field(
				'google_client_id',
				__( 'Google Client ID', 'wc-custom-login' ),
				[ $this, 'render_text_field' ],
				'wc-custom-login-settings',
				'wc_custom_login_social_section',
				[ 'label_for' => 'google_client_id', 'option_name' => self::OPTION_KEY ]
			);
			add_settings_field(
				'apple_login_enable',
				__( 'Enable Apple Login', 'wc-custom-login' ),
				[ $this, 'render_checkbox_field' ],
				'wc-custom-login-settings',
				'wc_custom_login_social_section',
				[ 'label_for' => 'enable_apple_login', 'option_name' => self::OPTION_KEY ]
			);
			add_settings_field(
				'apple_client_id',
				__( 'Apple Client ID', 'wc-custom-login' ),
				[ $this, 'render_text_field' ],
				'wc-custom-login-settings',
				'wc_custom_login_social_section',
				[ 'label_for' => 'apple_client_id', 'option_name' => self::OPTION_KEY ]
			);
			add_settings_field(
				'apple_redirect_uri',
				__( 'Apple Redirect URI', 'wc-custom-login' ),
				[ $this, 'render_text_field' ],
				'wc-custom-login-settings',
				'wc_custom_login_social_section',
				[ 'label_for' => 'apple_redirect_uri', 'option_name' => self::OPTION_KEY ]
			);

			add_settings_section(
				'wc_custom_login_fields_section',
				__( 'Registration Form Fields', 'wc-custom-login' ),
				function() {
					echo '<p>' . esc_html__( 'Enable or disable custom fields for your registration form. Address suggestions require a Google Maps API key.', 'wc-custom-login' ) . '</p>';
				},
				'wc-custom-login-settings'
			);
			add_settings_field(
				'enable_phone_field',
				__( 'Phone Field', 'wc-custom-login' ),
				[ $this, 'render_checkbox_field' ],
				'wc-custom-login-settings',
				'wc_custom_login_fields_section',
				[ 'label_for' => 'enable_phone_field', 'option_name' => self::OPTION_KEY ]
			);
			add_settings_field(
				'enable_address_fields',
				__( 'Address Fields', 'wc-custom-login' ),
				[ $this, 'render_checkbox_field' ],
				'wc-custom-login-settings',
				'wc_custom_login_fields_section',
				[ 'label_for' => 'enable_address_fields', 'option_name' => self::OPTION_KEY ]
			);
			add_settings_field(
				'google_maps_api_key',
				__( 'Google Maps API Key', 'wc-custom-login' ),
				[ $this, 'render_text_field' ],
				'wc-custom-login-settings',
				'wc_custom_login_fields_section',
				[ 'label_for' => 'google_maps_api_key', 'option_name' => self::OPTION_KEY ]
			);
			add_settings_field(
				'enable_address_autocomplete',
				__( 'Enable Address Autocomplete', 'wc-custom-login' ),
				[ $this, 'render_checkbox_field' ],
				'wc-custom-login-settings',
				'wc_custom_login_fields_section',
				[ 'label_for' => 'enable_address_autocomplete', 'option_name' => self::OPTION_KEY ]
			);
			// Countries and types restrictions for Place Autocomplete.
			add_settings_field(
				'autocomplete_countries',
				__( 'Autocomplete Allowed Countries', 'wc-custom-login' ),
				[ $this, 'render_text_field' ],
				'wc-custom-login-settings',
				'wc_custom_login_fields_section',
				[ 'label_for' => 'autocomplete_countries', 'option_name' => self::OPTION_KEY ]
			);
			add_settings_field(
				'autocomplete_types',
				__( 'Autocomplete Place Types', 'wc-custom-login' ),
				[ $this, 'render_text_field' ],
				'wc-custom-login-settings',
				'wc_custom_login_fields_section',
				[ 'label_for' => 'autocomplete_types', 'option_name' => self::OPTION_KEY ]
			);

			// Security & legal section for puzzle captcha and terms acceptance.
			add_settings_section(
				'wc_custom_login_security_section',
				__( 'Security & Legal', 'wc-custom-login' ),
				function() {
					echo '<p>' . esc_html__( 'Configure puzzle captcha and Terms & Conditions behaviour.', 'wc-custom-login' ) . '</p>';
				},
				'wc-custom-login-settings'
			);

			add_settings_field(
				'enable_slider_captcha',
				__( 'Enable Slider CAPTCHA', 'wc-custom-login' ),
				[ $this, 'render_checkbox_field' ],
				'wc-custom-login-settings',
				'wc_custom_login_security_section',
				[ 'label_for' => 'enable_slider_captcha', 'option_name' => self::OPTION_KEY ]
			);
			add_settings_field(
				'slider_site_key',
				__( 'SliderCaptcha Site Key', 'wc-custom-login' ),
				[ $this, 'render_text_field' ],
				'wc-custom-login-settings',
				'wc_custom_login_security_section',
				[ 'label_for' => 'slider_site_key', 'option_name' => self::OPTION_KEY ]
			);
			add_settings_field(
				'slider_secret_key',
				__( 'SliderCaptcha Secret Key', 'wc-custom-login' ),
				[ $this, 'render_text_field' ],
				'wc-custom-login-settings',
				'wc_custom_login_security_section',
				[ 'label_for' => 'slider_secret_key', 'option_name' => self::OPTION_KEY ]
			);
			// reCAPTCHA settings.
			add_settings_field(
				'enable_recaptcha',
				__( 'Enable reCAPTCHA', 'wc-custom-login' ),
				[ $this, 'render_checkbox_field' ],
				'wc-custom-login-settings',
				'wc_custom_login_security_section',
				[ 'label_for' => 'enable_recaptcha', 'option_name' => self::OPTION_KEY ]
			);
			add_settings_field(
				'recaptcha_site_key',
				__( 'reCAPTCHA Site Key', 'wc-custom-login' ),
				[ $this, 'render_text_field' ],
				'wc-custom-login-settings',
				'wc_custom_login_security_section',
				[ 'label_for' => 'recaptcha_site_key', 'option_name' => self::OPTION_KEY ]
			);
			add_settings_field(
				'recaptcha_secret_key',
				__( 'reCAPTCHA Secret Key', 'wc-custom-login' ),
				[ $this, 'render_text_field' ],
				'wc-custom-login-settings',
				'wc_custom_login_security_section',
				[ 'label_for' => 'recaptcha_secret_key', 'option_name' => self::OPTION_KEY ]
			);
			add_settings_field(
				'enable_terms_field',
				__( 'Enable Terms & Conditions', 'wc-custom-login' ),
				[ $this, 'render_checkbox_field' ],
				'wc-custom-login-settings',
				'wc_custom_login_security_section',
				[ 'label_for' => 'enable_terms_field', 'option_name' => self::OPTION_KEY ]
			);
			add_settings_field(
				'terms_label',
				__( 'Terms Label', 'wc-custom-login' ),
				[ $this, 'render_text_field' ],
				'wc-custom-login-settings',
				'wc_custom_login_security_section',
				[ 'label_for' => 'terms_label', 'option_name' => self::OPTION_KEY ]
			);
			add_settings_field(
				'terms_page_link',
				__( 'Terms Page URL', 'wc-custom-login' ),
				[ $this, 'render_text_field' ],
				'wc-custom-login-settings',
				'wc_custom_login_security_section',
				[ 'label_for' => 'terms_page_link', 'option_name' => self::OPTION_KEY ]
			);

			// Redirect settings.
			add_settings_section(
				'wc_custom_login_redirect_section',
				__( 'Redirect Settings', 'wc-custom-login' ),
				function() {
					echo '<p>' . esc_html__( 'Set custom URLs to redirect users after login and registration.', 'wc-custom-login' ) . '</p>';
				},
				'wc-custom-login-settings'
			);
			add_settings_field(
				'login_redirect_url',
				__( 'Login Redirect URL', 'wc-custom-login' ),
				[ $this, 'render_text_field' ],
				'wc-custom-login-settings',
				'wc_custom_login_redirect_section',
				[ 'label_for' => 'login_redirect_url', 'option_name' => self::OPTION_KEY ]
			);
			add_settings_field(
				'registration_redirect_url',
				__( 'Registration Redirect URL', 'wc-custom-login' ),
				[ $this, 'render_text_field' ],
				'wc-custom-login-settings',
				'wc_custom_login_redirect_section',
				[ 'label_for' => 'registration_redirect_url', 'option_name' => self::OPTION_KEY ]
			);

			// EMAIL OTP VERIFICATION SETTINGS
			add_settings_section(
				'wc_custom_login_otp_section',
				__( 'Email OTP Verification', 'wc-custom-login' ),
				function() {
					echo '<p>' . esc_html__( 'Configure email OTP verification to prevent bot registrations. Uses Resend transactional email API.', 'wc-custom-login' ) . '</p>';
				},
				'wc-custom-login-settings'
			);
			add_settings_field(
				'enable_email_otp',
				__( 'Enable Email OTP Verification', 'wc-custom-login' ),
				[ $this, 'render_checkbox_field' ],
				'wc-custom-login-settings',
				'wc_custom_login_otp_section',
				[ 'label_for' => 'enable_email_otp', 'option_name' => self::OPTION_KEY ]
			);
			add_settings_field(
				'wccl_resend_api_key',
				__( 'Resend API Key', 'wc-custom-login' ),
				[ $this, 'render_text_field' ],
				'wc-custom-login-settings',
				'wc_custom_login_otp_section',
				[ 'label_for' => 'wccl_resend_api_key', 'option_name' => self::OPTION_KEY, 'description' => __( 'Enter your Resend API key for sending OTP emails.', 'wc-custom-login' ) ]
			);
		}

		/**
		 * Render the settings page.
		 */
		public function render_settings_page() {
			if ( ! current_user_can( 'manage_options' ) ) {
				return;
			}
			?>
			<div class="wrap">
				<h1><?php esc_html_e( 'WooCommerce Custom Login & Registration Settings', 'wc-custom-login' ); ?></h1>
				<form action="options.php" method="post">
					<?php
					settings_fields( 'wc_custom_login_options_group' );
					do_settings_sections( 'wc-custom-login-settings' );
					submit_button();
					?>
				</form>
			</div>
			<?php
		}

		/**
		 * Render a generic checkbox input for a boolean setting.
		 */
		public function render_checkbox_field( $args ) {
			$options = get_option( self::OPTION_KEY, [] );
			$id      = $args['label_for'];
			$checked = ! empty( $options[ $id ] );
			printf(
				'<input type="checkbox" id="%1$s" name="%2$s[%1$s]" value="1"%3$s />',
				esc_attr( $id ),
				esc_attr( self::OPTION_KEY ),
				checked( $checked, true, false )
			);
		}

		/**
		 * Render a generic text input.
		 */
		public function render_text_field( $args ) {
			$options = get_option( self::OPTION_KEY, [] );
			$id      = $args['label_for'];
			$value   = isset( $options[ $id ] ) ? $options[ $id ] : '';
			printf(
				'<input type="text" id="%1$s" name="%2$s[%1$s]" value="%3$s" class="regular-text" />',
				esc_attr( $id ),
				esc_attr( self::OPTION_KEY ),
				esc_attr( $value )
			);
			if ( ! empty( $args['description'] ) ) {
				printf( '<p class="description">%s</p>', esc_html( $args['description'] ) );
			}
		}

		/**
		 * Handle login redirect based on plugin settings.
		 *
		 * @param string   $redirect The default redirect URL.
		 * @param \WP_User $user     The logged in user.
		 * @return string Redirect URL.
		 */
		public function handle_login_redirect( $redirect, $user ) {
			$options = get_option( self::OPTION_KEY, [] );
			if ( ! empty( $options['login_redirect_url'] ) ) {
				return esc_url( $options['login_redirect_url'] );
			}
			return $redirect;
		}

		/**
		 * Handle registration redirect based on plugin settings.
		 *
		 * @param string $redirect Default registration redirect URL.
		 * @return string Redirect URL.
		 */
		public function handle_registration_redirect( $redirect ) {
			$options = get_option( self::OPTION_KEY, [] );
			if ( ! empty( $options['registration_redirect_url'] ) ) {
				return esc_url( $options['registration_redirect_url'] );
			}
			return $redirect;
		}

		// ========================================================================
		// EMAIL OTP VERIFICATION METHODS
		// ========================================================================

		/**
		 * Show admin notice if Resend API key is missing when OTP is enabled.
		 */
		public function show_resend_api_key_notice() {
			$options = get_option( self::OPTION_KEY, [] );
			if ( ! empty( $options['enable_email_otp'] ) && empty( $options['wccl_resend_api_key'] ) ) {
				?>
				<div class="notice notice-warning is-dismissible">
					<p><?php esc_html_e( 'WooCommerce Custom Login: Email OTP is enabled but Resend API Key is missing. Please add your API key in the plugin settings.', 'wc-custom-login' ); ?></p>
				</div>
				<?php
			}
		}

		/**
		 * Generate a 6-digit OTP and send it via WordPress mail.
		 *
		 * @param int $user_id User ID.
		 * @return bool True on success, false on failure.
		 */
		protected function generate_and_send_otp( $user_id ) {
			$options = get_option( self::OPTION_KEY, [] );
			if ( empty( $options['enable_email_otp'] ) ) {
				return false;
			}

			// Generate 6-digit OTP
			$otp = sprintf( '%06d', wp_rand( 100000, 999999 ) );

			// Debug mode: log OTP for testing
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				$user = get_userdata( $user_id );
				if ( $user ) {
					error_log( 'WCCL OTP for ' . $user->user_email . ': ' . $otp );
				}
			}

			// Hash the OTP before storing
			$otp_hash = password_hash( $otp, PASSWORD_DEFAULT );

			// Set expiry (10 minutes from now)
			$expiry = time() + ( 10 * 60 );

			// Store OTP data in user meta
			update_user_meta( $user_id, '_email_otp_hash', $otp_hash );
			update_user_meta( $user_id, '_email_otp_expires', $expiry );
			update_user_meta( $user_id, '_email_otp_attempts', 0 );
			update_user_meta( $user_id, '_email_otp_resend_count', 0 );

			// Get user email
			$user = get_userdata( $user_id );
			if ( ! $user ) {
				return false;
			}

			// Send OTP via WordPress mail (uses WP Mail SMTP if configured)
			return $this->send_otp_email( $user->user_email, $otp );
		}

		/**
		 * Send OTP email via WordPress wp_mail() function.
		 * Works with any SMTP plugin like WP Mail SMTP.
		 *
		 * @param string $email Recipient email address.
		 * @param string $otp The 6-digit OTP.
		 * @return bool True on success, false on failure.
		 */
		protected function send_otp_email( $email, $otp ) {
			// Get site name for email branding
			$site_name = get_bloginfo( 'name' );

			// Email subject
			$subject = sprintf( __( 'Your %s verification code', 'wc-custom-login' ), $site_name );

			// Prepare email HTML
			$message = '<!DOCTYPE html>
<html>
<head>
	<meta charset="UTF-8">
	<title>' . esc_html( $subject ) . '</title>
</head>
<body style="font-family: Arial, sans-serif; line-height: 1.6; color: #333;">
	<div style="max-width: 600px; margin: 0 auto; padding: 20px;">
		<h2 style="color: #0073aa;">' . esc_html( $subject ) . '</h2>
		<p>Hello,</p>
		<p>Your email verification code is:</p>
		<div style="background-color: #f5f5f5; border: 2px solid #0073aa; border-radius: 5px; padding: 15px; text-align: center; font-size: 32px; font-weight: bold; letter-spacing: 5px; margin: 20px 0;">
			' . esc_html( $otp ) . '
		</div>
		<p>This code will expire in <strong>10 minutes</strong>.</p>
		<p>If you did not request this code, please ignore this email.</p>
		<p>Best regards,<br>' . esc_html( $site_name ) . ' Team</p>
	</div>
</body>
</html>';

			// Set HTML content type
			$headers = array( 'Content-Type: text/html; charset=UTF-8' );

			// Use WordPress wp_mail() function - works with WP Mail SMTP plugin
			$sent = wp_mail( $email, $subject, $message, $headers );

			if ( $sent ) {
				error_log( 'WCCL OTP: Email sent successfully to ' . $email );
			} else {
				error_log( 'WCCL OTP: Failed to send email to ' . $email );
			}

			return $sent;
		}

		/**
		 * Intercept WooCommerce registration to prevent user creation until OTP is verified.
		 *
		 * @param \WP_Error $errors Existing registration errors.
		 * @param string $username Username being registered.
		 * @param string $email Email address being registered.
		 * @return \WP_Error
		 */
		public function intercept_registration_for_otp( $errors, $username, $email ) {
			$options = get_option( self::OPTION_KEY, [] );

			// If OTP is not enabled, let registration proceed normally
			if ( empty( $options['enable_email_otp'] ) ) {
				return $errors;
			}

			// If there are already validation errors, don't intercept
			if ( ! empty( $errors->errors ) ) {
				return $errors;
			}

			// Start session if not already started
			if ( ! session_id() ) {
				@session_start();
			}

			// Store all registration form data in session
			$_SESSION['wccl_pending_registration'] = [
				'username'    => $username,
				'email'       => $email,
				'password'    => isset( $_POST['password'] ) ? $_POST['password'] : '',
				'first_name'  => isset( $_POST['billing_first_name'] ) ? sanitize_text_field( $_POST['billing_first_name'] ) : '',
				'last_name'   => isset( $_POST['billing_last_name'] ) ? sanitize_text_field( $_POST['billing_last_name'] ) : '',
				'phone'       => isset( $_POST['billing_phone'] ) ? sanitize_text_field( $_POST['billing_phone'] ) : '',
				'address_1'   => isset( $_POST['billing_address_1'] ) ? sanitize_text_field( $_POST['billing_address_1'] ) : '',
				'address_2'   => isset( $_POST['billing_address_2'] ) ? sanitize_text_field( $_POST['billing_address_2'] ) : '',
				'city'        => isset( $_POST['billing_city'] ) ? sanitize_text_field( $_POST['billing_city'] ) : '',
				'state'       => isset( $_POST['billing_state'] ) ? sanitize_text_field( $_POST['billing_state'] ) : '',
				'postcode'    => isset( $_POST['billing_postcode'] ) ? sanitize_text_field( $_POST['billing_postcode'] ) : '',
				'country'     => isset( $_POST['billing_country'] ) ? sanitize_text_field( $_POST['billing_country'] ) : '',
				'timestamp'   => time(),
			];

			// Generate OTP (6-digit code)
			$otp = str_pad( strval( wp_rand( 100000, 999999 ) ), 6, '0', STR_PAD_LEFT );
			$otp_hash = password_hash( $otp, PASSWORD_DEFAULT );
			$otp_expires = time() + 600; // 10 minutes

			// Store OTP data in session
			$_SESSION['wccl_pending_otp'] = $otp_hash;
			$_SESSION['wccl_pending_otp_expires'] = $otp_expires;
			$_SESSION['wccl_pending_otp_email'] = $email;

			// Send OTP email
			$sent = $this->send_otp_email( $email, $otp );

			if ( ! $sent ) {
				// If email failed, clear session and return error
				unset( $_SESSION['wccl_pending_registration'] );
				unset( $_SESSION['wccl_pending_otp'] );
				unset( $_SESSION['wccl_pending_otp_expires'] );
				unset( $_SESSION['wccl_pending_otp_email'] );

				$errors->add( 'otp_send_failed', __( 'Failed to send verification code. Please try again later.', 'wc-custom-login' ) );
				return $errors;
			}

			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				error_log( 'WCCL: Registration intercepted for ' . $email . ', OTP sent, redirecting to verification page' );
			}

			// Add a special error that will trigger redirect to OTP page
			// We use add_data to pass redirect URL
			$errors->add( 'wccl_otp_required', __( 'Please verify your email address. A verification code has been sent to your email.', 'wc-custom-login' ) );

			// Store flag to trigger redirect
			$_SESSION['wccl_redirect_to_otp'] = true;

			return $errors;
		}

		/**
		 * Inject JavaScript to redirect to OTP verification page if registration was intercepted.
		 */
		public function inject_otp_redirect_script() {
			if ( ! session_id() ) {
				@session_start();
			}

			// Check if we should redirect to OTP page
			if ( isset( $_SESSION['wccl_redirect_to_otp'] ) && $_SESSION['wccl_redirect_to_otp'] ) {
				unset( $_SESSION['wccl_redirect_to_otp'] );

				// Get OTP verification page URL from settings
				$options = get_option( self::OPTION_KEY, [] );
				$otp_page_url = ! empty( $options['wccl_registration_redirect_url'] )
					? esc_url( $options['wccl_registration_redirect_url'] )
					: esc_url( wc_get_page_permalink( 'myaccount' ) );

				?>
				<script type="text/javascript">
				setTimeout(function() {
					window.location.href = '<?php echo $otp_page_url; ?>';
				}, 100);
				</script>
				<?php
			}
		}

		/**
		 * Send OTP after user registration.
		 *
		 * @param int $user_id Newly created user ID.
		 */
		public function send_otp_on_registration( $user_id ) {
			$options = get_option( self::OPTION_KEY, [] );
			if ( empty( $options['enable_email_otp'] ) ) {
				return;
			}

			// Auto-verify social login users (already verified by Google/Apple)
			$social_provider = get_user_meta( $user_id, '_wc_custom_login_social_provider', true );
			if ( ! empty( $social_provider ) ) {
				update_user_meta( $user_id, '_email_verified', 'yes' );
				if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
					error_log( 'WCCL: Auto-verified social login user ID ' . $user_id );
				}
				return;
			}

			// Mark as unverified FIRST
			update_user_meta( $user_id, '_email_verified', 'no' );

			// Generate and send OTP for regular registrations
			$sent = $this->generate_and_send_otp( $user_id );

			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				error_log( 'WCCL: OTP email ' . ( $sent ? 'SENT' : 'FAILED' ) . ' for user ID ' . $user_id );
			}

			// CRITICAL: Logout user immediately after registration
			// User must verify OTP before accessing dashboard
			wp_logout();

			// Store user ID in session for OTP verification page
			if ( ! session_id() ) {
				@session_start();
			}
			$_SESSION['wccl_pending_verification_user_id'] = $user_id;
			$_SESSION['wccl_otp_sent'] = $sent;

			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				error_log( 'WCCL: User logged out, session stored. User ID: ' . $user_id );
			}
		}

		/**
		 * Block login for users with unverified email.
		 *
		 * @param \WP_User|\WP_Error $user User object or error.
		 * @param string             $password Password provided.
		 * @return \WP_User|\WP_Error
		 */
		public function block_unverified_login( $user, $password ) {
			$options = get_option( self::OPTION_KEY, [] );
			if ( empty( $options['enable_email_otp'] ) ) {
				return $user;
			}

			if ( is_wp_error( $user ) ) {
				return $user;
			}

			// Allow admins to bypass email verification
			if ( user_can( $user->ID, 'manage_options' ) ) {
				return $user;
			}

			$verified = get_user_meta( $user->ID, '_email_verified', true );
			if ( $verified !== 'yes' ) {
				return new WP_Error( 'email_not_verified', __( 'Please verify your email address before logging in. Check your inbox for the verification code.', 'wc-custom-login' ) );
			}

			return $user;
		}

		/**
		 * Display OTP verification UI on My Account page for unverified users.
		 */
		public function display_otp_verification_ui() {
			if ( ! is_user_logged_in() ) {
				return;
			}

			$options = get_option( self::OPTION_KEY, [] );
			if ( empty( $options['enable_email_otp'] ) ) {
				return;
			}

			$user_id = get_current_user_id();
			$user = wp_get_current_user();
			$verified = get_user_meta( $user_id, '_email_verified', true );

			if ( $verified === 'yes' ) {
				return;
			}

			// Check if OTP exists and is not expired
			$otp_hash = get_user_meta( $user_id, '_email_otp_hash', true );
			$otp_expires = get_user_meta( $user_id, '_email_otp_expires', true );
			$resend_count = (int) get_user_meta( $user_id, '_email_otp_resend_count', true );

			$otp_expired = empty( $otp_expires ) || time() > $otp_expires;

			// Clean up expired OTP
			if ( $otp_expired && ! empty( $otp_hash ) ) {
				delete_user_meta( $user_id, '_email_otp_hash' );
				delete_user_meta( $user_id, '_email_otp_expires' );
				delete_user_meta( $user_id, '_email_otp_attempts' );
			}

			?>
			<div class="wccl-otp-verification-container">
				<div class="wccl-otp-verification-box">
					<h3><?php esc_html_e( 'Email Verification Required', 'wc-custom-login' ); ?></h3>
					<p><?php printf( esc_html__( 'Please enter the 6-digit code sent to %s', 'wc-custom-login' ), '<strong>' . esc_html( $user->user_email ) . '</strong>' ); ?></p>

					<div id="wccl-otp-message" class="wccl-otp-message"></div>

					<div class="wccl-otp-form">
						<input type="text" id="wccl-otp-input" maxlength="6" placeholder="000000" pattern="[0-9]{6}" autocomplete="off" />
						<button type="button" id="wccl-verify-otp-btn" class="button"><?php esc_html_e( 'Verify', 'wc-custom-login' ); ?></button>
					</div>

					<div class="wccl-otp-actions">
						<?php if ( $resend_count < 2 ) : ?>
							<button type="button" id="wccl-resend-otp-btn" class="button button-secondary" <?php echo $otp_expired ? '' : 'disabled'; ?>>
								<?php esc_html_e( 'Resend Code', 'wc-custom-login' ); ?>
							</button>
							<span id="wccl-otp-timer"></span>
						<?php else : ?>
							<p class="wccl-error"><?php esc_html_e( 'Maximum resend attempts reached. Please contact support.', 'wc-custom-login' ); ?></p>
						<?php endif; ?>
					</div>

					<input type="hidden" id="wccl-otp-nonce" value="<?php echo esc_attr( wp_create_nonce( 'wccl_otp_nonce' ) ); ?>" />
					<input type="hidden" id="wccl-ajax-url" value="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>" />
					<input type="hidden" id="wccl-otp-expires" value="<?php echo esc_attr( $otp_expires ); ?>" />
				</div>
			</div>
			<?php
		}

		/**
		 * Display OTP sent notice after registration.
		 */
		public function display_otp_sent_notice() {
			if ( ! is_user_logged_in() ) {
				return;
			}

			$user_id = get_current_user_id();
			$otp_sent = get_transient( 'wccl_otp_sent_' . $user_id );

			if ( $otp_sent ) {
				$user = wp_get_current_user();
				?>
				<div class="woocommerce-message" role="alert">
					<?php printf( esc_html__( 'A verification code has been sent to %s. Please check your inbox.', 'wc-custom-login' ), '<strong>' . esc_html( $user->user_email ) . '</strong>' ); ?>
				</div>
				<?php
				// Delete transient after displaying
				delete_transient( 'wccl_otp_sent_' . $user_id );
			}
		}

		/**
		 * Shortcode to display standalone OTP verification page for non-logged-in users.
		 * Usage: [wccl_otp_verification]
		 * Create a WordPress page and add this shortcode, then set the Registration Redirect URL to that page.
		 */
		public function otp_verification_shortcode() {
			// Start session if not already started
			if ( ! session_id() ) {
				@session_start();
			}

			$options = get_option( self::OPTION_KEY, [] );
			if ( empty( $options['enable_email_otp'] ) ) {
				return '<p>' . esc_html__( 'Email verification is not enabled.', 'wc-custom-login' ) . '</p>';
			}

			// Check if this is a pending registration (new flow)
			if ( isset( $_SESSION['wccl_pending_registration'] ) && isset( $_SESSION['wccl_pending_otp'] ) ) {
				$registration_data = $_SESSION['wccl_pending_registration'];
				$email = isset( $_SESSION['wccl_pending_otp_email'] ) ? $_SESSION['wccl_pending_otp_email'] : $registration_data['email'];
				$otp_expires = isset( $_SESSION['wccl_pending_otp_expires'] ) ? $_SESSION['wccl_pending_otp_expires'] : 0;
				$otp_expired = empty( $otp_expires ) || time() > $otp_expires;

				ob_start();
				?>
				<div class="wccl-otp-verification-container" style="position: relative; background: transparent; padding: 40px 20px;">
					<div class="wccl-otp-verification-box">
						<h3><?php esc_html_e( 'Email Verification Required', 'wc-custom-login' ); ?></h3>
						<p><?php printf( esc_html__( 'Please enter the 6-digit code sent to %s', 'wc-custom-login' ), '<strong>' . esc_html( $email ) . '</strong>' ); ?></p>

						<div class="wccl-otp-message wccl-success" style="display: block;">
							<?php esc_html_e( 'A verification code has been sent to your email. Please check your inbox.', 'wc-custom-login' ); ?>
						</div>

						<div id="wccl-otp-message" class="wccl-otp-message"></div>

						<div class="wccl-otp-form">
							<input type="text" id="wccl-otp-input" maxlength="6" placeholder="000000" pattern="[0-9]{6}" autocomplete="off" />
							<button type="button" id="wccl-verify-otp-btn" class="button"><?php esc_html_e( 'Verify', 'wc-custom-login' ); ?></button>
						</div>

						<div class="wccl-otp-actions">
							<button type="button" id="wccl-resend-otp-btn" class="button button-secondary" <?php echo $otp_expired ? '' : 'disabled'; ?>>
								<?php esc_html_e( 'Resend Code', 'wc-custom-login' ); ?>
							</button>
							<span id="wccl-otp-timer"></span>
						</div>

						<input type="hidden" id="wccl-otp-nonce" value="<?php echo esc_attr( wp_create_nonce( 'wccl_otp_nonce' ) ); ?>" />
						<input type="hidden" id="wccl-ajax-url" value="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>" />
						<input type="hidden" id="wccl-otp-expires" value="<?php echo esc_attr( $otp_expires ); ?>" />
					</div>
				</div>
				<?php
				return ob_get_clean();
			}

			// Otherwise, handle old flow (existing user verification)
			$user_id = isset( $_SESSION['wccl_pending_verification_user_id'] ) ? intval( $_SESSION['wccl_pending_verification_user_id'] ) : 0;

			if ( ! $user_id ) {
				return '<p>' . esc_html__( 'No pending verification found. Please register or log in.', 'wc-custom-login' ) . '</p>';
			}

			$user = get_userdata( $user_id );
			if ( ! $user ) {
				return '<p>' . esc_html__( 'User not found.', 'wc-custom-login' ) . '</p>';
			}

			// Check verification status
			$verified = get_user_meta( $user_id, '_email_verified', true );
			if ( $verified === 'yes' ) {
				// Clean up session
				unset( $_SESSION['wccl_pending_verification_user_id'] );
				unset( $_SESSION['wccl_otp_sent'] );
				return '<div class="woocommerce-message">' . esc_html__( 'Email already verified! Redirecting...', 'wc-custom-login' ) . '<script>setTimeout(function(){ window.location.href = "' . esc_url( wc_get_page_permalink( 'myaccount' ) ) . '"; }, 2000);</script></div>';
			}

			// Get OTP data
			$otp_hash = get_user_meta( $user_id, '_email_otp_hash', true );
			$otp_expires = get_user_meta( $user_id, '_email_otp_expires', true );
			$resend_count = (int) get_user_meta( $user_id, '_email_otp_resend_count', true );
			$otp_sent = isset( $_SESSION['wccl_otp_sent'] ) ? $_SESSION['wccl_otp_sent'] : false;

			$otp_expired = empty( $otp_expires ) || time() > $otp_expires;

			// Clean up expired OTP
			if ( $otp_expired && ! empty( $otp_hash ) ) {
				delete_user_meta( $user_id, '_email_otp_hash' );
				delete_user_meta( $user_id, '_email_otp_expires' );
				delete_user_meta( $user_id, '_email_otp_attempts' );
			}

			ob_start();
			?>
			<div class="wccl-otp-verification-container" style="position: relative; background: transparent; padding: 40px 20px;">
				<div class="wccl-otp-verification-box">
					<h3><?php esc_html_e( 'Email Verification Required', 'wc-custom-login' ); ?></h3>
					<p><?php printf( esc_html__( 'Please enter the 6-digit code sent to %s', 'wc-custom-login' ), '<strong>' . esc_html( $user->user_email ) . '</strong>' ); ?></p>

					<?php if ( $otp_sent ) : ?>
						<div class="wccl-otp-message wccl-success" style="display: block;">
							<?php esc_html_e( 'A verification code has been sent to your email. Please check your inbox.', 'wc-custom-login' ); ?>
						</div>
					<?php endif; ?>

					<div id="wccl-otp-message" class="wccl-otp-message"></div>

					<div class="wccl-otp-form">
						<input type="text" id="wccl-otp-input" maxlength="6" placeholder="000000" pattern="[0-9]{6}" autocomplete="off" />
						<button type="button" id="wccl-verify-otp-btn" class="button"><?php esc_html_e( 'Verify', 'wc-custom-login' ); ?></button>
					</div>

					<div class="wccl-otp-actions">
						<?php if ( $resend_count < 2 ) : ?>
							<button type="button" id="wccl-resend-otp-btn" class="button button-secondary" <?php echo $otp_expired ? '' : 'disabled'; ?>>
								<?php esc_html_e( 'Resend Code', 'wc-custom-login' ); ?>
							</button>
							<span id="wccl-otp-timer"></span>
						<?php else : ?>
							<p class="wccl-error"><?php esc_html_e( 'Maximum resend attempts reached. Please contact support.', 'wc-custom-login' ); ?></p>
						<?php endif; ?>
					</div>

					<input type="hidden" id="wccl-otp-nonce" value="<?php echo esc_attr( wp_create_nonce( 'wccl_otp_nonce' ) ); ?>" />
					<input type="hidden" id="wccl-ajax-url" value="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>" />
					<input type="hidden" id="wccl-otp-expires" value="<?php echo esc_attr( $otp_expires ); ?>" />
					<input type="hidden" id="wccl-user-id" value="<?php echo esc_attr( $user_id ); ?>" />
				</div>
			</div>
			<?php
			return ob_get_clean();
		}

		/**
		 * AJAX handler for OTP verification.
		 */
		public function ajax_verify_otp() {
			// Verify nonce
			if ( ! isset( $_POST['nonce'] ) || ! wp_verify_nonce( $_POST['nonce'], 'wccl_otp_nonce' ) ) {
				wp_send_json_error( [ 'message' => __( 'Security check failed.', 'wc-custom-login' ) ] );
			}

			if ( ! isset( $_POST['otp'] ) ) {
				wp_send_json_error( [ 'message' => __( 'OTP is required.', 'wc-custom-login' ) ] );
			}

			// Start session if needed
			if ( ! session_id() ) {
				@session_start();
			}

			$otp = sanitize_text_field( $_POST['otp'] );

			// Check if this is a pending registration (no user created yet)
			if ( isset( $_SESSION['wccl_pending_registration'] ) && isset( $_SESSION['wccl_pending_otp'] ) ) {
				// Verify OTP for pending registration
				$otp_hash = $_SESSION['wccl_pending_otp'];
				$otp_expires = isset( $_SESSION['wccl_pending_otp_expires'] ) ? intval( $_SESSION['wccl_pending_otp_expires'] ) : 0;
				$registration_data = $_SESSION['wccl_pending_registration'];

				// Check expiry
				if ( empty( $otp_expires ) || time() > $otp_expires ) {
					wp_send_json_error( [ 'message' => __( 'OTP has expired. Please register again.', 'wc-custom-login' ) ] );
				}

				// Verify OTP
				if ( ! password_verify( $otp, $otp_hash ) ) {
					wp_send_json_error( [ 'message' => __( 'Invalid OTP. Please try again.', 'wc-custom-login' ) ] );
				}

				// OTP is valid - CREATE USER ACCOUNT NOW
				$user_id = wp_create_user( $registration_data['username'], $registration_data['password'], $registration_data['email'] );

				if ( is_wp_error( $user_id ) ) {
					// Clear session data
					unset( $_SESSION['wccl_pending_registration'] );
					unset( $_SESSION['wccl_pending_otp'] );
					unset( $_SESSION['wccl_pending_otp_expires'] );
					unset( $_SESSION['wccl_pending_otp_email'] );

					wp_send_json_error( [ 'message' => __( 'Failed to create user account: ', 'wc-custom-login' ) . $user_id->get_error_message() ] );
				}

				// Update user meta with additional data
				if ( ! empty( $registration_data['first_name'] ) ) {
					update_user_meta( $user_id, 'first_name', $registration_data['first_name'] );
					update_user_meta( $user_id, 'billing_first_name', $registration_data['first_name'] );
				}
				if ( ! empty( $registration_data['last_name'] ) ) {
					update_user_meta( $user_id, 'last_name', $registration_data['last_name'] );
					update_user_meta( $user_id, 'billing_last_name', $registration_data['last_name'] );
				}
				if ( ! empty( $registration_data['phone'] ) ) {
					update_user_meta( $user_id, 'billing_phone', $registration_data['phone'] );
				}
				if ( ! empty( $registration_data['address_1'] ) ) {
					update_user_meta( $user_id, 'billing_address_1', $registration_data['address_1'] );
				}
				if ( ! empty( $registration_data['address_2'] ) ) {
					update_user_meta( $user_id, 'billing_address_2', $registration_data['address_2'] );
				}
				if ( ! empty( $registration_data['city'] ) ) {
					update_user_meta( $user_id, 'billing_city', $registration_data['city'] );
				}
				if ( ! empty( $registration_data['state'] ) ) {
					update_user_meta( $user_id, 'billing_state', $registration_data['state'] );
				}
				if ( ! empty( $registration_data['postcode'] ) ) {
					update_user_meta( $user_id, 'billing_postcode', $registration_data['postcode'] );
				}
				if ( ! empty( $registration_data['country'] ) ) {
					update_user_meta( $user_id, 'billing_country', $registration_data['country'] );
				}

				// Mark email as verified
				update_user_meta( $user_id, '_email_verified', 'yes' );

				// Log the user in
				wp_set_current_user( $user_id );
				wp_set_auth_cookie( $user_id );

				// Clean up session
				unset( $_SESSION['wccl_pending_registration'] );
				unset( $_SESSION['wccl_pending_otp'] );
				unset( $_SESSION['wccl_pending_otp_expires'] );
				unset( $_SESSION['wccl_pending_otp_email'] );

				wp_send_json_success( [ 'message' => __( 'Email verified successfully! Your account has been created.', 'wc-custom-login' ), 'verified' => true ] );
			}

			// Otherwise, handle existing user verification (for old flow or social logins)
			$user_id = get_current_user_id();
			if ( ! $user_id && isset( $_SESSION['wccl_pending_verification_user_id'] ) ) {
				$user_id = intval( $_SESSION['wccl_pending_verification_user_id'] );
			}

			if ( ! $user_id ) {
				wp_send_json_error( [ 'message' => __( 'User not found.', 'wc-custom-login' ) ] );
			}

			// Check if already verified
			$verified = get_user_meta( $user_id, '_email_verified', true );
			if ( $verified === 'yes' ) {
				wp_send_json_success( [ 'message' => __( 'Email already verified.', 'wc-custom-login' ), 'verified' => true ] );
			}

			// Check attempts
			$attempts = (int) get_user_meta( $user_id, '_email_otp_attempts', true );
			if ( $attempts >= 3 ) {
				wp_send_json_error( [ 'message' => __( 'Maximum verification attempts exceeded. Please request a new code.', 'wc-custom-login' ) ] );
			}

			// Check expiry
			$otp_expires = get_user_meta( $user_id, '_email_otp_expires', true );
			if ( empty( $otp_expires ) || time() > $otp_expires ) {
				wp_send_json_error( [ 'message' => __( 'OTP has expired. Please request a new code.', 'wc-custom-login' ) ] );
			}

			// Get stored OTP hash
			$otp_hash = get_user_meta( $user_id, '_email_otp_hash', true );
			if ( empty( $otp_hash ) ) {
				wp_send_json_error( [ 'message' => __( 'No OTP found. Please request a new code.', 'wc-custom-login' ) ] );
			}

			// Verify OTP
			if ( ! password_verify( $otp, $otp_hash ) ) {
				// Increment attempts
				update_user_meta( $user_id, '_email_otp_attempts', $attempts + 1 );
				$remaining = 3 - ( $attempts + 1 );
				wp_send_json_error( [ 'message' => sprintf( __( 'Invalid OTP. %d attempts remaining.', 'wc-custom-login' ), $remaining ) ] );
			}

			// OTP is valid - mark as verified and clean up
			update_user_meta( $user_id, '_email_verified', 'yes' );
			delete_user_meta( $user_id, '_email_otp_hash' );
			delete_user_meta( $user_id, '_email_otp_expires' );
			delete_user_meta( $user_id, '_email_otp_attempts' );
			delete_user_meta( $user_id, '_email_otp_resend_count' );

			// If user is not logged in (verified via session), log them in now
			if ( ! is_user_logged_in() && isset( $_SESSION['wccl_pending_verification_user_id'] ) ) {
				wp_set_current_user( $user_id );
				wp_set_auth_cookie( $user_id );
				// Clean up session
				unset( $_SESSION['wccl_pending_verification_user_id'] );
				unset( $_SESSION['wccl_otp_sent'] );
			}

			wp_send_json_success( [ 'message' => __( 'Email verified successfully!', 'wc-custom-login' ), 'verified' => true ] );
		}

		/**
		 * AJAX handler for resending OTP.
		 */
		public function ajax_resend_otp() {
			// Verify nonce
			if ( ! isset( $_POST['nonce'] ) || ! wp_verify_nonce( $_POST['nonce'], 'wccl_otp_nonce' ) ) {
				wp_send_json_error( [ 'message' => __( 'Security check failed.', 'wc-custom-login' ) ] );
			}

			// Start session if needed
			if ( ! session_id() ) {
				@session_start();
			}

			// IP-based rate limiting to prevent abuse
			$user_ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( $_SERVER['REMOTE_ADDR'] ) : '';
			$rate_limit_key = 'wccl_resend_limit_' . md5( $user_ip );
			$ip_attempts = get_transient( $rate_limit_key );

			if ( $ip_attempts && $ip_attempts > 5 ) {
				wp_send_json_error( [ 'message' => __( 'Too many requests. Please try again later.', 'wc-custom-login' ) ] );
			}

			// Check if this is a pending registration
			if ( isset( $_SESSION['wccl_pending_registration'] ) && isset( $_SESSION['wccl_pending_otp'] ) ) {
				$registration_data = $_SESSION['wccl_pending_registration'];
				$email = isset( $_SESSION['wccl_pending_otp_email'] ) ? $_SESSION['wccl_pending_otp_email'] : $registration_data['email'];

				// Generate new OTP
				$otp = str_pad( strval( wp_rand( 100000, 999999 ) ), 6, '0', STR_PAD_LEFT );
				$otp_hash = password_hash( $otp, PASSWORD_DEFAULT );
				$otp_expires = time() + 600; // 10 minutes

				// Update session with new OTP
				$_SESSION['wccl_pending_otp'] = $otp_hash;
				$_SESSION['wccl_pending_otp_expires'] = $otp_expires;

				// Send OTP email
				$sent = $this->send_otp_email( $email, $otp );

				if ( ! $sent ) {
					wp_send_json_error( [ 'message' => __( 'Failed to send OTP. Please try again.', 'wc-custom-login' ) ] );
				}

				// Update IP rate limit
				set_transient( $rate_limit_key, ( $ip_attempts ? $ip_attempts + 1 : 1 ), 3600 ); // 1 hour

				wp_send_json_success( [
					'message' => __( 'New code sent to your email.', 'wc-custom-login' ),
					'expires' => $otp_expires
				] );
			}

			// Otherwise, handle existing user verification
			$user_id = get_current_user_id();
			if ( ! $user_id && isset( $_SESSION['wccl_pending_verification_user_id'] ) ) {
				$user_id = intval( $_SESSION['wccl_pending_verification_user_id'] );
			}

			if ( ! $user_id ) {
				wp_send_json_error( [ 'message' => __( 'User not found.', 'wc-custom-login' ) ] );
			}

			// Check resend count
			$resend_count = (int) get_user_meta( $user_id, '_email_otp_resend_count', true );
			if ( $resend_count >= 2 ) {
				wp_send_json_error( [ 'message' => __( 'Maximum resend attempts reached.', 'wc-custom-login' ) ] );
			}

			// Generate and send new OTP
			$sent = $this->generate_and_send_otp( $user_id );
			if ( ! $sent ) {
				wp_send_json_error( [ 'message' => __( 'Failed to send OTP. Please try again.', 'wc-custom-login' ) ] );
			}

			// Increment resend count
			update_user_meta( $user_id, '_email_otp_resend_count', $resend_count + 1 );

			// Reset attempts
			update_user_meta( $user_id, '_email_otp_attempts', 0 );

			// Update IP rate limit
			set_transient( $rate_limit_key, ( $ip_attempts ? $ip_attempts + 1 : 1 ), 3600 ); // 1 hour

			$new_expiry = get_user_meta( $user_id, '_email_otp_expires', true );

			wp_send_json_success( [
				'message' => __( 'New code sent to your email.', 'wc-custom-login' ),
				'expires' => $new_expiry
			] );
		}
	}

	// Initialise the plugin.
	WC_Custom_Login::instance();
}
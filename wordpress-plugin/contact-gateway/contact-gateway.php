<?php
/**
 * Plugin Name:       Contact Gateway (Turnstile)
 * Description:       [contact_gateway] shortcode: a Turnstile-protected contact form that relays to a turnstile-contact-gateway service with signed server-to-server requests.
 * Version:           0.2.0
 * Requires at least: 6.4
 * Requires PHP:      8.1
 * License:           MIT
 * Text Domain:       contact-gateway
 *
 * @package ContactGatewayPlugin
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/includes/class-cg-signer.php';

const CG_OPTION  = 'contact_gateway_settings';
const CG_VERSION = '0.2.0';

/**
 * Settings with defaults. The secret can also come from wp-config.php
 * (define( 'CONTACT_GATEWAY_SECRET', '...' )), which keeps it out of the database.
 *
 * @return array{gateway_url:string, secret:string, sitekey:string}
 */
function cg_settings(): array {
	$saved = get_option( CG_OPTION, array() );
	$saved = is_array( $saved ) ? $saved : array();
	$out   = array(
		'gateway_url' => isset( $saved['gateway_url'] ) && is_string( $saved['gateway_url'] ) ? $saved['gateway_url'] : '',
		'secret'      => isset( $saved['secret'] ) && is_string( $saved['secret'] ) ? $saved['secret'] : '',
		'sitekey'     => isset( $saved['sitekey'] ) && is_string( $saved['sitekey'] ) ? $saved['sitekey'] : '',
	);
	if ( defined( 'CONTACT_GATEWAY_SECRET' ) && is_string( CONTACT_GATEWAY_SECRET ) ) {
		$out['secret'] = CONTACT_GATEWAY_SECRET;
	}

	return $out;
}

/*
 * Shortcode. Renders the form markup; assets load only on pages that use it.
 */
add_shortcode(
	'contact_gateway',
	static function (): string {
		$s = cg_settings();
		if ( '' === $s['gateway_url'] || '' === $s['secret'] || '' === $s['sitekey'] ) {
			return current_user_can( 'manage_options' )
				? '<p>' . esc_html__( 'Contact Gateway is not configured yet (Settings > Contact Gateway).', 'contact-gateway' ) . '</p>'
				: '';
		}
		wp_enqueue_script( 'cg-turnstile', 'https://challenges.cloudflare.com/turnstile/v0/api.js', array(), null, array( 'strategy' => 'defer' ) ); // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- Cloudflare requires the unversioned URL.
		wp_enqueue_script( 'cg-form', plugins_url( 'assets/form.js', __FILE__ ), array(), CG_VERSION, array( 'strategy' => 'defer' ) );
		wp_localize_script(
			'cg-form',
			'cgForm',
			array(
				'stampUrl'  => esc_url_raw( rest_url( 'contact-gateway/v1/stamp' ) ),
				'submitUrl' => esc_url_raw( rest_url( 'contact-gateway/v1/submit' ) ),
			)
		);

		ob_start();
		?>
		<form class="cg-form" data-cg-form novalidate>
			<p><label for="cg-name"><?php esc_html_e( 'Name', 'contact-gateway' ); ?></label>
				<input id="cg-name" name="name" autocomplete="name" maxlength="100" required></p>
			<p><label for="cg-email"><?php esc_html_e( 'Email', 'contact-gateway' ); ?></label>
				<input id="cg-email" name="email" type="email" autocomplete="email" maxlength="254" required></p>
			<p><label for="cg-subject"><?php esc_html_e( 'Subject (optional)', 'contact-gateway' ); ?></label>
				<input id="cg-subject" name="subject" maxlength="150"></p>
			<p><label for="cg-message"><?php esc_html_e( 'Message', 'contact-gateway' ); ?></label>
				<textarea id="cg-message" name="message" rows="6" minlength="10" maxlength="5000" required></textarea></p>
			<div aria-hidden="true" style="position:absolute;left:-10000px;width:1px;height:1px;overflow:hidden">
				<label for="cg-website">Leave this empty</label>
				<input id="cg-website" name="website" tabindex="-1" autocomplete="off">
			</div>
			<input type="hidden" name="form_stamp" value="">
			<div class="cf-turnstile" data-sitekey="<?php echo esc_attr( $s['sitekey'] ); ?>"></div>
			<p><button type="submit"><?php esc_html_e( 'Send message', 'contact-gateway' ); ?></button></p>
			<p class="cg-status" role="status" aria-live="polite"></p>
		</form>
		<?php
		return (string) ob_get_clean();
	}
);

/*
 * REST routes. Public by design (it is a contact form): Turnstile, the form stamp and the
 * gateway's rate limits are the protection. Responses are never cached.
 */
add_action(
	'rest_api_init',
	static function (): void {
		register_rest_route(
			'contact-gateway/v1',
			'/stamp',
			array(
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => static function (): WP_REST_Response {
					$response = new WP_REST_Response( array( 'stamp' => CG_Signer::stamp( cg_settings()['secret'], time() ) ) );
					$response->header( 'Cache-Control', 'no-store' );

					return $response;
				},
			)
		);
		register_rest_route(
			'contact-gateway/v1',
			'/submit',
			array(
				'methods'             => 'POST',
				'permission_callback' => '__return_true',
				'callback'            => 'cg_relay',
			)
		);
	}
);

/**
 * Relays one submission to the gateway as a signed request, adding the visitor's IP.
 *
 * @param WP_REST_Request $request Incoming REST request.
 */
function cg_relay( WP_REST_Request $request ): WP_REST_Response {
	$s       = cg_settings();
	$payload = array();
	foreach ( array( 'name', 'email', 'subject', 'message', 'token', 'form_stamp', 'website' ) as $field ) {
		$value             = $request->get_param( $field );
		$payload[ $field ] = is_string( $value ) ? $value : '';
	}
	// The gateway validates everything; we only relay. REMOTE_ADDR is the visitor unless a proxy
	// sits in front of WordPress, in which case configure the web server's real-IP module.
	$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
	if ( false !== filter_var( $ip, FILTER_VALIDATE_IP ) ) {
		$payload['client_ip'] = $ip;
	}

	$body    = (string) wp_json_encode( $payload );
	$headers = array( 'Content-Type' => 'application/json' ) + CG_Signer::headers( $s['secret'], CG_Signer::request_id(), time(), $body );
	$key     = $request->get_header( 'idempotency_key' );
	if ( is_string( $key ) && 1 === preg_match( '/^[A-Za-z0-9_-]{16,64}$/', $key ) ) {
		$headers['Idempotency-Key'] = $key;
	}

	$result = wp_remote_post(
		untrailingslashit( $s['gateway_url'] ) . '/api/contact',
		array(
			'headers'     => $headers,
			'body'        => $body,
			'timeout'     => 8,
			'redirection' => 0,
		)
	);
	if ( is_wp_error( $result ) ) {
		$response = new WP_REST_Response(
			array(
				'ok'      => false,
				'error'   => 'gateway_unreachable',
				'message' => __( 'The message could not be sent right now. Please try again in a minute.', 'contact-gateway' ),
			),
			502
		);
	} else {
		$decoded  = json_decode( wp_remote_retrieve_body( $result ), true );
		$code     = (int) wp_remote_retrieve_response_code( $result );
		$response = new WP_REST_Response( is_array( $decoded ) ? $decoded : array( 'ok' => false, 'error' => 'bad_gateway_response' ), max( 100, min( 599, $code ) ) );
		$retry    = wp_remote_retrieve_header( $result, 'retry-after' );
		if ( is_string( $retry ) && '' !== $retry ) {
			$response->header( 'Retry-After', $retry );
		}
	}
	$response->header( 'Cache-Control', 'no-store' );

	return $response;
}

/*
 * Settings page.
 */
add_action(
	'admin_init',
	static function (): void {
		register_setting(
			'contact_gateway',
			CG_OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => static function ( $input ): array {
					$input = is_array( $input ) ? $input : array();

					return array(
						'gateway_url' => esc_url_raw( is_string( $input['gateway_url'] ?? null ) ? trim( $input['gateway_url'] ) : '', array( 'https', 'http' ) ),
						'secret'      => is_string( $input['secret'] ?? null ) ? trim( $input['secret'] ) : '',
						'sitekey'     => is_string( $input['sitekey'] ?? null ) ? sanitize_text_field( $input['sitekey'] ) : '',
					);
				},
			)
		);
	}
);

add_action(
	'admin_menu',
	static function (): void {
		add_options_page(
			__( 'Contact Gateway', 'contact-gateway' ),
			__( 'Contact Gateway', 'contact-gateway' ),
			'manage_options',
			'contact-gateway',
			static function (): void {
				$s = cg_settings();
				?>
				<div class="wrap">
					<h1><?php esc_html_e( 'Contact Gateway', 'contact-gateway' ); ?></h1>
					<form method="post" action="options.php">
						<?php settings_fields( 'contact_gateway' ); ?>
						<table class="form-table" role="presentation">
							<tr><th scope="row"><label for="cg-url"><?php esc_html_e( 'Gateway URL', 'contact-gateway' ); ?></label></th>
								<td><input id="cg-url" class="regular-text" name="<?php echo esc_attr( CG_OPTION ); ?>[gateway_url]" value="<?php echo esc_attr( $s['gateway_url'] ); ?>" placeholder="https://forms.example.com"></td></tr>
							<tr><th scope="row"><label for="cg-secret"><?php esc_html_e( 'Shared secret', 'contact-gateway' ); ?></label></th>
								<td><input id="cg-secret" class="regular-text" type="password" autocomplete="off" name="<?php echo esc_attr( CG_OPTION ); ?>[secret]" value="<?php echo esc_attr( $s['secret'] ); ?>" <?php disabled( defined( 'CONTACT_GATEWAY_SECRET' ) ); ?>>
								<p class="description"><?php esc_html_e( 'Same value as inbound_secret in the gateway config. Prefer define( "CONTACT_GATEWAY_SECRET", ... ) in wp-config.php.', 'contact-gateway' ); ?></p></td></tr>
							<tr><th scope="row"><label for="cg-sitekey"><?php esc_html_e( 'Turnstile sitekey', 'contact-gateway' ); ?></label></th>
								<td><input id="cg-sitekey" class="regular-text" name="<?php echo esc_attr( CG_OPTION ); ?>[sitekey]" value="<?php echo esc_attr( $s['sitekey'] ); ?>"></td></tr>
						</table>
						<?php submit_button(); ?>
					</form>
				</div>
				<?php
			}
		);
	}
);

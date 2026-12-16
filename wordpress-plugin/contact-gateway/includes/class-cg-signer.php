<?php
/**
 * Signing helpers shared with the gateway. No WordPress calls here, so the gateway's
 * PHPUnit suite loads this file and proves both sides compute identical bytes.
 *
 * @package ContactGatewayPlugin
 */

declare(strict_types=1);

if ( ! class_exists( 'CG_Signer' ) ) {
	/**
	 * Standard Webhooks request signatures and form stamps, as in the gateway's
	 * src/Security/Signature.php and src/Security/FormStamp.php.
	 */
	final class CG_Signer {

		/**
		 * Signature headers for a server-to-server POST.
		 *
		 * @param string $secret Shared inbound secret.
		 * @param string $id     Unique request id (replays are refused by the gateway).
		 * @param int    $time   Unix seconds.
		 * @param string $body   Exact request body bytes.
		 * @return array<string,string>
		 */
		public static function headers( string $secret, string $id, int $time, string $body ): array {
			$mac = hash_hmac( 'sha256', $id . '.' . $time . '.' . $body, $secret, true );

			return array(
				'webhook-id'        => $id,
				'webhook-timestamp' => (string) $time,
				'webhook-signature' => 'v1,' . base64_encode( $mac ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HMAC encoding, not obfuscation.
			);
		}

		/**
		 * Form stamp "v1.<time>.<base64url hmac>" minted with the shared secret.
		 *
		 * @param string $secret Shared inbound secret.
		 * @param int    $time   Unix seconds when the form was shown.
		 */
		public static function stamp( string $secret, int $time ): string {
			$payload = 'v1.' . $time;
			$mac     = hash_hmac( 'sha256', $payload, $secret, true );

			return $payload . '.' . rtrim( strtr( base64_encode( $mac ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		}

		/** Random request id for webhook-id. */
		public static function request_id(): string {
			return 'wp_' . bin2hex( random_bytes( 12 ) );
		}
	}
}

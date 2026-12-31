<?php
/**
 * AbacatePay webhook receiver.
 *
 * @package AbacatePay_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Receives the transparent.* events sent to /wc-api/abacatepay_wc_webhook and hands them to the gateway
 * the order was paid with (see AbacatePay_WC_Gateway::handle_webhook_event()).
 *
 * AbacatePay delivers in one of two formats, chosen by the date the webhook was created:
 * - Standard Webhooks (created from 2027-03-01): the webhook-signature HMAC, made with the webhook secret.
 * - Legacy: the webhookSecret query parameter proves it came from AbacatePay and the X-Webhook-Signature HMAC
 *   proves the body was not changed.
 *
 * @see https://docs.abacatepay.com/pages/webhooks/security
 */
final class AbacatePay_WC_Webhook {

	const ENDPOINT = 'abacatepay_wc_webhook';

	/**
	 * Public key AbacatePay uses to sign webhook bodies with HMAC-SHA256.
	 */
	const SIGNATURE_KEY = 't9dXRhHHo3yDEj5pVDYz0frf7q6bMKyMRmxxCPIPp3RCplBfXRxqlC6ZpiWmOqj4L63qEaeUOtrCI8P0VMUgo6iIga2ri9ogaHFs0WIIywSMg0q7RmBfybe1E5XJcfC4IW3alNqym0tXoAKkzvfEjZxV6bE0oG2zJrNNYmUCKZyV0KZ3JS8Votf9EAWWYdiDkMkpbMdPggfh1EqHlVkMiTady6jOR3hyzGEHrIz2Ret0xHKMbiqkr9HS1JhNHDX9';

	/**
	 * Maximum age (and clock skew) of a Standard Webhooks delivery, in seconds.
	 */
	const TOLERANCE = 300;

	/**
	 * Registers the endpoint.
	 */
	public static function init() {
		add_action( 'woocommerce_api_' . self::ENDPOINT, array( self::class, 'handle' ) );
	}

	/**
	 * URL to register in the AbacatePay dashboard.
	 *
	 * @return string
	 */
	public static function url() {
		return WC()->api_request_url( self::ENDPOINT );
	}

	/**
	 * Entry point.
	 */
	public static function handle() {
		$body = (string) file_get_contents( 'php://input' );

		$stored = AbacatePay_WC_Gateway::get_shared_setting( 'webhook_secret' );

		if ( '' !== self::header( 'WEBHOOK_SIGNATURE' ) ) {
			if ( ! self::is_valid_standard_signature( $body, $stored ) ) {
				AbacatePay_WC_Logger::warning( 'Webhook rejected: invalid webhook-signature.' );
				self::respond( 401, 'invalid signature' );
			}
		} else {
			self::authenticate_legacy( $body, $stored );
		}

		$payload = json_decode( $body, true );

		// Standard Webhooks names the event in "type" and the delivery in the webhook-id header.
		$event = '';
		if ( is_array( $payload ) ) {
			$event = isset( $payload['event'] ) ? $payload['event'] : ( isset( $payload['type'] ) ? $payload['type'] : '' );
		}

		if ( ! is_string( $event ) || '' === $event ) {
			self::respond( 400, 'invalid payload' );
		}

		$charge = isset( $payload['data']['transparent'] ) && is_array( $payload['data']['transparent'] ) ? $payload['data']['transparent'] : array();
		$reason = isset( $payload['data']['reason'] ) && is_string( $payload['data']['reason'] ) ? $payload['data']['reason'] : '';

		AbacatePay_WC_Logger::debug(
			'Webhook received',
			array(
				'id'     => isset( $payload['id'] ) ? $payload['id'] : self::header( 'WEBHOOK_ID' ),
				'event'  => $event,
				'charge' => isset( $charge['id'] ) ? $charge['id'] : null,
				'status' => isset( $charge['status'] ) ? $charge['status'] : null,
			)
		);

		if ( 0 !== strpos( $event, 'transparent.' ) ) {
			self::respond( 200, 'ignored' );
		}

		$order   = self::find_order( $charge );
		$gateway = $order ? AbacatePay_WC::gateway( $order->get_payment_method() ) : null;

		if ( ! $order || ! $gateway ) {
			// Not ours (another integration on the same AbacatePay account, or a deleted order). 2xx stops retries.
			self::respond( 200, 'order not found' );
		}

		$gateway->handle_webhook_event( $event, $charge, $reason, $order );

		self::respond( 200, 'ok' );
	}

	/**
	 * Finds the order from the metadata sent at charge creation, and checks the charge really belongs to it.
	 *
	 * @param array $charge data.transparent.
	 * @return WC_Order|null
	 */
	private static function find_order( array $charge ) {
		$charge_id = isset( $charge['id'] ) ? (string) $charge['id'] : '';
		$order_id  = isset( $charge['metadata']['wcOrderId'] ) ? absint( $charge['metadata']['wcOrderId'] ) : 0;

		if ( ! $order_id && isset( $charge['externalId'] ) && preg_match( '/^wc-(\d+)-/', (string) $charge['externalId'], $matches ) ) {
			$order_id = (int) $matches[1];
		}

		$order = $order_id ? wc_get_order( $order_id ) : null;

		if ( ! $order instanceof WC_Order ) {
			return null;
		}

		return AbacatePay_WC_Gateway::order_has_charge( $order, $charge_id ) ? $order : null;
	}

	/**
	 * Checks a legacy delivery: the webhookSecret query parameter and X-Webhook-Signature. Answers 401 and stops
	 * when either is wrong.
	 *
	 * @param string $body   Raw request body.
	 * @param string $stored Webhook secret from the settings.
	 */
	private static function authenticate_legacy( $body, $stored ) {
		$secret = isset( $_GET['webhookSecret'] ) ? sanitize_text_field( wp_unslash( $_GET['webhookSecret'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Server-to-server request, authenticated by the webhook secret.

		if ( '' === $stored || ! hash_equals( $stored, $secret ) ) {
			AbacatePay_WC_Logger::warning( 'Webhook rejected: invalid webhookSecret.' );
			self::respond( 401, 'invalid secret' );
		}

		if ( ! self::is_valid_signature( $body ) ) {
			AbacatePay_WC_Logger::warning( 'Webhook rejected: invalid X-Webhook-Signature.' );
			self::respond( 401, 'invalid signature' );
		}
	}

	/**
	 * Checks a Standard Webhooks delivery: webhook-signature is "v1,<base64>" (space-separated when there are
	 * several), the HMAC-SHA256 of "{webhook-id}.{webhook-timestamp}.{body}" made with the webhook secret.
	 *
	 * @param string $body   Raw request body.
	 * @param string $secret Webhook secret from the settings.
	 * @return bool
	 */
	private static function is_valid_standard_signature( $body, $secret ) {
		$id        = self::header( 'WEBHOOK_ID' );
		$timestamp = self::header( 'WEBHOOK_TIMESTAMP' );

		if ( '' === $id || ! ctype_digit( $timestamp ) || abs( time() - (int) $timestamp ) > self::TOLERANCE ) {
			return false;
		}

		// After "whsec_" the secret is base64; otherwise its bytes are the key.
		$key = 0 === strpos( $secret, 'whsec_' ) ? (string) base64_decode( strtr( substr( $secret, 6 ), '-_', '+/' ) ) : $secret; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode

		// An empty key would let anyone sign.
		if ( '' === $key ) {
			return false;
		}

		$expected = 'v1,' . base64_encode( hash_hmac( 'sha256', $id . '.' . $timestamp . '.' . $body, $key, true ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode

		foreach ( explode( ' ', self::header( 'WEBHOOK_SIGNATURE' ) ) as $signature ) {
			if ( hash_equals( $expected, $signature ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Reads a request header.
	 *
	 * @param string $name Name as in $_SERVER, without the HTTP_ prefix.
	 * @return string Empty when absent.
	 */
	private static function header( $name ) {
		return isset( $_SERVER[ 'HTTP_' . $name ] ) ? trim( (string) wp_unslash( $_SERVER[ 'HTTP_' . $name ] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compared or signed as it arrived.
	}

	/**
	 * Checks X-Webhook-Signature: base64 HMAC-SHA256 of the raw body.
	 *
	 * @param string $body Raw request body.
	 * @return bool
	 */
	private static function is_valid_signature( $body ) {
		$signature = self::header( 'X_WEBHOOK_SIGNATURE' );
		$key       = (string) apply_filters( 'abacatepay_wc_webhook_signature_key', self::SIGNATURE_KEY );
		$expected  = base64_encode( hash_hmac( 'sha256', $body, $key, true ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode

		return '' !== $signature && hash_equals( $expected, $signature );
	}

	/**
	 * Sends the response and stops.
	 *
	 * @param int    $status  HTTP status.
	 * @param string $message Short message, only useful in the AbacatePay webhook logs.
	 */
	private static function respond( $status, $message ) {
		wp_send_json( array( 'message' => $message ), $status );
	}
}

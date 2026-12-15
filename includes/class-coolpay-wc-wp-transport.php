<?php
/**
 * HTTP transport for the CoolPay library through the WordPress HTTP API.
 *
 * @package CoolPay_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

use CoolPay\Exception\NetworkException;
use CoolPay\Http\Request;
use CoolPay\Http\Response;
use CoolPay\Http\TransportInterface;

/**
 * Sends CoolPay API requests with wp_remote_request(), so the proxy settings of WordPress
 * (WP_PROXY_HOST and friends) and its CA bundle apply.
 */
final class CoolPay_WC_WP_Transport implements TransportInterface {

	/**
	 * Sends one request.
	 *
	 * @param Request $request Request.
	 * @return Response
	 * @throws NetworkException When no HTTP response was received.
	 */
	public function send( Request $request ): Response {
		$headers    = $request->getHeaders();
		$user_agent = $request->getHeader( 'User-Agent' );
		foreach ( array_keys( $headers ) as $name ) {
			if ( 0 === strcasecmp( $name, 'User-Agent' ) ) {
				unset( $headers[ $name ] );
			}
		}

		$args = array(
			'method'      => $request->getMethod(),
			'headers'     => $headers,
			'timeout'     => max( 1, (int) ceil( $request->getTimeout() ) ),
			'redirection' => 0,
			'httpversion' => '1.1',
			'blocking'    => true,
			'decompress'  => true,
		);
		if ( null !== $user_agent ) {
			$args['user-agent'] = $user_agent;
		}
		if ( null !== $request->getBody() ) {
			$args['body'] = $request->getBody();
		}

		$result = wp_remote_request( $request->getUrl(), $args );
		if ( is_wp_error( $result ) ) {
			throw new NetworkException( 'CoolPay API request failed: ' . esc_html( $result->get_error_message() ) );
		}

		$raw_headers = wp_remote_retrieve_headers( $result );
		$headers_out = array();
		if ( is_object( $raw_headers ) && method_exists( $raw_headers, 'getAll' ) ) {
			$headers_out = $raw_headers->getAll();
		} elseif ( is_array( $raw_headers ) ) {
			$headers_out = $raw_headers;
		}

		return new Response( (int) wp_remote_retrieve_response_code( $result ), $headers_out, (string) wp_remote_retrieve_body( $result ) );
	}
}

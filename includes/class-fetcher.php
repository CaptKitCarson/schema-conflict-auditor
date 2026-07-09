<?php
/**
 * Fetcher — pulls rendered HTML for a given URL via WP HTTP API.
 * Returns raw HTML string or WP_Error on failure.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class SCA_Fetcher {

	/**
	 * Fetch the rendered HTML of a URL.
	 *
	 * @param string $url Absolute URL to fetch.
	 * @return string|WP_Error HTML body or error.
	 */
	public function fetch( $url ) {
		$args = array(
			'timeout'     => 20,
			'redirection' => 5,
			'user-agent'  => 'SchemaConflictAuditor/' . SCA_VERSION . ' (+https://kitmobley.com/plugins/schema-conflict-auditor/)',
			'headers'     => array(
				'Accept'          => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
				'Accept-Language' => 'en-US,en;q=0.5',
			),
			'sslverify'   => true,
		);

		$response = wp_remote_get( $url, $args );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = wp_remote_retrieve_response_code( $response );
		if ( $code < 200 || $code >= 400 ) {
			return new WP_Error(
				'sca_http_error',
				sprintf( __( 'HTTP %d returned for %s', 'schema-conflict-auditor' ), $code, $url )
			);
		}

		$body = wp_remote_retrieve_body( $response );
		if ( empty( $body ) ) {
			return new WP_Error( 'sca_empty_body', __( 'Empty response body.', 'schema-conflict-auditor' ) );
		}

		return $body;
	}
}

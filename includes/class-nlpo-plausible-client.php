<?php
/**
 * NLPO Plausible Client
 *
 * @package NLPO_API
 */

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Client for Plausible Analytics API integration.
 *
 * Uses WordPress HTTP API with parallel requests via Requests library.
 * All pageviews are cached in a single transient.
 */
final class NLPO_Plausible_Client {

	/**
	 * Cache key for pageviews transient.
	 */
	private const string CACHE_KEY = 'nlpo_all_pageviews';

	/**
	 * Batch size for parallel requests.
	 */
	private const int BATCH_SIZE = 25;

	/**
	 * Fetches pageviews for multiple pages.
	 * Uses cache where possible, fetches missing paths in parallel.
	 *
	 * @param array<int, array{path: string, date: string}> $page_data Array of path and date pairs.
	 * @return array<string, int> Associative array of page_path => pageviews.
	 */
	public function fetch_pageviews_batch( array $page_data ): array {
		$plausible_token = NLPO_Settings::get( 'plausible_token' );

		if ( '' === $plausible_token ) {
			NLPO_Logger::error( 'Plausible API token not configured' );
			return array_fill_keys( array_column( $page_data, 'path' ), 0 );
		}

		$cached        = get_transient( self::CACHE_KEY );
		$all_pageviews = is_array( $cached ) ? array_filter( $cached, 'is_int' ) : [];

		$uncached = array_filter(
			$page_data,
			static fn( array $item ): bool => ! isset( $all_pageviews[ $item['path'] ] ),
		);

		$cached_count   = count( $page_data ) - count( $uncached );
		$uncached_count = count( $uncached );

		NLPO_Logger::debug(
			'Plausible cache status',
			[
				'cached'   => $cached_count,
				'uncached' => $uncached_count,
			],
		);

		if ( [] !== $uncached ) {
			$fetched = $this->fetch_in_batches( $uncached );

			$all_pageviews  = [ ...$all_pageviews, ...$fetched ];
			$cache_duration = (int) NLPO_Settings::get( 'cache_expiration' );

			set_transient( self::CACHE_KEY, $all_pageviews, $cache_duration );

			NLPO_Logger::debug( 'Plausible API requests completed', [ 'fetched' => count( $fetched ) ] );
		}

		$results = [];
		foreach ( $page_data as $item ) {
			$results[ $item['path'] ] = $all_pageviews[ $item['path'] ] ?? 0;
		}

		return $results;
	}

	/**
	 * Executes parallel requests in batches to avoid overwhelming the API.
	 *
	 * @param array<int, array{path: string, date: string}> $page_data Array of path and date pairs.
	 * @return array<string, int> Associative array of page_path => pageviews.
	 */
	private function fetch_in_batches( array $page_data ): array {
		$results = [];

		foreach ( array_chunk( $page_data, self::BATCH_SIZE ) as $batch ) {
			$results = [ ...$results, ...$this->fetch_batch( $batch ) ];
		}

		return $results;
	}

	/**
	 * Executes a batch of requests in parallel via WordPress HTTP API.
	 *
	 * @param array<int, array{path: string, date: string}> $page_data Array of path and date pairs.
	 * @return array<string, int> Associative array of page_path => pageviews.
	 */
	private function fetch_batch( array $page_data ): array {
		$requests = [];
		$results  = [];

		$base_url = (string) NLPO_Settings::get( 'plausible_base_url' );
		$site_id  = (string) NLPO_Settings::get( 'plausible_site_id' );
		$token    = (string) NLPO_Settings::get( 'plausible_token' );

		foreach ( $page_data as $item ) {
			$path      = $item['path'];
			$from_date = $item['date'];

			$url = sprintf(
				'%s/v1/stats/aggregate?site_id=%s&period=custom&date=%s,%s&filters=event:page==%s&metrics=pageviews',
				rtrim( $base_url, '/' ),
				rawurlencode( $site_id ),
				$from_date,
				gmdate( 'Y-m-d' ),
				rawurlencode( $path ),
			);

			$requests[ $path ] = [
				'url'     => $url,
				'headers' => [
					'Authorization' => 'Bearer ' . $token,
				],
			];
		}

		// Execute parallel requests via Requests library.
		$responses = \WpOrg\Requests\Requests::request_multiple( $requests, [ 'timeout' => 15 ] );

		foreach ( array_keys( $requests ) as $path ) {
			$results[ $path ] = $this->parse_response( $responses[ $path ] ?? null, $path );
		}

		return $results;
	}

	/**
	 * Parses a Plausible API response and extracts pageviews.
	 *
	 * @param mixed  $response The response object from the request.
	 * @param string $path The page path for error logging.
	 * @return int The number of pageviews, or 0 on failure.
	 */
	private function parse_response( mixed $response, string $path ): int {
		if ( ! is_object( $response ) ) {
			return 0;
		}

		$is_success  = ! empty( $response->success );
		$body        = $response->body ?? '';
		$status_code = $response->status_code ?? 0;

		if ( ! $is_success ) {
			NLPO_Logger::error(
				'Plausible request failed',
				[
					'path'   => $path,
					'status' => $status_code,
				],
			);
			return 0;
		}

		if ( ! is_string( $body ) || ! json_validate( $body ) ) {
			NLPO_Logger::error(
				'Invalid JSON response from Plausible',
				[ 'path' => $path ],
			);
			return 0;
		}

		$data      = json_decode( $body, true );
		$results   = is_array( $data ) ? ( $data['results'] ?? null ) : null;
		$pageviews = is_array( $results ) ? ( $results['pageviews'] ?? null ) : null;
		$value     = is_array( $pageviews ) ? ( $pageviews['value'] ?? null ) : null;

		return is_numeric( $value ) ? (int) $value : 0;
	}
}

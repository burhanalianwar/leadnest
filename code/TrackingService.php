<?php
/**
 * Tracked links and attribution (spec 6.6).
 *
 * A click never tells us who someone is: it records an anonymous visit against the
 * ln_vid cookie. When that visitor later becomes a lead (form now; website chat when
 * the widget exists), their visits are marked converted and the lead is credited to
 * the link's product, channel and post (last click wins).
 *
 * @package LeadNest
 */

namespace LeadNest\Services;

use LeadNest\Events;
use LeadNest\Exceptions\NotFoundException;
use LeadNest\Exceptions\ValidationException;
use LeadNest\Installer;
use LeadNest\Models\LinkVisit;
use LeadNest\Models\Product;
use LeadNest\Models\TrackedLink;
use LeadNest\Support\Clock;

defined( 'ABSPATH' ) || exit;

class TrackingService {

	const CODE_LENGTH = 6;

	/** No 0/o, 1/l/i: codes get typed from screenshots and printed cards. */
	const CODE_ALPHABET = 'abcdefghjkmnpqrstuvwxyz23456789';

	/** A click counts toward a lead that converts within this many days. */
	const ATTRIBUTION_DAYS = 30;

	/** Link-preview fetchers and crawlers: redirected, but not counted as visits. */
	const BOT_PATTERN = '/bot|crawl|spider|slurp|facebookexternalhit|whatsapp|telegram|preview|curl|wget|python-requests/i';

	// Links.

	public function create_link( int $product_id, array $input ): array {
		$product = Product::find( $product_id );
		if ( ! $product ) {
			throw NotFoundException::for( __( 'Product', 'leadnest' ), $product_id );
		}
		$channel = sanitize_key( (string) ( $input['channel'] ?? 'instagram' ) );
		if ( ! in_array( $channel, TrackedLink::CHANNELS, true ) ) {
			throw ValidationException::field( 'channel', __( 'Choose Instagram, Facebook, WhatsApp or Other.', 'leadnest' ) );
		}
		$destination = trim( (string) ( $input['destination_url'] ?? '' ) );
		if ( '' !== $destination && ! self::is_http_url( $destination ) ) {
			throw ValidationException::field( 'destination_url', __( 'Enter a full web address starting with https://', 'leadnest' ) );
		}
		$post_ref = preg_replace( '/[^A-Za-z0-9_.:-]/', '', (string) ( $input['post_ref'] ?? '' ) );

		$id = TrackedLink::insert(
			array(
				'code'            => $this->unique_code(),
				'product_id'      => $product_id,
				'channel'         => $channel,
				'post_ref'        => '' === $post_ref ? null : substr( $post_ref, 0, 191 ),
				'destination_url' => '' === $destination ? null : esc_url_raw( $destination ),
				'clicks'          => 0,
			)
		);
		return $this->present( TrackedLink::find( $id ) );
	}

	/**
	 * One link per social channel for a new product, so it is ready to share.
	 */
	public function ensure_channel_links( int $product_id ): void {
		foreach ( array( 'instagram', 'facebook', 'whatsapp' ) as $channel ) {
			if ( ! TrackedLink::first( array( 'product_id' => $product_id, 'channel' => $channel ) ) ) {
				$this->create_link( $product_id, array( 'channel' => $channel ) );
			}
		}
	}

	public function delete_link( int $id ): void {
		if ( ! TrackedLink::find( $id ) ) {
			throw NotFoundException::for( __( 'Link', 'leadnest' ), $id );
		}
		LinkVisit::delete_where( array( 'tracked_link_id' => $id ) );
		TrackedLink::delete( $id );
	}

	/** @return array[] With URL and stats. */
	public function links_for_product( int $product_id ): array {
		$links = TrackedLink::where( array( 'product_id' => $product_id ), 'id ASC' );
		$stats = $this->link_stats( array_column( $links, 'id' ) );
		return array_map( fn( $link ) => $this->present( $link, $stats[ $link['id'] ] ?? null ), $links );
	}

	/**
	 * Public short URL. Pretty permalinks give /go/{code}; plain permalinks fall back to
	 * a query string so links work on any WordPress setup.
	 */
	public static function url_for( string $code ): string {
		return get_option( 'permalink_structure' )
			? home_url( '/go/' . $code )
			: add_query_arg( 'leadnest_go', $code, home_url( '/' ) );
	}

	/**
	 * Where a click lands, with UTM tags so the landing page (and our form) know the source.
	 */
	public function destination( array $link ): string {
		$product = $link['product_id'] ? Product::find( $link['product_id'] ) : null;
		$base    = $link['destination_url'] ?: ( $product['page_url'] ?? '' ) ?: home_url( '/' );
		$args    = array(
			'utm_source'   => $link['channel'],
			'utm_medium'   => 'social',
			'utm_campaign' => $product ? sanitize_title( $product['name'] ) : 'leadnest',
			'utm_content'  => $link['post_ref'] ?: $link['code'],
		);
		// Pre-selects the product in LeadNest forms on the landing page.
		if ( $product ) {
			$args['ln_product'] = $product['id'];
		}
		return add_query_arg( array_map( 'rawurlencode', $args ), $base );
	}

	// Visits and attribution.

	/**
	 * @return bool Whether it was counted (bots and link previews are not).
	 */
	public function record_visit( array $link, string $visitor_id, string $user_agent = '', string $ip = '' ): bool {
		if ( '' === $user_agent || preg_match( self::BOT_PATTERN, $user_agent ) ) {
			return false;
		}
		TrackedLink::increment_clicks( $link['id'] );
		LinkVisit::insert(
			array(
				'tracked_link_id' => $link['id'],
				'visitor_id'      => $visitor_id,
				'ip_hash'         => '' === $ip ? null : hash_hmac( 'sha256', $ip, wp_salt( 'nonce' ) ),
				'user_agent'      => mb_substr( sanitize_text_field( $user_agent ), 0, 255 ),
				'visited_at'      => Clock::now(),
			)
		);
		return true;
	}

	/**
	 * The visitor's most recent tracked click within the attribution window.
	 *
	 * @return array{link:array,product:?array,visited_at:string}|null
	 */
	public function last_touch( string $visitor_id ): ?array {
		global $wpdb;
		if ( ! self::is_visitor_id( $visitor_id ) ) {
			return null;
		}
		$visits = LinkVisit::table();
		$row    = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT tracked_link_id, visited_at FROM {$visits} WHERE visitor_id = %s AND visited_at >= %s ORDER BY visited_at DESC, id DESC LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$visitor_id,
				Clock::ago( self::ATTRIBUTION_DAYS * DAY_IN_SECONDS )
			),
			ARRAY_A
		);
		$link = $row ? TrackedLink::find( (int) $row['tracked_link_id'] ) : null;
		if ( ! $link ) {
			return null;
		}
		return array(
			'link'       => $link,
			'product'    => $link['product_id'] ? Product::find( $link['product_id'] ) : null,
			'visited_at' => $row['visited_at'],
		);
	}

	/**
	 * Credits the visitor's unconverted clicks to the new lead and fires LINK_CONVERTED.
	 */
	public function mark_converted( string $visitor_id, array $contact, array $touch ): void {
		global $wpdb;
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE ' . LinkVisit::table() . ' SET converted_contact_id = %d, updated_at = %s WHERE visitor_id = %s AND converted_contact_id IS NULL', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name only.
				$contact['id'],
				Clock::now(),
				$visitor_id
			)
		);
		do_action( Events::LINK_CONVERTED, $contact, $touch['link'], $touch['product'] );
	}

	/**
	 * Summary rows for the tracked-link attribution, for contacts and timelines.
	 */
	public static function touch_summary( array $touch ): array {
		return array_filter(
			array(
				'code'    => $touch['link']['code'],
				'channel' => $touch['link']['channel'],
				'post'    => $touch['link']['post_ref'],
				'product' => $touch['product']['name'] ?? null,
			)
		);
	}

	// Stats.

	/**
	 * @param int[] $link_ids
	 * @return array<int,array{clicks:int,visitors:int,conversions:int}>
	 */
	public function link_stats( array $link_ids ): array {
		global $wpdb;
		$ids = array_filter( array_map( 'intval', $link_ids ) );
		if ( ! $ids ) {
			return array();
		}
		$visits       = LinkVisit::table();
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$rows         = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name and placeholders only.
			$wpdb->prepare( "SELECT tracked_link_id, COUNT(*) clicks, COUNT(DISTINCT visitor_id) visitors, COUNT(DISTINCT converted_contact_id) conversions FROM {$visits} WHERE tracked_link_id IN ({$placeholders}) GROUP BY tracked_link_id", $ids ),
			ARRAY_A
		);
		$out = array();
		foreach ( $rows as $row ) {
			$out[ (int) $row['tracked_link_id'] ] = array(
				'clicks'      => (int) $row['clicks'],
				'visitors'    => (int) $row['visitors'],
				'conversions' => (int) $row['conversions'],
			);
		}
		return $out;
	}

	/**
	 * Totals, per channel and per product (spec: "clicks and conversions per product and
	 * per channel").
	 */
	public function stats(): array {
		global $wpdb;
		$visits = LinkVisit::table();
		$links  = TrackedLink::table();

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names only.
		$group = static fn( string $column ) => $wpdb->get_results(
			"SELECT {$column} AS k, COUNT(v.id) clicks, COUNT(DISTINCT v.visitor_id) visitors, COUNT(DISTINCT v.converted_contact_id) conversions
			FROM {$links} l LEFT JOIN {$visits} v ON v.tracked_link_id = l.id GROUP BY {$column}",
			ARRAY_A
		);
		$by_channel = $group( 'l.channel' );
		$by_product = $group( 'l.product_id' );
		$totals     = $wpdb->get_row( "SELECT COUNT(*) clicks, COUNT(DISTINCT visitor_id) visitors, COUNT(DISTINCT converted_contact_id) conversions FROM {$visits}", ARRAY_A );
		// phpcs:enable

		$cast = static fn( array $row ) => array(
			'clicks'      => (int) $row['clicks'],
			'visitors'    => (int) $row['visitors'],
			'conversions' => (int) $row['conversions'],
		);
		$channels = array();
		foreach ( $by_channel as $row ) {
			$channels[ $row['k'] ] = $cast( $row );
		}
		$products = array();
		foreach ( $by_product as $row ) {
			if ( $row['k'] ) {
				$products[ (int) $row['k'] ] = $cast( $row );
			}
		}
		return array(
			'totals'   => $cast( $totals ),
			'channels' => (object) $channels,
			'products' => (object) $products,
		);
	}

	/**
	 * Contacts a product's links converted, newest first.
	 *
	 * @return array[] {contact_id, name, source, channel, converted_at}
	 */
	public function conversions_for_product( int $product_id, int $limit = 20 ): array {
		global $wpdb;
		$visits   = LinkVisit::table();
		$links    = TrackedLink::table();
		$contacts = Installer::table( 'contacts' );
		return array_map(
			static fn( $row ) => array(
				'contact_id'   => (int) $row['contact_id'],
				'name'         => $row['name'],
				'channel'      => $row['channel'],
				'converted_at' => Clock::to_iso( $row['converted_at'] ),
			),
			$wpdb->get_results(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names only.
					"SELECT c.id contact_id, c.name, l.channel, MAX(v.updated_at) converted_at FROM {$visits} v
					INNER JOIN {$links} l ON l.id = v.tracked_link_id INNER JOIN {$contacts} c ON c.id = v.converted_contact_id
					WHERE l.product_id = %d GROUP BY c.id, c.name, l.channel ORDER BY converted_at DESC LIMIT %d",
					$product_id,
					$limit
				),
				ARRAY_A
			)
		);
	}

	public function present( array $link, ?array $stats = null ): array {
		$link['url']   = self::url_for( $link['code'] );
		$link['stats'] = $stats ?? array(
			'clicks'      => 0,
			'visitors'    => 0,
			'conversions' => 0,
		);
		return $link;
	}

	public static function is_visitor_id( string $value ): bool {
		return (bool) preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $value );
	}

	public static function is_http_url( string $url ): bool {
		$scheme = wp_parse_url( $url, PHP_URL_SCHEME );
		return in_array( $scheme, array( 'http', 'https' ), true ) && (bool) wp_parse_url( $url, PHP_URL_HOST );
	}

	private function unique_code(): string {
		$max = strlen( self::CODE_ALPHABET ) - 1;
		for ( $attempt = 0; $attempt < 10; $attempt++ ) {
			$code = '';
			for ( $i = 0; $i < self::CODE_LENGTH; $i++ ) {
				$code .= self::CODE_ALPHABET[ random_int( 0, $max ) ];
			}
			if ( ! TrackedLink::find_by_code( $code ) ) {
				return $code;
			}
		}
		throw new \RuntimeException( 'LeadNest: could not generate a unique link code.' );
	}
}

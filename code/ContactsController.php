<?php
/**
 * /contacts — list, CRUD, bulk actions, CSV import/export, timeline and notes.
 *
 * @package LeadNest
 */

namespace LeadNest\Rest;

use LeadNest\Models\Contact;
use LeadNest\Models\Deal;
use LeadNest\Services\ActivityService;
use LeadNest\Services\ContactCsvService;
use LeadNest\Services\LeadService;
use LeadNest\Support\Clock;
use LeadNest\Support\Sources;
use WP_REST_Request;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

class ContactsController extends Controller {

	private LeadService $leads;
	private ActivityService $activities;

	public function __construct() {
		$this->leads      = new LeadService();
		$this->activities = new ActivityService();
	}

	public function register_routes(): void {
		$ns = Routes::NAMESPACE;

		register_rest_route(
			$ns,
			'/contacts',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'index' ),
					'permission_callback' => array( $this, 'can_access' ),
					'args'                => $this->filter_schema() + $this->pagination_schema() + array(
						'sort' => array(
							'type' => 'string',
							'enum' => array_keys( Contact::SORTS ),
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create' ),
					'permission_callback' => array( $this, 'can_access' ),
				),
			)
		);

		register_rest_route(
			$ns,
			'/contacts/meta',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'meta' ),
				'permission_callback' => array( $this, 'can_access' ),
			)
		);

		register_rest_route(
			$ns,
			'/contacts/bulk',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'bulk' ),
				// Tagging and assigning are everyday work; deleting needs a CRM admin.
				'permission_callback' => fn( WP_REST_Request $request ) => 'delete' === $request['action'] ? $this->can_manage() : $this->can_access(),
				'args'                => array(
					'action' => array(
						'type'     => 'string',
						'enum'     => array( 'tag', 'untag', 'assign', 'delete' ),
						'required' => true,
					),
					'ids'    => array(
						'type'     => 'array',
						'items'    => array( 'type' => 'integer' ),
						'required' => true,
					),
				),
			)
		);

		register_rest_route(
			$ns,
			'/contacts/export',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'export' ),
				'permission_callback' => array( $this, 'can_access' ),
				'args'                => $this->filter_schema(),
			)
		);

		register_rest_route(
			$ns,
			'/contacts/import',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'import' ),
				'permission_callback' => array( $this, 'can_manage' ),
			)
		);

		register_rest_route(
			$ns,
			'/contacts/(?P<id>\d+)',
			array(
				'args' => $this->id_arg(),
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'show' ),
					'permission_callback' => array( $this, 'can_access' ),
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update' ),
					'permission_callback' => array( $this, 'can_access' ),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete' ),
					'permission_callback' => array( $this, 'can_manage' ),
				),
			)
		);

		register_rest_route(
			$ns,
			'/contacts/(?P<id>\d+)/timeline',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'timeline' ),
				'permission_callback' => array( $this, 'can_access' ),
				'args'                => $this->id_arg() + $this->pagination_schema(),
			)
		);

		register_rest_route(
			$ns,
			'/contacts/(?P<id>\d+)/notes',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'add_note' ),
				'permission_callback' => array( $this, 'can_access' ),
				'args'                => $this->id_arg(),
			)
		);
	}

	public function index( WP_REST_Request $request ) {
		return $this->respond(
			function () use ( $request ) {
				[ $page, $per_page ] = $this->page_args( $request );
				$result              = Contact::search( $this->filters( $request ), (string) $request->get_param( 'sort' ), $page, $per_page );
				$summaries           = Deal::summaries_for_contacts( array_column( $result['items'], 'id' ) );
				foreach ( $result['items'] as &$contact ) {
					$contact['deal_summary'] = $summaries[ $contact['id'] ] ?? null;
				}
				return $this->paginated( $result['items'], $result['total'], $page, $per_page );
			}
		);
	}

	public function meta() {
		return $this->respond(
			static fn() => array(
				'cities'  => Contact::cities(),
				'tags'    => Contact::all_tags(),
				'sources' => Sources::ALL,
			)
		);
	}

	public function create( WP_REST_Request $request ) {
		return $this->respond( fn() => $this->leads->create( $this->body( $request ) )['contact'], 201 );
	}

	public function show( WP_REST_Request $request ) {
		return $this->respond( fn() => $this->leads->get( (int) $request['id'] ) );
	}

	public function update( WP_REST_Request $request ) {
		return $this->respond( fn() => $this->leads->update( (int) $request['id'], $this->body( $request ) ) );
	}

	public function delete( WP_REST_Request $request ) {
		return $this->respond(
			function () use ( $request ) {
				$this->leads->delete( (int) $request['id'] );
				return array( 'deleted' => true );
			}
		);
	}

	public function bulk( WP_REST_Request $request ) {
		return $this->respond(
			function () use ( $request ) {
				$ids  = (array) $request['ids'];
				$tags = (array) ( $request['tags'] ?? array() );

				switch ( $request['action'] ) {
					case 'tag':
						return array( 'changed' => $this->leads->bulk_tag( $ids, $tags ) );
					case 'untag':
						return array( 'changed' => $this->leads->bulk_tag( $ids, array(), $tags ) );
					case 'assign':
						return array( 'changed' => $this->leads->bulk_assign( $ids, $request['owner_user_id'] ?? null ) );
					default: // delete (permission_callback already required leadnest_manage).
						$ids = array_slice( array_filter( array_map( 'intval', $ids ) ), 0, LeadService::BULK_LIMIT );
						foreach ( $ids as $id ) {
							$this->leads->delete( $id );
						}
						return array( 'changed' => count( $ids ) );
				}
			}
		);
	}

	public function export( WP_REST_Request $request ) {
		return $this->respond( fn() => ( new ContactCsvService( $this->leads ) )->export( $this->filters( $request ) ) );
	}

	public function import( WP_REST_Request $request ) {
		return $this->respond(
			function () use ( $request ) {
				$files = $request->get_file_params();
				return ( new ContactCsvService( $this->leads ) )->import( $files['file'] ?? array() );
			}
		);
	}

	public function timeline( WP_REST_Request $request ) {
		return $this->respond(
			function () use ( $request ) {
				$id = (int) $request['id'];
				$this->leads->get( $id );
				[ $page, $per_page ] = $this->page_args( $request, 30 );
				$result              = $this->activities->timeline( $id, $page, $per_page );
				return $this->paginated( $result['items'], $result['total'], $page, $per_page );
			}
		);
	}

	public function add_note( WP_REST_Request $request ) {
		return $this->respond(
			function () use ( $request ) {
				$body = $this->body( $request );
				return $this->activities->add_note( (int) $request['id'], isset( $body['deal_id'] ) ? (int) $body['deal_id'] : null, (string) ( $body['body'] ?? '' ) );
			},
			201
		);
	}

	private function filter_schema(): array {
		$string = array( 'type' => 'string' );
		return array(
			'q'             => $string,
			'source'        => array(
				'type' => 'string',
				'enum' => array_merge( array( '' ), Sources::ALL ),
			),
			'tag'           => $string,
			'city'          => $string,
			'stage_id'      => array( 'type' => 'integer' ),
			'owner_user_id' => array( 'type' => 'integer' ),
			'date_from'     => array(
				'type'   => 'string',
				'format' => 'date',
			),
			'date_to'       => array(
				'type'   => 'string',
				'format' => 'date',
			),
		);
	}

	/**
	 * Request params => Contact::search() filters. date_from/date_to are local days, inclusive.
	 */
	private function filters( WP_REST_Request $request ): array {
		$text = static fn( $key ) => trim( sanitize_text_field( (string) $request->get_param( $key ) ) );
		return array_filter(
			array(
				'q'             => $text( 'q' ),
				'source'        => $text( 'source' ),
				'tag'           => $text( 'tag' ),
				'city'          => $text( 'city' ),
				'stage_id'      => (int) $request->get_param( 'stage_id' ),
				'owner_user_id' => (int) $request->get_param( 'owner_user_id' ),
				'created_from'  => Clock::local_day_to_utc( $text( 'date_from' ) ),
				'created_to'    => Clock::local_day_to_utc( $text( 'date_to' ), 1 ),
			)
		);
	}
}

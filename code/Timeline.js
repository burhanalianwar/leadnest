import { useEffect, useState } from '@wordpress/element';
import { Button } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import api, { errorMessage, post, withQuery } from '../api';
import { formatDateTime, formatMoney, timeAgo } from '../utils/format';
import { fieldLabel, sourceInfo } from '../utils/sources';
import { TextAreaField } from './fields';
import { Loading, LoadError } from './States';
import { useToast } from './Toasts';

const PER_PAGE = 30;

/** Human-readable list of the fields an "updated" entry changed. */
function changedFields( payload ) {
	return ( payload.fields || [] ).map( fieldLabel ).join( ', ' );
}

/** Icon and one-line description for each activity type. */
function describe( activity ) {
	const p = activity.payload || {};

	switch ( activity.type ) {
		case 'contact_created':
			if ( p.source === 'manual' ) {
				return {
					icon: 'admin-users',
					text: __( 'Contact added manually', 'leadnest' ),
				};
			}
			if ( p.source === 'import' ) {
				return {
					icon: 'upload',
					text: __( 'Contact imported from CSV', 'leadnest' ),
				};
			}
			return {
				icon: 'admin-users',
				text: sprintf(
					/* translators: %s: lead source, e.g. "Instagram". */
					__( 'New lead from %s', 'leadnest' ),
					sourceInfo( p.source ).label
				),
			};
		case 'contact_updated':
			return {
				icon: 'edit',
				text: sprintf(
					/* translators: %s: list of changed fields. */
					__( 'Contact updated: %s', 'leadnest' ),
					changedFields( p )
				),
			};
		case 'contact_merged':
			return {
				icon: 'randomize',
				text: sprintf(
					/* translators: %s: field that matched, e.g. "phone". */
					__( 'Matched to this contact by %s', 'leadnest' ),
					fieldLabel( p.matched_on )
				),
			};
		case 'deal_created':
			return {
				icon: 'money-alt',
				text: sprintf(
					/* translators: 1: deal title, 2: stage name, 3: deal value. */
					__( 'Deal “%1$s” created in %2$s · %3$s', 'leadnest' ),
					p.title,
					p.stage,
					formatMoney( p.value, p.currency )
				),
			};
		case 'deal_updated':
			return {
				icon: 'edit',
				text: sprintf(
					/* translators: 1: deal title, 2: list of changed fields. */
					__( 'Deal “%1$s” updated: %2$s', 'leadnest' ),
					p.title,
					changedFields( p )
				),
			};
		case 'deal_deleted':
			return {
				icon: 'trash',
				/* translators: %s: deal title. */
				text: sprintf( __( 'Deal “%s” deleted', 'leadnest' ), p.title ),
			};
		case 'stage_change': {
			const text = sprintf(
				/* translators: 1: deal title, 2: previous stage, 3: new stage. */
				__( '“%1$s” moved from %2$s to %3$s', 'leadnest' ),
				p.title,
				p.from,
				p.to
			);
			return {
				icon: p.status === 'won' ? 'awards' : 'arrow-right-alt',
				tone: p.status,
				text,
				detail: p.lost_reason
					? /* translators: %s: reason the deal was lost. */
						sprintf( __( 'Reason: %s', 'leadnest' ), p.lost_reason )
					: null,
			};
		}
		case 'note':
			return {
				icon: 'admin-comments',
				text: __( 'Note', 'leadnest' ),
				body: p.body,
			};
		case 'task_created':
			return {
				icon: 'clipboard',
				/* translators: %s: task title. */
				text: sprintf( __( 'Task added: %s', 'leadnest' ), p.title ),
			};
		case 'task_done':
			return {
				icon: 'yes-alt',
				tone: 'won',
				text: sprintf(
					/* translators: %s: task title. */
					__( 'Task completed: %s', 'leadnest' ),
					p.title
				),
			};
		case 'message': {
			const channel = sourceInfo(
				p.channel === 'website' ? 'website_chat' : p.channel
			).label;
			let format;
			if ( p.direction === 'out' && p.automation ) {
				/* translators: %s: channel name, e.g. "WhatsApp". */
				format = __( 'Automatic reply on %s', 'leadnest' );
			} else if ( p.direction === 'out' ) {
				/* translators: %s: channel name, e.g. "WhatsApp". */
				format = __( 'Replied on %s', 'leadnest' );
			} else if ( p.kind === 'comment' ) {
				/* translators: %s: channel name, e.g. "Instagram". */
				format = __( 'Commented on %s', 'leadnest' );
			} else {
				/* translators: %s: channel name, e.g. "Instagram". */
				format = __( 'Message on %s', 'leadnest' );
			}
			const failed = p.status === 'failed';
			let icon = p.kind === 'comment' ? 'admin-comments' : 'email-alt';
			if ( p.direction === 'out' ) {
				icon = failed ? 'warning' : 'undo';
			}
			return {
				icon,
				tone: failed ? 'lost' : null,
				text: sprintf( format, channel ),
				detail: p.preview,
			};
		}
		case 'form_submit': {
			let detail = null;
			if ( p.tracked_link ) {
				detail = sprintf(
					/* translators: 1: product name, 2: channel, 3: link code. */
					__(
						'Via tracked link: %1$s on %2$s (/go/%3$s)',
						'leadnest'
					),
					p.tracked_link.product || '—',
					sourceInfo( p.tracked_link.channel ).label,
					p.tracked_link.code
				);
			} else if ( p.utm_source ) {
				detail = sprintf(
					/* translators: %s: marketing source, e.g. "instagram / eid". */
					__( 'Came from: %s', 'leadnest' ),
					[ p.utm_source, p.utm_campaign ]
						.filter( Boolean )
						.join( ' / ' )
				);
			}
			return {
				icon: 'feedback',
				text: sprintf(
					/* translators: %s: form name. */
					__( 'Submitted the form “%s”', 'leadnest' ),
					p.form
				),
				body: ( p.fields || [] )
					.map( ( answer ) => `${ answer.label }: ${ answer.value }` )
					.join( '\n' ),
				detail,
			};
		}
		case 'automation':
			return {
				icon: 'controls-repeat',
				tone: p.status === 'partial' ? 'lost' : null,
				text: sprintf(
					/* translators: %s: automation name. */
					__( 'Automation “%s”', 'leadnest' ),
					p.automation
				),
				body: ( p.steps || [] )
					.map(
						( step ) =>
							( ( {
								done: '✓',
								skipped: '–',
								failed: '✗',
								wait: '⏱',
							} )[ step.status ] || '•' ) +
							' ' +
							step.summary
					)
					.join( '\n' ),
			};
		case 'comment_capture':
			return {
				icon: 'tag',
				text: sprintf(
					/* translators: %s: product name. */
					__(
						'Interested in %s (commented on its post)',
						'leadnest'
					),
					p.product
				),
				detail: p.keywords?.length
					? sprintf(
							/* translators: %s: matched keywords, e.g. "price". */
							__( 'Asked about the price: “%s”', 'leadnest' ),
							p.text
						)
					: p.text,
			};
		default:
			return {
				icon: 'marker',
				text: activity.type.replace( /_/g, ' ' ),
				body: p.body || p.text,
			};
	}
}

/**
 * Contact timeline, newest first, with a note composer. `refreshKey` changes when the
 * parent knows new entries exist (e.g. after a stage move).
 */
export default function Timeline( {
	contactId,
	dealId = null,
	refreshKey = 0,
} ) {
	const toast = useToast();
	const [ items, setItems ] = useState( [] );
	const [ page, setPage ] = useState( 1 );
	const [ totalPages, setTotalPages ] = useState( 1 );
	const [ loading, setLoading ] = useState( true );
	const [ error, setError ] = useState( null );
	const [ note, setNote ] = useState( '' );
	const [ saving, setSaving ] = useState( false );

	const load = ( nextPage ) => {
		setLoading( true );
		setError( null );
		return api(
			withQuery( `/contacts/${ contactId }/timeline`, {
				page: nextPage,
				per_page: PER_PAGE,
			} )
		)
			.then( ( response ) => {
				setItems( ( current ) =>
					nextPage === 1
						? response.items
						: [ ...current, ...response.items ]
				);
				setPage( nextPage );
				setTotalPages( response.total_pages );
			} )
			.catch( setError )
			.finally( () => setLoading( false ) );
	};

	useEffect( () => {
		load( 1 );
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ contactId, refreshKey ] );

	const addNote = async ( event ) => {
		event.preventDefault();
		if ( ! note.trim() ) {
			return;
		}
		setSaving( true );
		try {
			const created = await post( `/contacts/${ contactId }/notes`, {
				body: note,
				deal_id: dealId,
			} );
			setItems( ( current ) => [ created, ...current ] );
			setNote( '' );
		} catch ( e ) {
			toast( errorMessage( e ), 'error' );
		} finally {
			setSaving( false );
		}
	};

	return (
		<div className="ln-timeline">
			<form className="ln-note-form" onSubmit={ addNote }>
				<TextAreaField
					label={ __( 'Add a note', 'leadnest' ) }
					hideLabelFromVision
					placeholder={ __( 'Add a note…', 'leadnest' ) }
					value={ note }
					onChange={ setNote }
					rows={ 2 }
				/>
				<Button
					variant="secondary"
					type="submit"
					isBusy={ saving }
					disabled={ saving || ! note.trim() }
				>
					{ __( 'Add note', 'leadnest' ) }
				</Button>
			</form>

			{ error && (
				<LoadError error={ error } onRetry={ () => load( 1 ) } />
			) }

			<ol className="ln-timeline__list">
				{ items.map( ( activity ) => {
					const d = describe( activity );
					return (
						<li
							key={ activity.id }
							className={
								'ln-timeline__item' +
								( d.tone ? ' is-' + d.tone : '' )
							}
						>
							<span
								className={
									'ln-timeline__icon dashicons dashicons-' +
									d.icon
								}
								aria-hidden="true"
							/>
							<div className="ln-timeline__content">
								<div className="ln-timeline__text">
									{ d.text }
								</div>
								{ d.detail && (
									<div className="ln-timeline__detail">
										{ d.detail }
									</div>
								) }
								{ d.body && (
									<div className="ln-timeline__body">
										{ d.body }
									</div>
								) }
								<div className="ln-timeline__meta">
									<time
										dateTime={ activity.created_at }
										title={ formatDateTime(
											activity.created_at
										) }
									>
										{ timeAgo( activity.created_at ) }
									</time>
									{ activity.user_name && (
										<span> · { activity.user_name }</span>
									) }
								</div>
							</div>
						</li>
					);
				} ) }
			</ol>

			{ loading && <Loading /> }
			{ ! loading && ! error && ! items.length && (
				<p className="ln-muted">
					{ __( 'No activity yet.', 'leadnest' ) }
				</p>
			) }
			{ ! loading && page < totalPages && (
				<Button variant="link" onClick={ () => load( page + 1 ) }>
					{ __( 'Show older activity', 'leadnest' ) }
				</Button>
			) }
		</div>
	);
}

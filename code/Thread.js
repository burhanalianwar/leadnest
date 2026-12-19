import {
	useEffect,
	useLayoutEffect,
	useRef,
	useState,
} from '@wordpress/element';
import { Button, Dropdown, MenuGroup, MenuItem } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { SourceBadge } from '../../components/Badges';
import { formatDate, formatDateTime, formatTime } from '../../utils/format';
import { sourceInfo } from '../../utils/sources';

const channelSource = ( channel ) =>
	channel === 'website' ? 'website_chat' : channel;

function dayKey( iso ) {
	return iso ? formatDate( iso ) : '';
}

function Bubble( { message, channel, onRetry } ) {
	const out = message.direction === 'out';
	const failed = message.channel_status === 'failed';
	const time = formatTime( message.created_at );
	return (
		<li
			className={
				'ln-bubble' +
				( out ? ' is-out' : ' is-in' ) +
				( failed ? ' is-failed' : '' )
			}
		>
			{ message.attachments?.kind === 'comment' && (
				<span className="ln-bubble__tag">
					{ __( 'Public comment', 'leadnest' ) }
				</span>
			) }
			<div className="ln-bubble__body">{ message.body }</div>
			<div className="ln-bubble__meta">
				<SourceBadge source={ channelSource( channel ) } />
				{ out &&
					( message.sent_by_automation
						? __( 'Automation', 'leadnest' )
						: message.sent_by_name ) }
				<time
					dateTime={ message.created_at }
					title={ formatDateTime( message.created_at ) }
				>
					{ time }
				</time>
				{ out && ! failed && (
					<span className="ln-bubble__status">
						{ message.channel_status === 'delivered'
							? __( 'Delivered', 'leadnest' )
							: __( 'Sent', 'leadnest' ) }
					</span>
				) }
			</div>
			{ failed && (
				<div className="ln-bubble__error" role="alert">
					{ message.attachments?.error ||
						__( 'Not sent.', 'leadnest' ) }{ ' ' }
					<Button
						variant="link"
						onClick={ () => onRetry( message.body ) }
					>
						{ __( 'Try again', 'leadnest' ) }
					</Button>
				</div>
			) }
		</li>
	);
}

/** Middle pane: the message history and the reply box. */
export default function Thread( {
	conversation,
	messages,
	hasOlder,
	onLoadOlder,
	onSend,
	quickReplies,
	onBack,
	onToggleDetails,
} ) {
	const [ draft, setDraft ] = useState( '' );
	const [ sending, setSending ] = useState( false );
	const list = useRef( null );
	const input = useRef( null );
	const lastId = messages.length ? messages[ messages.length - 1 ].id : 0;
	const pinned = useRef( true );

	// Keep the view at the bottom when new messages arrive, unless the user scrolled up.
	useLayoutEffect( () => {
		if ( list.current && pinned.current ) {
			list.current.scrollTop = list.current.scrollHeight;
		}
	}, [ lastId, conversation.id ] );

	useEffect( () => {
		setDraft( '' );
		pinned.current = true;
	}, [ conversation.id ] );

	const onScroll = () => {
		const el = list.current;
		pinned.current = el.scrollHeight - el.scrollTop - el.clientHeight < 60;
	};

	const send = async ( body = draft ) => {
		if ( ! body.trim() || sending ) {
			return;
		}
		setSending( true );
		pinned.current = true;
		try {
			await onSend( body );
			setDraft( '' );
		} finally {
			setSending( false );
			input.current?.focus();
		}
	};

	const onKeyDown = ( event ) => {
		// Enter adds a line (people write long messages); Ctrl/Cmd+Enter sends.
		if ( event.key === 'Enter' && ( event.ctrlKey || event.metaKey ) ) {
			event.preventDefault();
			send();
		}
	};

	const insertTemplate = ( body ) => {
		setDraft( ( current ) =>
			current.trim() ? current.trimEnd() + '\n' + body : body
		);
		input.current?.focus();
	};

	const info = sourceInfo( channelSource( conversation.channel ) );
	let previousDay = '';

	return (
		<section
			className="ln-inbox__thread"
			aria-label={ __( 'Conversation', 'leadnest' ) }
		>
			<header className="ln-thread__header">
				<button
					type="button"
					className="ln-icon-button ln-thread__back"
					onClick={ onBack }
					aria-label={ __( 'Back to conversations', 'leadnest' ) }
				>
					<span
						className="dashicons dashicons-arrow-left-alt2"
						aria-hidden="true"
					/>
				</button>
				<div className="ln-thread__title">
					<strong>{ conversation.contact.name }</strong>
					<span className="ln-muted">
						{ info.label }
						{ conversation.kind === 'comment' &&
							` · ${ __( 'comment on', 'leadnest' ) } ${ conversation.post_ref }` }
						{ conversation.status === 'closed' &&
							` · ${ __( 'Closed', 'leadnest' ) }` }
					</span>
				</div>
				<button
					type="button"
					className="ln-icon-button ln-thread__details"
					onClick={ onToggleDetails }
					aria-label={ __( 'Contact details', 'leadnest' ) }
				>
					<span
						className="dashicons dashicons-id"
						aria-hidden="true"
					/>
				</button>
			</header>

			<ol
				className="ln-thread__messages"
				ref={ list }
				onScroll={ onScroll }
				aria-live="polite"
			>
				{ hasOlder && (
					<li className="ln-thread__older">
						<Button variant="link" onClick={ onLoadOlder }>
							{ __( 'Load earlier messages', 'leadnest' ) }
						</Button>
					</li>
				) }
				{ messages.map( ( message ) => {
					const day = dayKey( message.created_at );
					const separator = day !== previousDay;
					previousDay = day;
					return [
						separator && (
							<li
								key={ 'd' + day }
								className="ln-thread__day"
								aria-hidden="true"
							>
								{ day }
							</li>
						),
						<Bubble
							key={ message.id }
							message={ message }
							channel={ conversation.channel }
							onRetry={ send }
						/>,
					];
				} ) }
			</ol>

			<form
				className="ln-composer"
				onSubmit={ ( event ) => {
					event.preventDefault();
					send();
				} }
			>
				<textarea
					ref={ input }
					className="ln-composer__input"
					rows={ 2 }
					placeholder={ sprintf(
						/* translators: %s: channel name. */
						__( 'Reply on %s… (Ctrl+Enter to send)', 'leadnest' ),
						info.label
					) }
					aria-label={ __( 'Reply', 'leadnest' ) }
					value={ draft }
					onChange={ ( e ) => setDraft( e.target.value ) }
					onKeyDown={ onKeyDown }
				/>
				<div className="ln-composer__actions">
					<Dropdown
						popoverProps={ { placement: 'top-start' } }
						renderToggle={ ( { isOpen, onToggle } ) => (
							<Button
								variant="tertiary"
								icon="text-page"
								onClick={ onToggle }
								aria-expanded={ isOpen }
							>
								{ __( 'Quick replies', 'leadnest' ) }
							</Button>
						) }
						renderContent={ ( { onClose } ) => (
							<MenuGroup
								label={ __( 'Saved replies', 'leadnest' ) }
							>
								{ quickReplies.map( ( reply ) => (
									<MenuItem
										key={ reply.id }
										info={
											reply.body.length > 70
												? reply.body.slice( 0, 70 ) +
													'…'
												: reply.body
										}
										onClick={ () => {
											insertTemplate( reply.body );
											onClose();
										} }
									>
										{ reply.title }
									</MenuItem>
								) ) }
							</MenuGroup>
						) }
					/>
					<Button
						variant="primary"
						type="submit"
						icon="arrow-right-alt"
						iconPosition="right"
						isBusy={ sending }
						disabled={ sending || ! draft.trim() }
					>
						{ __( 'Send', 'leadnest' ) }
					</Button>
				</div>
			</form>
		</section>
	);
}

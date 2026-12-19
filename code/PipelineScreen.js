import { useMemo, useState } from '@wordpress/element';
import { Button, Modal } from '@wordpress/components';
import { __, _n, sprintf } from '@wordpress/i18n';
import { errorMessage, post } from '../../api';
import config from '../../config';
import useApi from '../../hooks/useApi';
import { href } from '../../router';
import { formatMoney } from '../../utils/format';
import DealDrawer from '../../components/DealDrawer';
import DealFormModal from '../../components/DealFormModal';
import EmptyState from '../../components/EmptyState';
import { SelectField, TextField } from '../../components/fields';
import PageHeader from '../../components/PageHeader';
import { LoadError, Loading } from '../../components/States';
import { useToast } from '../../components/Toasts';
import Board from './Board';
import { findDeal, moveDeal, replaceDeal } from './boardState';
import PipelineEditorModal from './PipelineEditorModal';

function NewPipelineModal( { onClose, onCreated } ) {
	const toast = useToast();
	const [ name, setName ] = useState( '' );
	const [ saving, setSaving ] = useState( false );

	const submit = async ( event ) => {
		event.preventDefault();
		setSaving( true );
		try {
			onCreated( await post( '/pipelines', { name } ) );
		} catch ( e ) {
			toast( errorMessage( e ), 'error' );
			setSaving( false );
		}
	};

	return (
		<Modal
			title={ __( 'New pipeline', 'leadnest' ) }
			onRequestClose={ onClose }
			size="small"
		>
			<form className="ln-form" onSubmit={ submit }>
				<TextField
					label={ __( 'Name', 'leadnest' ) }
					value={ name }
					onChange={ setName }
					placeholder={ __( 'e.g. Wholesale', 'leadnest' ) }
				/>
				<p className="ln-muted">
					{ __(
						'Starts with New Lead, In Progress, Won and Lost. You can change the stages next.',
						'leadnest'
					) }
				</p>
				<div className="ln-modal-actions">
					<Button variant="tertiary" onClick={ onClose }>
						{ __( 'Cancel', 'leadnest' ) }
					</Button>
					<Button
						variant="primary"
						type="submit"
						isBusy={ saving }
						disabled={ saving || ! name.trim() }
					>
						{ __( 'Create pipeline', 'leadnest' ) }
					</Button>
				</div>
			</form>
		</Modal>
	);
}

function LostReasonModal( { onSubmit } ) {
	const [ reason, setReason ] = useState( '' );
	return (
		<Modal
			title={ __( 'Why was this deal lost?', 'leadnest' ) }
			onRequestClose={ () => onSubmit( null ) }
			size="small"
		>
			<form
				className="ln-form"
				onSubmit={ ( event ) => {
					event.preventDefault();
					onSubmit( reason.trim() || null );
				} }
			>
				<TextField
					label={ __( 'Reason (optional)', 'leadnest' ) }
					value={ reason }
					onChange={ setReason }
					placeholder={ __( 'e.g. Price too high', 'leadnest' ) }
				/>
				<div className="ln-modal-actions">
					<Button
						variant="tertiary"
						onClick={ () => onSubmit( null ) }
					>
						{ __( 'Skip', 'leadnest' ) }
					</Button>
					<Button variant="primary" type="submit">
						{ __( 'Mark as lost', 'leadnest' ) }
					</Button>
				</div>
			</form>
		</Modal>
	);
}

export default function PipelineScreen( { params } ) {
	const toast = useToast();
	const pipelines = useApi( '/pipelines' );
	const list = pipelines.data || [];
	const requestedId = Number( params[ 0 ] ) || null;
	const pipeline =
		list.find( ( p ) => p.id === requestedId ) ||
		list.find( ( p ) => p.is_default ) ||
		list[ 0 ];

	const board = useApi(
		pipeline ? `/pipelines/${ pipeline.id }/board` : null
	);
	const [ openDealId, setOpenDealId ] = useState( null );
	const [ modal, setModal ] = useState( null ); // 'deal' | 'edit' | 'new-pipeline'
	const [ pendingLost, setPendingLost ] = useState( null ); // { dealId, stageId, previous }

	const summary = useMemo( () => {
		const stages = board.data?.stages || [];
		const open = stages.filter( ( s ) => ! s.is_won && ! s.is_lost );
		return {
			count: open.reduce( ( sum, s ) => sum + s.deal_count, 0 ),
			value: open.reduce( ( sum, s ) => sum + s.deal_value, 0 ),
			dealCounts: Object.fromEntries(
				stages.map( ( s ) => [ s.id, s.deal_count ] )
			),
		};
	}, [ board.data ] );

	const persistMove = async ( dealId, stageId, lostReason, previous ) => {
		try {
			const saved = await post( `/deals/${ dealId }/move`, {
				stage_id: stageId,
				...( lostReason ? { lost_reason: lostReason } : {} ),
			} );
			board.setData( ( current ) => replaceDeal( current, saved ) );
		} catch ( e ) {
			board.setData( previous );
			toast( errorMessage( e ), 'error' );
		}
	};

	const onMove = ( dealId, stageId ) => {
		const previous = board.data;
		const found = findDeal( previous, dealId );
		if ( ! found || found.stage.id === stageId ) {
			return;
		}
		// Update the board immediately; roll back if the server refuses.
		board.setData( moveDeal( previous, dealId, stageId ) );

		const target = previous.stages.find( ( s ) => s.id === stageId );
		if ( target?.is_lost ) {
			setPendingLost( { dealId, stageId, previous } );
			return;
		}
		persistMove( dealId, stageId, null, previous );
	};

	const goTo = ( id ) => {
		window.location.hash = href( 'pipeline', id );
	};

	if ( pipelines.error ) {
		return (
			<LoadError error={ pipelines.error } onRetry={ pipelines.reload } />
		);
	}
	if ( ! pipelines.data ) {
		return <Loading />;
	}
	if ( ! pipeline ) {
		return (
			<EmptyState
				icon="columns"
				title={ __( 'No pipelines yet', 'leadnest' ) }
			>
				{ config.user.canManage && (
					<Button
						variant="primary"
						onClick={ () => setModal( 'new-pipeline' ) }
					>
						{ __( 'Create a pipeline', 'leadnest' ) }
					</Button>
				) }
			</EmptyState>
		);
	}

	return (
		<div className="ln-pipeline-screen">
			<PageHeader
				title={ __( 'Pipeline', 'leadnest' ) }
				subtitle={
					board.data &&
					sprintf(
						/* translators: 1: number of open deals, 2: total value. */
						_n(
							'%1$d open deal worth %2$s',
							'%1$d open deals worth %2$s',
							summary.count,
							'leadnest'
						),
						summary.count,
						formatMoney( summary.value )
					)
				}
				actions={
					<>
						{ list.length > 1 && (
							<SelectField
								label={ __( 'Pipeline', 'leadnest' ) }
								hideLabelFromVision
								value={ String( pipeline.id ) }
								onChange={ ( v ) => goTo( v ) }
								options={ list.map( ( p ) => ( {
									value: String( p.id ),
									label: p.name,
								} ) ) }
							/>
						) }
						{ config.user.canManage && (
							<>
								<Button
									variant="secondary"
									icon="admin-generic"
									onClick={ () => setModal( 'edit' ) }
								>
									{ __( 'Edit stages', 'leadnest' ) }
								</Button>
								<Button
									variant="tertiary"
									onClick={ () => setModal( 'new-pipeline' ) }
								>
									{ __( 'New pipeline', 'leadnest' ) }
								</Button>
							</>
						) }
						<Button
							variant="primary"
							icon="plus"
							onClick={ () => setModal( 'deal' ) }
						>
							{ __( 'New deal', 'leadnest' ) }
						</Button>
					</>
				}
			/>

			{ board.error && (
				<LoadError error={ board.error } onRetry={ board.reload } />
			) }
			{ ( ! board.data || board.data.id !== pipeline.id ) &&
				! board.error && <Loading /> }
			{ board.data && board.data.id === pipeline.id && (
				<Board
					board={ board.data }
					onMove={ onMove }
					onOpen={ ( deal ) => setOpenDealId( deal.id ) }
				/>
			) }

			{ openDealId && (
				<DealDrawer
					dealId={ openDealId }
					onClose={ () => setOpenDealId( null ) }
					onChanged={ () => board.reload() }
				/>
			) }

			{ modal === 'deal' && (
				<DealFormModal
					pipelineId={ pipeline.id }
					onClose={ () => setModal( null ) }
					onSaved={ () => {
						setModal( null );
						toast( __( 'Deal created.', 'leadnest' ) );
						board.reload();
					} }
				/>
			) }

			{ modal === 'edit' && (
				<PipelineEditorModal
					pipeline={ pipeline }
					dealCounts={ summary.dealCounts }
					canDelete={ list.length > 1 }
					onClose={ () => setModal( null ) }
					onChanged={ () => {
						pipelines.reload();
						board.reload();
					} }
					onDeleted={ () => {
						setModal( null );
						pipelines.reload();
						goTo( '' );
					} }
				/>
			) }

			{ modal === 'new-pipeline' && (
				<NewPipelineModal
					onClose={ () => setModal( null ) }
					onCreated={ ( created ) => {
						pipelines.reload();
						goTo( created.id );
						setModal( 'edit' );
					} }
				/>
			) }

			{ pendingLost && (
				<LostReasonModal
					onSubmit={ ( reason ) => {
						const { dealId, stageId, previous } = pendingLost;
						setPendingLost( null );
						persistMove( dealId, stageId, reason, previous );
					} }
				/>
			) }
		</div>
	);
}

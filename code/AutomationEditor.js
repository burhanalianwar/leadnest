import { useEffect, useState } from '@wordpress/element';
import { Button, ToggleControl } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { del, errorMessage, fieldErrors, patch, post } from '../../api';
import config from '../../config';
import useApi from '../../hooks/useApi';
import useTeam from '../../hooks/useTeam';
import { href } from '../../router';
import ConfirmModal from '../../components/ConfirmModal';
import { SelectField, TextField } from '../../components/fields';
import PageHeader from '../../components/PageHeader';
import { LoadError, Loading } from '../../components/States';
import { useToast } from '../../components/Toasts';
import ParamInput from './ParamInput';
import RunsLog from './RunsLog';

const blank = () => ( {
	name: '',
	is_active: true,
	trigger_config: { type: 'message.received' },
	conditions: [],
	actions: [
		{
			type: 'send_reply',
			channel: 'same',
			message: __(
				'Assalam o Alaikum {first_name}! Thanks for your message.',
				'leadnest'
			),
		},
	],
} );

/** Errors come back keyed like "actions.1.message"; pick those under a prefix. */
const errorsUnder = ( errors, prefix ) =>
	Object.fromEntries(
		Object.entries( errors )
			.filter( ( [ k ] ) => k.startsWith( prefix + '.' ) )
			.map( ( [ k, v ] ) => [ k.slice( prefix.length + 1 ), v ] )
	);

function Params( { spec, values, onChange, data, errors, disabled } ) {
	return (
		<div className="ln-form-grid ln-auto-params">
			{ Object.entries( spec ).map( ( [ name, param ] ) => (
				<div
					key={ name }
					className={
						param.kind === 'message' ? 'ln-auto-param--wide' : ''
					}
				>
					<ParamInput
						param={ param }
						value={ values[ name ] }
						onChange={ ( v ) =>
							onChange( { ...values, [ name ]: v } )
						}
						data={ data }
						error={ errors[ name ] }
						disabled={ disabled }
					/>
				</div>
			) ) }
		</div>
	);
}

export default function AutomationEditor( { id } ) {
	const toast = useToast();
	const canEdit = config.user.canManage;
	const saved = useApi( id ? `/automations/${ id }` : null );
	const catalog = useApi( '/automations/catalog' );
	const pipelines = useApi( '/pipelines' );
	const forms = useApi( '/forms' );
	const products = useApi( '/products' );
	const team = useTeam();

	const [ values, setValues ] = useState( id ? null : blank );
	const [ errors, setErrors ] = useState( {} );
	const [ saving, setSaving ] = useState( false );
	const [ deleting, setDeleting ] = useState( false );
	const [ newAction, setNewAction ] = useState( '' );

	useEffect( () => {
		if ( saved.data ) {
			const {
				name,
				is_active: isActive,
				trigger_config: trigger,
				conditions,
				actions,
			} = saved.data;
			setValues( {
				name,
				is_active: isActive,
				trigger_config: trigger,
				conditions,
				actions,
			} );
		}
	}, [ saved.data ] );

	if ( saved.error ) {
		return <LoadError error={ saved.error } onRetry={ saved.reload } />;
	}
	if ( ! values || ! catalog.data ) {
		return <Loading />;
	}

	const c = catalog.data;
	const data = {
		pipelines: pipelines.data,
		forms: forms.data,
		products: products.data?.items,
		team,
	};
	const triggerDef = c.triggers.find(
		( t ) => t.key === values.trigger_config.type
	);
	const set = ( key, value ) =>
		setValues( ( v ) => ( { ...v, [ key ]: value } ) );
	const updateAt = ( list, index, item ) =>
		list.map( ( x, i ) => ( i === index ? item : x ) );

	const save = async ( event ) => {
		event.preventDefault();
		setSaving( true );
		setErrors( {} );
		try {
			const result = id
				? await patch( `/automations/${ id }`, values )
				: await post( '/automations', values );
			toast( __( 'Automation saved.', 'leadnest' ) );
			if ( id ) {
				saved.setData( result );
			} else {
				window.location.hash = href( 'automations', result.id );
			}
		} catch ( e ) {
			setErrors( fieldErrors( e ) );
			toast( errorMessage( e ), 'error' );
		} finally {
			setSaving( false );
		}
	};

	const move = ( index, delta ) => {
		const next = [ ...values.actions ];
		[ next[ index ], next[ index + delta ] ] = [
			next[ index + delta ],
			next[ index ],
		];
		set( 'actions', next );
	};

	return (
		<form className="ln-auto-editor" onSubmit={ save }>
			<a href={ href( 'automations' ) } className="ln-back">
				← { __( 'Automations', 'leadnest' ) }
			</a>
			<PageHeader
				title={
					id
						? values.name || __( 'Automation', 'leadnest' )
						: __( 'New automation', 'leadnest' )
				}
				actions={
					canEdit && (
						<>
							{ id && (
								<Button
									variant="tertiary"
									isDestructive
									onClick={ () => setDeleting( true ) }
								>
									{ __( 'Delete', 'leadnest' ) }
								</Button>
							) }
							<Button
								variant="primary"
								type="submit"
								isBusy={ saving }
								disabled={ saving }
							>
								{ id
									? __( 'Save automation', 'leadnest' )
									: __( 'Create automation', 'leadnest' ) }
							</Button>
						</>
					)
				}
			/>
			{ ! canEdit && (
				<p className="ln-alert">
					{ __(
						'Only CRM admins can change automations.',
						'leadnest'
					) }
				</p>
			) }

			<div className="ln-form-editor__grid">
				<div className="ln-form-editor__main">
					<section className="ln-card">
						<div className="ln-form-grid">
							<TextField
								label={ __( 'Name', 'leadnest' ) }
								value={ values.name }
								onChange={ ( v ) => set( 'name', v ) }
								error={ errors.name }
								disabled={ ! canEdit }
							/>
							<ToggleControl
								__nextHasNoMarginBottom
								label={ __( 'On', 'leadnest' ) }
								checked={ values.is_active }
								onChange={ ( v ) => set( 'is_active', v ) }
								disabled={ ! canEdit }
							/>
						</div>
					</section>

					<section className="ln-card ln-auto-block is-when">
						<h2 className="ln-card__title">
							<span className="ln-flow-chip is-when">
								{ __( 'When', 'leadnest' ) }
							</span>
						</h2>
						<SelectField
							label={ __( 'This happens', 'leadnest' ) }
							value={ values.trigger_config.type }
							onChange={ ( type ) =>
								set( 'trigger_config', { type } )
							}
							options={ c.triggers.map( ( t ) => ( {
								value: t.key,
								label: t.label,
							} ) ) }
							error={ errors.trigger_config }
							disabled={ ! canEdit }
						/>
						{ triggerDef &&
							Object.keys( triggerDef.params ).length > 0 && (
								<Params
									spec={ triggerDef.params }
									values={ values.trigger_config }
									onChange={ ( v ) =>
										set( 'trigger_config', {
											...v,
											type: values.trigger_config.type,
										} )
									}
									data={ data }
									errors={ errorsUnder(
										errors,
										'trigger_config'
									) }
									disabled={ ! canEdit }
								/>
							) }
					</section>

					<section className="ln-card ln-auto-block is-if">
						<h2 className="ln-card__title">
							<span className="ln-flow-chip is-if">
								{ __( 'If', 'leadnest' ) }
							</span>
							<span className="ln-muted">
								{ ' ' }
								{ __(
									'all of these are true (optional)',
									'leadnest'
								) }
							</span>
						</h2>
						{ errors.conditions && (
							<p className="ln-alert ln-alert--error">
								{ errors.conditions }
							</p>
						) }
						<ol className="ln-auto-rows">
							{ values.conditions.map( ( cond, i ) => {
								const def =
									c.conditions.find(
										( x ) => x.key === cond.field
									) || c.conditions[ 0 ];
								return (
									<li key={ i } className="ln-auto-row">
										<div className="ln-auto-condition">
											<SelectField
												label={ __(
													'Field',
													'leadnest'
												) }
												hideLabelFromVision
												value={ cond.field }
												onChange={ ( field ) => {
													const next =
														c.conditions.find(
															( x ) =>
																x.key === field
														);
													set(
														'conditions',
														updateAt(
															values.conditions,
															i,
															{
																field,
																op: next
																	.ops[ 0 ],
																value:
																	next.kind ===
																	'bool'
																		? true
																		: '',
															}
														)
													);
												} }
												options={ c.conditions.map(
													( x ) => ( {
														value: x.key,
														label: x.label,
													} )
												) }
												disabled={ ! canEdit }
											/>
											<SelectField
												label={ __(
													'Operator',
													'leadnest'
												) }
												hideLabelFromVision
												value={ cond.op }
												onChange={ ( op ) =>
													set(
														'conditions',
														updateAt(
															values.conditions,
															i,
															{ ...cond, op }
														)
													)
												}
												options={ def.ops.map(
													( op ) => ( {
														value: op,
														label: c.operators[
															op
														],
													} )
												) }
												disabled={ ! canEdit }
											/>
											<ParamInput
												param={ {
													kind: def.kind,
													label: __(
														'Value',
														'leadnest'
													),
												} }
												value={ cond.value }
												onChange={ ( value ) =>
													set(
														'conditions',
														updateAt(
															values.conditions,
															i,
															{ ...cond, value }
														)
													)
												}
												data={ data }
												error={
													errors[
														`conditions.${ i }`
													]
												}
												disabled={ ! canEdit }
											/>
										</div>
										{ canEdit && (
											<Button
												icon="trash"
												size="small"
												isDestructive
												label={ __(
													'Remove condition',
													'leadnest'
												) }
												onClick={ () =>
													set(
														'conditions',
														values.conditions.filter(
															( _, j ) => j !== i
														)
													)
												}
											/>
										) }
									</li>
								);
							} ) }
						</ol>
						{ canEdit && (
							<Button
								variant="secondary"
								icon="plus"
								onClick={ () =>
									set( 'conditions', [
										...values.conditions,
										{
											field: c.conditions[ 0 ].key,
											op: c.conditions[ 0 ].ops[ 0 ],
											value: '',
										},
									] )
								}
							>
								{ __( 'Add condition', 'leadnest' ) }
							</Button>
						) }
					</section>

					<section className="ln-card ln-auto-block is-then">
						<h2 className="ln-card__title">
							<span className="ln-flow-chip is-then">
								{ __( 'Then', 'leadnest' ) }
							</span>
							<span className="ln-muted">
								{ ' ' }
								{ __( 'do these, in order', 'leadnest' ) }
							</span>
						</h2>
						{ errors.actions && (
							<p className="ln-alert ln-alert--error">
								{ errors.actions }
							</p>
						) }
						<ol className="ln-auto-rows">
							{ values.actions.map( ( action, i ) => {
								const def = c.actions.find(
									( x ) => x.key === action.type
								);
								return (
									<li key={ i } className="ln-auto-row">
										<div className="ln-auto-action">
											<strong className="ln-auto-action__title">
												{ sprintf(
													/* translators: 1: step number, 2: action name. */
													__(
														'%1$d. %2$s',
														'leadnest'
													),
													i + 1,
													def?.label || action.type
												) }
											</strong>
											{ errors[ `actions.${ i }` ] && (
												<p className="ln-alert ln-alert--error">
													{
														errors[
															`actions.${ i }`
														]
													}
												</p>
											) }
											{ def && (
												<Params
													spec={ def.params }
													values={ action }
													onChange={ ( v ) =>
														set(
															'actions',
															updateAt(
																values.actions,
																i,
																{
																	...v,
																	type: action.type,
																}
															)
														)
													}
													data={ data }
													errors={ errorsUnder(
														errors,
														`actions.${ i }`
													) }
													disabled={ ! canEdit }
												/>
											) }
										</div>
										{ canEdit && (
											<div className="ln-field-row__buttons">
												<Button
													icon="arrow-up-alt2"
													size="small"
													label={ __(
														'Move up',
														'leadnest'
													) }
													disabled={ i === 0 }
													onClick={ () =>
														move( i, -1 )
													}
												/>
												<Button
													icon="arrow-down-alt2"
													size="small"
													label={ __(
														'Move down',
														'leadnest'
													) }
													disabled={
														i ===
														values.actions.length -
															1
													}
													onClick={ () =>
														move( i, 1 )
													}
												/>
												<Button
													icon="trash"
													size="small"
													isDestructive
													label={ __(
														'Remove action',
														'leadnest'
													) }
													onClick={ () =>
														set(
															'actions',
															values.actions.filter(
																( _, j ) =>
																	j !== i
															)
														)
													}
												/>
											</div>
										) }
									</li>
								);
							} ) }
						</ol>
						{ canEdit && (
							<div className="ln-inline-form">
								<SelectField
									label={ __( 'Add an action', 'leadnest' ) }
									value={ newAction }
									onChange={ setNewAction }
									options={ [
										{
											value: '',
											label: __( 'Choose…', 'leadnest' ),
										},
										...c.actions.map( ( a ) => ( {
											value: a.key,
											label: a.label,
										} ) ),
									] }
								/>
								<Button
									variant="secondary"
									icon="plus"
									disabled={ ! newAction }
									onClick={ () => {
										set( 'actions', [
											...values.actions,
											{ type: newAction },
										] );
										setNewAction( '' );
									} }
								>
									{ __( 'Add', 'leadnest' ) }
								</Button>
							</div>
						) }
						<p className="ln-muted ln-auto-help">
							{ sprintf(
								/* translators: %s: list of placeholders. */
								__(
									'In messages, tasks, notes and tags you can use: %s',
									'leadnest'
								),
								c.placeholders.join( ' ' )
							) }
						</p>
					</section>
				</div>

				<aside className="ln-form-editor__side">
					{ id ? (
						<RunsLog automationId={ id } />
					) : (
						<p className="ln-muted">
							{ __(
								'Runs appear here once the automation is saved and starts working.',
								'leadnest'
							) }
						</p>
					) }
				</aside>
			</div>

			{ deleting && (
				<ConfirmModal
					title={ sprintf(
						/* translators: %s: automation name. */
						__( 'Delete “%s”?', 'leadnest' ),
						values.name
					) }
					onCancel={ () => setDeleting( false ) }
					onConfirm={ async () => {
						await del( `/automations/${ id }` );
						toast( __( 'Automation deleted.', 'leadnest' ) );
						window.location.hash = href( 'automations' );
					} }
				>
					{ __(
						'Runs that are waiting stop. What it already did stays on contact timelines.',
						'leadnest'
					) }
				</ConfirmModal>
			) }
		</form>
	);
}

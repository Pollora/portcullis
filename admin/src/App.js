import apiFetch from '@wordpress/api-fetch';
import { Button, Card, CardBody, CardHeader, CheckboxControl, Notice, Spinner, TextControl, ToggleControl } from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { changes, formFrom, toggle } from './form';

const PATH = '/portcullis/v1/settings';

/** Where a value comes from, with a lock when the screen cannot change it. */
const Source = ( { setting } ) => (
	<p className={ setting.locked ? 'portcullis-source portcullis-source--locked' : 'portcullis-source' }>
		{ setting.locked && <span className="dashicons dashicons-lock" aria-hidden="true" /> }
		{ setting.from }
	</p>
);

const State = ( { on, label } ) => <span className={ `portcullis-state portcullis-state--${ on ? 'on' : 'off' }` }>{ label }</span>;

export default function App( { strings } ) {
	const [ view, setView ] = useState( null );
	const [ form, setForm ] = useState( null );
	const [ saving, setSaving ] = useState( false );
	const [ feedback, setFeedback ] = useState( null );

	const show = ( answer ) => {
		setView( answer );
		setForm( formFrom( answer.settings ) );
	};
	const fail = ( error ) => setFeedback( { status: 'error', text: error.message || strings.failed } );

	useEffect( () => {
		apiFetch( { path: PATH } ).then( show, fail );
	}, [] );

	if ( ! view ) {
		return feedback ? (
			<Notice status="error" isDismissible={ false }>
				{ feedback.text }
			</Notice>
		) : (
			<Spinner />
		);
	}

	const { settings, adoption, me, protections } = view;
	const pending = changes( settings, form );
	const set = ( key, value ) => setForm( { ...form, [ key ]: value } );

	const save = ( event ) => {
		event.preventDefault();
		setSaving( true );
		setFeedback( null );
		apiFetch( { path: PATH, method: 'POST', data: pending } )
			.then( ( answer ) => {
				show( answer );
				setFeedback( { status: 'success', text: strings.saved } );
			}, fail )
			.finally( () => setSaving( false ) );
	};

	return (
		<div className="portcullis-screen">
			{ view.notices.map( ( text ) => (
				<Notice key={ text } status="warning" isDismissible={ false }>
					{ text }
				</Notice>
			) ) }

			{ adoption && (
				<Card>
					<CardHeader>
						<h2>{ adoption.title }</h2>
					</CardHeader>
					<CardBody>
						<progress className="portcullis-progress" max={ adoption.total } value={ adoption.protected } aria-label={ adoption.title } />
						<p>{ adoption.detail }</p>
					</CardBody>
				</Card>
			) }

			<Card>
				<CardHeader>
					<h2>{ strings.twoFactor }</h2>
				</CardHeader>
				<CardBody>
					{ me.advice && (
						<Notice status="info" isDismissible={ false }>
							{ me.advice } <a href={ me.url }>{ strings.setUpMine }</a>
						</Notice>
					) }
					<form onSubmit={ save }>
						<div className="portcullis-row">
							<ToggleControl
								__nextHasNoMarginBottom
								label={ strings.enabled }
								help={ strings.enabledHelp }
								checked={ form.enabled }
								disabled={ settings.enabled.locked }
								onChange={ ( value ) => set( 'enabled', value ) }
							/>
							<Source setting={ settings.enabled } />
						</div>

						<fieldset className="portcullis-row" disabled={ settings.require_roles.locked }>
							<legend>{ strings.roles }</legend>
							<p className="portcullis-help">{ strings.rolesHelp }</p>
							<div className="portcullis-roles">
								{ view.roles.map( ( role ) => (
									<CheckboxControl
										__nextHasNoMarginBottom
										key={ role.slug }
										label={ role.name }
										checked={ form.require_roles.includes( role.slug ) }
										disabled={ settings.require_roles.locked }
										onChange={ ( on ) => set( 'require_roles', toggle( form.require_roles, role.slug, on ) ) }
									/>
								) ) }
							</div>
							<Source setting={ settings.require_roles } />
						</fieldset>

						<div className="portcullis-row">
							<TextControl
								__nextHasNoMarginBottom
								__next40pxDefaultSize
								className="portcullis-days"
								type="number"
								min="0"
								max={ view.maxGraceDays }
								label={ strings.grace }
								help={ strings.graceHelp }
								value={ form.grace_days }
								disabled={ settings.grace_days.locked }
								onChange={ ( value ) => set( 'grace_days', value ) }
							/>
							<Source setting={ settings.grace_days } />
						</div>

						{ feedback && (
							<Notice status={ feedback.status } isDismissible={ false }>
								{ feedback.text }
							</Notice>
						) }
						<Button __next40pxDefaultSize variant="primary" type="submit" isBusy={ saving } disabled={ saving || Object.keys( pending ).length === 0 }>
							{ strings.save }
						</Button>
					</form>
				</CardBody>
			</Card>

			<Card>
				<CardHeader>
					<h2>{ strings.others }</h2>
				</CardHeader>
				<CardBody>
					{ protections.map( ( protection ) => (
						<div className="portcullis-protection" key={ protection.name }>
							<div>
								<strong>{ protection.name }</strong>
								<p>{ protection.detail }</p>
							</div>
							<State on={ protection.active } label={ protection.state } />
						</div>
					) ) }
				</CardBody>
			</Card>
		</div>
	);
}

import apiFetch from '@wordpress/api-fetch';
import { Button, CheckboxControl, Notice, Spinner, TextControl, ToggleControl } from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { changes, formFrom, toggle } from './form';
import Import from './Import';
import Mark from './Mark';
import Pending from './Pending';
import Ring from './Ring';

const PATH = '/portcullis/v1/settings';

/** Where a value comes from, with a lock when the screen cannot change it. */
const Source = ( { setting } ) => (
	<p className={ `portcullis-source${ setting.locked ? ' portcullis-source--locked' : '' }` }>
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
	const [ proof, setProof ] = useState( null );
	const [ listed, setListed ] = useState( false );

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

	const { settings, adoption, status, me, protections } = view;
	const pending = changes( settings, form );
	const set = ( key, value ) => {
		setForm( { ...form, [ key ]: value } );
		setProof( null );
		setFeedback( null );
	};

	const save = ( event ) => {
		event.preventDefault();
		setSaving( true );
		setFeedback( null );
		apiFetch( { path: PATH, method: 'POST', data: proof === null ? pending : { ...pending, confirmation: proof } } )
			.then(
				( answer ) => {
					show( answer );
					setProof( null );
					setFeedback( { status: 'success', text: strings.saved } );
				},
				( error ) => {
					// The server decides what lowers the protection, and then asks who is saving.
					if ( error.code === 'portcullis_confirm' ) {
						setProof( '' );
					}
					fail( error );
				}
			)
			.finally( () => setSaving( false ) );
	};

	return (
		<div className="portcullis-screen">
			<header className="portcullis-brand">
				<Mark />
				<span className="portcullis-brand__name">Portcullis</span>
				<span className="portcullis-brand__by">by Pollora</span>
			</header>

			{ view.notices.map( ( text ) => (
				<Notice key={ text } status="warning" isDismissible={ false }>
					{ text }
				</Notice>
			) ) }

			<section className="portcullis-hero">
				{ adoption && <Ring share={ adoption.protected / adoption.total } /> }
				<div className="portcullis-hero__text">
					<p className="portcullis-eyebrow">{ strings.twoFactor }</p>
					<h2 className="portcullis-headline">{ adoption ? adoption.title : status.title }</h2>
					<p>{ adoption ? adoption.detail : status.detail }</p>
					{ adoption && adoption.protected < adoption.total && (
						<Button variant="link" className="portcullis-who" aria-expanded={ listed } onClick={ () => setListed( ! listed ) }>
							{ listed ? strings.hide : strings.who }
						</Button>
					) }
				</div>
			</section>

			{ listed && adoption && adoption.protected < adoption.total && (
				// Read again when a save changes who is concerned.
				<Pending key={ adoption.title } strings={ strings } />
			) }

			{ /* Read again when the second step is turned on or off. */ }
			<Import key={ String( settings.enabled.value ) } strings={ strings } asked={ me.proof } onImported={ () => apiFetch( { path: PATH } ).then( setView, fail ) } />

			<section className="portcullis-panel">
				<h2>{ strings.settings }</h2>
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

						<div className="portcullis-row">
							<ToggleControl
								__nextHasNoMarginBottom
								label={ strings.email }
								help={ strings.emailHelp }
								checked={ form.methods.includes( 'email' ) }
								disabled={ settings.methods.locked }
								onChange={ ( on ) => set( 'methods', toggle( form.methods, 'email', on ) ) }
							/>
							<ToggleControl
								__nextHasNoMarginBottom
								label={ strings.passkey }
								help={ strings.passkeyHelp }
								checked={ form.methods.includes( 'passkey' ) }
								disabled={ settings.methods.locked }
								onChange={ ( on ) => set( 'methods', toggle( form.methods, 'passkey', on ) ) }
							/>
							{ view.addedMethods.map( ( method ) => (
								<ToggleControl
									__nextHasNoMarginBottom
									key={ method.id }
									label={ method.label }
									help={ strings.addedHelp }
									checked={ form.methods.includes( method.id ) }
									disabled={ settings.methods.locked }
									onChange={ ( on ) => set( 'methods', toggle( form.methods, method.id, on ) ) }
								/>
							) ) }
							<Source setting={ settings.methods } />
						</div>

						<div className="portcullis-row">
							<ToggleControl
								__nextHasNoMarginBottom
								label={ strings.passwordless }
								help={ strings.passwordlessHelp }
								checked={ form.passwordless }
								disabled={ settings.passwordless.locked || ! form.enabled || ! form.methods.includes( 'passkey' ) }
								onChange={ ( on ) => set( 'passwordless', on ) }
							/>
							<Source setting={ settings.passwordless } />
						</div>

						<div className="portcullis-row">
							<TextControl
								__nextHasNoMarginBottom
								__next40pxDefaultSize
								className="portcullis-days"
								type="number"
								min="0"
								max={ view.maxTrustedDays }
								label={ strings.trusted }
								help={ strings.trustedHelp }
								value={ form.trusted_devices_days }
								disabled={ settings.trusted_devices_days.locked }
								onChange={ ( value ) => set( 'trusted_devices_days', value ) }
							/>
							<Source setting={ settings.trusted_devices_days } />
						</div>

						{ feedback && (
							<Notice status={ feedback.status } isDismissible={ false }>
								{ feedback.text }
							</Notice>
						) }
						{ proof !== null && (
							<TextControl
								__nextHasNoMarginBottom
								__next40pxDefaultSize
								className="portcullis-days portcullis-proof"
								type={ me.proof.secret ? 'password' : 'text' }
								autoComplete={ me.proof.secret ? 'current-password' : 'one-time-code' }
								label={ me.proof.label }
								value={ proof }
								onChange={ setProof }
							/>
						) }
						<Button __next40pxDefaultSize variant="primary" type="submit" isBusy={ saving } disabled={ saving || Object.keys( pending ).length === 0 }>
							{ strings.save }
						</Button>
					</form>
			</section>

			<section>
				<h2 className="portcullis-title">{ strings.others }</h2>
				<div className="portcullis-protections">
					{ protections.map( ( protection ) => (
						<div className="portcullis-panel portcullis-protection" key={ protection.name }>
							<State on={ protection.active } label={ protection.state } />
							<strong>{ protection.name }</strong>
							<p>{ protection.detail }</p>
						</div>
					) ) }
				</div>
			</section>
		</div>
	);
}

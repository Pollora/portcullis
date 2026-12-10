import apiFetch from '@wordpress/api-fetch';
import { Button, Notice, TextControl } from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';

const PATH = '/portcullis/v1/import';

/**
 * What a site coming from the Two Factor plugin has left to do. Nothing otherwise.
 *
 * `asked` says what proves it is you (label, and whether it is a password).
 */
export default function Import( { strings, asked, onImported } ) {
	const [ panel, setPanel ] = useState( null );
	const [ importing, setImporting ] = useState( false );
	const [ feedback, setFeedback ] = useState( null );
	const [ proof, setProof ] = useState( null );

	const fail = ( error ) => setFeedback( { status: 'error', text: error.message || strings.failed } );

	useEffect( () => {
		apiFetch( { path: PATH } ).then( ( answer ) => setPanel( answer.panel ), fail );
	}, [] );

	const takeOver = () => {
		setImporting( true );
		setFeedback( null );
		apiFetch( { path: PATH, method: 'POST', data: proof === null ? {} : { confirmation: proof } } )
			.then(
				( answer ) => {
					setPanel( answer.panel );
					setProof( null );
					setFeedback( { status: 'success', text: answer.message } );
					onImported();
				},
				( error ) => {
					// The server asks who takes the accounts over to prove it is them.
					if ( error.code === 'portcullis_confirm' ) {
						setProof( '' );
					}
					fail( error );
				}
			)
			.finally( () => setImporting( false ) );
	};

	if ( ! panel && ! feedback ) {
		return null;
	}

	return (
		<section className="portcullis-panel">
			<h2>{ strings.migration }</h2>
			{ feedback && (
				<Notice status={ feedback.status } isDismissible={ false }>
					{ feedback.text }
				</Notice>
			) }
			{ panel && <p>{ panel.detail }</p> }
			{ panel?.advice && <p className="portcullis-help">{ panel.advice }</p> }
			{ panel?.rows.length > 0 && (
				<table className="portcullis-accounts">
					<thead>
						<tr>
							<th scope="col">{ strings.account }</th>
							<th scope="col">{ strings.why }</th>
						</tr>
					</thead>
					<tbody>
						{ panel.rows.map( ( row ) => (
							<tr key={ row.login }>
								<td>
									<strong>{ row.name }</strong>
									<span>{ row.login }</span>
								</td>
								<td>{ row.reason }</td>
							</tr>
						) ) }
					</tbody>
				</table>
			) }
			{ panel?.more && <p className="portcullis-help">{ panel.more }</p> }
			{ panel?.ready && proof !== null && (
				<TextControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					className="portcullis-days portcullis-proof"
					type={ asked.secret ? 'password' : 'text' }
					autoComplete={ asked.secret ? 'current-password' : 'one-time-code' }
					label={ asked.label }
					value={ proof }
					onChange={ setProof }
				/>
			) }
			{ panel?.ready && (
				<Button __next40pxDefaultSize variant="primary" isBusy={ importing } disabled={ importing } onClick={ takeOver }>
					{ strings.takeOver }
				</Button>
			) }
			{ panel?.plugins && (
				<Button __next40pxDefaultSize variant="secondary" href={ panel.plugins }>
					{ strings.plugins }
				</Button>
			) }
		</section>
	);
}

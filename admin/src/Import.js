import apiFetch from '@wordpress/api-fetch';
import { Button, Notice } from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';

const PATH = '/portcullis/v1/import';

/** What a site coming from the Two Factor plugin has left to do. Nothing otherwise. */
export default function Import( { strings, onImported } ) {
	const [ panel, setPanel ] = useState( null );
	const [ importing, setImporting ] = useState( false );
	const [ feedback, setFeedback ] = useState( null );

	const fail = ( error ) => setFeedback( { status: 'error', text: error.message || strings.failed } );

	useEffect( () => {
		apiFetch( { path: PATH } ).then( ( answer ) => setPanel( answer.panel ), fail );
	}, [] );

	const takeOver = () => {
		setImporting( true );
		setFeedback( null );
		apiFetch( { path: PATH, method: 'POST' } )
			.then( ( answer ) => {
				setPanel( answer.panel );
				setFeedback( { status: 'success', text: answer.message } );
				onImported();
			}, fail )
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

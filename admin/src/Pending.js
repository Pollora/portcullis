import apiFetch from '@wordpress/api-fetch';
import { Button, Notice, Spinner } from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';

const PATH = '/portcullis/v1/pending';

/** Who has no second factor yet, and the reminder. */
export default function Pending( { strings } ) {
	const [ list, setList ] = useState( null );
	const [ sending, setSending ] = useState( false );
	const [ feedback, setFeedback ] = useState( null );

	const fail = ( error ) => setFeedback( { status: 'error', text: error.message || strings.failed } );

	useEffect( () => {
		apiFetch( { path: PATH } ).then( setList, fail );
	}, [] );

	const remind = () => {
		setSending( true );
		setFeedback( null );
		apiFetch( { path: PATH, method: 'POST' } )
			.then( ( answer ) => {
				setList( answer );
				setFeedback( { status: 'info', text: answer.message } );
			}, fail )
			.finally( () => setSending( false ) );
	};

	return (
		<section className="portcullis-panel">
			<h2>{ strings.pending }</h2>
			{ ! list && ! feedback && <Spinner /> }
			{ list && (
				<table className="portcullis-accounts">
					<thead>
						<tr>
							<th scope="col">{ strings.account }</th>
							<th scope="col">{ strings.standing }</th>
						</tr>
					</thead>
					<tbody>
						{ list.rows.map( ( row ) => (
							<tr key={ row.login }>
								<td>
									<strong>{ row.name }</strong>
									<span>{ row.login }</span>
								</td>
								<td className={ row.overdue ? 'portcullis-overdue' : undefined }>
									{ row.status }
									{ row.reminded && <span>{ row.reminded }</span> }
								</td>
							</tr>
						) ) }
					</tbody>
				</table>
			) }
			{ list?.more && <p className="portcullis-help">{ list.more }</p> }
			{ feedback && (
				<Notice status={ feedback.status } isDismissible={ false }>
					{ feedback.text }
				</Notice>
			) }
			{ list && (
				<>
					<Button __next40pxDefaultSize variant="secondary" isBusy={ sending } disabled={ sending } onClick={ remind }>
						{ strings.remind }
					</Button>
					<p className="portcullis-help">{ strings.remindHelp }</p>
				</>
			) }
		</section>
	);
}

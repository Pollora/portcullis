const RADIUS = 66;
const LENGTH = 2 * Math.PI * RADIUS;

/** The share of the accounts concerned that are protected. The words beside it say the same. */
export default function Ring( { share } ) {
	const percent = new Intl.NumberFormat( document.documentElement.lang || undefined, { style: 'percent' } ).format( share );

	return (
		<div className={ `portcullis-ring${ share === 1 ? ' portcullis-ring--full' : '' }` } aria-hidden="true">
			<svg viewBox="0 0 160 160" width="160" height="160">
				<defs>
					<linearGradient id="portcullis-ring-g" x1="0" y1="0" x2="1" y2="1">
						<stop offset="0" stopColor="#fb196d" />
						<stop offset="1" stopColor="#feb017" />
					</linearGradient>
				</defs>
				<circle className="portcullis-ring__track" cx="80" cy="80" r={ RADIUS } />
				{ share > 0 && (
					<circle className="portcullis-ring__arc" cx="80" cy="80" r={ RADIUS } strokeDasharray={ `${ share * LENGTH } ${ LENGTH }` } transform="rotate(-90 80 80)" />
				) }
			</svg>
			<span className="portcullis-ring__value">{ percent }</span>
		</div>
	);
}

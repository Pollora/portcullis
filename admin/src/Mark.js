/** The mark of Portcullis: a cell of the hive, in the gradient of Pollora, holding a lowered gate. */
export default function Mark() {
	return (
		<svg className="portcullis-mark" viewBox="0 0 32 32" width="44" height="44" aria-hidden="true">
			<defs>
				<linearGradient id="portcullis-mark-g" x1="0" y1="0" x2="1" y2="1">
					<stop offset="0" stopColor="#fb196d" />
					<stop offset="1" stopColor="#ff8c12" />
				</linearGradient>
			</defs>
			<path d="M16 1l13 7.5v15L16 31 3 23.5v-15z" fill="url(#portcullis-mark-g)" />
			<path d="M11 9v13l1 2.4 1-2.4V9zM15 9v13l1 2.4 1-2.4V9zM19 9v13l1 2.4 1-2.4V9z" fill="#1d142a" />
			<path d="M9.5 12.5h13M9.5 17.5h13" stroke="#1d142a" strokeWidth="1.8" />
		</svg>
	);
}

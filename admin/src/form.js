/** Settings typed in a text field. */
const NUMBERS = [ 'grace_days', 'trusted_devices_days' ];

/** What the form starts from: the value in force of each setting. */
export const formFrom = ( settings ) =>
	Object.fromEntries(
		Object.entries( settings ).map( ( [ key, setting ] ) => [ key, NUMBERS.includes( key ) ? String( setting.value ) : setting.value ] )
	);

const same = ( a, b ) => JSON.stringify( Array.isArray( a ) ? [ ...a ].sort() : a ) === JSON.stringify( Array.isArray( b ) ? [ ...b ].sort() : b );

/**
 * The settings to save: those the person changed, never a locked one. Leaving the others out keeps them following their default.
 */
export const changes = ( settings, form ) => {
	const initial = formFrom( settings );

	return Object.fromEntries(
		Object.entries( form )
			.filter( ( [ key, value ] ) => ! settings[ key ].locked && ! same( value, initial[ key ] ) )
			.map( ( [ key, value ] ) => [ key, NUMBERS.includes( key ) ? value.trim() : value ] )
	);
};

/** The list with the role added, or removed. */
export const toggle = ( roles, role, on ) => ( on ? [ ...roles.filter( ( r ) => r !== role ), role ] : roles.filter( ( r ) => r !== role ) );

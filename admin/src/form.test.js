import { changes, formFrom, toggle } from './form';

const settings = {
	enabled: { value: true, locked: false },
	require_roles: { value: [ 'administrator', 'editor' ], locked: false },
	grace_days: { value: 14, locked: false },
};

test( 'an untouched form saves nothing', () => {
	expect( changes( settings, formFrom( settings ) ) ).toEqual( {} );
} );

test( 'only what changed is saved, whatever the order of the roles', () => {
	const form = { ...formFrom( settings ), require_roles: [ 'editor', 'administrator' ], grace_days: ' 7 ' };

	expect( changes( settings, form ) ).toEqual( { grace_days: '7' } );
} );

test( 'a locked setting is never sent', () => {
	const locked = { ...settings, enabled: { value: true, locked: true } };

	expect( changes( locked, { ...formFrom( locked ), enabled: false } ) ).toEqual( {} );
} );

test( 'roles are added once and removed', () => {
	expect( toggle( [ 'editor' ], 'editor', true ) ).toEqual( [ 'editor' ] );
	expect( toggle( [ 'editor' ], 'author', true ) ).toEqual( [ 'editor', 'author' ] );
	expect( toggle( [ 'editor', 'author' ], 'editor', false ) ).toEqual( [ 'author' ] );
} );

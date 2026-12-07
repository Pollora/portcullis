import { createRoot } from '@wordpress/element';
import App from './App';
import './style.css';

const container = document.getElementById( 'portcullis-settings' );

if ( container ) {
	createRoot( container ).render( <App strings={ window.portcullisSettings.strings } /> );
}

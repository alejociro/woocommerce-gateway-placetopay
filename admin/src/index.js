import { createElement, render } from '@wordpress/element';
import App from './App';
import './style.scss';

const root = document.getElementById( 'p2p-admin' );

if ( root ) {
	render( <App config={ JSON.parse( root.dataset.config ) } />, root );
}

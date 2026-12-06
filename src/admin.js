/**
 * The Concierge dashboard: one view per menu item, chosen by `data-view`, as in Chiaro,
 * Agenda and Postino. Data comes from the `concierge/v1/admin` API.
 */
import domReady from '@wordpress/dom-ready';
import { mount as bancoMount } from '@frascella-dev/banco-wp-ui-kit';

import Overview from './views/Overview';
import Connect from './views/Connect';
import Connections from './views/Connections';
import Tools from './views/Tools';
import Activity from './views/Activity';
import Rules from './views/Rules';
import Settings from './views/Settings';
import './admin.scss';

const VIEWS = { overview: Overview, connect: Connect, connections: Connections, tools: Tools, activity: Activity, rules: Rules, settings: Settings };

domReady( () => {
	const mount = document.getElementById( 'concierge-app' );
	if ( mount ) {
		const View = VIEWS[ mount.dataset.view ] || Overview;
		bancoMount( mount.id, View, { appClass: false } );
	}
} );

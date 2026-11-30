/**
 * Settings: the log, other plugins' abilities, data on uninstall, and the wp-config switches.
 */
import { Card, CardBody, CardHeader, ToggleControl, SelectControl } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

export default function Settings( { state, save } ) {
	const { settings, developer_constants: constants } = state;
	return (
		<div className="concierge__grid">
			<Card>
				<CardHeader><strong>{ __( 'Activity log', 'concierge' ) }</strong></CardHeader>
				<CardBody className="concierge__stack">
					<SelectControl
						__nextHasNoMarginBottom
						label={ __( 'Keep the log and undo history for', 'concierge' ) }
						value={ String( settings.log_retention ) }
						options={ [
							{ value: '30', label: __( '30 days', 'concierge' ) },
							{ value: '90', label: __( '90 days', 'concierge' ) },
							{ value: '180', label: __( '180 days', 'concierge' ) },
							{ value: '365', label: __( '1 year', 'concierge' ) },
							{ value: '0', label: __( 'Forever', 'concierge' ) },
						] }
						onChange={ ( v ) => save( { log_retention: Number( v ) } ) }
					/>
					<ToggleControl
						__nextHasNoMarginBottom
						label={ __( 'Record what each call asked for', 'concierge' ) }
						help={ __( 'Arguments are stored with passwords, keys and tokens removed. Long texts are shortened.', 'concierge' ) }
						checked={ settings.log_arguments }
						onChange={ ( log_arguments ) => save( { log_arguments } ) }
					/>
				</CardBody>
			</Card>
			<Card>
				<CardHeader><strong>{ __( 'Abilities', 'concierge' ) }</strong></CardHeader>
				<CardBody className="concierge__stack">
					<ToggleControl
						__nextHasNoMarginBottom
						label={ __( 'Publish Concierge\'s tools as WordPress abilities', 'concierge' ) }
						help={ __( 'Lets WordPress\'s own AI features and the official MCP Adapter use them too (through /wp-json/wp-abilities/v1, with the same permissions).', 'concierge' ) }
						checked={ settings.expose_abilities }
						onChange={ ( expose_abilities ) => save( { expose_abilities } ) }
					/>
					<ToggleControl
						__nextHasNoMarginBottom
						label={ __( 'Delete everything on uninstall', 'concierge' ) }
						help={ __( 'Settings, connections, the log and undo history. Off: deleting the plugin keeps them, in case you reinstall.', 'concierge' ) }
						checked={ settings.delete_data }
						onChange={ ( delete_data ) => save( { delete_data } ) }
					/>
				</CardBody>
			</Card>
			<Card className="concierge__span">
				<CardHeader><strong>{ __( 'Switches in wp-config.php', 'concierge' ) }</strong></CardHeader>
				<CardBody>
					<p className="concierge__muted">{ __( 'The most powerful tools need a line in wp-config.php as well as the switch here, so that nobody who gets into this screen can turn them on alone.', 'concierge' ) }</p>
					<table className="concierge__table">
						<tbody>
							<tr>
								<td><code>define( 'CONCIERGE_DEVELOPER', true );</code></td>
								<td>{ __( 'Writing files, raw options, WP-CLI.', 'concierge' ) }</td>
								<td><span className={ `concierge__tag ${ constants.CONCIERGE_DEVELOPER ? 'is-danger' : '' }` }>{ constants.CONCIERGE_DEVELOPER ? __( 'set', 'concierge' ) : __( 'not set', 'concierge' ) }</span></td>
							</tr>
							<tr>
								<td><code>define( 'CONCIERGE_ALLOW_PHP_EVAL', true );</code></td>
								<td>{ __( 'Running PHP code. Only on a development copy.', 'concierge' ) }</td>
								<td><span className={ `concierge__tag ${ constants.CONCIERGE_ALLOW_PHP_EVAL ? 'is-danger' : '' }` }>{ constants.CONCIERGE_ALLOW_PHP_EVAL ? __( 'set', 'concierge' ) : __( 'not set', 'concierge' ) }</span></td>
							</tr>
						</tbody>
					</table>
					<p className="concierge__muted">{ __( 'Concierge version', 'concierge' ) } { state.version }</p>
				</CardBody>
			</Card>
		</div>
	);
}

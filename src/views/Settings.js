/**
 * Settings: the log, other plugins' abilities, data on uninstall, and the wp-config switches.
 * Sections on the side, one Save, like the siblings' Settings.
 */
import { ToggleControl } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { SelectField } from '@frascella-dev/banco-wp-ui-kit';

import { Badge, Card, Header, Loading, PageNotice, Sections, common, useSettings } from '../components';

const sectionList = () => [
	[ 'log', __( 'Activity log', 'concierge' ) ],
	[ 'abilities', __( 'Abilities and data', 'concierge' ) ],
	[ 'status', __( 'Status', 'concierge' ) ],
];

export default function Settings() {
	const { state, draft, set, notice, setNotice, saveButton } = useSettings();

	return (
		<div className="banco-app">
			<Header view="settings" title={ __( 'Settings', 'concierge' ) } actions={ saveButton } />
			<PageNotice notice={ notice } onRemove={ () => setNotice( null ) } />
			{ ! draft ? <Loading /> : (
				<Sections sections={ sectionList() } label={ __( 'Settings sections', 'concierge' ) }>
					{ ( section ) => (
						<>
							{ section === 'log' && (
								<Card title={ __( 'Activity log', 'concierge' ) } subtitle={ __( 'Every call is logged, with what it changed and how to undo it.', 'concierge' ) }>
									<div className="banco-fields">
										<SelectField
											{ ...common }
											label={ __( 'Keep the log and undo history for', 'concierge' ) }
											value={ String( draft.log_retention ) }
											options={ [
												{ value: '30', label: __( '30 days', 'concierge' ) },
												{ value: '90', label: __( '90 days', 'concierge' ) },
												{ value: '180', label: __( '180 days', 'concierge' ) },
												{ value: '365', label: __( '1 year', 'concierge' ) },
												{ value: '0', label: __( 'Forever', 'concierge' ) },
											] }
											onChange={ ( v ) => set( { log_retention: Number( v ) } ) }
										/>
										<ToggleControl
											__nextHasNoMarginBottom
											label={ __( 'Record what each call asked for', 'concierge' ) }
											help={ __( 'Arguments are stored with passwords, keys and tokens removed. Long texts are shortened.', 'concierge' ) }
											checked={ draft.log_arguments }
											onChange={ ( log_arguments ) => set( { log_arguments } ) }
										/>
									</div>
								</Card>
							) }

							{ section === 'abilities' && (
								<Card title={ __( 'Abilities and data', 'concierge' ) }>
									<div className="banco-fields">
										<ToggleControl
											__nextHasNoMarginBottom
											label={ __( 'Publish Concierge’s tools as WordPress abilities', 'concierge' ) }
											help={ __( 'Lets WordPress’s own AI features and the official MCP Adapter use them too (through /wp-json/wp-abilities/v1, with the same permissions).', 'concierge' ) }
											checked={ draft.expose_abilities }
											onChange={ ( expose_abilities ) => set( { expose_abilities } ) }
										/>
										<ToggleControl
											__nextHasNoMarginBottom
											label={ __( 'Delete everything on uninstall', 'concierge' ) }
											help={ __( 'Settings, connections, the log and undo history. Off: deleting the plugin keeps them, in case you reinstall.', 'concierge' ) }
											checked={ draft.delete_data }
											onChange={ ( delete_data ) => set( { delete_data } ) }
										/>
									</div>
								</Card>
							) }

							{ section === 'status' && (
								<Card flush title={ __( 'Switches in wp-config.php', 'concierge' ) } subtitle={ __( 'The most powerful tools need a line in wp-config.php as well as the switch here, so that nobody who gets into this screen can turn them on alone.', 'concierge' ) }>
									<table className="banco-table">
										<tbody>
											{ [
												[ 'CONCIERGE_DEVELOPER', __( 'Writing files, raw options, WP-CLI.', 'concierge' ) ],
												[ 'CONCIERGE_ALLOW_PHP_EVAL', __( 'Running PHP code. Only on a development copy.', 'concierge' ) ],
											].map( ( [ name, what ] ) => (
												<tr key={ name }>
													<td>
														<code>{ `define( '${ name }', true );` }</code>
														<span className="banco-table__secondary">{ what }</span>
													</td>
													<td className="is-actions">
														{ state.developer_constants[ name ] ? <Badge tone="bad">{ __( 'set', 'concierge' ) }</Badge> : <Badge>{ __( 'not set', 'concierge' ) }</Badge> }
													</td>
												</tr>
											) ) }
											<tr>
												<td>{ __( 'Concierge version', 'concierge' ) }</td>
												<td className="is-actions">{ state.version }</td>
											</tr>
										</tbody>
									</table>
								</Card>
							) }
						</>
					) }
				</Sections>
			) }
		</div>
	);
}

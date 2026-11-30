/**
 * Site brief: what every AI client is told about this site before it does anything.
 */
import { useState } from '@wordpress/element';
import { Card, CardBody, CardHeader, TextareaControl, Button } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

export default function Brief( { state, save } ) {
	const [ brief, setBrief ] = useState( state.settings.brief );
	const [ busy, setBusy ] = useState( false );
	const dirty = brief !== state.settings.brief;

	return (
		<div className="concierge__grid">
			<Card>
				<CardHeader><strong>{ __( 'Site brief', 'concierge' ) }</strong></CardHeader>
				<CardBody>
					<p className="concierge__muted">{ __( 'Tone, language, audience, house rules ("never publish without asking", "British English", "product names in bold"). Clients read it when they connect.', 'concierge' ) }</p>
					<TextareaControl __nextHasNoMarginBottom value={ brief } onChange={ setBrief } rows={ 14 } placeholder={ __( 'We write for small business owners, in a warm and plain tone…', 'concierge' ) } />
					<div className="concierge__buttons">
						<Button variant="primary" disabled={ ! dirty || busy } isBusy={ busy } onClick={ () => {
							setBusy( true );
							save( { brief } ).finally( () => setBusy( false ) );
						} }>{ __( 'Save brief', 'concierge' ) }</Button>
						{ dirty && <Button variant="tertiary" onClick={ () => setBrief( state.settings.brief ) }>{ __( 'Discard changes', 'concierge' ) }</Button> }
					</div>
				</CardBody>
			</Card>
			<Card>
				<CardHeader><strong>{ __( 'What clients receive', 'concierge' ) }</strong></CardHeader>
				<CardBody>
					<p className="concierge__muted">{ __( 'Your brief, plus the rules in force on this site. Updated when you save.', 'concierge' ) }</p>
					<pre className="concierge__preview">{ state.instructions }</pre>
				</CardBody>
			</Card>
		</div>
	);
}

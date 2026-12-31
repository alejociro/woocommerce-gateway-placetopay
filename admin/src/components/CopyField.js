import { createElement, useState } from '@wordpress/element';
import { Button } from '@wordpress/components';
import { useCopyToClipboard } from '@wordpress/compose';

export default function CopyField( { label, help, value, i18n } ) {
	const [ copied, setCopied ] = useState( false );
	const ref = useCopyToClipboard( value, () => {
		setCopied( true );
		setTimeout( () => setCopied( false ), 2000 );
	} );

	return (
		<div className="p2p-admin__copy-field">
			<span className="p2p-admin__label">{ label }</span>
			<div className="p2p-admin__copy-row">
				<code className="p2p-admin__code">{ value }</code>
				<Button variant="secondary" ref={ ref } size="compact">
					{ copied ? i18n.copied : i18n.copy }
				</Button>
			</div>
			{ help && <p className="p2p-admin__help">{ help }</p> }
		</div>
	);
}

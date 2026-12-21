import { createElement } from '@wordpress/element';
import { Card, CardBody, CardHeader } from '@wordpress/components';

export default function Section( { title, help, className = '', children, footer } ) {
	return (
		<Card className={ `p2p-admin__card ${ className }` }>
			<CardHeader>
				<div>
					<h2 className="p2p-admin__card-title">{ title }</h2>
					{ help && <p className="p2p-admin__card-help">{ help }</p> }
				</div>
			</CardHeader>
			{ children && <CardBody className="p2p-admin__card-body">{ children }</CardBody> }
			{ footer }
		</Card>
	);
}

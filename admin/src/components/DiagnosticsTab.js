import { createElement, useEffect, useState } from '@wordpress/element';
import { Button, Dashicon, Notice, Spinner } from '@wordpress/components';
import { useCopyToClipboard } from '@wordpress/compose';
import Section from './Section';

const ICONS = {
	ok: 'yes-alt',
	warning: 'warning',
	error: 'dismiss',
	info: 'info-outline',
};

function report( config, groups ) {
	const lines = [ `${ config.client } - ${ new Date().toISOString() }` ];

	groups.forEach( ( group ) => {
		lines.push( '', `## ${ group.title }` );
		group.items.forEach( ( item ) =>
			lines.push( `- [${ item.status }] ${ item.label }: ${ item.value }` )
		);
	} );

	return lines.join( '\n' );
}

export default function DiagnosticsTab( { api, config } ) {
	const { i18n } = config;
	const [ groups, setGroups ] = useState( null );
	const [ loading, setLoading ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ copied, setCopied ] = useState( false );
	const copyRef = useCopyToClipboard( () => report( config, groups || [] ), () => setCopied( true ) );

	const load = async () => {
		setLoading( true );
		setError( '' );
		setCopied( false );

		try {
			setGroups( ( await api.diagnostics() ).groups );
		} catch ( requestError ) {
			setError( requestError?.message || i18n.requestFailed );
		} finally {
			setLoading( false );
		}
	};

	useEffect( () => {
		load();
	}, [] );

	const statusLabel = {
		ok: i18n.statusOk,
		warning: i18n.statusWarning,
		error: i18n.statusError,
		info: i18n.statusInfo,
	};

	return (
		<div className="p2p-admin__diagnostics">
			<div className="p2p-admin__toolbar p2p-admin__toolbar--end">
				<Button variant="secondary" onClick={ load } isBusy={ loading } disabled={ loading }>
					{ i18n.refresh }
				</Button>
				<Button variant="primary" ref={ copyRef } disabled={ ! groups || loading }>
					{ i18n.copyReport }
				</Button>
			</div>

			{ copied && (
				<Notice status="success" onRemove={ () => setCopied( false ) }>
					{ i18n.reportCopied }
				</Notice>
			) }
			{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
			{ ! groups && ! error && <Spinner /> }

			{ groups &&
				groups.map( ( group ) => (
					<Section key={ group.id } title={ group.title } className="p2p-admin__card--wide">
						<ul className="p2p-admin__checks">
							{ group.items.map( ( item ) => (
								<li key={ item.label } className={ `p2p-admin__check p2p-admin__check--${ item.status }` }>
									<Dashicon icon={ ICONS[ item.status ] } title={ statusLabel[ item.status ] } />
									<span className="p2p-admin__check-label">{ item.label }</span>
									<span className="p2p-admin__check-value">
										{ item.value }
										{ item.help && <span className="p2p-admin__help">{ item.help }</span> }
									</span>
								</li>
							) ) }
						</ul>
					</Section>
				) ) }
		</div>
	);
}

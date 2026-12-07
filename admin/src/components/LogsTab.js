import { createElement, useEffect, useMemo, useState } from '@wordpress/element';
import { Button, Notice, SelectControl, Spinner, TextControl } from '@wordpress/components';
import Section from './Section';

const LEVEL_GROUPS = {
	error: [ 'emergency', 'alert', 'critical', 'error' ],
	warning: [ 'warning' ],
	info: [ 'notice', 'info' ],
	debug: [ 'debug' ],
};

const PAGE_SIZE = 100;

const SHORT_MESSAGE_LENGTH = 300;

function LogEntry( { entry, i18n } ) {
	const [ expanded, setExpanded ] = useState( false );
	const group = groupOf( entry.level );
	const long = entry.message.length > SHORT_MESSAGE_LENGTH;

	return (
		<div className={ `p2p-admin__log-entry p2p-admin__log-entry--${ group }` }>
			<span className="p2p-admin__log-time">{ entry.time.replace( 'T', ' ' ).slice( 0, 19 ) }</span>
			<span className={ `p2p-admin__level p2p-admin__level--${ group }` }>{ entry.level }</span>
			<div>
				<pre className="p2p-admin__log-message">
					{ long && ! expanded ? `${ entry.message.slice( 0, SHORT_MESSAGE_LENGTH ) }…` : entry.message }
				</pre>
				{ long && (
					<Button variant="link" onClick={ () => setExpanded( ! expanded ) }>
						{ expanded ? i18n.showLess : i18n.showAll }
					</Button>
				) }
			</div>
		</div>
	);
}

const groupOf = ( level ) =>
	Object.keys( LEVEL_GROUPS ).find( ( group ) => LEVEL_GROUPS[ group ].includes( level ) ) || 'info';

function download( name, entries ) {
	const text = entries
		.slice()
		.reverse()
		.map( ( entry ) => `${ entry.time } ${ entry.level.toUpperCase() } ${ entry.message }` )
		.join( '\n' );
	const url = URL.createObjectURL( new Blob( [ text ], { type: 'text/plain' } ) );
	const link = document.createElement( 'a' );

	link.href = url;
	link.download = name;
	link.click();
	URL.revokeObjectURL( url );
}

export default function LogsTab( { api, config } ) {
	const { i18n } = config;
	const [ files, setFiles ] = useState( null );
	const [ file, setFile ] = useState( '' );
	const [ log, setLog ] = useState( null );
	const [ loading, setLoading ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ level, setLevel ] = useState( '' );
	const [ search, setSearch ] = useState( '' );
	const [ limit, setLimit ] = useState( PAGE_SIZE );

	useEffect( () => setLimit( PAGE_SIZE ), [ file, level, search ] );

	const loadFiles = async () => {
		setError( '' );

		try {
			const response = await api.logs();
			setFiles( response.files );
			setFile( ( current ) =>
				response.files.some( ( item ) => item.name === current )
					? current
					: response.files[ 0 ]?.name || ''
			);
		} catch ( requestError ) {
			setFiles( [] );
			setError( requestError?.message || i18n.requestFailed );
		}
	};

	const loadFile = async ( name ) => {
		if ( ! name ) {
			setLog( null );
			return;
		}

		setLoading( true );
		setError( '' );

		try {
			setLog( await api.logFile( name ) );
		} catch ( requestError ) {
			setLog( null );
			setError( requestError?.message || i18n.requestFailed );
		} finally {
			setLoading( false );
		}
	};

	useEffect( () => {
		loadFiles();
	}, [] );

	useEffect( () => {
		loadFile( file );
	}, [ file ] );

	const entries = useMemo( () => {
		const term = search.trim().toLowerCase();

		return ( log?.entries || [] ).filter(
			( entry ) =>
				( ! level || groupOf( entry.level ) === level ) &&
				( ! term || entry.message.toLowerCase().includes( term ) )
		);
	}, [ log, level, search ] );

	if ( files === null ) {
		return <Spinner />;
	}

	if ( files.length === 0 ) {
		return (
			<Section title={ i18n.noLogs } help={ i18n.noLogsHelp }>
				{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
				<a href={ config.links.wooCommerceLogs }>{ i18n.wooCommerceLogs }</a>
			</Section>
		);
	}

	return (
		<div className="p2p-admin__logs">
			<div className="p2p-admin__toolbar">
				<SelectControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ i18n.logFile }
					value={ file }
					options={ files.map( ( item ) => ( { value: item.name, label: item.date } ) ) }
					onChange={ setFile }
				/>
				<SelectControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ i18n.logLevel }
					value={ level }
					options={ [
						{ value: '', label: i18n.allLevels },
						{ value: 'error', label: i18n.levelError },
						{ value: 'warning', label: i18n.levelWarning },
						{ value: 'info', label: i18n.levelInfo },
						{ value: 'debug', label: i18n.levelDebug },
					] }
					onChange={ setLevel }
				/>
				<div className="p2p-admin__toolbar-search">
					<TextControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						type="search"
						label={ i18n.search }
						placeholder={ i18n.searchPlaceholder }
						value={ search }
						onChange={ setSearch }
					/>
				</div>
				<div className="p2p-admin__toolbar-actions">
					<Button variant="secondary" onClick={ () => { loadFiles(); loadFile( file ); } } disabled={ loading }>
						{ i18n.refresh }
					</Button>
					<Button variant="secondary" onClick={ () => download( file, log?.entries || [] ) } disabled={ ! log }>
						{ i18n.download }
					</Button>
				</div>
			</div>

			{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
			{ log?.truncated && <Notice status="warning" isDismissible={ false }>{ i18n.truncated }</Notice> }

			{ loading ? (
				<Spinner />
			) : (
				<div className="p2p-admin__log-list">
					<p className="p2p-admin__help">{ i18n.entries.replace( '%d', entries.length ) }</p>
					{ entries.length === 0 && <p>{ i18n.noEntries }</p> }
					{ entries.slice( 0, limit ).map( ( entry, index ) => (
						<LogEntry key={ `${ file }-${ index }` } entry={ entry } i18n={ i18n } />
					) ) }
					{ entries.length > limit && (
						<div className="p2p-admin__log-more">
							<Button variant="secondary" onClick={ () => setLimit( limit + PAGE_SIZE ) }>
								{ i18n.showMore }
							</Button>
						</div>
					) }
				</div>
			) }
		</div>
	);
}

import {
	createElement,
	useEffect,
	useMemo,
	useState,
} from '@wordpress/element';
import { Button, Notice, Snackbar, TabPanel } from '@wordpress/components';
import { createApi } from './api';
import Header from './components/Header';
import SettingsTab from './components/SettingsTab';
import LogsTab from './components/LogsTab';
import TransactionsTab from './components/TransactionsTab';
import SavedCardsTab from './components/SavedCardsTab';
import DiagnosticsTab from './components/DiagnosticsTab';

const isEqual = ( a, b ) => JSON.stringify( a ) === JSON.stringify( b );

export default function App( { config } ) {
	const { i18n } = config;
	const api = useMemo( () => createApi( config.restNamespace ), [] );

	const [ saved, setSaved ] = useState( config.settings.values );
	const [ values, setValues ] = useState( config.settings.values );
	const [ secrets, setSecrets ] = useState( {} );
	const [ savedSecrets, setSavedSecrets ] = useState(
		config.settings.secrets
	);
	const [ saving, setSaving ] = useState( false );
	const [ errors, setErrors ] = useState( [] );
	const [ snackbar, setSnackbar ] = useState( '' );

	const dirty =
		! isEqual( values, saved ) ||
		Object.values( secrets ).some( ( secret ) => secret !== '' );

	useEffect( () => {
		const warn = ( event ) => {
			if ( dirty ) {
				event.preventDefault();
				event.returnValue = '';
			}
		};

		window.addEventListener( 'beforeunload', warn );

		return () => window.removeEventListener( 'beforeunload', warn );
	}, [ dirty ] );

	const setValue = ( key, value ) =>
		setValues( ( current ) => ( { ...current, [ key ]: value } ) );

	const setSecret = ( key, value ) =>
		setSecrets( ( current ) => ( { ...current, [ key ]: value } ) );

	const discard = () => {
		setValues( saved );
		setSecrets( {} );
		setErrors( [] );
	};

	const save = async () => {
		setSaving( true );
		setErrors( [] );

		try {
			const response = await api.saveSettings( { ...values, ...secrets } );

			setSaved( response.values );
			setValues( response.values );
			setSavedSecrets( response.secrets );
			setSecrets( {} );
			setSnackbar( i18n.saved );
		} catch ( error ) {
			setErrors(
				error?.errors?.length
					? error.errors
					: [ error?.message || i18n.saveFailed ]
			);

			if ( error?.values ) {
				setSaved( error.values );
			}
		} finally {
			setSaving( false );
		}
	};

	const selectTab = ( tab ) => {
		const url = new URL( window.location.href );
		url.searchParams.set( 'tab', tab );
		window.history.replaceState( null, '', url );
	};

	const tabs = [
		{ name: 'settings', title: i18n.tabSettings },
		{ name: 'transactions', title: i18n.tabTransactions },
		{ name: 'cards', title: i18n.tabCards },
		{ name: 'logs', title: i18n.tabLogs },
		{ name: 'diagnostics', title: i18n.tabDiagnostics },
	];

	return (
		<div className="p2p-admin">
			<Header
				config={ config }
				values={ values }
				onChange={ setValue }
			/>

			{ errors.length > 0 && (
				<Notice
					status="error"
					onRemove={ () => setErrors( [] ) }
					className="p2p-admin__notice"
				>
					<strong>{ i18n.saveFailed }</strong>
					<ul>
						{ errors.map( ( error ) => (
							<li key={ error }>{ error }</li>
						) ) }
					</ul>
				</Notice>
			) }

			<TabPanel
				className="p2p-admin__tabs"
				tabs={ tabs }
				initialTabName={ config.tab }
				onSelect={ selectTab }
			>
				{ ( tab ) => {
					if ( tab.name === 'transactions' ) {
						return <TransactionsTab api={ api } config={ config } />;
					}

					if ( tab.name === 'cards' ) {
						return <SavedCardsTab api={ api } config={ config } />;
					}

					if ( tab.name === 'logs' ) {
						return <LogsTab api={ api } config={ config } />;
					}

					if ( tab.name === 'diagnostics' ) {
						return (
							<DiagnosticsTab api={ api } config={ config } />
						);
					}

					return (
						<SettingsTab
							api={ api }
							config={ config }
							values={ values }
							secrets={ secrets }
							savedSecrets={ savedSecrets }
							onChange={ setValue }
							onSecretChange={ setSecret }
						/>
					);
				} }
			</TabPanel>

			{ dirty && (
				<div className="p2p-admin__save-bar">
					<span>{ i18n.unsavedChanges }</span>
					<Button
						variant="tertiary"
						onClick={ discard }
						disabled={ saving }
					>
						{ i18n.discard }
					</Button>
					<Button
						variant="primary"
						onClick={ save }
						isBusy={ saving }
						disabled={ saving }
					>
						{ saving ? i18n.saving : i18n.save }
					</Button>
				</div>
			) }

			{ snackbar && (
				<div className="p2p-admin__snackbar">
					<Snackbar onRemove={ () => setSnackbar( '' ) }>
						{ snackbar }
					</Snackbar>
				</div>
			) }
		</div>
	);
}

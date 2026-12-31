import { createElement, useState } from '@wordpress/element';
import { Button, CardFooter, Notice } from '@wordpress/components';
import Section from './Section';
import Field from './Field';
import CopyField from './CopyField';

const CUSTOM_URL_FIELD = 'custom_connection_url';

const NOTICE_STATUS = {
	ok: 'success',
	invalid_credentials: 'error',
	error: 'error',
};

function ConnectionTest( { api, config, values, secrets } ) {
	const { i18n } = config;
	const [ testing, setTesting ] = useState( false );
	const [ result, setResult ] = useState( null );

	const test = async () => {
		setTesting( true );
		setResult( null );

		try {
			setResult(
				await api.testConnection( {
					environment: values.enviroment_mode,
					login: values.login,
					tranKey: secrets.tran_key || '',
					customUrl: values[ CUSTOM_URL_FIELD ] || '',
				} )
			);
		} catch ( error ) {
			setResult( { status: 'error', message: error?.message || i18n.requestFailed } );
		} finally {
			setTesting( false );
		}
	};

	return (
		<CardFooter className="p2p-admin__connection-test">
			<Button variant="secondary" onClick={ test } isBusy={ testing } disabled={ testing }>
				{ testing ? i18n.testingConnection : i18n.testConnection }
			</Button>
			{ result && (
				<Notice status={ NOTICE_STATUS[ result.status ] || 'error' } isDismissible={ false }>
					{ result.message }
				</Notice>
			) }
		</CardFooter>
	);
}

export default function SettingsTab( {
	api,
	config,
	values,
	secrets,
	savedSecrets,
	onChange,
	onSecretChange,
} ) {
	const { i18n, settings } = config;

	const isVisible = ( field ) =>
		field.key !== CUSTOM_URL_FIELD ||
		values.enviroment_mode === config.customEnvironment;

	const renderFields = ( fields ) =>
		fields.filter( isVisible ).map( ( field ) => (
			<Field
				key={ field.key }
				field={ field }
				value={ values[ field.key ] }
				secretValue={ secrets[ field.key ] }
				secretSaved={ savedSecrets[ field.key ] }
				i18n={ i18n }
				onChange={ ( value ) =>
					field.secret
						? onSecretChange( field.key, value )
						: onChange( field.key, value )
				}
			/>
		) );

	const sections = [
		[ 'checkout', i18n.sectionCheckout, i18n.sectionCheckoutHelp ],
		[ 'amounts', i18n.sectionAmounts, i18n.sectionAmountsHelp ],
		[ 'saved_cards', i18n.sectionSavedCards, i18n.sectionSavedCardsHelp ],
		[ 'other', i18n.sectionOther, i18n.sectionOtherHelp ],
	].filter( ( [ id ] ) => settings.sections[ id ]?.length );

	return (
		<div className="p2p-admin__settings">
			{ settings.sections.connection && (
				<Section
					className="p2p-admin__card--wide"
					title={ i18n.sectionConnection }
					help={ i18n.sectionConnectionHelp }
					footer={
						<ConnectionTest
							api={ api }
							config={ config }
							values={ values }
							secrets={ secrets }
						/>
					}
				>
					<div className="p2p-admin__grid">
						{ renderFields( settings.sections.connection ) }
					</div>
				</Section>
			) }

			{ sections.map( ( [ id, title, help ], index ) => {
				const alone = index === sections.length - 1 && sections.length % 2 === 1;

				return (
					<Section
						key={ id }
						title={ title }
						help={ help }
						className={ alone ? 'p2p-admin__card--wide' : '' }
					>
						{ alone ? (
							<div className="p2p-admin__grid">
								{ renderFields( settings.sections[ id ] ) }
							</div>
						) : (
							renderFields( settings.sections[ id ] )
						) }
					</Section>
				);
			} ) }

			<Section
				className="p2p-admin__card--wide"
				title={ i18n.sectionIntegration }
				help={ i18n.sectionIntegrationHelp }
			>
				<CopyField
					label={ i18n.notificationUrl }
					help={ i18n.notificationUrlHelp }
					value={ config.integration.notificationUrl }
					i18n={ i18n }
				/>
				<CopyField
					label={ i18n.scheduleTaskPath }
					help={ i18n.scheduleTaskPathHelp }
					value={ config.integration.scheduleTaskPath }
					i18n={ i18n }
				/>
			</Section>

			<p className="p2p-admin__footer-link">
				<a href={ config.links.wooCommerceSettings }>{ i18n.wooCommerceSettings }</a>
			</p>
		</div>
	);
}

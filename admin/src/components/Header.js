import { createElement } from '@wordpress/element';
import { FormToggle } from '@wordpress/components';

const ENVIRONMENT_FIELD = 'enviroment_mode';

function environmentLabel( config, environment ) {
	const field = config.settings.sections.connection?.find(
		( item ) => item.key === ENVIRONMENT_FIELD
	);
	const option = field?.options.find( ( item ) => item.value === environment );

	return option ? option.label : environment;
}

export default function Header( { config, values, onChange } ) {
	const { i18n } = config;
	const environment = values[ ENVIRONMENT_FIELD ];
	const isProduction = environment === config.productionEnvironment;
	const enabled = values.enabled === true;

	return (
		<div className="p2p-admin__header">
			<div className="p2p-admin__brand">
				{ config.logo && (
					<img
						className="p2p-admin__logo"
						src={ config.logo }
						alt={ config.client }
					/>
				) }
				<h1 className="p2p-admin__title">{ config.client }</h1>
				{ environment && (
					<span
						className={ `p2p-admin__badge p2p-admin__badge--${
							isProduction ? 'production' : 'test'
						}` }
						title={ i18n.environment }
					>
						{ environmentLabel( config, environment ) }
					</span>
				) }
			</div>

			{ config.settings.header.some( ( field ) => field.key === 'enabled' ) && (
				<div className="p2p-admin__status">
					<FormToggle
						id="p2p-admin-enabled"
						checked={ enabled }
						onChange={ () => onChange( 'enabled', ! enabled ) }
						aria-describedby="p2p-admin-enabled-help"
					/>
					<div>
						<label
							className="p2p-admin__status-label"
							htmlFor="p2p-admin-enabled"
						>
							{ enabled ? i18n.enabled : i18n.disabled }
						</label>
						<span
							id="p2p-admin-enabled-help"
							className="p2p-admin__status-help"
						>
							{ i18n.enabledHelp }
						</span>
					</div>
				</div>
			) }
		</div>
	);
}

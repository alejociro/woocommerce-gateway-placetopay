import { createElement } from '@wordpress/element';
import {
	FormTokenField,
	SelectControl,
	TextControl,
	ToggleControl,
} from '@wordpress/components';

/**
 * A field of the WooCommerce settings of the gateway, by its type.
 */
export default function Field( { field, value, onChange, secretValue, secretSaved, i18n } ) {
	const help = field.description || undefined;

	if ( field.type === 'checkbox' ) {
		return (
			<ToggleControl
				__nextHasNoMarginBottom
				label={ field.title }
				help={ field.label || help }
				checked={ value === true }
				disabled={ field.readOnly }
				onChange={ onChange }
			/>
		);
	}

	if ( field.type === 'select' ) {
		return (
			<SelectControl
				__nextHasNoMarginBottom
				__next40pxDefaultSize
				label={ field.title }
				help={ help }
				value={ value }
				options={ field.options }
				disabled={ field.readOnly }
				onChange={ onChange }
			/>
		);
	}

	if ( field.type === 'multiselect' ) {
		const labelOf = ( optionValue ) =>
			field.options.find( ( option ) => option.value === optionValue )
				?.label ?? optionValue;
		const valueOf = ( label ) =>
			field.options.find( ( option ) => option.label === label )?.value;

		return (
			<div className="p2p-admin__field">
				<FormTokenField
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					__experimentalExpandOnFocus
					label={ field.title }
					value={ ( value || [] ).map( labelOf ) }
					suggestions={ field.options.map( ( option ) => option.label ) }
					disabled={ field.readOnly }
					onChange={ ( tokens ) =>
						onChange(
							tokens
								.map( ( token ) =>
									valueOf( typeof token === 'string' ? token : token.value )
								)
								.filter( Boolean )
						)
					}
				/>
				{ help && <p className="p2p-admin__help">{ help }</p> }
			</div>
		);
	}

	if ( field.secret ) {
		return (
			<TextControl
				__nextHasNoMarginBottom
				__next40pxDefaultSize
				type="password"
				autoComplete="new-password"
				label={ field.title }
				help={ secretSaved ? i18n.secretSaved : help }
				placeholder={ secretSaved ? '••••••••' : '' }
				value={ secretValue || '' }
				onChange={ onChange }
			/>
		);
	}

	return (
		<TextControl
			__nextHasNoMarginBottom
			__next40pxDefaultSize
			type={ field.type === 'password' ? 'password' : 'text' }
			label={ field.title }
			help={ help }
			value={ value ?? '' }
			readOnly={ field.readOnly }
			onChange={ onChange }
		/>
	);
}

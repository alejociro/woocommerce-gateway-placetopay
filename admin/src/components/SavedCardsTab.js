import { createElement, useEffect, useState } from '@wordpress/element';
import { Button, Notice, Spinner, TextControl } from '@wordpress/components';
import { useDebounce } from '@wordpress/compose';
import Section from './Section';

export default function SavedCardsTab( { api, config } ) {
	const { i18n } = config;
	const [ search, setSearch ] = useState( '' );
	const [ query, setQuery ] = useState( '' );
	const [ page, setPage ] = useState( 1 );
	const [ result, setResult ] = useState( null );
	const [ loading, setLoading ] = useState( false );
	const [ error, setError ] = useState( '' );
	const [ message, setMessage ] = useState( null );
	const [ deleting, setDeleting ] = useState( 0 );

	const applySearch = useDebounce( ( value ) => {
		setPage( 1 );
		setQuery( value );
	}, 400 );

	const load = async () => {
		setLoading( true );
		setError( '' );

		try {
			setResult( await api.cards( { search: query, page } ) );
		} catch ( requestError ) {
			setError( requestError?.message || i18n.requestFailed );
		} finally {
			setLoading( false );
		}
	};

	useEffect( () => {
		load();
	}, [ query, page ] );

	const remove = async ( card ) => {
		// eslint-disable-next-line no-alert
		if ( ! window.confirm( i18n.deleteCardConfirm.replace( '%1$s', card.card ).replace( '%2$s', card.lastDigits ).replace( '%3$s', card.email ) ) ) {
			return;
		}

		setDeleting( card.id );
		setMessage( null );

		try {
			const response = await api.deleteCard( card.id );
			setMessage( { status: response.invalidated ? 'success' : 'warning', text: response.message } );
			await load();
		} catch ( requestError ) {
			setMessage( { status: 'error', text: requestError?.message || i18n.requestFailed } );
		} finally {
			setDeleting( 0 );
		}
	};

	return (
		<div className="p2p-admin__transactions">
			{ ! config.savedCardsEnabled && (
				<Notice status="info" isDismissible={ false }>
					{ i18n.savedCardsDisabled }
				</Notice>
			) }

			<div className="p2p-admin__toolbar">
				<div className="p2p-admin__toolbar-search">
					<TextControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						type="search"
						label={ i18n.search }
						placeholder={ i18n.cardsSearchPlaceholder }
						value={ search }
						onChange={ ( value ) => {
							setSearch( value );
							applySearch( value );
						} }
					/>
				</div>
				<div className="p2p-admin__toolbar-actions">
					<Button variant="secondary" onClick={ load } disabled={ loading }>
						{ i18n.refresh }
					</Button>
				</div>
			</div>

			{ error && <Notice status="error" isDismissible={ false }>{ error }</Notice> }
			{ message && (
				<Notice status={ message.status } onRemove={ () => setMessage( null ) }>
					{ message.text }
				</Notice>
			) }

			{ result === null ? (
				<Spinner />
			) : result.total === 0 ? (
				<Section title={ i18n.noCards } help={ i18n.noCardsHelp } />
			) : (
				<div className={ `p2p-admin__table-wrap${ loading ? ' is-loading' : '' }` }>
					<table className="p2p-admin__table">
						<thead>
							<tr>
								<th>{ i18n.customer }</th>
								<th>{ i18n.card }</th>
								<th>{ i18n.expiration }</th>
								<th>{ i18n.environment }</th>
								<th />
							</tr>
						</thead>
						<tbody>
							{ result.items.map( ( card ) => (
								<tr key={ card.id }>
									<td>
										{ card.customerUrl ? (
											<a href={ card.customerUrl }>{ card.customer || card.email }</a>
										) : (
											card.customer || '—'
										) }
										{ card.email && <span className="p2p-admin__help">{ card.email }</span> }
									</td>
									<td>
										<span className="p2p-admin__card">
											{ card.icon && <img className="p2p-admin__card-icon" src={ card.icon } alt="" /> }
											{ `${ card.card } •••• ${ card.lastDigits }` }
										</span>
										{ card.isDefault && <span className="p2p-admin__help">{ i18n.defaultCard }</span> }
									</td>
									<td>{ card.expiration }</td>
									<td>{ card.environmentLabel || '—' }</td>
									<td className="p2p-admin__number">
										<Button
											variant="link"
											isDestructive
											onClick={ () => remove( card ) }
											isBusy={ deleting === card.id }
											disabled={ deleting !== 0 }
										>
											{ i18n.deleteCard }
										</Button>
									</td>
								</tr>
							) ) }
						</tbody>
					</table>
					<div className="p2p-admin__pagination">
						<span>
							{ i18n.cardsCount.replace( '%d', result.total ) }
							{ result.pages > 1 &&
								` · ${ i18n.pageOf.replace( '%1$d', result.page ).replace( '%2$d', result.pages ) }` }
						</span>
						<Button
							variant="secondary"
							onClick={ () => setPage( page - 1 ) }
							disabled={ loading || page <= 1 }
						>
							{ i18n.previous }
						</Button>
						<Button
							variant="secondary"
							onClick={ () => setPage( page + 1 ) }
							disabled={ loading || page >= result.pages }
						>
							{ i18n.next }
						</Button>
					</div>
				</div>
			) }
		</div>
	);
}

import { createElement, Fragment, useEffect, useState } from '@wordpress/element';
import { Button, Notice, SelectControl, Spinner, TextControl } from '@wordpress/components';
import { useDebounce } from '@wordpress/compose';
import Section from './Section';

export function StatusBadge( { transaction } ) {
	return (
		<span className={ `p2p-admin__status-badge p2p-admin__status-badge--${ transaction.statusGroup }` }>
			{ transaction.statusLabel }
		</span>
	);
}

export function paymentText( transaction, i18n ) {
	const parts = [];

	if ( transaction.paymentMethod ) {
		parts.push( transaction.paymentMethod );
	}

	if ( transaction.lastDigits ) {
		parts.push( `•••• ${ transaction.lastDigits }` );
	}

	if ( transaction.installments > 1 ) {
		parts.push( i18n.installments.replace( '%d', transaction.installments ) );
	}

	return parts.join( ' · ' );
}

function Detail( { transaction, i18n } ) {
	const rows = [
		[ i18n.requestId, transaction.requestId ],
		[ i18n.internalReference, transaction.internalReference ],
		[ i18n.reference, transaction.reference ],
		[ i18n.customer, transaction.customer ],
		[ i18n.message, transaction.message ],
		[ i18n.updated, transaction.updated ],
	].filter( ( [ , value ] ) => value !== null && value !== '' );

	return (
		<div className="p2p-admin__transaction-detail">
			<dl>
				{ rows.map( ( [ label, value ] ) => (
					<Fragment key={ label }>
						<dt>{ label }</dt>
						<dd>{ value }</dd>
					</Fragment>
				) ) }
			</dl>
			{ transaction.response && (
				<details>
					<summary>{ i18n.response }</summary>
					<pre className="p2p-admin__code p2p-admin__code--block">
						{ JSON.stringify( transaction.response, null, 2 ) }
					</pre>
				</details>
			) }
		</div>
	);
}

function Row( { transaction, i18n } ) {
	const [ open, setOpen ] = useState( false );

	return (
		<Fragment>
			<tr className={ open ? 'is-open' : '' }>
				<td>
					<Button variant="link" onClick={ () => setOpen( ! open ) } aria-expanded={ open }>
						{ transaction.date }
					</Button>
				</td>
				<td>
					{ transaction.orderUrl ? (
						<a href={ transaction.orderUrl }>#{ transaction.orderId }</a>
					) : (
						'—'
					) }
					{ transaction.type !== 'payment' && (
						<span className="p2p-admin__help">{ transaction.typeLabel }</span>
					) }
				</td>
				<td className="p2p-admin__number">{ transaction.amount || '—' }</td>
				<td>
					<StatusBadge transaction={ transaction } />
					{ transaction.statusGroup === 'error' && transaction.message && (
						<span className="p2p-admin__help">{ transaction.message }</span>
					) }
				</td>
				<td>{ paymentText( transaction, i18n ) || '—' }</td>
				<td>{ transaction.authorization || '—' }</td>
				<td>{ transaction.environmentLabel }</td>
			</tr>
			{ open && (
				<tr className="p2p-admin__transaction-detail-row">
					<td colSpan={ 7 }>
						<Detail transaction={ transaction } i18n={ i18n } />
					</td>
				</tr>
			) }
		</Fragment>
	);
}

export default function TransactionsTab( { api, config } ) {
	const { i18n } = config;
	const [ filters, setFilters ] = useState( { status: '', environment: '', type: '', search: '' } );
	const [ search, setSearch ] = useState( '' );
	const [ page, setPage ] = useState( 1 );
	const [ result, setResult ] = useState( null );
	const [ loading, setLoading ] = useState( false );
	const [ error, setError ] = useState( '' );

	const applySearch = useDebounce( ( value ) => {
		setPage( 1 );
		setFilters( ( current ) => ( { ...current, search: value } ) );
	}, 400 );

	const setFilter = ( key, value ) => {
		setPage( 1 );
		setFilters( ( current ) => ( { ...current, [ key ]: value } ) );
	};

	const load = async () => {
		setLoading( true );
		setError( '' );

		try {
			setResult( await api.transactions( { ...filters, page } ) );
		} catch ( requestError ) {
			setError( requestError?.message || i18n.requestFailed );
		} finally {
			setLoading( false );
		}
	};

	useEffect( () => {
		load();
	}, [ filters, page ] );

	const all = ( label, options ) => [ { value: '', label }, ...options ];

	return (
		<div className="p2p-admin__transactions">
			<div className="p2p-admin__toolbar">
				<SelectControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ i18n.status }
					value={ filters.status }
					options={ all( i18n.allStatuses, config.transactions.statuses ) }
					onChange={ ( value ) => setFilter( 'status', value ) }
				/>
				<SelectControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ i18n.environment }
					value={ filters.environment }
					options={ all( i18n.allEnvironments, config.transactions.environments ) }
					onChange={ ( value ) => setFilter( 'environment', value ) }
				/>
				<SelectControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ i18n.type }
					value={ filters.type }
					options={ all( i18n.allTypes, config.transactions.types ) }
					onChange={ ( value ) => setFilter( 'type', value ) }
				/>
				<div className="p2p-admin__toolbar-search">
					<TextControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						type="search"
						label={ i18n.search }
						placeholder={ i18n.transactionsSearchPlaceholder }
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

			{ result === null ? (
				<Spinner />
			) : result.total === 0 ? (
				<Section title={ i18n.noTransactions } help={ i18n.noTransactionsHelp } />
			) : (
				<div className={ `p2p-admin__table-wrap${ loading ? ' is-loading' : '' }` }>
					<table className="p2p-admin__table">
						<thead>
							<tr>
								<th>{ i18n.date }</th>
								<th>{ i18n.order }</th>
								<th className="p2p-admin__number">{ i18n.amount }</th>
								<th>{ i18n.status }</th>
								<th>{ i18n.payment }</th>
								<th>{ i18n.authorization }</th>
								<th>{ i18n.environment }</th>
							</tr>
						</thead>
						<tbody>
							{ result.items.map( ( transaction ) => (
								<Row key={ transaction.id } transaction={ transaction } i18n={ i18n } />
							) ) }
						</tbody>
					</table>
					<div className="p2p-admin__pagination">
						<span>
							{ i18n.transactionsCount.replace( '%d', result.total ) }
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

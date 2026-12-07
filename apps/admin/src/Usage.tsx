/**
 * A7: usage (rest-v1 §3.3, W9) and the monthly budget (W12). A bar chart of estimated cost or answers per day for
 * the last 7, 30 or 90 days, the totals, the split by model, and the budget with this month's estimate. The chart is
 * an inline SVG (no chart library, nothing remote); the same numbers are in a table for screen readers and keyboard
 * users. Estimates come from the model registry prices, so they can differ from the provider's bill.
 */
import { useEffect, useId, useState, useRef } from 'react';
import { __, _n, sprintf } from '@wordpress/i18n';
import { errorText, get, providersUrl } from './api';
import type { UsageDay, UsageReport } from './types';
import { Notice, Row } from './ui';

type Metric = 'cost_est' | 'calls';

const RANGES = [ 7, 30, 90 ] as const;
const usd = ( n: number ) => `$${ n.toFixed( n > 0 && n < 0.1 ? 3 : 2 ) }`;
const day = ( d: Date ) => d.toISOString().slice( 0, 10 );

/** from/to for "the last n days", today included (UTC, like the server's rollup). */
export function rangeOf( n: number, now = new Date() ): { from: string; to: string } {
	const to = new Date( Date.UTC( now.getUTCFullYear(), now.getUTCMonth(), now.getUTCDate() ) );
	const from = new Date( to );
	from.setUTCDate( from.getUTCDate() - ( n - 1 ) );
	return { from: day( from ), to: day( to ) };
}

export function UsageRows( { saved }: { saved: unknown } ) {
	const [ range, setRange ] = useState< ( typeof RANGES )[ number ] >( 30 );
	const [ metric, setMetric ] = useState< Metric >( 'cost_est' );
	const [ report, setReport ] = useState< UsageReport | null >( null );
	const [ error, setError ] = useState( '' );
	const first = useRef( true );
	useEffect( () => {
		const { from, to } = rangeOf( range );
		const plain = first.current && range === 30;
		first.current = false;
		setError( '' );
		// The first view (30 days) asks without a range: the server's default is the last 30 days, and that exact
		// path is preloaded with the page (Admin_Page::preload_paths), so the screen makes no request on load.
		get< UsageReport >( plain ? '/admin/usage' : `/admin/usage?from=${ from }&to=${ to }` ).then( setReport, ( e ) => setError( errorText( e ) ) );
	}, [ range, saved ] );

	return (
		<>
			<Row label={ __( 'Usage (estimate)', 'flareo' ) } hint={ __( 'From the model prices Flareo knows. Your provider\'s bill is the real figure.', 'flareo' ) }>
				<div className="usage stack">
					<div className="usage__controls">
						<div className="segmented" role="radiogroup" aria-label={ __( 'Period', 'flareo' ) }>
							{ RANGES.map( ( n ) => (
								<label key={ n } className={ `segmented__option${ range === n ? ' segmented__option--current' : '' }` }>
									<input className="segmented__input" type="radio" name="flareo-usage-range" checked={ range === n } onChange={ () => setRange( n ) } />
									{ /* translators: %s: number of days. */ sprintf( __( '%s days', 'flareo' ), String( n ) ) }
								</label>
							) ) }
						</div>
						<div className="segmented" role="radiogroup" aria-label={ __( 'Show', 'flareo' ) }>
							{ ( [ [ 'cost_est', __( 'Cost', 'flareo' ) ], [ 'calls', __( 'Answers', 'flareo' ) ] ] as [ Metric, string ][] ).map( ( [ m, label ] ) => (
								<label key={ m } className={ `segmented__option${ metric === m ? ' segmented__option--current' : '' }` }>
									<input className="segmented__input" type="radio" name="flareo-usage-metric" checked={ metric === m } onChange={ () => setMetric( m ) } />
									{ label }
								</label>
							) ) }
						</div>
					</div>
					{ error && <Notice kind="danger">{ error }</Notice> }
					{ ! report && ! error && <p className="setting__note">{ __( 'Loading usage…', 'flareo' ) }</p> }
					{ report && <UsageReportView report={ report } metric={ metric } /> }
				</div>
			</Row>
			{ /* 1.1: the budget is site-wide (every feature that calls a provider), so it's set in AI API Provider. */ }
			<Row label={ __( 'Monthly budget', 'flareo' ) } hint={ __( 'When this month\'s estimate reaches it, the chatbot stops answering until the 1st (UTC); visitors can still email the team.', 'flareo' ) }>
				{ report && <BudgetMeter budget={ report.budget_month_usd } spent={ report.month_cost_est } /> }
				<p className="setting__note">
					<a href={ providersUrl() }>{ __( 'Change the budget in Connections → API Providers →', 'flareo' ) }</a>
				</p>
			</Row>
		</>
	);
}

/** This month's estimate against the budget (W12). `spent` null: the server can't say (shown as "—"). */
export function BudgetMeter( { budget, spent: known }: { budget: number; spent: number | null } ) {
	const spent = known ?? 0;
	if ( ! budget ) {
		return (
			<p className="setting__note" id="flareo-budget-state">
				{ /* translators: %s: amount in USD. */ sprintf( __( 'No cap. This month so far: %s.', 'flareo' ), known === null ? '—' : usd( spent ) ) }
			</p>
		);
	}
	const pct = Math.min( 100, Math.round( ( spent / budget ) * 100 ) );
	const tone = pct >= 100 ? ' progress--danger' : pct >= 80 ? ' progress--warning' : '';
	return (
		<div className={ `progress${ tone }` } id="flareo-budget-state">
			<div className="progress__head">
				<span className="progress__label" id="flareo-budget-label">
					{ __( 'This month', 'flareo' ) }
				</span>
				<span className="progress__value">{ /* translators: 1: spent, 2: budget, 3: percent. */ sprintf( __( '%1$s of %2$s (%3$s%%)', 'flareo' ), usd( spent ), usd( budget ), String( pct ) ) }</span>
			</div>
			<div className="progress__track" role="progressbar" aria-labelledby="flareo-budget-label" aria-valuemin={ 0 } aria-valuemax={ 100 } aria-valuenow={ pct }>
				<div className="progress__bar" style={ { [ '--fill' as string ]: `${ pct }%` } } />
			</div>
			{ pct >= 100 ? (
				<Notice kind="danger">{ __( 'The budget is used up: AI answers are off until the 1st. Raise the budget to turn them back on now.', 'flareo' ) }</Notice>
			) : pct >= 80 ? (
				<Notice kind="warning">{ __( 'Over 80% of the budget is used.', 'flareo' ) }</Notice>
			) : null }
		</div>
	);
}

/** The chart, the totals and the per-model table for one report. */
export function UsageReportView( { report, metric }: { report: UsageReport; metric: Metric } ) {
	const t = report.total;
	if ( ! t.calls ) {
		return <p className="usage__empty">{ __( 'No answers in this period yet.', 'flareo' ) }</p>;
	}
	return (
		<>
			<div className="stats">
				<div className="stat">
					<span className="stat__label">{ __( 'Answers', 'flareo' ) }</span>
					<span className="stat__value" data-stat="calls">{ t.calls.toLocaleString() }</span>
				</div>
				<div className="stat">
					<span className="stat__label">{ __( 'Estimated cost', 'flareo' ) }</span>
					<span className="stat__value" data-stat="cost">{ usd( t.cost_est ) }</span>
				</div>
				<div className="stat">
					<span className="stat__label">{ __( 'Tokens in / out', 'flareo' ) }</span>
					<span className="stat__value" data-stat="tokens">{ `${ compact( t.tokens_in ) } / ${ compact( t.tokens_out ) }` }</span>
				</div>
			</div>
			<Chart days={ report.days } metric={ metric } />
			<details className="disclosure usage__table">
				<summary className="disclosure__summary">{ __( 'Show the numbers', 'flareo' ) }</summary>
				<div className="disclosure__body">
					<table className="table">
						<thead>
							<tr>
								<th className="table__head-cell" scope="col">{ __( 'Day', 'flareo' ) }</th>
								<th className="table__head-cell" scope="col">{ __( 'Answers', 'flareo' ) }</th>
								<th className="table__head-cell" scope="col">{ __( 'Tokens in', 'flareo' ) }</th>
								<th className="table__head-cell" scope="col">{ __( 'Tokens out', 'flareo' ) }</th>
								<th className="table__head-cell" scope="col">{ __( 'Cost', 'flareo' ) }</th>
							</tr>
						</thead>
						<tbody>
							{ report.days.map( ( d ) => (
								<tr key={ d.day } className="table__row">
									<th className="table__cell" scope="row">{ d.day }</th>
									<td className="table__cell">{ d.calls }</td>
									<td className="table__cell">{ d.tokens_in.toLocaleString() }</td>
									<td className="table__cell">{ d.tokens_out.toLocaleString() }</td>
									<td className="table__cell">{ usd( d.cost_est ) }</td>
								</tr>
							) ) }
						</tbody>
					</table>
				</div>
			</details>
			{ report.by_model.length > 0 && (
				<div className="table-scroll">
				<table className="table usage__models">
					<caption className="usage__caption">{ __( 'By model', 'flareo' ) }</caption>
					<thead>
						<tr>
							<th className="table__head-cell" scope="col">{ __( 'Model', 'flareo' ) }</th>
							<th className="table__head-cell" scope="col">{ __( 'Answers', 'flareo' ) }</th>
							<th className="table__head-cell" scope="col">{ __( 'Cost', 'flareo' ) }</th>
						</tr>
					</thead>
					<tbody>
						{ report.by_model.map( ( m ) => (
							<tr key={ m.model } className="table__row">
								<th className="table__cell" scope="row">
									<code>{ m.model }</code>
								</th>
								<td className="table__cell">{ m.calls.toLocaleString() }</td>
								<td className="table__cell">{ usd( m.cost_est ) }</td>
							</tr>
						) ) }
					</tbody>
				</table>
				</div>
			) }
		</>
	);
}

const compact = ( n: number ) => ( n >= 1e6 ? `${ ( n / 1e6 ).toFixed( 1 ) }M` : n >= 1e3 ? `${ Math.round( n / 1e3 ) }k` : String( n ) );

/** Bars per day. The SVG scales to the row's width; each bar has a native tooltip (<title>). */
function Chart( { days, metric }: { days: UsageDay[]; metric: Metric } ) {
	const id = useId();
	const W = 640;
	const H = 160;
	const PAD = 18;
	const values = days.map( ( d ) => d[ metric ] );
	// The tallest day fills the chart; the floor only stops a division by zero (a small site's day can cost under a cent).
	const max = Math.max( ...values ) || ( metric === 'calls' ? 1 : 0.01 );
	const slot = W / Math.max( days.length, 1 );
	const bar = Math.max( 2, slot * 0.7 );
	const label = ( v: number ) => ( metric === 'calls' ? String( v ) : usd( v ) );
	const total = values.reduce( ( a, b ) => a + b, 0 );
	const busiest = days[ values.indexOf( Math.max( ...values ) ) ];
	const today = day( new Date() );
	const summary =
		metric === 'calls'
			? /* translators: 1: answers, 2: number of days, 3: busiest day, 4: answers that day. */ sprintf( _n( '%1$s answers in %2$s day.', '%1$s answers in %2$s days. Busiest: %3$s with %4$s.', days.length, 'flareo' ), String( total ), String( days.length ), busiest?.day ?? '', String( busiest?.calls ?? 0 ) )
			: /* translators: 1: amount, 2: number of days, 3: busiest day, 4: amount that day. */ sprintf( _n( '%1$s in %2$s day.', '%1$s in %2$s days. Highest: %3$s with %4$s.', days.length, 'flareo' ), usd( total ), String( days.length ), busiest?.day ?? '', usd( busiest?.cost_est ?? 0 ) );
	return (
		<figure className="usage__chart">
			<svg viewBox={ `0 0 ${ W } ${ H + PAD }` } role="img" aria-labelledby={ `${ id }-t` } aria-describedby={ `${ id }-d` } preserveAspectRatio="none">
				<title id={ `${ id }-t` }>{ metric === 'calls' ? __( 'Answers per day', 'flareo' ) : __( 'Estimated cost per day', 'flareo' ) }</title>
				<desc id={ `${ id }-d` }>{ summary }</desc>
				<line x1="0" x2={ W } y1={ H } y2={ H } className="usage__axis" />
				{ days.map( ( d, i ) => {
					const h = Math.round( ( d[ metric ] / max ) * ( H - 4 ) );
					// 1.0 (admin-spec §8): today's bar is the brand colour with the edge; the rest are the chart colour.
					return (
						<rect key={ d.day } className={ d.day === today ? 'usage__bar usage__bar--today' : 'usage__bar' } data-day={ d.day } x={ i * slot + ( slot - bar ) / 2 } y={ H - h } width={ bar } height={ Math.max( h, d[ metric ] > 0 ? 1 : 0 ) } rx={ Math.min( 4, bar / 3 ) }>
							<title>{ `${ d.day }: ${ label( d[ metric ] ) }` }</title>
						</rect>
					);
				} ) }
			</svg>
			<figcaption className="usage__axis-labels" aria-hidden="true">
				<span>{ days[ 0 ]?.day }</span>
				<span>{ /* translators: %s: the highest value on the chart. */ sprintf( __( 'max %s', 'flareo' ), label( max ) ) }</span>
				<span>{ days[ days.length - 1 ]?.day }</span>
			</figcaption>
		</figure>
	);
}

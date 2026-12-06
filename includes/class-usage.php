<?php
/**
 * AI usage and estimated cost, per month and per day (§10, W9), and the optional monthly budget (W12).
 *
 * @package P21\Flareo
 */

declare( strict_types=1 );

namespace P21\Flareo;

defined( 'ABSPATH' ) || exit;

/**
 * Counts tokens and the estimated cost of each AI call in atomic monthly counters (Settings: this
 * month and last month) and in the daily rollup table (the usage chart). With `budget_month_usd`
 * above 0, questions stop with `budget_reached` once this month's estimate reaches it (W12); 0, the
 * default, is no cap, and the rate limits and the provider account's own limit bound abuse.
 */
final class Usage {

	/**
	 * Option name of a month.
	 *
	 * @param string|null $month YYYYMM; this month when null.
	 */
	public static function option( ?string $month = null ): string {
		return 'p21_flareo_usage_' . ( $month ?? gmdate( 'Ym' ) );
	}

	/**
	 * Usage of a month.
	 *
	 * @param string|null $month YYYYMM.
	 * @return array{calls: int, estimated: int, input: int, cache_write: int, cache_read: int, output: int, cost: float}
	 */
	public static function month( ?string $month = null ): array {
		$month  = $month ?? gmdate( 'Ym' );
		$stored = get_option( self::option( $month ), array() );
		$usage  = array_merge(
			array(
				'calls'       => 0,
				'estimated'   => 0,
				'input'       => 0,
				'cache_write' => 0,
				'cache_read'  => 0,
				'output'      => 0,
				'cost'        => 0.0,
			),
			is_array( $stored ) ? $stored : array()
		);
		// Since 0.1.7 the counters are atomic rows (§10b); the option keeps what earlier versions recorded.
		$prefix = 'usage:' . $month . ':';
		foreach ( Conversations\Repository::counters_like( $prefix ) as $bucket => $n ) {
			$field = substr( $bucket, strlen( $prefix ) );
			if ( 'cost_micro' === $field ) {
				$usage['cost'] = (float) $usage['cost'] + $n / 1000000;
			} elseif ( isset( $usage[ $field ] ) ) {
				$usage[ $field ] = (int) $usage[ $field ] + $n;
			}
		}
		return $usage;
	}

	/**
	 * This month and last month, for Settings.
	 *
	 * @return array{this: array<string, mixed>, last: array<string, mixed>}
	 */
	public static function summary(): array {
		$this_month = gmdate( 'Ym' );
		$last_month = gmdate( 'Ym', strtotime( gmdate( 'Y-m-01' ) . ' -1 month' ) );
		$out        = array();
		foreach ( array(
			'this' => $this_month,
			'last' => $last_month,
		) as $key => $month ) {
			$usage       = self::month( $month );
			$out[ $key ] = array(
				'month' => substr( $month, 0, 4 ) . '-' . substr( $month, 4 ),
				'calls' => (int) $usage['calls'],
				'cost'  => round( (float) $usage['cost'], 4 ),
			);
		}
		return $out;
	}

	/**
	 * Add one call to this month's counters.
	 *
	 * @param array<string, int> $tokens input, cache_write, cache_read, output.
	 * @param float              $cost   Estimated USD.
	 * @param string             $model     Model id, for the daily rollup (W9).
	 * @param bool               $estimated The tokens are an estimate (an aborted stream, D3). The cost
	 *                                      still counts toward the monthly cap.
	 * @param string             $feature   The feature that spent it (D8): the rollup's `surface` column.
	 */
	public static function record( array $tokens, float $cost, string $model = '', bool $estimated = false, string $feature = 'chatbot' ): void {
		// Atomic increments (§10b): parallel answers never lose each other's counts. Kept 400 days.
		$prefix = 'usage:' . gmdate( 'Ym' ) . ':';
		$keep   = 400 * DAY_IN_SECONDS;
		Conversations\Repository::counter_add( $prefix . 'calls', $keep );
		if ( $estimated ) {
			Conversations\Repository::counter_add( $prefix . 'estimated', $keep );
		}
		foreach ( array( 'input', 'cache_write', 'cache_read', 'output' ) as $kind ) {
			$n = (int) ( $tokens[ $kind ] ?? 0 );
			if ( $n > 0 ) {
				Conversations\Repository::counter_add( $prefix . $kind, $keep, $n );
			}
		}
		$micro = (int) round( max( 0.0, $cost ) * 1000000 );
		if ( $micro > 0 ) {
			Conversations\Repository::counter_add( $prefix . 'cost_micro', $keep, $micro );
		}
		// The daily rollup per model (W9): it survives the log purge and feeds the usage chart.
		Conversations\Repository::usage_add(
			$model,
			(int) ( $tokens['input'] ?? 0 ) + (int) ( $tokens['cache_write'] ?? 0 ) + (int) ( $tokens['cache_read'] ?? 0 ),
			(int) ( $tokens['output'] ?? 0 ),
			$cost,
			$feature,
			0,
			$estimated
		);
	}

	/**
	 * This month's estimated cost in USD (UTC month).
	 */
	public static function month_cost(): float {
		return (float) self::month()['cost'];
	}

	/**
	 * W12: seconds until the budget frees up (the 1st of next month, UTC), or 0 when there is no cap
	 * or this month's estimate is under it.
	 */
	public static function budget_wait(): int {
		$budget = (float) Settings::get( 'budget_month_usd' );
		if ( $budget <= 0 || self::month_cost() < $budget ) {
			return 0;
		}
		$next = strtotime( gmdate( 'Y-m-01 00:00:00', strtotime( gmdate( 'Y-m-01' ) . ' +1 month' ) ) . ' UTC' );
		return max( 1, (int) $next - time() );
	}

	/**
	 * GET /admin/usage (contract §3.3, W9): days with zeros filled in, totals by model, and the total.
	 *
	 * @param string $from YYYY-MM-DD.
	 * @param string $to   YYYY-MM-DD.
	 * @return array<string, mixed>
	 */
	public static function report( string $from, string $to ): array {
		$zero  = array(
			'calls'      => 0,
			'estimated'  => 0,
			'tokens_in'  => 0,
			'tokens_out' => 0,
			'cost_est'   => 0.0,
		);
		$days  = array();
		$start = strtotime( $from . ' 00:00:00 UTC' );
		$end   = strtotime( $to . ' 00:00:00 UTC' );
		for ( $t = $start; $t <= $end; $t += DAY_IN_SECONDS ) {
			$days[ gmdate( 'Y-m-d', $t ) ] = array( 'day' => gmdate( 'Y-m-d', $t ) ) + $zero;
		}
		$models = array();
		$total  = $zero;
		foreach ( Conversations\Repository::usage_between( $from, $to ) as $row ) {
			$model = $row['model'];
			if ( ! isset( $models[ $model ] ) ) {
				$models[ $model ] = array( 'model' => $model ) + $zero;
			}
			foreach ( array_keys( $zero ) as $field ) {
				if ( isset( $days[ $row['day'] ] ) ) {
					$days[ $row['day'] ][ $field ] += $row[ $field ];
				}
				$models[ $model ][ $field ] += $row[ $field ];
				$total[ $field ]            += $row[ $field ];
			}
		}
		$round = static function ( array $row ): array {
			$row['cost_est'] = round( (float) $row['cost_est'], 6 );
			return $row;
		};
		usort( $models, static fn( array $a, array $b ): int => $b['cost_est'] <=> $a['cost_est'] ?: strcmp( $a['model'], $b['model'] ) );
		return array(
			'from'             => $from,
			'to'               => $to,
			'days'             => array_map( $round, array_values( $days ) ),
			'by_model'         => array_map( $round, $models ),
			'total'            => $round( $total ),
			'budget_month_usd' => (float) Settings::get( 'budget_month_usd' ),
			'month_cost_est'   => round( self::month_cost(), 6 ),
		);
	}
}

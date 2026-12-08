<?php
/**
 * One table for every list in the admin that can grow (#325): a widefat striped table, one row each, every cell named
 * for the stacked phone layout, and past SHOWN rows a "Show all" link (?all=<key>) that needs no script.
 *
 * @package AIWithMe
 */

namespace AIWithMe\Admin;

defined( 'ABSPATH' ) || exit;

final class Table {
	/** Rows a list shows before its "Show all" link. */
	public const SHOWN = 20;

	/** Whether the page was asked to show list $key in full, with ?all=<key>. */
	public static function all( string $key ): bool {
		return isset( $_GET['all'] ) && sanitize_key( wp_unslash( $_GET['all'] ) ) === $key; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which list to show in full, nothing more.
	}

	/** The table: $heads are plain-text column names ('' names an action column), $rows each row's already-escaped cells; unless asked for in full, the first SHOWN, then "Show all $total" back to $back. */
	public static function render( string $key, array $heads, array $rows, string $back, ?int $total = null ): string {
		$total = max( $total ?? 0, count( $rows ) );
		$rows  = self::all( $key ) ? $rows : array_slice( $rows, 0, self::SHOWN );
		$out   = '<div class="aiwm-scroll" id="aiwm-' . esc_attr( $key ) . '-list"><table class="widefat striped aiwm-table"><thead><tr>';
		$out  .= implode( '', array_map( fn( string $head ): string => '<th scope="col">' . esc_html( $head ) . '</th>', $heads ) ) . '</tr></thead><tbody>';
		foreach ( $rows as $cells ) {
			$out .= '<tr>';
			foreach ( array_values( $cells ) as $i => $cell ) {
				$out .= '<td data-label="' . esc_attr( $heads[ $i ] ?? '' ) . '">' . $cell . '</td>';
			}
			$out .= '</tr>';
		}
		$out .= '</tbody></table></div>';
		if ( count( $rows ) < $total ) {
			/* translators: %s: how many there are in all. */
			$out .= '<p><a href="' . esc_url( add_query_arg( 'all', $key, $back ) . '#aiwm-' . $key . '-list' ) . '">' . esc_html( sprintf( __( 'Show all %s', 'ai-with-me' ), number_format_i18n( $total ) ) ) . '</a></p>';
		}
		return $out;
	}
}

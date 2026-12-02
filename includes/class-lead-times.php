<?php
/**
 * Validation and display formatting for time to dispatch.
 *
 * @package CustomAvailabilityMessages
 */

namespace PiotrPesta\CustomAvailabilityMessages;

defined( 'ABSPATH' ) || exit;

/** Validates a lead-time rule independently of a message rule. */
final class Lead_Times {
	const OPTION = 'ppcam_global_lead_times';
	const META   = '_ppcam_lead_times';
	const TOKEN  = '{lead_time}';
	const LIMITS = array(
		'hours'         => 87600,
		'calendar_days' => 3650,
		'business_days' => 3650,
	);

	/**
	 * Normalize a persisted rule. Invalid data and inheritance return null.
	 *
	 * @param mixed $rule Stored rule.
	 * @return array|null
	 */
	public static function normalize( $rule ): ?array {
		if ( ! is_array( $rule ) ) {
			return null;
		}
		$mode = $rule['mode'] ?? null;
		if ( 'none' === $mode ) {
			return array( 'mode' => 'none' );
		}
		$unit = $rule['unit'] ?? null;
		if ( 'set' !== $mode || ! is_string( $unit ) || ! isset( self::LIMITS[ $unit ] ) ) {
			return null;
		}
		$min = self::number( $rule['min'] ?? null );
		$max = self::number( $rule['max'] ?? null );
		if ( null === $min || null === $max || $min > $max || $max > self::LIMITS[ $unit ] ) {
			return null;
		}
		return array(
			'mode' => 'set',
			'min'  => $min,
			'max'  => $max,
			'unit' => $unit,
		);
	}

	/**
	 * Apply supplied rows, keeping omitted and invalid rows intact.
	 *
	 * @param array $stored Previously saved rules.
	 * @param array $posted Unslashed, submitted rows keyed by state.
	 * @return array{rules: array, invalid: string[]}
	 */
	public static function update( array $stored, array $posted ): array {
		$invalid = array();
		foreach ( Rules::STATES as $state ) {
			if ( ! array_key_exists( $state, $posted ) ) {
				continue;
			}
			$row    = $posted[ $state ];
			$mode   = is_array( $row ) ? ( $row['mode'] ?? null ) : null;
			$format = is_array( $row ) ? ( $row['calendar_format'] ?? null ) : null;
			if ( ! in_array( $format, array( 'inherit', 'short', 'full' ), true ) ) {
				$format = self::calendar_format( $stored[ $state ] ?? null );
			}
			if ( 'inherit' === $mode ) {
				if ( null === $format || 'inherit' === $format ) {
					unset( $stored[ $state ] );
				} else {
					$stored[ $state ] = array(
						'mode'            => 'inherit',
						'calendar_format' => $format,
					);
				}
				continue;
			}
			if ( 'set' === $mode && '' === ( $row['max'] ?? null ) ) {
				$row['max'] = $row['min'] ?? null;
			}
			$rule = self::normalize( $row );
			if ( null === $rule ) {
				$invalid[] = $state;
				continue;
			}
			if ( 'calendar_days' === ( $rule['unit'] ?? null ) && null !== $format && 'inherit' !== $format ) {
				$rule['calendar_format'] = $format;
			}
			$stored[ $state ] = $rule;
		}
		return array(
			'rules'   => $stored,
			'invalid' => $invalid,
		);
	}

	/**
	 * Read a presentation preference without treating it as a numeric term.
	 *
	 * @param mixed $row Stored lead-time row.
	 * @return string|null
	 */
	public static function calendar_format( $row ): ?string {
		$mode = is_array( $row ) ? ( $row['mode'] ?? null ) : null;
		if ( 'inherit' !== $mode && ( 'set' !== $mode || 'calendar_days' !== ( $row['unit'] ?? null ) ) ) {
			return null;
		}
		$format = $row['calendar_format'] ?? null;
		return in_array( $format, array( 'short', 'full' ), true ) ? $format : null;
	}

	/**
	 * Format one value or a range for a visible message.
	 *
	 * @param int    $min   Minimum time.
	 * @param int    $max   Maximum time.
	 * @param string $unit  One of the supported units.
	 * @param bool   $short Use the short display name for calendar days.
	 * @return string
	 */
	public static function format( int $min, int $max, string $unit, bool $short = false ): string {
		$number = number_format_i18n( $min );
		if ( $min !== $max ) {
			/* translators: 1: Minimum time, 2: Maximum time. */
			$number = sprintf( __( '%1$s–%2$s', 'custom-availability-messages-for-woocommerce' ), $number, number_format_i18n( $max ) );
		}
		if ( 'calendar_days' === $unit && $short ) {
			/* translators: %s: Number of calendar days or a range. */
			return sprintf( _n( '%s day', '%s days', $max, 'custom-availability-messages-for-woocommerce' ), $number );
		}
		$unit_format = match ( $unit ) {
			/* translators: %s: Number of hours or a range. */
			'hours'         => _n( '%s hour', '%s hours', $max, 'custom-availability-messages-for-woocommerce' ),
			/* translators: %s: Number of calendar days or a range. */
			'calendar_days' => _n( '%s calendar day', '%s calendar days', $max, 'custom-availability-messages-for-woocommerce' ),
			/* translators: %s: Number of business days or a range. */
			'business_days' => _n( '%s business day', '%s business days', $max, 'custom-availability-messages-for-woocommerce' ),
			default         => '%s',
		};
		return sprintf( $unit_format, $number );
	}

	/**
	 * Accept integers and their unsigned decimal representations.
	 *
	 * @param mixed $value Submitted or stored value.
	 * @return int|null
	 */
	private static function number( $value ): ?int {
		if ( is_string( $value ) && ctype_digit( $value ) ) {
			$value = (int) $value;
		}
		return is_int( $value ) && $value >= 0 ? $value : null;
	}
}

<?php
/**
 * Reader for PHP-serialized scalars and arrays (no unserialize()).
 *
 * @package Fennec\Forms
 */

declare(strict_types=1);

namespace Fennec\Forms\Importers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Parses the subset of PHP's serialize() format that other form plugins use
 * for stored list values: null, booleans, integers, floats, strings and
 * (nested) arrays. Objects, references and anything else make the whole value
 * unreadable, so no class is ever instantiated and no PHP code runs.
 */
final class Serialized_Reader {

	/**
	 * Deepest array nesting accepted.
	 */
	private const MAX_DEPTH = 8;

	/**
	 * @var string
	 */
	private string $data;

	/**
	 * @var int
	 */
	private int $pos = 0;

	/**
	 * @param string $data Serialized string.
	 */
	private function __construct( string $data ) {
		$this->data = $data;
	}

	/**
	 * Decode a serialized value.
	 *
	 * @param string $data Serialized string.
	 * @return array{ok: bool, value: mixed} ok is false when the input is not a supported serialized value.
	 */
	public static function parse( string $data ): array {
		$reader = new self( $data );
		try {
			$value = $reader->value( 0 );
		} catch ( \UnexpectedValueException $e ) {
			return array(
				'ok'    => false,
				'value' => null,
			);
		}
		$ok = strlen( $data ) === $reader->pos;
		return array(
			'ok'    => $ok,
			'value' => $ok ? $value : null,
		);
	}

	/**
	 * @param int $depth Current nesting depth.
	 * @return mixed
	 * @throws \UnexpectedValueException On anything outside the supported subset.
	 */
	private function value( int $depth ) {
		$type = $this->data[ $this->pos ] ?? '';
		switch ( $type ) {
			case 'N':
				$this->expect( 'N;' );
				return null;
			case 'b':
				$this->expect( 'b:' );
				$raw = $this->until( ';' );
				if ( '0' !== $raw && '1' !== $raw ) {
					throw new \UnexpectedValueException( 'bool' );
				}
				return '1' === $raw;
			case 'i':
				$this->expect( 'i:' );
				$raw = $this->until( ';' );
				if ( ! preg_match( '/^-?\d{1,19}$/', $raw ) ) {
					throw new \UnexpectedValueException( 'int' );
				}
				return (int) $raw;
			case 'd':
				$this->expect( 'd:' );
				$raw = $this->until( ';' );
				if ( ! is_numeric( $raw ) ) {
					throw new \UnexpectedValueException( 'float' );
				}
				return (float) $raw;
			case 's':
				$this->expect( 's:' );
				$length = $this->length( ':' );
				$this->expect( '"' );
				if ( $this->pos + $length > strlen( $this->data ) ) {
					throw new \UnexpectedValueException( 'string' );
				}
				$value      = substr( $this->data, $this->pos, $length );
				$this->pos += $length;
				$this->expect( '";' );
				return $value;
			case 'a':
				if ( $depth >= self::MAX_DEPTH ) {
					throw new \UnexpectedValueException( 'depth' );
				}
				$this->expect( 'a:' );
				$count = $this->length( ':' );
				$this->expect( '{' );
				$out = array();
				for ( $i = 0; $i < $count; $i++ ) {
					$key = $this->value( self::MAX_DEPTH );
					if ( ! is_int( $key ) && ! is_string( $key ) ) {
						throw new \UnexpectedValueException( 'key' );
					}
					$out[ $key ] = $this->value( $depth + 1 );
				}
				$this->expect( '}' );
				return $out;
			default:
				throw new \UnexpectedValueException( 'type' );
		}
	}

	/**
	 * @param string $token Literal that must come next.
	 * @throws \UnexpectedValueException When it does not.
	 */
	private function expect( string $token ): void {
		if ( substr( $this->data, $this->pos, strlen( $token ) ) !== $token ) {
			throw new \UnexpectedValueException( 'token' );
		}
		$this->pos += strlen( $token );
	}

	/**
	 * Text up to (and consuming) a terminator.
	 *
	 * @param string $end Terminator.
	 * @throws \UnexpectedValueException When it is missing.
	 */
	private function until( string $end ): string {
		$stop = strpos( $this->data, $end, $this->pos );
		if ( false === $stop ) {
			throw new \UnexpectedValueException( 'end' );
		}
		$raw       = substr( $this->data, $this->pos, $stop - $this->pos );
		$this->pos = $stop + strlen( $end );
		return $raw;
	}

	/**
	 * A non-negative length followed by a terminator.
	 *
	 * @param string $end Terminator.
	 * @throws \UnexpectedValueException When it is not a plain length.
	 */
	private function length( string $end ): int {
		$raw = $this->until( $end );
		if ( ! preg_match( '/^\d{1,9}$/', $raw ) ) {
			throw new \UnexpectedValueException( 'length' );
		}
		return (int) $raw;
	}
}

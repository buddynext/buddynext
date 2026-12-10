<?php
/**
 * BuddyNext — Resolved nav.
 *
 * The output of NavRegistry::resolve() for one context: items grouped by layer,
 * gated, ordered, deduped, and (for primary) nested with their sub-nav children.
 * Renderers consume this; they never re-sort or re-gate.
 *
 * @package BuddyNext\Nav
 */

declare( strict_types=1 );

namespace BuddyNext\Nav;

/**
 * Immutable resolved-nav result.
 */
final class ResolvedNav {

	/**
	 * Wrap the resolved, layer-keyed item map.
	 *
	 * @param array<string,NavItem[]> $by_layer Items keyed by layer
	 *                                          (primary | metric | rail | context).
	 *                                          Primary holds top-level items only;
	 *                                          sub-nav is on each item's ->children.
	 * @param NavItem[]               $route_only Items that answer their route but
	 *                                            show in no layer (a hidden tab its
	 *                                            owner still needs, see NavOverrides).
	 */
	public function __construct( private array $by_layer, private array $route_only = array() ) {}

	/**
	 * Items for a layer (empty array when none).
	 *
	 * @param string $layer primary | metric | rail | context.
	 * @return NavItem[]
	 */
	public function layer( string $layer ): array {
		return $this->by_layer[ $layer ] ?? array();
	}

	/**
	 * Whether a layer has any items.
	 *
	 * @param string $layer Layer name.
	 */
	public function has( string $layer ): bool {
		return ! empty( $this->by_layer[ $layer ] );
	}

	/**
	 * Items that answer their route but are drawn in no layer.
	 *
	 * @return NavItem[]
	 */
	public function route_only(): array {
		return $this->route_only;
	}

	/**
	 * Every tab id a route may open: primary tabs, their sub-tabs, metric panels
	 * and route-only items. The router, the profile template and the panel
	 * renderer read this one list so they cannot disagree.
	 *
	 * @return string[]
	 */
	public function routable_ids(): array {
		$ids = array();
		foreach ( $this->layer( 'primary' ) as $item ) {
			$ids[] = $item->id;
			foreach ( $item->children as $child ) {
				$ids[] = $child->id;
			}
		}
		foreach ( array_merge( $this->layer( 'metric' ), $this->route_only ) as $item ) {
			$ids[] = $item->id;
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * All layers, keyed by layer name.
	 *
	 * @return array<string,NavItem[]>
	 */
	public function all(): array {
		return $this->by_layer;
	}
}

import { unlinkSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import type { BrowserContext } from '@playwright/test';
import { wp } from './wp';

/**
 * Run a journey with a partner plugin switched off, for one browser only.
 *
 * A throwaway mu-plugin drops the plugins named in the bn_qa_off cookie (and their
 * Pro add-ons) from that request's active list. Nothing is deactivated on the site, so no
 * deactivation routine runs and other journeys never see it. Rewrite rules are held as they
 * are, or a page opened without a partner could store rules that miss the partner's URLs.
 */
const COOKIE = 'bn_qa_off';

/** Every partner BuddyNext has a bridge for, by plugin folder. */
export const PARTNERS = [
    'buddypress-member-blog',
    'eventonomy',
    'jetonomy',
    'learnomy',
    'wb-gamification',
    'wb-listora',
    'wp-career-board',
    'wpmediaverse',
];

/** Installs the switch; returns its remover. `name` keeps two specs' files apart. */
export function installPartnerSwitch(name: string): () => void {
    const file = join(process.env.BN_WP_PATH ?? '', 'wp-content', 'mu-plugins', `qa-partner-switch-${name}.php`);
    writeFileSync(
        file,
        `<?php
if ( ! empty( $_COOKIE['${COOKIE}'] ) ) {
	add_filter(
		'option_active_plugins',
		static function ( $plugins ) {
			$off = explode( '.', (string) $_COOKIE['${COOKIE}'] );
			return array_values( array_filter( (array) $plugins, static fn( $p ) => ! in_array( preg_replace( '/-pro$/', '', dirname( $p ) ), $off, true ) ) );
		}
	);
	add_filter( 'pre_update_option_rewrite_rules', static fn( $rules, $old ) => $old, 10, 2 );
	add_action( 'send_headers', static fn() => header( 'X-BN-QA-Active: ' . implode( ',', array_map( 'dirname', (array) get_option( 'active_plugins' ) ) ) ) );
}
`
    );
    return () => {
        try {
            unlinkSync(file);
        } catch {
            /* already gone */
        }
    };
}

/** Switch these partners off for this browser; an empty list switches them all back on. */
export async function setPartnersOff(ctx: BrowserContext, baseURL: string, slugs: string[]): Promise<void> {
    await ctx.clearCookies({ name: COOKIE });
    if (slugs.length) {
        await ctx.addCookies([{ name: COOKIE, value: slugs.join('.'), domain: new URL(baseURL).hostname, path: '/' }]);
    }
}

/** The partners active on the site under test. */
export async function activePartners(): Promise<string[]> {
    const names = (await wp(['plugin', 'list', '--status=active', '--field=name'])).split(/\s+/);
    return PARTNERS.filter((p) => names.includes(p));
}

#!/usr/bin/env node
/**
 * Fail on an Interactivity store action or callback that uses the event synchronously
 * without withSyncEvent().
 *
 * WordPress hands an unwrapped action an async proxy of the event. Calling preventDefault(),
 * stopPropagation() or stopImmediatePropagation(), or reading currentTarget, on it is
 * deprecated and stops working once core runs those actions asynchronously: forms submit
 * natively, links navigate, menus close as they open. The four names are core's own list
 * (wrapEventAsync in wp-includes/js/dist/script-modules/interactivity).
 *
 * Usage: node bin/check-sync-events.mjs [plugin-dir ...]   (default: this plugin)
 * Exit 0 = clean, 1 = violations listed, 2 = the TypeScript parser is not installed.
 */
import { createRequire } from 'node:module';
import { readFileSync, readdirSync, statSync } from 'node:fs';
import { join, dirname, relative } from 'node:path';
import { fileURLToPath } from 'node:url';

const here = dirname( fileURLToPath( import.meta.url ) );
let ts;
try {
	ts = createRequire( join( here, '..', 'package.json' ) )( 'typescript' );
} catch {
	console.error( 'check-sync-events: typescript not installed (npm install in buddynext) - skipped' );
	process.exit( 2 );
}

const SYNC = new Set( [ 'preventDefault', 'stopPropagation', 'stopImmediatePropagation', 'currentTarget' ] );
const roots = process.argv.slice( 2 ).length ? process.argv.slice( 2 ) : [ join( here, '..' ) ];

function jsFiles( dir ) {
	const out = [];
	for ( const name of readdirSync( dir ) ) {
		const p = join( dir, name );
		if ( statSync( p ).isDirectory() ) {
			if ( 'vendor' !== name && 'node_modules' !== name ) {
				out.push( ...jsFiles( p ) );
			}
		} else if ( /\.m?js$/.test( name ) && ! /\.min\.m?js$/.test( name ) ) {
			out.push( p );
		}
	}
	return out;
}

// True when `name` is used synchronously anywhere in `body` (nested callbacks included,
// unless one re-declares the name as its own parameter).
function usesSync( body, name ) {
	let hit = null;
	const visit = ( n ) => {
		if ( hit ) {
			return;
		}
		if ( ts.isFunctionLike( n ) && n !== body && n.parameters?.some( ( p ) => ts.isIdentifier( p.name ) && p.name.text === name ) ) {
			return;
		}
		if ( ( ts.isPropertyAccessExpression( n ) || ts.isPropertyAccessChain?.( n ) ) && ts.isIdentifier( n.expression ) && n.expression.text === name && SYNC.has( n.name.text ) ) {
			hit = n.name.text;
			return;
		}
		ts.forEachChild( n, visit );
	};
	ts.forEachChild( body, visit );
	return hit;
}

function firstParam( fn ) {
	const p = fn.parameters?.[ 0 ];
	if ( ! p ) {
		return null;
	}
	if ( ts.isObjectBindingPattern( p.name ) ) {
		const bad = p.name.elements.map( ( e ) => ( e.propertyName ?? e.name ).getText() ).find( ( k ) => SYNC.has( k ) );
		return bad ? { destructured: bad } : null;
	}
	return ts.isIdentifier( p.name ) ? p.name.text : null;
}

const problems = [];
for ( const root of roots ) {
	for ( const file of jsFiles( join( root, 'assets', 'js' ) ) ) {
		const text = readFileSync( file, 'utf8' );
		if ( ! text.includes( '@wordpress/interactivity' ) ) {
			continue;
		}
		const sf = ts.createSourceFile( file, text, ts.ScriptTarget.Latest, true, ts.ScriptKind.JS );
		const check = ( obj, path ) => {
			for ( const prop of obj.properties ) {
				const key = prop.name?.getText();
				let fn = null;
				if ( ts.isMethodDeclaration( prop ) ) {
					fn = prop;
				} else if ( ts.isPropertyAssignment( prop ) ) {
					const init = prop.initializer;
					if ( ts.isObjectLiteralExpression( init ) ) {
						check( init, `${ path }.${ key }` );
						continue;
					}
					if ( ts.isCallExpression( init ) && 'withSyncEvent' === init.expression.getText() ) {
						continue;
					}
					if ( ts.isFunctionExpression( init ) || ts.isArrowFunction( init ) ) {
						fn = init;
					}
				}
				if ( ! fn ) {
					continue;
				}
				const param = firstParam( fn );
				const hit = param && ( 'string' === typeof param ? fn.body && usesSync( fn.body, param ) : param.destructured );
				if ( hit ) {
					const line = sf.getLineAndCharacterOfPosition( prop.getStart() ).line + 1;
					problems.push( `${ relative( join( root, '..' ), file ) }:${ line } ${ path }.${ key } uses event.${ hit } without withSyncEvent()` );
				}
			}
		};
		const visit = ( n ) => {
			if ( ts.isCallExpression( n ) && 'store' === n.expression.getText() ) {
				for ( const arg of n.arguments ) {
					if ( ! ts.isObjectLiteralExpression( arg ) ) {
						continue;
					}
					for ( const prop of arg.properties ) {
						const key = prop.name?.getText();
						if ( ( 'actions' === key || 'callbacks' === key ) && ts.isPropertyAssignment( prop ) && ts.isObjectLiteralExpression( prop.initializer ) ) {
							check( prop.initializer, key );
						}
					}
				}
			}
			ts.forEachChild( n, visit );
		};
		visit( sf );
	}
}

if ( problems.length ) {
	console.error( problems.join( '\n' ) );
	console.error( `\n${ problems.length } store action(s) need withSyncEvent() - import it from @wordpress/interactivity and wrap the action.` );
	process.exit( 1 );
}
console.log( 'check-sync-events: clean' );

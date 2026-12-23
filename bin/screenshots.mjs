#!/usr/bin/env node
/**
 * Capture the WordPress.org screenshots.
 *
 *   npm run screenshots
 *
 * Prerequisites: `npx playwright install chromium`, and the local site running.
 * Drives Playwright's own Chromium rather than an installed Chrome, so the
 * renderer is pinned to the Playwright version in package.json and does not
 * drift under you when the browser auto-updates.
 *
 * Environment:
 *   OSG_URL      site URL           (default http://vchs-test.local)
 *   OSG_OUT      output directory   (default .wordpress-org)
 *   OSG_WP_ARGS  extra wp-cli args  (e.g. --require=/tmp/dbhost.php)
 *   OSG_COOKIE   pre-made logged-in cookie value, skipping wp-cli
 *
 * Screenshot numbering is load-bearing: `screenshot-N.png` pairs with the Nth
 * line of readme.txt's `== Screenshots ==` block, and a mismatch fails silently
 * on WordPress.org, attaching captions to the wrong images. SHOTS below is the
 * single source of that order — keep it in step with the readme.
 */

import { chromium } from 'playwright';
import { execFileSync } from 'node:child_process';
import { mkdirSync, readFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const PLUGIN_DIR = path.resolve( path.dirname( fileURLToPath( import.meta.url ) ), '..' );
const SITE_ROOT  = path.resolve( PLUGIN_DIR, '../../..' );

const SITE    = process.env.OSG_URL || 'http://vchs-test.local';
const OUT_DIR = path.resolve( PLUGIN_DIR, process.env.OSG_OUT || '.wordpress-org' );
const WP_ARGS = ( process.env.OSG_WP_ARGS || '' ).split( ' ' ).filter( Boolean );

// The shots frame #wpbody-content, which sits ~180 CSS px narrower than the
// viewport once the admin sidebar is excluded. 1440 puts the content at the
// 1260 CSS px the previous set used, i.e. 2520px at 2x.
const WIDTH = 1440;
const SCALE = 2;

// wp-admin on a plugin-heavy dev site is slow; 30s default is not enough.
const NAV_TIMEOUT = Number( process.env.OSG_TIMEOUT || 120000 );

const SETTINGS_URL = `${ SITE }/wp-admin/admin.php?page=onsite-spam-guard`;
const LOGS_URL     = `${ SITE }/wp-admin/admin.php?page=onsite-spam-guard-spam-logs`;
const TEST_URL     = `${ SITE }/wp-admin/admin.php?page=onsite-spam-guard-test`;
const DASH_URL     = `${ SITE }/wp-admin/index.php`;
/** The published order. Keep in step with readme.txt `== Screenshots ==`. */
const SHOTS = [
	// The General tab lists every form the plugin protects on this site, and
	// carries monitor mode — the best single picture of what it covers.
	{ n: 1, url: SETTINGS_URL, tab: 'general',   name: 'General tab' },
	{ n: 2, url: SETTINGS_URL, tab: 'guards',    name: 'Guards tab' },
	// Every active integration adds a section here, so the tab grows without
	// bound. Show the intro plus the two sections that illustrate the caption
	// rather than a 6000px image the listing page shrinks to mush: job
	// listings with their own starting link limit, and a contact form in
	// monitor mode with its review. Needs WP Job Manager and Contact Form 7
	// active on the site generating the shots.
	{
		n: 3, url: SETTINGS_URL, tab: 'contexts', name: 'Per-form tab',
		sections: [ 'Job submissions (WP Job Manager)', 'Contact Form 7 forms' ],
	},
	{ n: 4, url: SETTINGS_URL, tab: 'allowlist', name: 'Allowlist tab' },
	{ n: 5, url: SETTINGS_URL, tab: 'logging',   name: 'Logging tab' },
	{ n: 6, url: LOGS_URL,     tab: null,        name: 'Spam Logs viewer' },
	// A test run on the page, so the shot shows a verdict rather than an
	// empty form: a link in the name blocks, and the placeholder phone number
	// is on trial by default, so it shows what Log only looks like here too.
	// Documentation addresses and reserved domains only.
	{
		n: 7, url: TEST_URL, tab: null, name: 'Test a Submission',
		submit: {
			context: 'jetpack_form',
			author:  'Growth Team https://example.com/seo',
			email:   'outreach@example.com',
			phone:   '(555) 555-0142',
			content: 'Hi, I just visited your website and found a few quick wins for your search ranking. Can we schedule a 10-minute call this week?',
			ip:      '203.0.113.50',
		},
	},
	// Only the At a Glance box. Other plugins add their own counts to it;
	// those are hidden so the shot shows core's lines and this plugin's.
	{
		n: 8, url: DASH_URL, tab: null, name: 'At a Glance', frame: '#dashboard_right_now',
		keep: [ 'post-count', 'page-count', 'comment-count', 'onsite-spam-guard-glance', 'onsite-spam-guard-glance-monitored' ],
	},
];

/**
 * Settings applied for the capture and restored afterwards, so the shots show
 * features in real use rather than describing them. The Per-form shot shows the
 * contact form set to Monitor — the way a new form is rolled out safely.
 */
const FIXTURE_OPTIONS = {
	simple_spam_shield_monitor_mode__contact_form_7: 'monitor',
	// Setting the mode starts its clock now, so the review above the form
	// would count only rows logged from this second: none of the seeded ones,
	// which are hours old. Five days in, it shows what a site owner deciding
	// whether to enforce actually sees. Must follow the mode, which it
	// overrides; applied in order.
	simple_spam_shield_monitor_since__contact_form_7: Math.floor( Date.now() / 1000 ) - 5 * 86400,
	// A populated allowlist shows every entry format it accepts, in
	// documentation-only ranges (RFC 5737, RFC 3849) and a reserved domain.
	simple_spam_shield_allowlist: '203.0.113.24\n198.51.100.0/24\n2001:db8::/32\n@example.org',
	// Local runs a proxy in front of every site, so this is the correctly
	// configured state here, and the diagnostics panel says so. Left off, the
	// panel accurately warns about an unused proxy — true, but it reads as a
	// fault to someone browsing the listing.
	simple_spam_shield_trust_proxy: '1',
};

/**
 * Run PHP through wp-cli and return only what it deliberately printed.
 *
 * Other plugins on a dev site emit deprecation notices into the same stream,
 * and PHP writes them without a trailing newline — so filtering line by line
 * still leaves fragments glued to the front of a real value. Delimiting the
 * payload is the only reliable extraction; anything outside the markers is
 * someone else's noise.
 */
function wp( php ) {
	const START = '<<<OSG';
	const END   = 'OSG>>>';

	const raw = execFileSync(
		'wp',
		[ 'eval', `echo "${ START }"; ${ php } ; echo "${ END }";`, ...WP_ARGS, '--skip-themes' ],
		{ cwd: SITE_ROOT, encoding: 'utf8', maxBuffer: 32 * 1024 * 1024 }
	);

	const start = raw.indexOf( START );
	const end   = raw.indexOf( END );

	if ( start === -1 || end === -1 ) {
		throw new Error( `wp-cli produced no delimited output. Raw tail: ${ raw.slice( -300 ) }` );
	}

	return raw.slice( start + START.length, end ).trim();
}

/**
 * Refuse to run when readme.txt's `== Screenshots ==` captions and SHOTS
 * disagree in number: WordPress.org pairs them by position, so a mismatch
 * attaches captions to the wrong images without any error.
 */
function checkCaptions() {
	const readme = readFileSync( path.join( PLUGIN_DIR, 'readme.txt' ), 'utf8' );
	const block  = readme.split( /^== Screenshots ==$/m )[ 1 ]?.split( /^== /m )[ 0 ] ?? '';
	const count  = ( block.match( /^\d+\. /gm ) || [] ).length;

	if ( count !== SHOTS.length ) {
		throw new Error( `readme.txt has ${ count } screenshot captions but SHOTS has ${ SHOTS.length }. Keep them in step.` );
	}
}

/**
 * Published shots frame the content area only: no admin bar, no sidebar, no
 * notices. The admin bar in particular can carry debug output (Query
 * Monitor's timings) that must never ship. The footer sits in
 * #wpbody-content's bottom padding, so a short page's shot ended by slicing
 * through it mid-line. Applied after every page load, a form POST included.
 */
async function hideChrome( page ) {
	await page.addStyleTag( {
		content: `#wpadminbar, #wpfooter, .update-nag, #screen-meta-links,
		          .notice:not(.inline), .updated:not(.inline), .error:not(.inline)
		              { display: none !important; }
		          html.wp-toolbar { padding-top: 0 !important; }`,
	} );
}

/**
 * Auth cookies, minted directly rather than by driving wp-login.php, so the
 * script never needs anyone's password.
 *
 * Both cookies are required. auth_redirect() validates with an empty scheme
 * (wp-includes/pluggable.php), which falls back to the *auth* cookie rather
 * than the logged-in one — so a logged-in cookie alone gets bounced to
 * wp-login.php with reauth=1, looking exactly like a bad password.
 */
function authCookies() {
	const out = wp( `
		$user = get_users( [ "role" => "administrator", "number" => 1 ] );
		if ( ! $user ) {
			echo "NO_ADMIN";
		} else {
			$id = $user[0]->ID;
			$exp = time() + 3600;
			$token = WP_Session_Tokens::get_instance( $id )->create( $exp );
			echo AUTH_COOKIE . "\t" . wp_generate_auth_cookie( $id, $exp, "auth", $token ) . "\n";
			echo LOGGED_IN_COOKIE . "\t" . wp_generate_auth_cookie( $id, $exp, "logged_in", $token );
		}
	` );

	if ( out === 'NO_ADMIN' || ! out.includes( '\t' ) ) {
		throw new Error( `Could not mint auth cookies. wp-cli said: ${ out }` );
	}

	const host = new URL( SITE ).hostname;

	// Tab-separated: the cookie value itself contains '|' separators.
	return out.split( '\n' ).map( ( line ) => {
		const [ name, value ] = line.trim().split( '\t' );
		return { name, value, domain: host, path: '/' };
	} );
}

/** Seed obviously-fictional blocked submissions so the log viewer has content. */
function seedLogs() {
	const ids = wp( `
		global $wpdb;
		$t = \\Simple_Spam_Shield\\Core\\Database_Manager::table_name();
		$rows = [
			// A check on trial: logged and let through, shown as "Logged only".
			[ "placeholder_phone", "placeholder_phone", "jetpack_form", "Submission rejected — the phone number is a placeholder.", "Free website audit for your business. Call (555) 555-0142 today.", "198.51.100.77", "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36", "log_only" ],
			[ "name_url",   "name_url",            "comment",      "Submission rejected — the name contains a link.", "Nice article, thanks for sharing.", "203.0.113.45", "Mozilla/5.0 (compatible; LinkBot/3.0)" ],
			[ "honeypot",   "honeypot,link_limit", "comment",      "Submission rejected.", "Cheap meds, best prices: http://example.invalid http://example.invalid http://example.invalid http://example.invalid", "203.0.113.14", "Mozilla/5.0 (compatible; SpamBot/2.1)" ],
			[ "link_limit", "link_limit",          "jetpack_form", "Too many links in the submission.", "Great site! Visit http://example.invalid and http://example.invalid and http://example.invalid and http://example.invalid", "203.0.113.87", "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36" ],
			[ "time_gate",  "time_gate",           "woo_review",   "Submission completed too quickly.", "Amazing product buy now", "198.51.100.32", "python-requests/2.31.0" ],
			[ "duplicate",  "duplicate",           "comment",      "Duplicate submission detected — please wait before resubmitting.", "Thanks for the great post!", "198.51.100.5", "Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15" ],
			[ "honeypot",   "honeypot",            "comment",      "Submission rejected.", "SEO services, guaranteed first page ranking", "203.0.113.201", "Mozilla/5.0 (compatible; Bot/1.0)" ],
			[ "honeypot",   "honeypot",            "registration", "Submission rejected.", "casino_bonus_77", "203.0.113.160", "python-requests/2.31.0" ],
			// Monitor mode: logged and let through, shown as "Would have blocked".
			[ "keyword_block", "keyword_block",    "contact_form_7", "Submission rejected — contains blocked content.", "Limited offer: guaranteed crypto returns, reply today", "198.51.100.140", "Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36", "monitored" ],
			[ "time_gate",  "time_gate",           "contact_form_7", "Submission rejected — please slow down.", "hello", "198.51.100.141", "python-requests/2.31.0", "monitored" ],
		];
		$ids = [];
		$i = 0;
		foreach ( $rows as $r ) {
			$wpdb->insert( $t, [
				"blocked_at"     => gmdate( "Y-m-d H:i:s", time() - ( ++$i * 5400 ) ),
				"guard"          => $r[0],
				"guards_matched" => $r[1],
				"context"        => $r[2],
				"reason"         => $r[3],
				"content"        => $r[4],
				"ip_address"     => $r[5],
				"user_agent"     => $r[6],
				"outcome"        => $r[7] ?? "blocked",
			] );
			$ids[] = (int) $wpdb->insert_id;
		}
		// A cached 7-day summary would leave the seeded rows out of the
		// Spam Logs and At a Glance counts.
		\\Simple_Spam_Shield\\Core\\Database_Manager::flush_stats();
		echo implode( ",", $ids );
	` );

	return ids.split( ',' ).filter( Boolean );
}

function removeSeededLogs( ids ) {
	if ( ! ids.length ) {
		return;
	}
	// Delete exactly the rows we made, by id — never by a pattern that could
	// also match the site owner's own log entries.
	wp( `
		global $wpdb;
		$t = \\Simple_Spam_Shield\\Core\\Database_Manager::table_name();
		$ids = array_map( "intval", [ ${ ids.join( ',' ) } ] );
		$in = implode( ",", $ids );
		echo (int) $wpdb->query( "DELETE FROM {$t} WHERE id IN ({$in})" );
		// The Spam Logs shot cached the 7-day summary with these rows in it;
		// left, the site reports blocks that never happened for 15 minutes.
		\\Simple_Spam_Shield\\Core\\Database_Manager::flush_stats();
	` );
}

/**
 * A fingerprint of everything the run touches: the plugin's options (names,
 * values, autoload), its transients, and the log row count. Compared before
 * and after, it turns "restored afterwards" from an intention into a check.
 */
function siteState() {
	return wp( `
		global $wpdb;
		echo md5( wp_json_encode( [
			$wpdb->get_results( "SELECT option_name, option_value, autoload FROM {$wpdb->options} WHERE option_name LIKE 'simple\\\\_spam\\\\_shield\\\\_%' ORDER BY option_name", ARRAY_A ),
			$wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE '\\\\_transient\\\\_%simple\\\\_spam\\\\_shield%' ORDER BY option_name" ),
			$wpdb->get_var( "SELECT COUNT(*) FROM " . \\Simple_Spam_Shield\\Core\\Database_Manager::table_name() ),
		] ) );
	` );
}

/**
 * Apply FIXTURE_OPTIONS and return the previous values, so they can be put
 * back exactly — including removing an option that did not exist before.
 * Base64 carries the JSON into PHP so no value can break the quoting.
 */
function applyFixtures() {
	const payload = Buffer.from( JSON.stringify( FIXTURE_OPTIONS ) ).toString( 'base64' );
	// Every previous value is read before any is written. Writing one can
	// create another through an option hook — setting a monitor mode starts
	// its clock — and reading as it went recorded that just-created value as
	// the one to restore, leaving it behind.
	const out     = wp( `
		$fixtures = json_decode( base64_decode( '${ payload }' ), true );
		$saved    = [];
		foreach ( $fixtures as $name => $value ) {
			$saved[ $name ] = get_option( $name, null );
		}
		foreach ( $fixtures as $name => $value ) {
			update_option( $name, $value );
		}
		echo wp_json_encode( $saved );
	` );

	return JSON.parse( out );
}

function restoreFixtures( saved ) {
	if ( ! saved ) {
		return;
	}
	const payload = Buffer.from( JSON.stringify( saved ) ).toString( 'base64' );
	wp( `
		foreach ( json_decode( base64_decode( '${ payload }' ), true ) as $name => $value ) {
			if ( null === $value ) {
				delete_option( $name );
			} else {
				update_option( $name, $value );
			}
		}
		echo "ok";
	` );
}

async function main() {
	checkCaptions();
	mkdirSync( OUT_DIR, { recursive: true } );
	const before  = siteState();
	const cookies = authCookies();
	const seeded  = seedLogs();
	console.log( `seeded ${ seeded.length } example log rows` );

	let savedFixtures = null;
	try {
		savedFixtures = applyFixtures();
	} catch ( err ) {
		removeSeededLogs( seeded );
		throw err;
	}
	console.log( `applied ${ Object.keys( FIXTURE_OPTIONS ).length } fixture setting(s)` );

	const browser = await chromium.launch();
	const context = await browser.newContext( {
		viewport: { width: WIDTH, height: 900 },
		deviceScaleFactor: SCALE,
	} );

	// A dev site loaded with plugins can take 20s+ to render wp-admin, well
	// past Playwright's 30s default once assets are counted.
	context.setDefaultTimeout( NAV_TIMEOUT );
	context.setDefaultNavigationTimeout( NAV_TIMEOUT );

	await context.addCookies( cookies );

	const page = await context.newPage();

	try {
		let currentUrl = null;

		for ( const shot of SHOTS ) {
			// The tabs are client-side, so five of the shots come from one
			// page load. On a site this slow that is worth the extra bookkeeping.
			if ( shot.url !== currentUrl ) {
				await page.goto( shot.url, { waitUntil: 'domcontentloaded' } );

				if ( page.url().includes( 'wp-login.php' ) ) {
					throw new Error( 'Not authenticated — the generated cookies were rejected.' );
				}

				await page.waitForLoadState( 'load' );
				currentUrl = shot.url;
				await hideChrome( page );
			}

			// Run a test on the page the way an admin would: fill in the form
			// and press Test. The result is rendered by the POST's response.
			if ( shot.submit ) {
				await page.selectOption( '#simple-spam-shield-test-context', shot.submit.context );
				for ( const field of [ 'author', 'email', 'phone', 'ip' ] ) {
					await page.fill( `input[name="${ field }"]`, shot.submit[ field ] );
				}
				await page.fill( '#simple-spam-shield-test-content', shot.submit.content );
				await Promise.all( [
					page.waitForNavigation( { waitUntil: 'load' } ),
					page.click( '#simple_spam_shield_test' ),
				] );
				if ( await page.locator( '.wrap table.widefat' ).count() === 0 ) {
					throw new Error( 'Test a Submission showed no result after pressing Test.' );
				}
				// The POST is a new page: the next shot must load its own.
				currentUrl = null;
				await hideChrome( page );
			}

			// Presentation only: hide list items other plugins add to a box,
			// keeping those whose class names are listed.
			if ( shot.keep ) {
				const hidden = await page.evaluate(
					( { frame, keep } ) => {
						const items = document.querySelectorAll( `${ frame } .main li` );
						let n = 0;
						items.forEach( ( li ) => {
							const own = li.className.split( /\s+/ ).concat(
								Array.from( li.querySelectorAll( '[class]' ) ).flatMap( ( el ) => el.className.split( /\s+/ ) )
							);
							if ( ! keep.some( ( name ) => own.includes( name ) ) ) {
								li.style.display = 'none';
								n++;
							}
						} );
						return { total: items.length, hidden: n };
					},
					{ frame: shot.frame, keep: shot.keep }
				);
				if ( hidden.total === hidden.hidden ) {
					throw new Error( `Every item in ${ shot.frame } was hidden: did a class name change?` );
				}
			}

			if ( shot.tab ) {
				const selector = `.nav-tab[data-sss-tab="${ shot.tab }"]`;
				const tab = page.locator( selector );

				// Fail loudly. A silently missed tab captures whichever tab the
				// page restored from localStorage — plausible-looking and wrong,
				// which has bitten this script's predecessor before.
				if ( await tab.count() === 0 ) {
					throw new Error( `Tab "${ shot.tab }" not found (${ selector }). Did the tab id change?` );
				}

				await tab.click();
				await page.waitForFunction(
					( id ) => {
						const el = document.querySelector( `.nav-tab[data-sss-tab="${ id }"]` );
						return el && el.classList.contains( 'nav-tab-active' );
					},
					shot.tab
				);
			}

			// Trim to whole sections. Cutting by pixel height would end the
			// image mid-field; removing surplus sections ends it on a clean
			// boundary.
			//
			// Scoped to the active tab's panel: every tab renders into the same
			// container and is shown or hidden with CSS, so an unscoped query
			// walks all five tabs' headings and removes the wrong ones.
			if ( shot.sections && shot.tab ) {
				const kept = await page.evaluate(
					( { tab, keep } ) => {
						const panel = document.querySelector( `[data-sss-panel="${ tab }"]` );
						if ( ! panel ) {
							return null;
						}

						const headings = Array.from( panel.querySelectorAll( 'h2' ) );
						const found    = [];

						// The first heading introduces the tab and carries its
						// explanatory text, so it always stays.
						headings.slice( 1 ).forEach( ( heading ) => {
							const title = heading.textContent.trim();

							if ( keep.includes( title ) ) {
								found.push( title );
								return;
							}

							// Remove the heading and everything up to the next one.
							let node = heading;
							while ( node ) {
								const next = node.nextElementSibling;
								node.remove();
								if ( ! next || next.tagName === 'H2' ) {
									break;
								}
								node = next;
							}
						} );

						return found;
					},
					{ tab: shot.tab, keep: shot.sections }
				);

				if ( null === kept ) {
					throw new Error( `Could not find the "${ shot.tab }" panel to trim.` );
				}

				// Fail loudly rather than publishing a shot missing the sections
				// it was meant to show — a renamed section would otherwise pass
				// silently and leave a thinner image than intended.
				const missing = shot.sections.filter( ( name ) => ! kept.includes( name ) );
				if ( missing.length ) {
					throw new Error( `Sections not found on the "${ shot.tab }" tab: ${ missing.join( ', ' ) }` );
				}
			}

			// Drop rows left over from local testing on the dev site — a
			// loopback IP and a WP-CLI user agent are noise in a listing image.
			// Presentation only: nothing is deleted from the site's own logs.
			if ( shot.url === LOGS_URL ) {
				const actions = await page.evaluate( () => {
					document.querySelectorAll( '#the-list tr' ).forEach( ( row ) => {
						if ( /127\.0\.0\.1|::1|WP CLI/.test( row.textContent || '' ) ) {
							row.remove();
						}
					} );
					// Row actions (Test, Delete) appear only on hover. Show the
					// first row's, as WordPress does for keyboard focus, so the
					// shot carries what its caption describes.
					const first = document.querySelector( '#the-list tr .row-actions' );
					if ( first ) {
						first.classList.add( 'visible' );
					}
					return first ? first.textContent.trim() : '';
				} );
				if ( ! /Test/.test( actions ) ) {
					throw new Error( `The first log entry has no Test link (row actions: "${ actions }").` );
				}
			}

			// Element screenshot, not fullPage: a full page here is dominated by
			// the admin sidebar's height and comes out mostly whitespace, which
			// the listing page then shrinks to mush.
			const frame = shot.frame || '#wpbody-content';
			const body  = page.locator( frame );
			if ( await body.count() === 0 ) {
				throw new Error( `Could not find ${ frame } to frame the shot.` );
			}

			const file = path.join( OUT_DIR, `screenshot-${ shot.n }.png` );
			await body.screenshot( { path: file } );
			console.log( `screenshot-${ shot.n }.png  ${ shot.name }` );
		}
	} finally {
		await browser.close();
		removeSeededLogs( seeded );
		console.log( 'seeded log rows removed' );
		restoreFixtures( savedFixtures );
		console.log( 'fixture settings restored' );
	}

	if ( siteState() !== before ) {
		throw new Error( 'The site was not left as it was found: plugin options, transients or log rows differ. Inspect them before running again.' );
	}
	console.log( 'site state verified unchanged' );
}

main().catch( ( err ) => {
	console.error( `\nFAILED: ${ err.message }` );
	process.exit( 1 );
} );

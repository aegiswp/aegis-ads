/**
 * Aegis Ads — front-end runtime.
 *
 * Network slots arrive as inert markup. This script waits for consent, fills slots as
 * they near the screen, opens overlays, rotates groups, and counts impressions,
 * viewable impressions, and clicks. Aegis Pro adds refresh, header bidding, caps,
 * click-fraud protection, and ad-block recovery through the same configuration object.
 *
 * @package Aegis\Ads
 */
( function () {
	'use strict';

	const cfg = window.aegisAds || {};
	const nets = cfg.networks || {};
	const doc = document;

	/* ------------------------------------------------------------------ *
	 * Helpers
	 * ------------------------------------------------------------------ */

	const device = () => {
		const w = window.innerWidth;
		return w < 600 ? 'mobile' : w < 1024 ? 'tablet' : 'desktop';
	};

	// The visitor's own calendar day, so "per day" limits reset at their midnight.
	const today = () => {
		const d = new Date();
		return d.getFullYear() + '-' + ( d.getMonth() + 1 ) + '-' + d.getDate();
	};

	const storage = ( type ) => {
		try {
			const s = window[ type ];
			const k = '__aad';
			s.setItem( k, '1' );
			s.removeItem( k );
			return s;
		} catch ( e ) {
			return null;
		}
	};

	const local = storage( 'localStorage' );
	const session = storage( 'sessionStorage' );

	const read = ( s, key, fallback ) => {
		try {
			const v = s && s.getItem( key );
			return v ? JSON.parse( v ) : fallback;
		} catch ( e ) {
			return fallback;
		}
	};

	const write = ( s, key, value ) => {
		try {
			if ( s ) {
				s.setItem( key, JSON.stringify( value ) );
			}
		} catch ( e ) {}
	};

	const cookie = ( name ) => {
		const m = doc.cookie.match( new RegExp( '(?:^|; )' + name.replace( /[.*+?^${}()|[\]\\-]/g, '\\$&' ) + '=([^;]*)' ) );
		return m ? decodeURIComponent( m[ 1 ] ) : null;
	};

	const scripts = {};
	let networkScriptFailed = false;

	function loadScript( src, attrs = {} ) {
		if ( ! scripts[ src ] ) {
			scripts[ src ] = new Promise( ( resolve, reject ) => {
				const s = doc.createElement( 'script' );
				s.async = true;
				s.src = src;
				Object.keys( attrs ).forEach( ( k ) => s.setAttribute( k, attrs[ k ] ) );
				s.onload = resolve;
				s.onerror = () => {
					networkScriptFailed = true;
					onBlocked();
					reject( new Error( src ) );
				};
				doc.head.appendChild( s );
			} );
		}

		return scripts[ src ];
	}

	const isHidden = ( el ) => el.getClientRects().length === 0;

	const adOf = ( el ) => el.closest( '.aegis-ad[data-aegis-ad]' );

	/* ------------------------------------------------------------------ *
	 * Tracking
	 * ------------------------------------------------------------------ */

	const queue = [];
	let flushTimer = null;

	function flush() {
		flushTimer = null;

		if ( ! queue.length || ! cfg.trackUrl ) {
			return;
		}

		const body = JSON.stringify( { e: queue.splice( 0, queue.length ), d: device() } );

		if ( navigator.sendBeacon && navigator.sendBeacon( cfg.trackUrl, new Blob( [ body ], { type: 'application/json' } ) ) ) {
			return;
		}

		window.fetch( cfg.trackUrl, { method: 'POST', body, keepalive: true, headers: { 'Content-Type': 'application/json' } } ).catch( () => {} );
	}

	function track( type, el ) {
		const ad = el ? Number( el.dataset.aegisAd || 0 ) : 0;
		const placement = el ? el.dataset.placement || 'manual' : '_adblock';

		if ( cfg.ga4 && typeof window.gtag === 'function' && ( type === 'i' || type === 'c' ) ) {
			// Own names: GA4 reserves ad_click, and allows ad_impression from apps only.
			window.gtag( 'event', type === 'c' ? 'aegis_ad_click' : 'aegis_ad_impression', { ad_id: String( ad ), ad_placement: placement, ad_platform: 'aegis_ads' } );
		}

		if ( ! cfg.track ) {
			return;
		}

		queue.push( [ type, ad, placement ] );

		if ( queue.length >= 40 ) {
			flush();
		} else if ( ! flushTimer ) {
			flushTimer = window.setTimeout( flush, 4000 );
		}
	}

	doc.addEventListener( 'visibilitychange', () => doc.visibilityState === 'hidden' && flush() );
	window.addEventListener( 'pagehide', flush );

	// Clicks on links inside your own ads (network clicks happen inside their iframes).
	function onOwnAdClick( e ) {
		const link = e.target.closest && e.target.closest( 'a[href]' );
		const ad = link && adOf( link );

		if ( ! ad || ad.dataset.network ) {
			return;
		}

		if ( cfg.clickFraud && fraudBlocked( 'ad:' + ad.dataset.aegisAd, ad ) ) {
			e.preventDefault();
			e.stopPropagation();
			return;
		}

		track( 'c', ad );
		noteClick( ad );
		flush();
		fraudNote( 'ad:' + ad.dataset.aegisAd, ad );
	}

	doc.addEventListener( 'click', onOwnAdClick, true );
	doc.addEventListener( 'auxclick', onOwnAdClick, true );

	/* ------------------------------------------------------------------ *
	 * Consent
	 * ------------------------------------------------------------------ */

	const consent = ( function () {
		const mode = ( cfg.consent && cfg.consent.mode ) || 'off';
		const source = ( cfg.consent && cfg.consent.cmp ) || 'auto';
		const listeners = [];
		let state = null; // { allowed, personalized }
		let gcmLayer = null;
		let gcmSeen = false;
		const gcmValues = {};

		// Global Privacy Control: the visitor's browser says do not sell or share. Ads may still run, but not personalized.
		const gpc = () => navigator.globalPrivacyControl === true;

		function set( allowed, personalized ) {
			const next = { allowed: !! allowed, personalized: !! allowed && !! personalized && ! gpc() };
			const changed = ! state || state.allowed !== next.allowed || state.personalized !== next.personalized;
			state = next;

			if ( changed ) {
				listeners.forEach( ( fn ) => fn( state ) );
			}
		}

		function tcf() {
			if ( typeof window.__tcfapi !== 'function' ) {
				return false;
			}

			window.__tcfapi( 'addEventListener', 2, ( data, ok ) => {
				if ( ! ok || ! data || ( data.eventStatus !== 'tcloaded' && data.eventStatus !== 'useractioncomplete' ) ) {
					return;
				}

				if ( ! data.gdprApplies ) {
					set( true, true );
					return;
				}

				const p = ( data.purpose && data.purpose.consents ) || {};
				set( !! p[ 1 ], !! ( p[ 1 ] && p[ 3 ] && p[ 4 ] ) );
			} );

			return true;
		}

		function gcm() {
			const dl = window.dataLayer;

			if ( ! Array.isArray( dl ) ) {
				return false;
			}

			const consentOf = ( entry ) => entry && entry[ 0 ] === 'consent' && entry[ 2 ] && typeof entry[ 2 ] === 'object' ? entry[ 2 ] : null;
			// Hook each dataLayer once: detection runs repeatedly.
			if ( dl === gcmLayer ) {
				return gcmSeen;
			}

			gcmLayer = dl;
			const apply = ( entry ) => {
				const values = consentOf( entry );

				if ( values ) {
					gcmSeen = true;
					Object.assign( gcmValues, values );
					set( gcmValues.ad_storage === 'granted', gcmValues.ad_personalization !== 'denied' && gcmValues.ad_user_data !== 'denied' );
				}
			};

			Array.prototype.forEach.call( dl, apply );

			const push = dl.push.bind( dl );
			dl.push = function () {
				Array.prototype.forEach.call( arguments, apply );
				return push.apply( null, arguments );
			};

			return gcmSeen;
		}

		function cookiebot() {
			if ( ! window.Cookiebot ) {
				return false;
			}

			const update = () => window.Cookiebot.hasResponse && set( window.Cookiebot.consent.marketing, window.Cookiebot.consent.marketing );
			window.addEventListener( 'CookiebotOnAccept', update );
			window.addEventListener( 'CookiebotOnDecline', update );
			update();
			return true;
		}

		function complianz() {
			if ( ! window.complianz && cookie( 'cmplz_banner-status' ) === null && cookie( 'cmplz_marketing' ) === null ) {
				return false;
			}

			const update = () => {
				// In opt-out regions Complianz allows marketing before any cookie exists, so ask it.
				const allowed = typeof window.cmplz_has_consent === 'function' && window.complianz && window.complianz.consenttype
					? !! window.cmplz_has_consent( 'marketing' )
					: cookie( 'cmplz_marketing' ) === 'allow';

				// No cookie and no permission means no choice yet: leave the starting state.
				if ( allowed || cookie( 'cmplz_marketing' ) !== null ) {
					set( allowed, allowed );
				}
			};
			doc.addEventListener( 'cmplz_status_change', () => window.setTimeout( update, 0 ) );
			doc.addEventListener( 'cmplz_fire_categories', () => window.setTimeout( update, 0 ) );
			update();
			return true;
		}

		function cookieyes() {
			if ( typeof window.getCkyConsent !== 'function' && cookie( 'cookieyes-consent' ) === null ) {
				return false;
			}

			const update = () => {
				const v = cookie( 'cookieyes-consent' ) || '';
				if ( /consent:yes/.test( v ) || /consent:no/.test( v ) ) {
					const ok = /advertisement:yes/.test( v );
					set( ok, ok );
				}
			};
			doc.addEventListener( 'cookieyes_consent_update', () => window.setTimeout( update, 0 ) );
			update();
			return true;
		}

		// WP Consent API: the shared WordPress standard that many banners publish to. Marketing is the category for ads.
		function wpconsent() {
			if ( typeof window.wp_has_consent !== 'function' ) {
				return false;
			}

			const update = () => {
				// Until the banner has set a consent type there is no answer, and an empty answer is not a refusal.
				if ( ! window.wp_consent_type ) {
					return;
				}

				const ok = !! window.wp_has_consent( 'marketing' );
				set( ok, ok );
			};

			// The consent type is set after load, and each change fires this event. Both can happen after this script.
			doc.addEventListener( 'wp_consent_type_defined', update );
			doc.addEventListener( 'wp_listen_for_consent_change', update );
			update();
			return true;
		}

		// Real Cookie Banner exposes consent through TCF and Google Consent Mode.
		const detectors = { tcf, gcm, wpconsent, cookiebot, complianz, cookieyes, rcb: () => tcf() || gcm() };

		function start() {
			if ( mode === 'off' ) {
				set( true, true );
				return;
			}

			// Non-personalized ads may load before any choice is made.
			if ( mode === 'npa' ) {
				set( true, false );
			}

			const order = source === 'auto' ? [ 'tcf', 'wpconsent', 'cookiebot', 'complianz', 'cookieyes', 'gcm' ] : [ source ];
			let tries = 0;

			const attempt = () => {
				if ( order.some( ( name ) => detectors[ name ] && detectors[ name ]() ) ) {
					return;
				}

				// Consent tools often load after this script, some only on first interaction.
				// Keep looking, less often after a few seconds. Without a signal nothing changes:
				// "wait" loads no network ads and "npa" stays non-personalized.
				window.setTimeout( attempt, ++tries < 20 ? 150 : 1000 );
			};

			attempt();
		}

		return {
			start,
			ready() {
				return new Promise( ( resolve ) => {
					if ( state && state.allowed ) {
						resolve( state );
						return;
					}

					listeners.push( function wait( s ) {
						if ( s.allowed ) {
							listeners.splice( listeners.indexOf( wait ), 1 );
							resolve( s );
						}
					} );
				} );
			},
			onChange( fn ) {
				listeners.push( fn );
			},
			get personalized() {
				return !! ( state && state.personalized );
			},
		};
	} )();

	/* ------------------------------------------------------------------ *
	 * Pro rules in the browser: end dates and frequency caps
	 * ------------------------------------------------------------------ */

	function eligible( el ) {
		if ( ! el || ! el.dataset ) {
			return true;
		}

		if ( el.dataset.end && Date.now() > Number( el.dataset.end ) ) {
			return false;
		}

		const id = el.dataset.aegisAd;
		const perSession = Number( el.dataset.capSession || 0 );
		const perDay = Number( el.dataset.capDay || 0 );

		if ( perSession && read( session, 'aad_cs_' + id, 0 ) >= perSession ) {
			return false;
		}

		if ( perDay ) {
			const day = read( local, 'aad_cd_' + id, {} );
			if ( day.d === today() && day.n >= perDay ) {
				return false;
			}
		}

		if ( el.dataset.lang ) {
			const tongues = ( navigator.languages || [ navigator.language ] ).map( ( tag ) => String( tag ).toLowerCase() );
			const codes = el.dataset.lang.split( ',' ).map( ( code ) => code.trim().toLowerCase().replace( /_/g, '-' ) ).filter( Boolean );
			// A code matches its whole tag or a regional form of it: "ca" is not "en-ca".
			const match = codes.some( ( code ) => tongues.some( ( tag ) => tag === code || tag.startsWith( code + '-' ) ) );
			if ( ( el.dataset.langMode === 'exclude' ) === match ) {
				return false;
			}
		}

		if ( el.dataset.ua ) {
			const match = navigator.userAgent.toLowerCase().includes( el.dataset.ua.toLowerCase() );
			if ( ( el.dataset.uaMode === 'exclude' ) === match ) {
				return false;
			}
		}

		if ( el.dataset.visitor === 'new' && ! audience.fresh ) {
			return false;
		}

		if ( el.dataset.visitor === 'returning' && audience.fresh ) {
			return false;
		}

		if ( el.dataset.pvMin && audience.views < Number( el.dataset.pvMin ) ) {
			return false;
		}

		if ( el.dataset.pvMax && audience.views > Number( el.dataset.pvMax ) ) {
			return false;
		}

		if ( el.dataset.seen && read( local, 'aad_seen_' + id, 0 ) >= Number( el.dataset.seen ) ) {
			return false;
		}

		if ( el.dataset.clicked && read( local, 'aad_clk_' + id, 0 ) >= Number( el.dataset.clicked ) ) {
			return false;
		}

		return true;
	}

	const audience = { views: 0, fresh: false };

	function beginAudience() {
		audience.fresh = read( local, 'aad_ret', '' ) !== '1';
		audience.views = Number( read( local, 'aad_pv', 0 ) ) + 1;
		write( local, 'aad_pv', audience.views );
		write( local, 'aad_ret', '1' );
	}

	function noteClick( ad ) {
		if ( ad && ad.dataset.clicked ) {
			write( local, 'aad_clk_' + ad.dataset.aegisAd, Number( read( local, 'aad_clk_' + ad.dataset.aegisAd, 0 ) ) + 1 );
		}
	}

	function countCap( el ) {
		const id = el.dataset.aegisAd;

		if ( el.dataset.capSession ) {
			write( session, 'aad_cs_' + id, read( session, 'aad_cs_' + id, 0 ) + 1 );
		}

		if ( el.dataset.capDay ) {
			const day = read( local, 'aad_cd_' + id, {} );
			write( local, 'aad_cd_' + id, { d: today(), n: day.d === today() ? day.n + 1 : 1 } );
		}

		if ( el.dataset.seen ) {
			write( local, 'aad_seen_' + id, Number( read( local, 'aad_seen_' + id, 0 ) ) + 1 );
		}
	}

	/* ------------------------------------------------------------------ *
	 * Groups: pick one variant (weighted, ordered, or a sticky A/B variant)
	 * ------------------------------------------------------------------ */

	const onceShown = new Set();
	const campaignShown = new Map();

	function onceBlocks( ad ) {
		const taken = campaignShown.get( ad.dataset.campaign );

		return ( ad.dataset.once === '1' && onceShown.has( ad.dataset.aegisAd ) ) || ( taken !== undefined && taken !== ad.dataset.aegisAd );
	}

	function rememberOnce( ad ) {
		if ( ad.dataset.once === '1' ) {
			onceShown.add( ad.dataset.aegisAd );
		}

		if ( ad.dataset.campaign && ! campaignShown.has( ad.dataset.campaign ) ) {
			campaignShown.set( ad.dataset.campaign, ad.dataset.aegisAd );
		}
	}

	/**
	 * The ad to show, or null. Follows the fallback when this one is expired,
	 * over its cap, or already used its one spot on the page.
	 */
	function choose( ad, seen ) {
		if ( ! ad || ad.nodeType !== 1 || ! ad.dataset.aegisAd || seen.has( ad.dataset.aegisAd ) ) {
			return null;
		}

		seen.add( ad.dataset.aegisAd );

		if ( eligible( ad ) && ! onceBlocks( ad ) ) {
			return ad;
		}

		const tpl = ad.querySelector( ':scope > template.aegis-ad__fallback' );
		const next = tpl && tpl.content ? tpl.content.firstElementChild : null;

		return choose( next, seen );
	}

	function resolveGroup( group ) {
		const options = Array.from( group.querySelectorAll( ':scope > template' ) )
			.map( ( template ) => ( { template, ad: choose( template.content.firstElementChild, new Set() ) } ) )
			.filter( ( option ) => option.ad );

		if ( ! options.length ) {
			group.remove();
			return;
		}

		const key = 'aad_g_' + group.dataset.group;
		let pick;

		if ( group.dataset.mode === 'ordered' ) {
			const n = read( local, key, 0 );
			pick = options[ n % options.length ];
			write( local, key, n + 1 );
		} else if ( group.dataset.mode === 'ab' ) {
			// Keep each visitor on one variant so the test compares people, not page views.
			const kept = read( local, key, -1 );
			const index = kept >= 0 && kept < options.length ? kept : Math.floor( Math.random() * options.length );
			write( local, key, index );
			pick = options[ index ];
		} else {
			const total = options.reduce( ( sum, option ) => sum + Number( option.template.dataset.weight || 1 ), 0 );
			let roll = Math.random() * total;
			pick = options.find( ( option ) => ( roll -= Number( option.template.dataset.weight || 1 ) ) < 0 ) || options[ 0 ];
		}

		const node = pick.ad.cloneNode( true );
		group.replaceWith( node );
		activate( node );
	}

	/**
	 * A network had nothing for this slot: show the ad's fallback in its place.
	 * Returns false when there is none to show, so the caller can collapse the slot.
	 */
	function swapFallback( wrapper ) {
		const tpl = wrapper.querySelector( ':scope > template.aegis-ad__fallback' );
		const next = tpl && tpl.content ? tpl.content.firstElementChild : null;
		const chosen = choose( next, new Set( [ wrapper.dataset.aegisAd ] ) );

		if ( ! chosen ) {
			return false;
		}

		const node = chosen.cloneNode( true );
		wrapper.replaceWith( node );
		activate( node );
		return true;
	}

	/* ------------------------------------------------------------------ *
	 * Networks
	 * ------------------------------------------------------------------ */

	const gamSlots = new Map(); // element id → { slot, el, refreshes, seconds, viewed, excluded, inView }
	let gamReady = null;

	function gam() {
		if ( gamReady ) {
			return gamReady;
		}

		window.googletag = window.googletag || { cmd: [] };
		loadScript( 'https://securepubads.g.doubleclick.net/tag/js/gpt.js' ).catch( () => {} );

		gamReady = new Promise( ( resolve ) => {
			window.googletag.cmd.push( () => {
				const pubads = window.googletag.pubads();

				if ( cfg.single ) {
					pubads.enableSingleRequest();
				}

				if ( cfg.collapse ) {
					pubads.collapseEmptyDivs();
				}

				if ( cfg.lazy && cfg.lazy.enabled ) {
					pubads.enableLazyLoad( { fetchMarginPercent: cfg.lazy.fetch, renderMarginPercent: cfg.lazy.render, mobileScaling: cfg.lazy.mobile } );
				}

				if ( bidding() ) {
					pubads.disableInitialLoad();
				}

				pubads.setPrivacySettings( { nonPersonalizedAds: ! consent.personalized } );
				consent.onChange( ( s ) => pubads.setPrivacySettings( { nonPersonalizedAds: ! s.personalized } ) );

				pubads.addEventListener( 'slotRenderEnded', ( event ) => {
					const info = gamSlots.get( event.slot.getSlotElementId() );

					if ( ! info ) {
						return;
					}

					const wrapper = adOf( info.el );

					if ( event.isEmpty ) {
						if ( wrapper && ! info.refreshes ) {
							if ( swapFallback( wrapper ) ) {
								gamSlots.delete( event.slot.getSlotElementId() );
								window.googletag.destroySlots( [ event.slot ] );
							} else if ( cfg.collapse ) {
								wrapper.hidden = true;
							}
						}
						return;
					}

					if ( wrapper ) {
						wrapper.hidden = false;
						track( 'i', wrapper );
						countCap( wrapper );
					}

					const r = cfg.refresh;
					const size = Array.isArray( event.size ) ? event.size.join( 'x' ) : 'fluid';

					// Backfill (AdSense, AdX) has no line item and must never be refreshed.
					info.excluded =
						! r ||
						! event.lineItemId ||
						r.advertisers.includes( Number( event.advertiserId ) ) ||
						r.lineItems.includes( Number( event.lineItemId ) ) ||
						r.sizes.includes( size );
					info.viewed = false;
					info.seconds = 0;
				} );

				pubads.addEventListener( 'impressionViewable', ( event ) => {
					const info = gamSlots.get( event.slot.getSlotElementId() );

					if ( info ) {
						info.viewed = true;
						const wrapper = adOf( info.el );
						if ( wrapper ) {
							track( 'v', wrapper );
						}
					}
				} );

				window.googletag.enableServices();
				resolve();
			} );
		} );

		return gamReady;
	}

	/** Sizes that fit the slot's container, keeping "fluid". */
	function fittingSizes( el, list ) {
		// The empty slot and its centered parent have no width yet; the ad wrapper spans the column.
		const box = adOf( el ) ? adOf( el ).parentElement : el.parentElement;
		const width = ( box && box.clientWidth ) || window.innerWidth;
		const sizes = list
			.split( ',' )
			.map( ( s ) => s.trim() )
			.filter( Boolean )
			.map( ( s ) => ( s === 'fluid' ? 'fluid' : s.split( 'x' ).map( Number ) ) );
		const fit = sizes.filter( ( s ) => s === 'fluid' || s[ 0 ] <= width );

		if ( fit.length ) {
			return fit;
		}

		// Nothing fits: offer the narrowest so the slot can still fill.
		const fixed = sizes.filter( ( s ) => s !== 'fluid' ).sort( ( a, b ) => a[ 0 ] - b[ 0 ] );
		return fixed.length ? [ fixed[ 0 ] ] : [ 'fluid' ];
	}

	function bidding() {
		return !! ( nets.prebid || nets.aps );
	}

	/** Header bidding (Aegis Pro): Prebid.js and Amazon APS bid, then GAM requests the slot. */
	function bid( slots ) {
		const work = [];
		const timeout = Math.max( Number( ( nets.prebid && nets.prebid.timeout ) || 0 ), Number( ( nets.aps && nets.aps.timeout ) || 0 ), 500 );

		if ( nets.prebid && nets.prebid.script_url ) {
			work.push(
				new Promise( ( resolve ) => {
					window.pbjs = window.pbjs || { que: [] };
					loadScript( nets.prebid.script_url ).catch( resolve );
					window.pbjs.que.push( () => {
						const pbjs = window.pbjs;

						if ( ! pbjs.__aegisConfigured ) {
							const config = { priceGranularity: nets.prebid.granularity || 'medium' };

							if ( cfg.consent && cfg.consent.mode !== 'off' ) {
								config.consentManagement = { gdpr: { cmpApi: 'iab', timeout: 8000, defaultGdprScope: true }, usp: { cmpApi: 'iab', timeout: 100 } };
							}

							pbjs.setConfig( config );
							pbjs.__aegisConfigured = true;
						}

						const units = slots
							.map( ( info ) => {
								const code = info.el.dataset.unit.split( '/' ).pop();
								const bids = nets.prebid.bidders[ code ] || nets.prebid.bidders[ '*' ] || [];
								const banner = info.sizes.filter( ( s ) => s !== 'fluid' );
								return bids.length && banner.length ? { code: info.el.id, mediaTypes: { banner: { sizes: banner } }, bids } : null;
							} )
							.filter( Boolean );

						if ( ! units.length ) {
							resolve();
							return;
						}

						pbjs.removeAdUnit( units.map( ( u ) => u.code ) );
						pbjs.addAdUnits( units );
						pbjs.requestBids( {
							adUnitCodes: units.map( ( u ) => u.code ),
							timeout: Number( nets.prebid.timeout || 1000 ),
							bidsBackHandler: () => {
								window.googletag.cmd.push( () => pbjs.setTargetingForGPTAsync( units.map( ( u ) => u.code ) ) );
								resolve();
							},
						} );
					} );
				} )
			);
		}

		if ( nets.aps && nets.aps.pub_id ) {
			work.push(
				new Promise( ( resolve ) => {
					if ( ! window.apstag ) {
						const q = ( c, r ) => window.apstag._Q.push( [ c, r ] );
						window.apstag = { init() { q( 'i', arguments ); }, fetchBids() { q( 'f', arguments ); }, setDisplayBids() {}, targetingKeys() { return []; }, _Q: [] };
						loadScript( 'https://c.amazon-adsystem.com/aax2/apstag.js' ).catch( resolve );
						window.apstag.init( { pubID: nets.aps.pub_id, adServer: 'googletag' } );
					}

					window.apstag.fetchBids(
						{
							slots: slots.map( ( info ) => ( { slotID: info.el.id, slotName: info.el.dataset.unit, sizes: info.sizes.filter( ( s ) => s !== 'fluid' ) } ) ),
							timeout: Number( nets.aps.timeout || 1000 ),
						},
						() => window.googletag.cmd.push( () => {
							window.apstag.setDisplayBids();
							resolve();
						} )
					);
				} )
			);
		}

		// Never wait longer than the timeout plus a margin, even if a bidder hangs.
		return Promise.race( [ Promise.all( work ), new Promise( ( r ) => window.setTimeout( r, timeout + 300 ) ) ] );
	}

	function fillGam( el ) {
		return gam().then( () => {
			window.googletag.cmd.push( () => {
				const sizes = fittingSizes( el, el.dataset.sizes || '' );
				const slot = window.googletag.defineSlot( el.dataset.unit, sizes, el.id );

				if ( ! slot ) {
					return;
				}

				slot.addService( window.googletag.pubads() );

				if ( cfg.refresh ) {
					slot.setTargeting( 'refresh', '0' );
				}

				const box = el.closest( '.aegis-ad' );
				const keys = ( ( el.dataset.keys || '' ) + '|' + ( ( box && box.dataset.gamKeys ) || '' ) ).split( '|' );
				keys.forEach( ( pair ) => {
					const at = pair.indexOf( '=' );
					if ( at > 0 ) {
						slot.setTargeting( pair.slice( 0, at ), pair.slice( at + 1 ) );
					}
				} );

				const info = { slot, el, sizes, refreshes: 0, seconds: 0, viewed: false, excluded: true, inView: false };
				gamSlots.set( el.id, info );
				window.googletag.display( el.id );

				if ( bidding() ) {
					bid( [ info ] ).then( () => window.googletag.cmd.push( () => window.googletag.pubads().refresh( [ slot ] ) ) );
				}

				if ( cfg.refresh ) {
					watchRefresh( info );
				}
			} );
		} );
	}

	/* Ad Refresh Control (Aegis Pro). */

	let refreshTimer = null;
	const refreshObserver =
		cfg.refresh && 'IntersectionObserver' in window
			? new IntersectionObserver(
					( entries ) =>
						entries.forEach( ( entry ) => {
							const info = gamSlots.get( entry.target.id );
							if ( info ) {
								info.inView = entry.intersectionRatio >= cfg.refresh.threshold / 100;
							}
						} ),
					{ threshold: [ 0, cfg.refresh.threshold / 100 ] }
			  )
			: null;

	function watchRefresh( info ) {
		const r = cfg.refresh;
		const code = info.el.dataset.unit.split( '/' ).pop();

		if ( ! refreshObserver || r.slots.includes( info.el.id ) || r.slots.includes( code ) || r.slots.includes( info.el.dataset.unit ) ) {
			return;
		}

		refreshObserver.observe( info.el );

		if ( refreshTimer ) {
			return;
		}

		refreshTimer = window.setInterval( () => {
			if ( doc.visibilityState !== 'visible' ) {
				return;
			}

			gamSlots.forEach( ( slot ) => {
				if ( slot.excluded || ! slot.viewed || ! slot.inView || slot.refreshes >= r.max ) {
					return;
				}

				if ( ++slot.seconds < r.interval ) {
					return;
				}

				slot.seconds = 0;
				slot.viewed = false;
				slot.refreshes++;

				const go = () =>
					window.googletag.cmd.push( () => {
						slot.slot.setTargeting( 'refresh', String( slot.refreshes ) );
						window.googletag.pubads().refresh( [ slot.slot ] );
					} );

				if ( bidding() ) {
					bid( [ slot ] ).then( go );
				} else {
					go();
				}
			} );
		}, 1000 );
	}

	function fillAdsense( el ) {
		const client = el.dataset.adClient;

		if ( ! consent.personalized ) {
			( window.adsbygoogle = window.adsbygoogle || [] ).requestNonPersonalizedAds = 1;
		}

		loadScript( 'https://pagead2.googlesyndication.com/pagead/js/adsbygoogle.js?client=' + encodeURIComponent( client ), { crossorigin: 'anonymous' } ).catch( () => {} );

		// AdSense marks the unit filled or unfilled; count only filled units.
		new MutationObserver( ( list, observer ) => {
			const status = el.getAttribute( 'data-ad-status' );
			const wrapper = adOf( el );

			if ( ! status || ! wrapper ) {
				return;
			}

			observer.disconnect();

			if ( status === 'unfilled' ) {
				if ( ! swapFallback( wrapper ) && cfg.collapse ) {
					wrapper.hidden = true;
				}
				return;
			}

			observeImpression( wrapper );
		} ).observe( el, { attributes: true, attributeFilter: [ 'data-ad-status' ] } );

		try {
			( window.adsbygoogle = window.adsbygoogle || [] ).push( {} );
		} catch ( e ) {}
	}

	function fillMedianet( el ) {
		window._mNHandle = window._mNHandle || {};
		window._mNHandle.queue = window._mNHandle.queue || [];
		window.medianet_versionId = window.medianet_versionId || '3121199';
		loadScript( 'https://contextual.media.net/dmedianet.js?cid=' + encodeURIComponent( nets.medianet.customer_id ) ).catch( () => {} );
		window._mNHandle.queue.push( () => window._mNDetails.loadTag( el.dataset.crid, el.dataset.size, el.id ) );
		observeImpression( adOf( el ) );
	}

	let ezoicStarted = false;

	function fillEzoic( el ) {
		window.ezstandalone = window.ezstandalone || {};
		window.ezstandalone.cmd = window.ezstandalone.cmd || [];

		if ( ! ezoicStarted ) {
			ezoicStarted = true;
			loadScript( 'https://www.ezojs.com/ezoic/sa.min.js' ).catch( () => {} );
		}

		window.ezstandalone.cmd.push( () => window.ezstandalone.showAds( Number( el.dataset.placeholder ) ) );
		observeImpression( adOf( el ) );
	}

	let broadstreetStarted = false;

	function fillBroadstreet( el ) {
		const zone = doc.createElement( 'broadstreet-zone' );
		zone.setAttribute( 'zone-id', el.dataset.zone );
		el.appendChild( zone );

		if ( ! broadstreetStarted ) {
			broadstreetStarted = true;
			loadScript( 'https://cdn.broadstreetads.com/init-2.min.js' )
				.then( () => window.broadstreet && window.broadstreet.watch( { networkId: Number( nets.broadstreet.network_id ) } ) )
				.catch( () => {} );
		}

		observeImpression( adOf( el ) );
	}

	const fillers = { gam: fillGam, adsense: fillAdsense, medianet: fillMedianet, ezoic: fillEzoic, broadstreet: fillBroadstreet };

	/* ------------------------------------------------------------------ *
	 * Impressions and lazy loading
	 * ------------------------------------------------------------------ */

	const viewTimers = new WeakMap();
	const seen = new WeakSet();

	const impressionObserver =
		'IntersectionObserver' in window
			? new IntersectionObserver(
					( entries ) =>
						entries.forEach( ( entry ) => {
							const el = entry.target;

							if ( entry.isIntersecting && ! seen.has( el ) ) {
								seen.add( el );
								track( 'i', el );
								countCap( el );
							}

							// Viewable: half the ad on screen for one second.
							if ( entry.intersectionRatio >= 0.5 && ! viewTimers.has( el ) ) {
								viewTimers.set(
									el,
									window.setTimeout( () => {
										track( 'v', el );
										impressionObserver.unobserve( el );
									}, 1000 )
								);
							} else if ( entry.intersectionRatio < 0.5 && viewTimers.has( el ) ) {
								window.clearTimeout( viewTimers.get( el ) );
								viewTimers.delete( el );
							}
						} ),
					{ threshold: [ 0, 0.5 ] }
			  )
			: null;

	function observeImpression( el ) {
		if ( el && impressionObserver && ! el.dataset.aadObserved ) {
			el.dataset.aadObserved = '1';
			impressionObserver.observe( el );
		}
	}

	const margin = () => {
		const lazy = cfg.lazy || {};
		const scale = device() === 'mobile' ? Number( lazy.mobile || 1 ) : 1;
		return Math.round( ( window.innerHeight * Number( lazy.fetch || 0 ) * scale ) / 100 ) + 'px';
	};

	const loadObserver =
		cfg.lazy && cfg.lazy.enabled && 'IntersectionObserver' in window
			? new IntersectionObserver(
					( entries ) =>
						entries.forEach( ( entry ) => {
							if ( entry.isIntersecting ) {
								loadObserver.unobserve( entry.target );
								fill( entry.target );
							}
						} ),
					{ rootMargin: margin() + ' 0px' }
			  )
			: null;

	function fill( slot ) {
		if ( slot.dataset.aadFilled ) {
			return;
		}

		slot.dataset.aadFilled = '1';
		consent.ready().then( () => {
			const filler = fillers[ slot.dataset.network ];
			if ( filler ) {
				filler( slot );
			}
		} );
	}

	/** Start one ad wrapper: enforce caps, then fill network slots or count own ads. */
	function activate( ad ) {
		if ( ad.dataset.aadActive || ad.closest( 'template' ) ) {
			return;
		}

		// Hidden by device targeting or inside a closed overlay: start when shown.
		if ( isHidden( ad ) ) {
			return;
		}

		const chosen = choose( ad, new Set() );

		if ( ! chosen ) {
			ad.remove();
			return;
		}

		if ( chosen !== ad ) {
			const node = chosen.cloneNode( true );
			ad.replaceWith( node );
			activate( node );
			return;
		}

		ad.dataset.aadActive = '1';
		rememberOnce( ad );

		const slot = ad.querySelector( '.aegis-ad__slot[data-network]' );

		if ( ! slot ) {
			observeImpression( ad );
			return;
		}

		ad.dataset.network = slot.dataset.network;

		if ( loadObserver ) {
			loadObserver.observe( slot );
		} else {
			fill( slot );
		}
	}

	function scan( root = doc ) {
		root.querySelectorAll( '.aegis-ad-group, .aegis-ad[data-aegis-ad]' ).forEach( ( node ) => {
			if ( node.classList.contains( 'aegis-ad-group' ) ) {
				resolveGroup( node );
			} else if ( ! node.closest( 'template' ) ) {
				activate( node );
			}
		} );
	}

	/* ------------------------------------------------------------------ *
	 * Overlays: sticky footer, popup, slide-in
	 * ------------------------------------------------------------------ */

	function frequencyAllows( overlay ) {
		const key = 'aad_o_' + overlay.dataset.id;

		switch ( overlay.dataset.frequency ) {
			case 'session':
				return ! read( session, key, false );
			case 'day':
				return read( local, key, '' ) !== today();
		}

		return true;
	}

	function remember( overlay ) {
		const key = 'aad_o_' + overlay.dataset.id;

		if ( overlay.dataset.frequency === 'session' ) {
			write( session, key, true );
		} else if ( overlay.dataset.frequency === 'day' ) {
			write( local, key, today() );
		}
	}

	function openOverlay( overlay ) {
		if ( ! overlay.hidden ) {
			return;
		}

		const previous = doc.activeElement;
		overlay.hidden = false;
		scan( overlay );

		const locked = [];

		const close = () => {
			overlay.hidden = true;
			locked.splice( 0 ).forEach( ( node ) => node.removeAttribute( 'inert' ) );
			remember( overlay );
			doc.removeEventListener( 'keydown', onKey );

			if ( overlay.dataset.overlay === 'sticky' ) {
				doc.body.classList.remove( 'has-aegis-sticky-ad' );
				doc.documentElement.style.scrollPaddingBottom = '';
			}

			if ( overlay.dataset.overlay === 'skin' ) {
				doc.body.classList.remove( 'aegis-has-skin' );
			}

			if ( overlay.dataset.overlay === 'popup' && previous && previous.focus ) {
				previous.focus();
			}
		};

		const onKey = ( e ) => e.key === 'Escape' && overlay.dataset.overlay === 'popup' && close();

		overlay.querySelector( '.aegis-overlay__close' ).addEventListener( 'click', close );
		doc.addEventListener( 'keydown', onKey );

		if ( overlay.dataset.overlay === 'popup' ) {
			// A modal dialog: nothing behind it takes focus or is read out until it closes.
			overlay.removeAttribute( 'inert' );

			for ( let node = overlay; node.parentElement && node !== doc.body; node = node.parentElement ) {
				Array.from( node.parentElement.children ).forEach( ( sibling ) => {
					if ( sibling !== node && ! sibling.hasAttribute( 'inert' ) ) {
						sibling.setAttribute( 'inert', '' );
						locked.push( sibling );
					}
				} );
			}

			overlay.addEventListener( 'click', ( e ) => e.target === overlay && close() );
			overlay.querySelector( '.aegis-overlay__close' ).focus();
		}

		if ( overlay.dataset.overlay === 'sticky' ) {
			doc.body.classList.add( 'has-aegis-sticky-ad' );
			// The scroll padding keeps a focused control from ending up behind the bar.
			const size = () => {
				if ( overlay.hidden ) {
					return;
				}

				doc.body.style.setProperty( '--aegis-sticky-height', overlay.offsetHeight + 'px' );
				doc.documentElement.style.scrollPaddingBottom = overlay.offsetHeight + 'px';
			};
			size();
			if ( 'ResizeObserver' in window ) {
				new ResizeObserver( size ).observe( overlay );
			}
		}

		if ( overlay.dataset.overlay === 'sticky' || overlay.dataset.overlay === 'slidein' ) {
			stepAside( overlay );
		}

		if ( overlay.dataset.overlay === 'skin' ) {
			doc.body.classList.add( 'aegis-has-skin' );
		}
	}

	/**
	 * A fixed box must not fully hide the control the keyboard is on (WCAG 2.4.11). Scrolling cannot always
	 * free it, so the box turns see-through until focus moves. It stays focusable, unlike a hidden element.
	 */
	function stepAside( box ) {
		const check = () => {
			const target = doc.activeElement;
			let covered = false;

			if ( target && target !== doc.body && ! box.contains( target ) && target.matches( ':focus-visible' ) ) {
				const over = box.getBoundingClientRect();
				const under = target.getBoundingClientRect();
				covered = under.top >= over.top && under.bottom <= over.bottom && under.left >= over.left && under.right <= over.right;
			}

			box.style.opacity = covered ? '0' : '';
			box.style.pointerEvents = covered ? 'none' : '';
		};

		// The next frame, and again on scroll: the browser may still be scrolling the control into view.
		doc.addEventListener( 'focusin', () => window.requestAnimationFrame( check ) );
		window.addEventListener( 'scroll', check, { passive: true } );
	}

	function overlays() {
		doc.querySelectorAll( '.aegis-overlay[data-id]' ).forEach( ( overlay ) => {
			if ( ! frequencyAllows( overlay ) ) {
				overlay.remove();
				return;
			}

			const type = overlay.dataset.overlay;
			const trigger = cfg.pro ? overlay.dataset.trigger : 'delay';

			if ( type === 'sticky' ) {
				openOverlay( overlay );
				return;
			}

			if ( type === 'skin' ) {
				if ( window.innerWidth < 1280 ) {
					overlay.remove();
					return;
				}

				openOverlay( overlay );
				return;
			}

			if ( trigger === 'scroll' ) {
				const target = Number( overlay.dataset.scroll || 50 ) / 100;
				const onScroll = () => {
					const max = doc.documentElement.scrollHeight - window.innerHeight;
					if ( max <= 0 || window.scrollY / max >= target ) {
						window.removeEventListener( 'scroll', onScroll );
						openOverlay( overlay );
					}
				};
				window.addEventListener( 'scroll', onScroll, { passive: true } );
				return;
			}

			if ( trigger === 'exit' && device() === 'desktop' ) {
				const onLeave = ( e ) => {
					if ( ! e.relatedTarget && e.clientY <= 0 ) {
						doc.removeEventListener( 'mouseout', onLeave );
						openOverlay( overlay );
					}
				};
				doc.addEventListener( 'mouseout', onLeave );
				return;
			}

			window.setTimeout( () => openOverlay( overlay ), Number( overlay.dataset.delay || 0 ) * 1000 );
		} );
	}

	/* ------------------------------------------------------------------ *
	 * Ad-block recovery (Aegis Pro)
	 * ------------------------------------------------------------------ */

	let blockedHandled = false;

	function onBlocked() {
		if ( blockedHandled || ! cfg.adblock ) {
			return;
		}

		blockedHandled = true;
		track( 'b', null );

		if ( cfg.adblock.fallback ) {
			doc.querySelectorAll( '.aegis-ad--network' ).forEach( ( ad ) => {
				const holder = doc.createElement( 'div' );
				holder.innerHTML = cfg.adblock.fallback;
				const house = holder.firstElementChild;
				const inner = ad.querySelector( ':scope > .aegis-ad__inner' );
				const creative = house && house.querySelector( ':scope > .aegis-ad__inner' );

				if ( ! inner || ! creative ) {
					return;
				}

				// Only the creative changes: the box keeps its label, alignment, margin and device rules.
				const slot = inner.querySelector( '[data-network]' );
				ad.classList.remove( 'aegis-ad--network', `aegis-ad--${ slot ? slot.dataset.network : ad.dataset.network }` );
				ad.classList.add( ...house.classList );
				inner.replaceWith( creative );
				ad.querySelector( ':scope > template.aegis-ad__fallback' )?.remove();

				// The network ad's size, caps and state do not apply to the replacement.
				Array.from( ad.attributes ).forEach( ( { name } ) => name.startsWith( 'data-' ) && name !== 'data-placement' && ad.removeAttribute( name ) );
				ad.dataset.aegisAd = house.dataset.aegisAd;
				ad.style.removeProperty( '--aegis-ad-min-height' );
				ad.hidden = false;
				activate( ad );
			} );
		}

		const message = cfg.adblock.message;

		if ( message && ! read( session, 'aad_adblock', false ) ) {
			const box = doc.createElement( 'div' );
			box.className = 'aegis-adblock-notice';
			box.setAttribute( 'role', 'dialog' );
			box.setAttribute( 'aria-label', message.title );

			const title = doc.createElement( 'h2' );
			title.textContent = message.title;
			const text = doc.createElement( 'p' );
			text.textContent = message.text;
			box.append( title, text );

			if ( message.dismissible ) {
				const close = doc.createElement( 'button' );
				close.type = 'button';
				close.className = 'aegis-overlay__close';
				close.setAttribute( 'aria-label', ( cfg.i18n && cfg.i18n.close ) || 'Close' );
				close.innerHTML = '<svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" focusable="false"><path d="m13.06 12 6.47-6.47-1.06-1.06L12 10.94 5.53 4.47 4.47 5.53 10.94 12l-6.47 6.47 1.06 1.06L12 13.06l6.47 6.47 1.06-1.06L13.06 12Z" fill="currentColor"/></svg>';
				close.addEventListener( 'click', () => {
					box.remove();
					write( session, 'aad_adblock', true );
				} );
				box.appendChild( close );
			}

			doc.body.appendChild( box );
			stepAside( box );
		}
	}

	function detectAdblock() {
		if ( ! cfg.adblock ) {
			return;
		}

		const bait = doc.createElement( 'div' );
		bait.className = 'adsbox ad-banner ad-placement pub_300x250 text-ad textAd';
		bait.setAttribute( 'aria-hidden', 'true' );
		bait.style.cssText = 'position:absolute;left:-9999px;top:-9999px;width:1px;height:10px;';
		bait.innerHTML = '&nbsp;';
		doc.body.appendChild( bait );

		window.setTimeout( () => {
			const style = window.getComputedStyle( bait );
			const blocked = bait.offsetHeight === 0 || style.display === 'none' || style.visibility === 'hidden' || networkScriptFailed;
			bait.remove();

			if ( blocked ) {
				onBlocked();
			}
		}, 400 );
	}

	/* ------------------------------------------------------------------ *
	 * Click-fraud protection: a visitor may click the same ad only so many
	 * times in a window. Further clicks are covered so they never reach the
	 * link or the network iframe, including AdSense Auto ads.
	 * ------------------------------------------------------------------ */

	const AD_HOST = /googlesyndication|doubleclick|googleadservices|adnxs|amazon-adsystem|media\.net|ezoic|broadstreetads|pubmatic|rubiconproject|openx\.net|criteo|3lift|casalemedia|smartadserver|indexww|taboola|outbrain/;

	function fraudLog() {
		const now = Date.now();
		const span = cfg.clickFraud.hours * 3600000;
		const raw = read( local, 'aad_cf', {} );
		const next = {};

		Object.keys( raw ).forEach( ( key ) => {
			const times = ( Array.isArray( raw[ key ] ) ? raw[ key ] : [] ).filter( ( t ) => now - t < span );

			if ( times.length ) {
				next[ key ] = times.slice( -30 );
			}
		} );

		return next;
	}

	function fraudOver( key ) {
		return ( ( fraudLog()[ key ] ) || [] ).length >= cfg.clickFraud.limit;
	}

	function fraudTarget( node ) {
		if ( ! node || ! node.closest ) {
			return null;
		}

		const ad = node.closest( '.aegis-ad[data-aegis-ad]' );

		if ( ad ) {
			return { key: 'ad:' + ad.dataset.aegisAd, box: ad };
		}

		const ins = node.closest( 'ins.adsbygoogle' );
		const slot = ( ins && ins.getAttribute( 'data-ad-slot' ) ) || slotFromFrame( node );

		if ( slot ) {
			return { key: 'slot:' + slot, box: ins || node.parentElement || node };
		}

		if ( ins ) {
			return { key: 'auto', box: ins };
		}

		if ( node.tagName === 'IFRAME' ) {
			let host = '';

			try {
				host = new URL( node.src, window.location.href ).hostname;
			} catch ( e ) {
				host = '';
			}

			if ( AD_HOST.test( host ) || AD_HOST.test( node.src || '' ) ) {
				return { key: 'net:' + host, box: node };
			}
		}

		return null;
	}

	function slotFromFrame( node ) {
		const frame = node.tagName === 'IFRAME' ? node : node.querySelector && node.querySelector( 'iframe' );
		const src = frame && frame.src ? frame.src : '';
		const match = src.match( /[?&](?:google_ad_slot|iu)=([^&]+)/ );

		return match ? decodeURIComponent( match[ 1 ] ) : '';
	}

	function fraudShield( box ) {
		if ( ! box || box.nodeType !== 1 ) {
			return;
		}

		if ( box.tagName === 'IFRAME' ) {
			fraudShieldFrame( box );
			return;
		}

		if ( box.querySelector( ':scope > .aegis-click-shield' ) ) {
			return;
		}

		if ( window.getComputedStyle( box ).position === 'static' ) {
			box.style.position = 'relative';
		}

		const cover = doc.createElement( 'div' );
		cover.className = 'aegis-click-shield';
		cover.setAttribute( 'aria-hidden', 'true' );
		box.appendChild( cover );
	}

	function fraudShieldFrame( frame ) {
		if ( frame.dataset.aadShield === '1' ) {
			return;
		}

		frame.dataset.aadShield = '1';
		const cover = doc.createElement( 'div' );
		cover.className = 'aegis-click-shield is-fixed';
		cover.setAttribute( 'aria-hidden', 'true' );

		const place = () => {
			const rect = frame.getBoundingClientRect();
			cover.hidden = rect.width < 2 || rect.height < 2;
			cover.style.left = rect.left + 'px';
			cover.style.top = rect.top + 'px';
			cover.style.width = rect.width + 'px';
			cover.style.height = rect.height + 'px';
		};

		place();
		window.addEventListener( 'scroll', place, true );
		window.addEventListener( 'resize', place );

		if ( window.ResizeObserver ) {
			new ResizeObserver( place ).observe( frame );
		}

		doc.body.appendChild( cover );
	}

	function fraudBlocked( key, box ) {
		if ( ! cfg.clickFraud || ! fraudOver( key ) ) {
			return false;
		}

		fraudShield( box );
		return true;
	}

	function fraudNote( key, box ) {
		if ( ! cfg.clickFraud || ! key ) {
			return;
		}

		const log = fraudLog();
		const times = log[ key ] || [];
		times.push( Date.now() );
		log[ key ] = times.slice( -30 );
		write( local, 'aad_cf', log );

		if ( times.length >= cfg.clickFraud.limit ) {
			fraudShield( box );
		}
	}

	function fraudSweep( root ) {
		if ( ! cfg.clickFraud ) {
			return;
		}

		( root || doc ).querySelectorAll( '.aegis-ad[data-aegis-ad], ins.adsbygoogle, iframe' ).forEach( ( el ) => {
			const found = fraudTarget( el );

			if ( found && fraudOver( found.key ) ) {
				fraudShield( found.box );
			}
		} );
	}

	function watchClicks() {
		if ( ! cfg.clickFraud ) {
			return;
		}

		fraudSweep( doc );

		let sweepTimer = null;
		const observer = new MutationObserver( () => {
			window.clearTimeout( sweepTimer );
			sweepTimer = window.setTimeout( () => fraudSweep( doc ), 200 );
		} );

		if ( doc.body ) {
			observer.observe( doc.body, { childList: true, subtree: true } );
		}

		// A click inside a cross-origin ad frame blurs the page and focuses the frame.
		window.addEventListener( 'blur', () => {
			window.setTimeout( () => {
				const active = doc.activeElement;
				const found = active && fraudTarget( active );

				if ( ! found ) {
					return;
				}

				if ( fraudOver( found.key ) ) {
					fraudShield( found.box );
					return;
				}

				fraudNote( found.key, found.box );
			}, 0 );
		} );
	}

	/* ------------------------------------------------------------------ *
	 * Slider and parallax
	 * ------------------------------------------------------------------ */

	function layouts() {
		doc.querySelectorAll( '.aegis-slider' ).forEach( ( root ) => {
			const slides = Array.from( root.querySelectorAll( '.aegis-slider__slide' ) );

			if ( slides.length < 2 ) {
				return;
			}

			const dots = root.querySelector( '.aegis-slider__dots' );
			const reduced = window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches;
			const interval = Math.min( 30, Math.max( 3, Number( root.dataset.interval || 6 ) ) ) * 1000;
			let index = 0;
			let timer = 0;

			const show = ( next ) => {
				index = ( next + slides.length ) % slides.length;
				slides.forEach( ( slide, i ) => {
					slide.hidden = i !== index;
				} );

				if ( dots ) {
					Array.from( dots.children ).forEach( ( dot, i ) => {
						dot.classList.toggle( 'is-current', i === index );

						if ( i === index ) {
							dot.setAttribute( 'aria-current', 'true' );
						} else {
							dot.removeAttribute( 'aria-current' );
						}
					} );
				}

				scan( slides[ index ] );
			};

			slides.forEach( ( slide, i ) => {
				const dot = doc.createElement( 'button' );
				dot.type = 'button';
				dot.className = 'aegis-slider__dot';
				dot.setAttribute( 'aria-label', ( ( cfg.i18n && cfg.i18n.slide ) || 'Slide' ) + ' ' + ( i + 1 ) );
				dot.addEventListener( 'click', () => {
					show( i );
					queue();
				} );
				dots.appendChild( dot );
			} );

			const pause = root.querySelector( '.aegis-slider__pause' );
			let paused = false;

			const queue = () => {
				window.clearInterval( timer );

				if ( ! reduced && ! paused ) {
					timer = window.setInterval( () => show( index + 1 ), interval );
				}
			};

			root.querySelector( '.aegis-slider__prev' ).addEventListener( 'click', () => {
				show( index - 1 );
				queue();
			} );
			root.querySelector( '.aegis-slider__next' ).addEventListener( 'click', () => {
				show( index + 1 );
				queue();
			} );
			if ( pause && reduced ) {
				pause.hidden = true;
			} else if ( pause ) {
				pause.addEventListener( 'click', () => {
					paused = ! paused;
					pause.classList.toggle( 'is-paused', paused );
					pause.setAttribute( 'aria-label', paused ? pause.dataset.play : pause.dataset.pause );
					queue();
				} );
			}

			root.addEventListener( 'mouseenter', () => window.clearInterval( timer ) );
			root.addEventListener( 'mouseleave', queue );
			root.addEventListener( 'focusin', () => window.clearInterval( timer ) );
			root.addEventListener( 'focusout', ( event ) => {
				if ( ! root.contains( event.relatedTarget ) ) {
					queue();
				}
			} );
			show( 0 );
			queue();
		} );

		const windows = Array.from( doc.querySelectorAll( '.aegis-parallax' ) );

		if ( ! windows.length || window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches ) {
			return;
		}

		let frame = 0;
		const move = () => {
			frame = 0;
			windows.forEach( ( node ) => {
				const layer = node.querySelector( '.aegis-parallax__layer' );

				if ( ! layer ) {
					return;
				}

				const rect = node.getBoundingClientRect();
				const speed = Number( node.dataset.speed || 40 ) / 100;
				const shift = ( rect.top + rect.height / 2 - window.innerHeight / 2 ) * speed * -0.35;
				layer.style.transform = 'translate3d(0,' + shift.toFixed( 1 ) + 'px,0)';
			} );
		};

		window.addEventListener(
			'scroll',
			() => {
				if ( ! frame ) {
					frame = window.requestAnimationFrame( move );
				}
			},
			{ passive: true }
		);
		move();
	}

	/* ------------------------------------------------------------------ *
	 * Start
	 * ------------------------------------------------------------------ */

	function watchNetworkClicks() {
		let hovered = null;

		doc.addEventListener( 'mouseover', ( event ) => {
			hovered = event.target.closest ? event.target.closest( '.aegis-ad--network' ) : null;
		} );
		doc.addEventListener( 'mouseout', ( event ) => {
			const ad = event.target.closest ? event.target.closest( '.aegis-ad--network' ) : null;
			if ( ad && hovered === ad && ! ad.contains( event.relatedTarget ) ) {
				hovered = null;
			}
		} );
		window.addEventListener( 'blur', () => {
			const ad = hovered;
			if ( ! ad ) {
				return;
			}
			hovered = null;
			if ( cfg.clickFraud && fraudBlocked( 'ad:' + ad.dataset.aegisAd, ad ) ) {
				return;
			}
			noteClick( ad );
			track( 'c', ad );
		} );
	}

	/**
	 * Selector placements: the server prints each ad in a hidden holder. Move it next to the element the selector
	 * names, before any ad starts, and drop the holder when there is no such element.
	 */
	function placeBySelector() {
		doc.querySelectorAll( '.aegis-ad-queue[data-selector]' ).forEach( ( queue ) => {
			const ad = queue.firstElementChild;
			let target = null;

			try {
				const found = Array.from( doc.querySelectorAll( queue.dataset.selector ) ).filter( ( el ) => ! queue.contains( el ) && ! el.closest( '.aegis-ad, .aegis-ad-group, .aegis-ad-queue' ) );
				target = found[ Math.max( 0, ( parseInt( queue.dataset.occurrence, 10 ) || 1 ) - 1 ) ] || null;
			} catch ( error ) {
				target = null;
			}

			if ( ad && target ) {
				const where = queue.dataset.position;

				if ( where === 'before' ) {
					target.before( ad );
				} else if ( where === 'prepend' ) {
					target.prepend( ad );
				} else if ( where === 'append' ) {
					target.append( ad );
				} else {
					target.after( ad );
				}
			}

			queue.remove();
		} );
	}

	function start() {
		beginAudience();
		consent.start();
		placeBySelector();
		scan();
		overlays();
		layouts();
		detectAdblock();
		watchClicks();
		watchNetworkClicks();

		// Device-hidden ads start if the window is resized into their range.
		let resizeTimer = null;
		window.addEventListener( 'resize', () => {
			window.clearTimeout( resizeTimer );
			resizeTimer = window.setTimeout( () => scan(), 300 );
		} );

		// AdSense Auto ads: load the code on every page once consent allows.
		if ( cfg.autoAds ) {
			consent.ready().then( () => {
				if ( ! consent.personalized ) {
					( window.adsbygoogle = window.adsbygoogle || [] ).requestNonPersonalizedAds = 1;
				}
				loadScript( 'https://pagead2.googlesyndication.com/pagead/js/adsbygoogle.js?client=' + encodeURIComponent( cfg.autoAds ), { crossorigin: 'anonymous' } ).catch( () => {} );
			} );
		}
	}

	if ( doc.readyState === 'loading' ) {
		doc.addEventListener( 'DOMContentLoaded', start );
	} else {
		start();
	}

	/** Public API: start ads added to the page later (infinite scroll, AJAX). */
	window.aegisAdsScan = scan;
} )();

/**
 * Aegis Ads — Ads Manager (Aegis → Advertising).
 *
 * Built on the shared Aegis admin UI kit (window.aegisUI, admin-ui.css): a toolbar with
 * tabs, a canvas, and a side panel with "Add items" and "Item settings". Edits stay local
 * until Save; networks and ads.txt save on their own.
 *
 * @package Aegis\Ads
 */
( function ( apiFetch, i18n, config, ui ) {
	'use strict';

	if ( ! config || ! apiFetch || ! i18n ) {
		return;
	}

	const { __, _n, sprintf } = i18n;

	if ( ! ui ) {
		const el = document.getElementById( 'aegis-ads-app' );
		if ( el ) {
			el.innerHTML = `<div class="notice notice-warning inline"><p>${ __( 'Update the Aegis plugin to 1.0.3 or later to use the Ads Manager.', 'aegis-ads' ) }</p></div>`;
		}
		return;
	}

	// Each mount gets its own signal, so a remount removes the previous listeners on document.
	let unmount = null;

	ui.mount( 'aegis-ads-app', ( root ) => {
		if ( unmount ) {
			unmount();
		}

		const controller = new window.AbortController();
		unmount = () => controller.abort();
		start( root, controller.signal );
	} );

	function start( root, signal ) {
		const params = new URLSearchParams( window.location.search );
		const requested = params.get( 'tab' ) || '';
		const campaignParam = Number( params.get( 'campaign' ) || 0 );
		const advertiserParam = Number( params.get( 'advertiser' ) || 0 );

		// [ key, label, icon, pro, more ]. Pro-only tabs open from "More".
		const TABS = [
			[ 'overview', __( 'Overview', 'aegis-ads' ), 'dashboard', false, false ],
			[ 'ads', __( 'Ads', 'aegis-ads' ), 'megaphone', false, false ],
			[ 'placements', __( 'Placements', 'aegis-ads' ), 'layout', false, false ],
			[ 'networks', __( 'Networks', 'aegis-ads' ), 'networking', false, false ],
			[ 'advertisers', __( 'Advertisers', 'aegis-ads' ), 'businessperson', false, false ],
			[ 'insights', __( 'Insights', 'aegis-ads' ), 'chart-bar', false, false ],
			[ 'groups', __( 'Groups', 'aegis-ads' ), 'randomize', true, true ],
			[ 'packages', __( 'Packages', 'aegis-ads' ), 'cart', true, true ],
		];
		const SIDEBAR = [ 'ads', 'placements', 'groups', 'advertisers' ];

		const scope = campaignParam
			? { type: 'campaign', id: campaignParam }
			: advertiserParam
				? { type: 'advertiser', id: advertiserParam }
				: { type: 'all', id: 0 };
		const knownTabs = new Set( [ 'overview', 'adstxt', 'settings', ...TABS.map( ( t ) => t[ 0 ] ) ] );
		let tab = knownTabs.has( requested ) ? requested : 'overview';

		if ( scope.type !== 'all' && tab === 'overview' ) {
			tab = 'ads';
		}

		const state = {
			data: null,
			onboarding: null,
			tab,
			section: window.location.hash.replace( /^#/, '' ) || 'general',
			scope,
			selected: null, // { kind, id }
			panel: 'add',
			dirty: { ads: new Set(), placements: false, groups: false, advertisers: new Set(), campaigns: new Set() },
			adFilter: 'all',
			query: '',
			insights: { days: 30, by: 'ad', data: null },
			packageEdit: null,
		};

		const esc = ( value ) =>
			String( value ?? '' ).replace( /[&<>"']/g, ( c ) => ( { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' } )[ c ] );

		const icon = ( name, extra = '' ) => `<span class="dashicons dashicons-${ esc( name ) } ${ extra }" aria-hidden="true"></span>`;

		const api = ( path, options = {} ) => apiFetch( { path: config.restPath + path, ...options } );

		const formatter = new Intl.NumberFormat();
		const num = ( n ) => formatter.format( Number( n || 0 ) );
		const pct = ( n, digits = 2 ) => Number( n || 0 ).toFixed( digits ) + '%';
		const sizeLabel = ( size ) => ( size ? String( size ).replace( 'x', '×' ) : __( 'Responsive', 'aegis-ads' ) );

		const proBadge = ( show = ! config.pro ) => ( show ? ` <span class="aegis-pro-badge">${ esc( __( 'Pro', 'aegis-ads' ) ) }</span>` : '' );

		// A code ad is only offered to someone whose code the server will keep.
		const canWrite = ( type ) => ( type.key !== 'php' || config.canPhp ) && ( type.key !== 'html' || config.unfiltered );
		const typeOf = ( key ) => config.adTypes.find( ( t ) => t.key === key ) || { label: key, icon: 'megaphone' };
		const placementType = ( key ) => config.placementTypes.find( ( t ) => t.key === key ) || { label: key, icon: 'layout', description: '' };
		const network = ( key ) => state.data.networks.find( ( n ) => n.key === key );

		const findAd = ( id ) => state.data.ads.find( ( a ) => a.id === Number( id ) );
		const findPlacement = ( id ) => state.data.placements.find( ( p ) => p.id === id );
		const findGroup = ( id ) => state.data.groups.find( ( g ) => g.id === id );
		const findAdvertiser = ( id ) => state.data.advertisers.find( ( a ) => a.id === Number( id ) );
		const findCampaign = ( id ) => state.data.campaigns.find( ( c ) => c.id === Number( id ) );

		const refLabel = ( ref ) => {
			if ( ! ref ) {
				return '';
			}

			if ( ref.startsWith( 'group:' ) ) {
				const g = findGroup( ref.slice( 6 ) );
				/* translators: %s: group name */
				return g ? sprintf( __( 'Group: %s', 'aegis-ads' ), g.name ) : __( 'Missing Group', 'aegis-ads' );
			}

			const ad = findAd( ref.slice( 3 ) );
			return ad ? ad.title : __( 'Deleted Ad', 'aegis-ads' );
		};

		const toast = ( message, type = 'success' ) => ui.toast( root, message, type );

		const fail = ( error ) => toast( ( error && error.message ) || __( 'Something went wrong. Check your connection and try again.', 'aegis-ads' ), 'error' );

		function isDirty() {
			const d = state.dirty;
			return d.ads.size > 0 || d.placements || d.groups || d.advertisers.size > 0 || d.campaigns.size > 0;
		}

		function markDirty( kind, id ) {
			if ( kind === 'ad' ) {
				state.dirty.ads.add( Number( id ) );
			} else if ( kind === 'placement' ) {
				state.dirty.placements = true;
			} else if ( kind === 'group' ) {
				state.dirty.groups = true;
			} else if ( kind === 'advertiser' ) {
				state.dirty.advertisers.add( Number( id ) );
			} else if ( kind === 'campaign' ) {
				state.dirty.campaigns.add( Number( id ) );
			}

			showDirty();
		}

		// Only the app's own save bar: the Settings form in the canvas has its own status line.
		function showDirty() {
			ui.status( root.querySelector( '.aegis-ui-canvas > .aegis-ui-savebar .aegis-ui-status' ), isDirty() ? __( 'Unsaved Changes', 'aegis-ads' ) : '' );
		}

		function setBusy( busy ) {
			ui.busy( root, busy );
		}

		function syncUrl() {
			const url = new URL( window.location.href );
			url.searchParams.set( 'tab', state.tab );
			url.searchParams.delete( 'advertiser' );
			url.searchParams.delete( 'campaign' );

			if ( state.scope.type === 'advertiser' ) {
				url.searchParams.set( 'advertiser', String( state.scope.id ) );
			}

			if ( state.scope.type === 'campaign' ) {
				url.searchParams.set( 'campaign', String( state.scope.id ) );
			}

			url.hash = state.tab === 'settings' ? state.section : '';

			window.history.replaceState( null, '', url.toString() );
		}

		/** Settings markup lives outside the app so redrawing the canvas does not destroy it. */
		function parkSettings() {
			const panel = document.querySelector( '.aegis-ads-settings-page' );
			const park = document.getElementById( 'aegis-ads-settings' );

			if ( panel && park && panel.parentElement !== park ) {
				park.appendChild( panel );
			}
		}

		function setPath( obj, path, value ) {
			const keys = path.split( '.' );
			const last = keys.pop();
			const target = keys.reduce( ( o, k, i ) => {
				const next = i + 1 < keys.length ? keys[ i + 1 ] : last;
				// Named keys on an array would vanish in JSON, so turn empty lists into objects.
				if ( o[ k ] == null || typeof o[ k ] !== 'object' || ( Array.isArray( o[ k ] ) && ! /^\d+$/.test( next ) ) ) {
					o[ k ] = Array.isArray( o[ k ] ) ? Object.assign( {}, o[ k ] ) : {};
				}
				return o[ k ];
			}, obj );
			target[ last ] = value;
		}

		function selectedItem() {
			const s = state.selected;

			if ( ! s ) {
				return null;
			}

			const finders = { ad: findAd, placement: findPlacement, group: findGroup, advertiser: findAdvertiser, campaign: findCampaign };
			const obj = finders[ s.kind ] ? finders[ s.kind ]( s.id ) : null;

			return obj ? { kind: s.kind, obj } : null;
		}

		function select( kind, id ) {
			state.selected = { kind, id };
			state.panel = 'settings';
			renderCanvas();
			renderSidebar();
		}

		const field = ( label, control, help = '' ) => ui.field( label, control, help );

		const input = ( path, value, attrs = '' ) => `<input class="aegis-ui-input" data-bind="${ esc( path ) }" value="${ esc( value ) }" ${ attrs }>`;

		// A second class attribute is ignored by the browser, so a caller's class replaces the default one.
		const textarea = ( path, value, attrs = '' ) => `<textarea ${ attrs.includes( 'class=' ) ? '' : 'class="aegis-ui-input"' } data-bind="${ esc( path ) }" ${ attrs }>${ esc( value ) }</textarea>`;

		const selectBox = ( path, value, options, attrs = '' ) =>
			`<select class="aegis-ui-input" data-bind="${ esc( path ) }" ${ attrs }>${ options
				.map( ( o ) =>
					o.group
						? `<optgroup label="${ esc( o.group ) }">${ o.options.map( ( x ) => `<option value="${ esc( x.value ) }"${ String( x.value ) === String( value ) ? ' selected' : '' }>${ esc( x.label ) }</option>` ).join( '' ) }</optgroup>`
						: `<option value="${ esc( o.value ) }"${ String( o.value ) === String( value ) ? ' selected' : '' }>${ esc( o.label ) }</option>`
				)
				.join( '' ) }</select>`;

		const check = ( path, value, label, attrs = '' ) =>
			`<label class="aegis-ui-check"><input type="checkbox" data-bind="${ esc( path ) }" data-kind="bool"${ value === '1' || value === true ? ' checked' : '' } ${ attrs }> ${ esc( label ) }</label>`;

		const checkList = ( path, values, options ) =>
			`<div class="aegis-ui-checks">${ options
				.map( ( o ) => `<label class="aegis-ui-check"><input type="checkbox" data-bind-list="${ esc( path ) }" value="${ esc( o.value ) }"${ ( values || [] ).map( String ).includes( String( o.value ) ) ? ' checked' : '' }> ${ esc( o.label ) }</label>` )
				.join( '' ) }</div>`;

		const segmented = ( path, value, options ) =>
			`<div class="aegis-ui-segmented" role="group">${ options
				.map( ( [ v, label ] ) => `<button type="button" data-action="segment" data-bind="${ esc( path ) }" data-value="${ esc( v ) }" class="${ String( v ) === String( value ) ? 'is-active' : '' }">${ esc( label ) }</button>` )
				.join( '' ) }</div>`;

		const switchControl = ( attrs, checked, label ) =>
			`<label class="aegis-ui-switch" title="${ esc( label ) }"><input type="checkbox" ${ attrs }${ checked ? ' checked' : '' } aria-label="${ esc( label ) }"><span></span></label>`;

		const proLock = ( text ) =>
			config.pro
				? ''
				: `<div class="aegis-ui-locked">${ icon( 'lock' ) }<span>${ esc( text || __( 'Available with Aegis Pro.', 'aegis-ads' ) ) }</span><a class="button" href="${ esc( config.licenseUrl ) }">${ esc( __( 'Get Aegis Pro', 'aegis-ads' ) ) }</a></div>`;

		function adOptions( empty ) {
			const options = [ { value: '', label: empty } ];
			const ads = state.data.ads.map( ( a ) => ( {
				value: 'ad:' + a.id,
				label: a.title + ( a.status === 'publish' ? '' : ' — ' + __( 'paused', 'aegis-ads' ) ),
			} ) );

			if ( ads.length ) {
				options.push( { group: __( 'Ads', 'aegis-ads' ), options: ads } );
			}

			if ( config.pro && state.data.groups.length ) {
				options.push( { group: __( 'Groups', 'aegis-ads' ), options: state.data.groups.map( ( g ) => ( { value: 'group:' + g.id, label: g.name } ) ) } );
			}

			return options;
		}

		// Charts from the Aegis Dash kit need a real element, so markup holds a place and
		// mountCharts() fills it in. Older Dash versions keep the simple SVG charts.
		const chartData = {};

		function chartHost( name, daily ) {
			chartData[ name ] = daily;
			return `<div class="aad-chart-host" data-chart="${ name }"></div>`;
		}

		function mountCharts() {
			if ( ! window.aegisChart ) {
				return;
			}

			root.querySelectorAll( '[data-chart]' ).forEach( ( host ) => {
				const daily = chartData[ host.dataset.chart ] || [];

				window.aegisChart.render( host, {
					labels: daily.map( ( d ) => d.key ),
					series: [
						[ 'impressions', __( 'Impressions', 'aegis-ads' ) ],
						[ 'viewable', __( 'Viewable', 'aegis-ads' ) ],
						[ 'clicks', __( 'Clicks', 'aegis-ads' ) ],
					].map( ( [ key, label ] ) => ( { label, values: daily.map( ( d ) => d[ key ] ) } ) ),
					ariaLabel: __( 'Impressions, viewable impressions, and clicks per day', 'aegis-ads' ),
					text: chartText(),
				} );
			} );
		}

		function chartText() {
			return {
				total: __( 'Total', 'aegis-ads' ),
				average: __( 'Daily Average', 'aegis-ads' ),
				active: __( 'Days with Activity', 'aegis-ads' ),
				peak: __( 'Peak', 'aegis-ads' ),
				day: __( 'Day', 'aegis-ads' ),
				week: __( 'Week', 'aegis-ads' ),
				month: __( 'Month', 'aegis-ads' ),
				year: __( 'Year', 'aegis-ads' ),
				date: __( 'Date', 'aegis-ads' ),
				table: __( 'Show Figures', 'aegis-ads' ),
				period: __( 'Period', 'aegis-ads' ),
				days7: __( 'Last 7 Days', 'aegis-ads' ),
				days30: __( 'Last 30 Days', 'aegis-ads' ),
				days90: __( 'Last 90 Days', 'aegis-ads' ),
				days365: __( 'Last 12 Months', 'aegis-ads' ),
				custom: __( 'Custom Dates', 'aegis-ads' ),
				from: __( 'From', 'aegis-ads' ),
				to: __( 'To', 'aegis-ads' ),
				apply: __( 'Apply', 'aegis-ads' ),
			};
		}

		function chart( daily, metric = 'impressions' ) {
			if ( ! daily || ! daily.length ) {
				return '';
			}

			if ( window.aegisChart ) {
				return chartHost( 'overview', daily );
			}

			const max = Math.max( 1, ...daily.map( ( d ) => d[ metric ] ) );
			const w = 12;
			const h = 150;
			const width = daily.length * w;
			const bars = daily
				.map( ( d, i ) => {
					const bh = Math.max( d[ metric ] > 0 ? 2 : 0, Math.round( ( d[ metric ] / max ) * ( h - 10 ) ) );
					return `<rect class="bar" x="${ i * w + 2 }" y="${ h - bh }" width="${ w - 4 }" height="${ bh }" rx="2"><title>${ esc( d.key ) }: ${ esc( num( d[ metric ] ) ) }</title></rect>`;
				} )
				.join( '' );

			// Bars stretch to the card width; labels stay in HTML so text is never distorted.
			return `<svg class="aad-chart" viewBox="0 0 ${ width } ${ h + 1 }" preserveAspectRatio="none" role="img" aria-label="${ esc( __( 'Impressions per Day', 'aegis-ads' ) ) }">
				<line class="grid" x1="0" x2="${ width }" y1="${ h + 0.5 }" y2="${ h + 0.5 }"></line>
				${ bars }
			</svg>
			<div class="aad-chart-axis"><span>${ esc( daily[ 0 ].key ) }</span><span>${ esc( sprintf( /* translators: %s: number */ __( 'Peak: %s', 'aegis-ads' ), num( max ) ) ) }</span><span>${ esc( daily[ daily.length - 1 ].key ) }</span></div>`;
		}

		/**
		 * Line chart. With no rows yet, every series sits on one flat line.
		 *
		 * @param {Array<{key: string, impressions?: number, viewable?: number, clicks?: number}>} daily Days.
		 */
		function lineChart( daily ) {
			if ( window.aegisChart && daily && daily.length ) {
				return chartHost( 'insights', daily );
			}

			const series = [
				[ 'impressions', __( 'Impressions', 'aegis-ads' ) ],
				[ 'viewable', __( 'Viewable', 'aegis-ads' ) ],
				[ 'clicks', __( 'Clicks', 'aegis-ads' ) ],
			];
			const days = daily && daily.length ? daily : [ { key: '', impressions: 0, viewable: 0, clicks: 0 }, { key: '', impressions: 0, viewable: 0, clicks: 0 } ];
			const peak = Math.max( 0, ...days.flatMap( ( d ) => series.map( ( [ key ] ) => Number( d[ key ] ) || 0 ) ) );
			const max = Math.max( 1, peak );
			const width = 640;
			const height = 160;
			const pad = 12;
			const x = ( i ) => ( days.length === 1 ? width / 2 : pad + ( i * ( width - pad * 2 ) ) / ( days.length - 1 ) );
			const y = ( value, index ) => {
				const plotted = height - pad - ( ( Number( value ) || 0 ) / max ) * ( height - pad * 2 );
				return peak === 0 ? plotted - index * 6 : plotted;
			};
			const lines = series
				.map( ( [ key ], index ) => {
					const points = days.map( ( d, i ) => `${ x( i ).toFixed( 1 ) },${ y( d[ key ], index ).toFixed( 1 ) }` ).join( ' ' );
					return `<polyline class="aad-line aad-line--${ key }" points="${ points }"></polyline>`;
				} )
				.join( '' );
			const first = days[ 0 ].key;
			const last = days[ days.length - 1 ].key;

			return `<svg class="aad-chart aad-chart--lines" viewBox="0 0 ${ width } ${ height }" role="img" aria-label="${ esc( __( 'Impressions, viewable impressions, and clicks per day', 'aegis-ads' ) ) }">
				<line class="grid" x1="${ pad }" x2="${ width - pad }" y1="${ height - pad }" y2="${ height - pad }"></line>
				${ lines }
			</svg>
			<ul class="aad-chart-legend">${ series.map( ( [ key, label ] ) => `<li><i class="aad-line--${ key }"></i>${ esc( label ) }</li>` ).join( '' ) }</ul>
			<div class="aad-chart-axis"><span>${ esc( first ) }</span><span>${ esc( sprintf( /* translators: %s: number */ __( 'Peak: %s', 'aegis-ads' ), num( peak ) ) ) }</span><span>${ esc( last ) }</span></div>`;
		}

		async function boot() {
			restoreAppearance();

			const embedded = readBootState();

			if ( embedded ) {
				applyBoot( embedded );
				return;
			}

			try {
				applyBoot( await api( '/state' ) );
			} catch ( error ) {
				root.innerHTML = `<div class="aegis-ui-empty"><div class="aegis-ui-icon">${ icon( 'warning' ) }</div><h2>${ esc( __( 'The Ads Manager could not load', 'aegis-ads' ) ) }</h2><p>${ esc( ( error && error.message ) || '' ) }</p></div>`;
			}
		}

		function readBootState() {
			const node = document.getElementById( 'aegis-ads-boot' );

			if ( ! node || ! node.textContent ) {
				return null;
			}

			try {
				return JSON.parse( node.textContent );
			} catch ( error ) {
				return null;
			}
		}

		function applyBoot( data ) {
			state.data = data;

			if ( state.scope.type === 'all' && data.insights && data.insights.by === state.insights.by && Number( data.insights.days ) === state.insights.days ) {
				data.insights.scope = 'all:0';
				state.insights.data = data.insights;
			}

			if ( config.canManage && data.setup && data.setup.done !== '1' ) {
				state.onboarding = state.onboarding || newSetupView();
			}

			render();

		}

		async function save() {
			if ( ! isDirty() ) {
				toast( __( 'Nothing to save.', 'aegis-ads' ) );
				return;
			}

			setBusy( true );

			try {
				for ( const id of state.dirty.ads ) {
					const ad = findAd( id );

					if ( ! ad ) {
						continue;
					}

					const settings = { ...ad };
					[ 'id', 'title', 'status', 'edit_url', 'thumb', 'stats', 'content' ].forEach( ( k ) => delete settings[ k ] );
					const saved = await api( '/ads/' + id, { method: 'POST', data: { title: ad.title, status: ad.status, settings } } );
					Object.assign( ad, saved );
				}

				if ( state.dirty.placements ) {
					state.data.placements = await api( '/placements', { method: 'POST', data: { placements: state.data.placements } } );
				}

				if ( state.dirty.groups ) {
					state.data.groups = await api( '/groups', {
						method: 'POST',
						data: { groups: state.data.groups.map( ( g ) => ( { ...g, ads: g.ads.map( ( a ) => ( { id: a.id, weight: a.weight } ) ) } ) ) },
					} );
				}

				for ( const id of state.dirty.advertisers ) {
					const adv = findAdvertiser( id );
					if ( adv ) {
						Object.assign( adv, await api( '/advertisers/' + id, { method: 'POST', data: adv } ) );
					}
				}

				for ( const id of state.dirty.campaigns ) {
					const campaign = findCampaign( id );
					if ( campaign ) {
						Object.assign( campaign, await api( '/campaigns/' + id, { method: 'POST', data: campaign } ) );
					}
				}

				state.dirty = { ads: new Set(), placements: false, groups: false, advertisers: new Set(), campaigns: new Set() };
				showDirty();
				toast( __( 'Saved.', 'aegis-ads' ) );
				render();
			} catch ( error ) {
				fail( error );
			} finally {
				setBusy( false );
			}
		}

		function normalizeScope() {
			if ( state.scope.type === 'advertiser' && ! findAdvertiser( state.scope.id ) ) {
				state.scope = { type: 'all', id: 0 };
			}

			if ( state.scope.type === 'campaign' && ! findCampaign( state.scope.id ) ) {
				state.scope = { type: 'all', id: 0 };
			}
		}

		function scopeKey() {
			return state.scope.type + ':' + ( state.scope.id || 0 );
		}

		function scopeLabel() {
			if ( state.scope.type === 'advertiser' ) {
				const advertiser = findAdvertiser( state.scope.id );
				return advertiser ? advertiser.name : __( 'All Ads', 'aegis-ads' );
			}

			if ( state.scope.type === 'campaign' ) {
				const campaign = findCampaign( state.scope.id );
				return campaign ? campaign.name : __( 'All Ads', 'aegis-ads' );
			}

			return __( 'All Ads', 'aegis-ads' );
		}

		function scopeIcon() {
			if ( state.scope.type === 'advertiser' ) {
				return 'businessperson';
			}

			if ( state.scope.type === 'campaign' ) {
				return 'flag';
			}

			return 'dashboard';
		}

		function scopedAds( ads = state.data.ads ) {
			if ( state.scope.type === 'advertiser' ) {
				return ads.filter( ( ad ) => Number( ad.advertiser ) === Number( state.scope.id ) );
			}

			if ( state.scope.type === 'campaign' ) {
				return ads.filter( ( ad ) => Number( ad.campaign ) === Number( state.scope.id ) );
			}

			return ads;
		}

		function scopedGroups( groups ) {
			if ( state.scope.type === 'all' ) {
				return groups;
			}

			const ids = new Set( scopedAds().map( ( ad ) => ad.id ) );
			return groups.filter( ( group ) => group.ads.some( ( item ) => ids.has( Number( item.id ) ) ) );
		}

		function applyScope( type, id ) {
			state.scope = { type, id: Number( id ) || 0 };
			state.selected = null;
			state.panel = 'add';
			state.insights.data = null;

			if ( type === 'all' ) {
				state.tab = 'overview';
			} else if ( state.tab === 'overview' ) {
				state.tab = 'ads';
			}

			if ( state.tab === 'advertisers' && type === 'advertiser' ) {
				state.selected = { kind: 'advertiser', id: state.scope.id };
				state.panel = 'settings';
			}

			if ( state.tab === 'advertisers' && type === 'campaign' ) {
				state.selected = { kind: 'campaign', id: state.scope.id };
				state.panel = 'settings';
			}

			syncUrl();
			render();
		}

		function scopeOption( type, id, ic, name, count, child ) {
			const current = state.scope.type === type && Number( state.scope.id || 0 ) === Number( id );

			return `<li role="presentation"${ child ? ' class="is-child"' : '' }><button type="button" role="option" class="aad-scope-option${ current ? ' is-current' : '' }" data-action="scope" data-type="${ type }" data-id="${ id }" aria-selected="${ current }"><span class="aegis-ui-icon aegis-ui-icon--sm">${ icon( ic ) }</span><span class="aad-scope-option-name">${ esc( name ) }</span><span class="aad-scope-option-count">${ count }</span></button></li>`;
		}

		function renderScopeList( filter = '' ) {
			const list = root.querySelector( '.aad-scope-list' );

			if ( ! list || ! state.data ) {
				return;
			}

			const q = filter.trim().toLowerCase();
			const ads = state.data.ads;
			const countFor = ( pred ) => ads.filter( pred ).length;
			const allLabel = __( 'All Ads', 'aegis-ads' );
			let html = '';

			if ( ! q || allLabel.toLowerCase().includes( q ) ) {
				html += scopeOption( 'all', 0, 'dashboard', allLabel, ads.length, false );
			}

			state.data.advertisers.forEach( ( advertiser ) => {
				const campaigns = state.data.campaigns.filter( ( campaign ) => Number( campaign.advertiser ) === Number( advertiser.id ) );
				const parentMatch = ! q || advertiser.name.toLowerCase().includes( q );
				const childMatches = campaigns.filter( ( campaign ) => ! q || campaign.name.toLowerCase().includes( q ) );

				if ( ! parentMatch && ! childMatches.length ) {
					return;
				}

				html += scopeOption( 'advertiser', advertiser.id, 'businessperson', advertiser.name, countFor( ( ad ) => Number( ad.advertiser ) === Number( advertiser.id ) ), false );
				( parentMatch ? campaigns : childMatches ).forEach( ( campaign ) => {
					html += scopeOption( 'campaign', campaign.id, 'flag', campaign.name, countFor( ( ad ) => Number( ad.campaign ) === Number( campaign.id ) ), true );
				} );
			} );

			state.data.campaigns
				.filter( ( campaign ) => ! campaign.advertiser || ! findAdvertiser( campaign.advertiser ) )
				.forEach( ( campaign ) => {
					if ( q && ! campaign.name.toLowerCase().includes( q ) ) {
						return;
					}

					html += scopeOption( 'campaign', campaign.id, 'flag', campaign.name, countFor( ( ad ) => Number( ad.campaign ) === Number( campaign.id ) ), false );
				} );

			list.innerHTML = html;
		}

		function scopePicker() {
			return `<div class="aad-scope-picker">
				<button type="button" class="aad-scope-toggle aegis-ui-picker-toggle" data-action="scope-toggle" aria-haspopup="listbox" aria-expanded="false">
					<span class="aegis-ui-icon aegis-ui-icon--sm">${ icon( scopeIcon() ) }</span>
					<span class="aad-scope-name aegis-ui-picker-name">${ esc( scopeLabel() ) }</span>
					${ icon( 'arrow-down-alt2', 'aegis-ui-caret' ) }
				</button>
				<div class="aad-scope-menu" hidden>
					<input type="search" class="aegis-ui-input aad-scope-search" data-action="scope-search" placeholder="${ esc( __( 'Search Advertisers', 'aegis-ads' ) ) }" aria-label="${ esc( __( 'Search Advertisers', 'aegis-ads' ) ) }">
					<ul class="aad-scope-list aegis-ui-menu-list" role="listbox"></ul>
					<form class="aad-scope-new">
						<input type="text" class="aegis-ui-input" placeholder="${ esc( __( 'Advertiser Name', 'aegis-ads' ) ) }" aria-label="${ esc( __( 'Advertiser Name', 'aegis-ads' ) ) }" required>
						<button type="submit" class="button button-primary">${ esc( __( 'Create', 'aegis-ads' ) ) }</button>
					</form>
					<button type="button" class="aad-scope-new-toggle" data-action="scope-new">${ icon( 'plus-alt2' ) } ${ esc( __( 'New Advertiser', 'aegis-ads' ) ) }</button>
				</div>
			</div>`;
		}

		function needsSave() {
			return [ 'ads', 'placements', 'groups', 'advertisers' ].includes( state.tab ) || ( isDirty() && state.tab !== 'settings' );
		}

		/* ------------------------------------------------------------------ *
		 * Screen layout: icon rail, section list and breadcrumbs
		 * ------------------------------------------------------------------ */

		// Outline paths on a 24 pixel grid, and the Aegis mark.
		const MARK = 'M10.06 7.75 L12.02 3.87 L13.95 7.72 L16.65 9.29 L12.03 0 L7.34 9.3 L10.06 7.75 Z M18.37 12.72 L18.2 12.36 L15.5 10.79 L17.02 13.68 L20.05 18.61 L12.02 15.17 L3.98 18.62 L6.96 13.68 L8.39 10.81 L5.67 12.39 L5.5 12.71 L0 22.87 L12.01 16.87 L24 22.94 L18.37 12.72 Z';
		const ICONS = {
			home: 'M4 11l8-7 8 7v9H4zM9 20v-5h6v5',
			delivery: 'M4 5h16v14H4zM4 10h16M9 10v9',
			supply: 'M4 8h13M14 5l3 3-3 3M20 16H7M10 13l-3 3 3 3',
			sales: 'M4 12a5 5 0 1 0 10 0a5 5 0 1 0-10 0M10 12a5 5 0 1 0 10 0a5 5 0 1 0-10 0',
			insights: 'M5 20V10M12 20V4M19 20v-7',
			settings: 'M4 7h10M18 7h2M4 17h2M10 17h10M14 7a2 2 0 1 0 4 0a2 2 0 1 0-4 0M6 17a2 2 0 1 0 4 0a2 2 0 1 0-4 0',
			moon: 'M20 14A8 8 0 1 1 10 4a7 7 0 0 0 10 10z',
			sun: 'M12 8a4 4 0 1 0 0 8a4 4 0 1 0 0-8M12 3v2M12 19v2M3 12h2M19 12h2M6 6l1 1M17 17l1 1M6 18l1-1M17 7l1-1',
			panel: 'M4 5h16v14H4zM10 5v14',
			info: 'M3 12a9 9 0 1 0 18 0a9 9 0 1 0-18 0M12 11v5M12 8h.01',
			overview: 'M4 4h7v7H4zM13 4h7v7h-7zM4 13h7v7H4zM13 13h7v7h-7z',
			ads: 'M4 10v4h3l8 5V5l-8 5zM18 9a4 4 0 0 1 0 6',
			placements: 'M4 5h16v14H4zM4 10h16M9 10v9',
			groups: 'M4 7h4l8 10h4M4 17h4l8-10h4M17 4l3 3-3 3M17 14l3 3-3 3',
			networks: 'M10 5h4v4h-4zM4 15h4v4H4zM16 15h4v4h-4zM12 9v3M6 15v-3h12v3',
			adstxt: 'M6 3h8l4 4v14H6zM14 3v4h4M9 13h6M9 17h6',
			advertisers: 'M8 8a4 4 0 1 0 8 0a4 4 0 1 0-8 0M4 21c0-4 4-6 8-6s8 2 8 6',
			packages: 'M12 3l8 4v10l-8 4-8-4V7zM4 7l8 4 8-4M12 11v10',
			insights_tab: 'M5 20V10M12 20V4M19 20v-7',
			general: 'M4 7h10M18 7h2M4 17h2M10 17h10M14 7a2 2 0 1 0 4 0a2 2 0 1 0-4 0M6 17a2 2 0 1 0 4 0a2 2 0 1 0-4 0',
			consent: 'M12 3l8 3v6c0 5-4 8-8 9-4-1-8-4-8-9V6zM9 12l2 2 4-4',
			suppression: 'M3 12c3-5 6-7 9-7s6 2 9 7c-3 5-6 7-9 7s-6-2-9-7zM4 4l16 16',
			sponsored: 'M4 12a5 5 0 1 0 10 0a5 5 0 1 0-10 0M10 12a5 5 0 1 0 10 0a5 5 0 1 0-10 0',
			refresh: 'M20 12a8 8 0 1 1-3-6M17 2v4h-4',
			adblock: 'M3 12a9 9 0 1 0 18 0a9 9 0 1 0-18 0M6 6l12 12',
			clickfraud: 'M6 3l12 9-6 1-3 6z',
			developers: 'M9 7l-5 5 5 5M15 7l5 5-5 5',
		};

		// The note at the head of each section; Settings sections bring their own.
		const NOTES = {
			overview: [ __( 'The last 30 days', 'aegis-ads' ), __( 'How your ads and networks performed, and what is still to set up.', 'aegis-ads' ) ],
			ads: [ __( 'Your Ads', 'aegis-ads' ), __( 'A published ad is active; a draft is paused and shows nowhere. Numbers are for the last 30 days.', 'aegis-ads' ) ],
			placements: [ __( 'Where Ads Show', 'aegis-ads' ), __( 'Choose an ad or a group, and who sees it, then switch the placement on.', 'aegis-ads' ) ],
			groups: [ __( 'Rotation and Tests', 'aegis-ads' ), __( 'A group shows one of several ads in the same place.', 'aegis-ads' ) ],
			networks: [ __( 'Ad Networks', 'aegis-ads' ), __( 'Connect a network to serve its ad units on this site.', 'aegis-ads' ) ],
			adstxt: [ __( 'Authorized Sellers', 'aegis-ads' ), __( 'Serve ads.txt and app-ads.txt, or redirect them to a network.', 'aegis-ads' ) ],
			advertisers: [ __( 'Advertisers and Campaigns', 'aegis-ads' ), __( 'Group direct-sold ads and sponsored posts, and track their goals.', 'aegis-ads' ) ],
			packages: [ __( 'Sell Ad Space', 'aegis-ads' ), __( 'Packages are sold through your WooCommerce checkout.', 'aegis-ads' ) ],
			insights: [ __( 'Cookieless Counting', 'aegis-ads' ), __( 'Impressions, viewable impressions, clicks and click-through rate.', 'aegis-ads' ) ],
		};

		// Settings has an Insights section and there is an Insights screen: both use the same drawing.
		const iconFor = ( entry ) => entry.section ? ( entry.section === 'insights' ? 'insights_tab' : entry.section ) : ( entry.tab === 'insights' ? 'insights_tab' : entry.tab );

		const outline = ( name ) => `<svg class="aad-shell-icon" width="18" height="18" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="${ ICONS[ name ] || ICONS.info }"/></svg>`;

		const settingsSections = () =>
			Array.from( document.querySelectorAll( '.aegis-ads-settings-page [data-aad-section]' ) ).map( ( button ) => ( {
				tab: 'settings',
				section: button.dataset.aadSection,
				label: Array.from( button.childNodes ).filter( ( node ) => node.nodeType === 3 ).map( ( node ) => node.textContent ).join( '' ).trim(),
				icon: ( button.querySelector( '.dashicons' ) || { className: '' } ).className.replace( /^.*dashicons-/, '' ),
				pro: !! button.querySelector( '.aegis-pro-badge' ),
			} ) );

		function areas() {
			const item = ( key ) => {
				const [ , label, ic, pro ] = TABS.find( ( t ) => t[ 0 ] === key );
				return { tab: key, label, icon: ic, pro: pro && ! config.pro };
			};

			return [
				{ key: 'home', label: __( 'Overview', 'aegis-ads' ), items: state.scope.type === 'all' ? [ item( 'overview' ) ] : [] },
				{ key: 'delivery', label: __( 'Delivery', 'aegis-ads' ), items: [ item( 'ads' ), item( 'placements' ), item( 'groups' ) ] },
				{ key: 'supply', label: __( 'Supply', 'aegis-ads' ), items: [ item( 'networks' ), { tab: 'adstxt', label: __( 'ads.txt', 'aegis-ads' ), icon: 'media-text' } ] },
				{ key: 'sales', label: __( 'Direct Sales', 'aegis-ads' ), items: [ item( 'advertisers' ), item( 'packages' ) ] },
				{ key: 'insights', label: __( 'Insights', 'aegis-ads' ), items: [ item( 'insights' ) ] },
				{ key: 'settings', label: __( 'Settings', 'aegis-ads' ), items: settingsSections() },
			].filter( ( area ) => area.items.length );
		}

		const goTo = ( entry ) => `data-action="tab" data-tab="${ esc( entry.tab ) }"${ entry.section ? ` data-section="${ esc( entry.section ) }"` : '' }`;

		const isCurrent = ( entry ) => entry.tab === state.tab && ( ! entry.section || entry.section === state.section );

		function shell( content ) {
			const all = areas();
			const area = all.find( ( a ) => a.items.some( isCurrent ) ) || all[ 0 ];
			const current = area.items.find( isCurrent ) || area.items[ 0 ];
			const dark = root.classList.contains( 'is-dark' );
			const crumbs = [ __( 'Aegis Ads', 'aegis-ads' ), area.label, current.label ].filter( ( crumb, i, list ) => crumb !== list[ i - 1 ] );

			const note = ! current.section && NOTES[ current.tab ];
			// Aegis Dash offers a slot under its bar; without one the note stays in the page.
			const slot = document.querySelector( '[data-aegis-note]' );

			if ( slot ) {
				slot.innerHTML = note ? `${ outline( 'info' ) }<p><strong>${ esc( note[ 0 ] ) }</strong> ${ esc( note[ 1 ] ) }</p>` : '';
				slot.hidden = ! note;
			}

			return `<div class="aad-rail">
					<span class="aad-logo"><svg width="22" height="22" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true" focusable="false"><path fill-rule="evenodd" d="${ MARK }"/></svg></span>
					${ all.map( ( a ) => `<button type="button" class="aad-tool${ a === area ? ' is-active' : '' }" ${ goTo( a.items[ 0 ] ) } aria-label="${ esc( a.label ) }" title="${ esc( a.label ) }">${ outline( a.key ) }</button>` ).join( '' ) }
					<button type="button" class="aad-tool aad-theme" data-action="shell-theme" aria-pressed="${ dark }" aria-label="${ esc( __( 'Dark Appearance', 'aegis-ads' ) ) }">${ outline( dark ? 'sun' : 'moon' ) }</button>
				</div>
				<nav class="aad-nav" aria-label="${ esc( __( 'Aegis Ads Sections', 'aegis-ads' ) ) }">
					<div class="aad-navhead"><span>${ esc( area.label ) }</span><button type="button" class="aad-tool" data-action="shell-nav" aria-expanded="${ ! root.classList.contains( 'is-nav-closed' ) }" aria-label="${ esc( __( 'Show Section Names', 'aegis-ads' ) ) }">${ outline( 'panel' ) }</button></div>
					${ area.items.map( ( entry ) => `<button type="button" class="aad-link" ${ goTo( entry ) } title="${ esc( entry.label ) }"${ entry === current ? ' aria-current="page"' : '' }>${ outline( iconFor( entry ) ) }<span>${ esc( entry.label ) }${ entry.pro ? proBadge( true ) : '' }</span></button>` ).join( '' ) }
				</nav>
				<div class="aad-page">
					<ol class="aad-crumbs">${ crumbs.map( ( crumb, i ) => `<li${ i === crumbs.length - 1 ? ' aria-current="page"' : '' }>${ esc( crumb ) }</li>` ).join( '' ) }</ol>
					<h2 class="aad-title">${ esc( current.label ) }</h2>
					${ ! slot && note ? `<div class="aad-banner">${ outline( 'info' ) }<div><strong>${ esc( note[ 0 ] ) }</strong><p>${ esc( note[ 1 ] ) }</p></div></div>` : '' }
					${ content }
				</div>`;
		}

		// As in Aegis Press: a long admin menu makes the page taller than the window, so reach its foot.
		function fillHeight() {
			const menu = document.getElementById( 'adminmenuwrap' );
			const bar = document.getElementById( 'wpadminbar' );
			root.style.minHeight = '';

			if ( ! menu || ! menu.offsetHeight ) {
				return;
			}

			const top = root.getBoundingClientRect().top + window.scrollY;
			const foot = ( bar ? bar.offsetHeight : 0 ) + menu.offsetHeight;

			if ( foot - top > root.offsetHeight ) {
				root.style.minHeight = foot - top + 'px';
			}
		}

		function showSettingsSection() {
			root.querySelectorAll( '.aad-settings-section' ).forEach( ( section ) => section.classList.toggle( 'is-active', section.id === state.section ) );
		}

		function toggleAppearance( name, key ) {
			const on = root.classList.toggle( name );

			try {
				window.localStorage.setItem( key, on ? '1' : '' );

				if ( name === 'is-dark' ) {
					window.localStorage.setItem( 'aegisAdminTheme', on ? 'dark' : 'light' );
				} else {
					window.localStorage.setItem( 'aegisAdminNavClosed', on ? '1' : '' );
				}
			} catch ( error ) {}
		}

		function restoreAppearance() {
			root.classList.add( 'aad-shell', 'aegis-app-tokens' );

			try {
				// Appearance is shared with the other Aegis screens; the Ads keys are the older ones.
				const theme = window.localStorage.getItem( 'aegisAdminTheme' );
				const closed = window.localStorage.getItem( 'aegisAdminNavClosed' );
				root.classList.toggle( 'is-dark', theme === null ? window.localStorage.getItem( 'aegisAdsDark' ) === '1' : theme === 'dark' );
				root.classList.toggle( 'is-nav-closed', ( closed === null ? window.localStorage.getItem( 'aegisAdsNavClosed' ) : closed ) === '1' );
			} catch ( error ) {}
		}

		/**
		 * Redrawing replaces the markup, which would drop keyboard focus to the top of
		 * the page. Put it back on the same control, or on the view's heading when the
		 * control is gone.
		 */
		function keepFocus( draw ) {
			const was = document.activeElement;

			if ( ! was || was === root || ! root.contains( was ) ) {
				draw();
				return;
			}

			const marks = Array.from( was.attributes ).filter( ( a ) => a.name.startsWith( 'data-' ) || [ 'name', 'aria-label' ].includes( a.name ) || ( a.name === 'value' && was.type === 'radio' ) );
			const selector = was.id
				? '#' + window.CSS.escape( was.id )
				: was.tagName.toLowerCase() + marks.map( ( a ) => `[${ a.name }="${ window.CSS.escape( a.value ) }"]` ).join( '' );
			const index = Array.from( root.querySelectorAll( selector ) ).indexOf( was );
			const caret = was.selectionStart;

			draw();

			if ( document.activeElement === was ) {
				return;
			}

			let next = was.isConnected ? was : root.querySelectorAll( selector )[ index ];

			if ( ! next ) {
				next = root.querySelector( '.aad-view h2' );
				next?.setAttribute( 'tabindex', '-1' );
			}

			next?.focus( { preventScroll: true } );

			if ( typeof caret === 'number' && typeof next?.selectionStart === 'number' ) {
				next.setSelectionRange( caret, caret );
			}
		}

		function render() {
			keepFocus( drawShell );
		}

		function drawShell() {
			normalizeScope();

			if ( ! settingsSections().some( ( entry ) => entry.section === state.section ) ) {
				state.section = 'general';
			}

			const wide = ! SIDEBAR.includes( state.tab ) || ( state.tab === 'groups' && ! config.pro );

			parkSettings();

			// Every tool here is refused to the Ads Manager role, so the role gets no Tools menu.
			const tools = ! config.canManage ? '' : ui.menu( {
				label: __( 'Tools', 'aegis-ads' ),
				icon: 'admin-tools',
				items: [
					{ action: 'import', icon: 'upload', label: __( 'Import', 'aegis-ads' ), desc: __( 'A .json backup, or the sample ads shipped with the plugin.', 'aegis-ads' ) },
					{ action: 'export', icon: 'download', label: __( 'Export', 'aegis-ads' ), desc: __( 'Ads, placements, advertisers, campaigns, and groups from this site.', 'aegis-ads' ) },
					'-',
					{ action: 'setup', icon: 'welcome-learn-more', label: __( 'Setup Wizard', 'aegis-ads' ), desc: __( 'Run the guided setup again.', 'aegis-ads' ) },
					{ action: 'reset', danger: true, icon: 'warning', label: __( 'Reset Ads…', 'aegis-ads' ), desc: __( 'Remove every ad, advertiser, campaign, and group, and start again.', 'aegis-ads' ) },
				],
			} );
			// Views render into .aad-view (display: contents), so the save bar stays put when only the view is redrawn.
			const savebar = needsSave()
				? `<div class="aegis-ui-savebar"><span class="aegis-ui-status" role="status"></span><button type="button" class="button button-primary aegis-ui-btn" data-action="save">${ icon( 'saved' ) } ${ esc( __( 'Save', 'aegis-ads' ) ) }</button></div>`
				: '';

			// Main action, like Open Site Editor on the Dashboard: a new ad of the first type.
			const firstType = config.adTypes && config.adTypes.length ? config.adTypes[ 0 ].key : '';
			const addAd = firstType
				? `<button type="button" class="button button-primary aegis-ui-btn" data-action="new-ad" data-type="${ esc( firstType ) }">${ icon( 'plus-alt2' ) } ${ esc( __( 'Add Ad', 'aegis-ads' ) ) }</button>`
				: '';

			root.innerHTML = shell( ui.frame( {
				scope: scopePicker(),
				actions: tools + addAd,
				canvas: `<div class="aad-view"></div>${ savebar }`,
				panel: wide ? '' : ' ', // renderSidebar() fills it.
				panelLabel: __( 'Add Items', 'aegis-ads' ),
			} ) );

			const panel = root.querySelector( '.aegis-ui-panel' );

			if ( panel ) {
				panel.classList.add( 'has-tabs' );
			}

			root.classList.toggle( 'is-settings', state.tab === 'settings' );
			showDirty();
			renderScopeList();
			renderCanvas();
			renderSidebar();
			fillHeight();
		}

		function renderCanvas() {
			keepFocus( drawCanvas );
		}

		function drawCanvas() {
			const canvas = root.querySelector( '.aad-view' );

			if ( ! canvas ) {
				return;
			}

			if ( state.tab === 'settings' ) {
				const panel = document.querySelector( '.aegis-ads-settings-page' );

				if ( panel ) {
					canvas.replaceChildren( panel );
					showSettingsSection();
				}

				return;
			}

			const views = { overview, ads: adsView, placements: placementsView, groups: groupsView, networks: networksView, advertisers: advertisersView, packages: packagesView, adstxt: adsTxtView, insights: insightsView };
			canvas.innerHTML = views[ state.tab ]();
			mountCharts();

			if ( state.tab === 'overview' ) {
				drawSetup();
			}

			// Only administrators can save ads.txt, so for everyone else it is read-only.
			if ( state.tab === 'adstxt' && ! config.canManage ) {
				const grid = canvas.querySelector( '.aad-adstxt' );
				canvas.querySelector( '[data-action="adstxt-save"]' )?.remove();
				grid?.querySelectorAll( 'input, textarea, select, button' ).forEach( ( field ) => {
					field.disabled = true;
				} );
				grid?.insertAdjacentHTML( 'beforebegin', `<div class="aegis-ui-notice">${ icon( 'lock' ) }<p>${ esc( __( 'Only an administrator can change ads.txt.', 'aegis-ads' ) ) }</p></div>` );
			}

			if ( state.tab === 'insights' ) {
				mountPeriod();
				loadInsights();
			}
		}

		function mountPeriod() {
			const i = state.insights;

			window.aegisChart?.period( root.querySelector( '.aad-period' ), {
				from: i.from || i.data?.from,
				to: i.to || i.data?.to,
				text: chartText(),
				onChange( from, to, days ) {
					i.days = days || i.days;
					i.from = days ? '' : from;
					i.to = days ? '' : to;
					loadInsights();
				},
			} );
		}

		let canvasTimer = null;
		const refreshCanvas = () => {
			window.clearTimeout( canvasTimer );
			canvasTimer = window.setTimeout( renderCanvas, 250 );
		};

		function renderSidebar() {
			keepFocus( drawSidebar );
		}

		function drawSidebar() {
			const sidebar = root.querySelector( '.aegis-ui-panel' );

			if ( ! sidebar ) {
				return;
			}

			const item = selectedItem();
			const panel = item ? state.panel : 'add';
			const tabs = [
				{ key: 'add', label: __( 'Add Items', 'aegis-ads' ) },
				{ key: 'settings', label: __( 'Item Settings', 'aegis-ads' ) },
			];

			sidebar.innerHTML = `${ ui.panelTabs( tabs, panel ) }
				<div class="aegis-ui-panel-body">${ panel === 'add' ? palette() : item ? itemSettings( item ) : `<div class="aegis-ui-panel-empty">${ icon( 'admin-generic' ) }<p>${ esc( __( 'Select an item to edit its settings.', 'aegis-ads' ) ) }</p></div>` }</div>`;

			if ( panel === 'settings' && item && item.kind === 'ad' && ( item.obj.type === 'block' || item.obj.type === 'html' ) ) {
				loadPreview( item.obj );
			}
		}

		function overview() {
			const d = state.data;
			const t = d.overview.totals;
			const p = d.overview.previous;
			const active = d.ads.filter( ( a ) => a.status === 'publish' ).length;
			const placementsOn = d.placements.filter( ( pl ) => pl.enabled === '1' && pl.ad );
			const networksOn = d.networks.filter( ( n ) => n.active );
			const top = [ ...d.ads ].sort( ( a, b ) => b.stats.impressions - a.stats.impressions ).slice( 0, 5 );
			const kit = d.mediaKit;

			const steps = [
				[ active > 0 || networksOn.length > 0, __( 'Create an ad or connect a network', 'aegis-ads' ), __( 'Image, text, block, and HTML ads, or units from Google Ad Manager, AdSense, and more.', 'aegis-ads' ), 'ads' ],
				[ placementsOn.length > 0, __( 'Turn on a Placement', 'aegis-ads' ), __( 'Choose where ads show: header, in articles, between posts, sticky footer, and more.', 'aegis-ads' ), 'placements' ],
				[ d.adsTxt.settings.enabled === '1', __( 'Publish ads.txt', 'aegis-ads' ), __( 'Networks pay only for inventory listed in your ads.txt.', 'aegis-ads' ), 'adstxt' ],
				[ null, __( 'Add ad slots to your templates', 'aegis-ads' ), __( 'Insert the "Ads: Ad Slots" patterns in the Site Editor, or place Ad Slot blocks anywhere.', 'aegis-ads' ), 'patterns' ],
				[ !! kit.id, __( 'Create a Media Kit', 'aegis-ads' ), __( 'An "Advertise with us" page for direct sales.', 'aegis-ads' ), 'mediakit' ],
			];

			// The ad slot step cannot be detected, so it is left out of the count and never marked as next.
			const tracked = steps.filter( ( [ done ] ) => done !== null );
			const next = steps.findIndex( ( [ done ] ) => done === false );
			const stepButton = ( target, i ) => {
				const css = i === next ? 'button button-primary aegis-ui-btn' : 'button-link';

				if ( target === 'patterns' ) {
					return `<a class="${ css }" href="${ esc( config.patternsUrl ) }">${ esc( __( 'Open', 'aegis-ads' ) ) }</a>`;
				}

				if ( target === 'mediakit' ) {
					return kit.id ? '' : `<button type="button" class="${ css }" data-action="media-kit">${ esc( __( 'Create', 'aegis-ads' ) ) }</button>`;
				}

				return `<button type="button" class="${ css }" data-action="tab" data-tab="${ esc( target ) }">${ esc( __( 'Open', 'aegis-ads' ) ) }</button>`;
			};

			return `
				${ state.onboarding ? '<section class="aegis-ui-card aegis-ui-card--wide aad-onboarding" data-onboarding tabindex="-1"></section>' : '' }
				${
					d.ads.length || state.onboarding || ! config.canManage
						? ''
						: `<section class="aegis-ui-card aegis-ui-card--wide"><div class="aegis-ui-card-head"><div><h3>${ icon( 'upload' ) } ${ esc( __( 'Start with Ads', 'aegis-ads' ) ) }</h3><p>${ esc( __( 'Import sample ads, or bring a backup from another site.', 'aegis-ads' ) ) }</p></div></div><div class="aegis-ui-card-body">${ startChoices() }</div></section>`
				}
				${ ui.stats( [
					{ label: __( 'Impressions', 'aegis-ads' ), value: num( t.impressions ), metaHtml: ui.trend( t.impressions, p.impressions ) },
					{ label: __( 'Viewable', 'aegis-ads' ), value: num( t.viewable ), metaHtml: ui.trend( t.viewable, p.viewable ) },
					{ label: __( 'Clicks', 'aegis-ads' ), value: num( t.clicks ), metaHtml: ui.trend( t.clicks, p.clicks ) },
					{ label: __( 'Click-through Rate', 'aegis-ads' ), value: pct( t.ctr ) },
				] ) }
				<div class="aegis-ui-grid">
					<section class="aegis-ui-card aegis-ui-card--wide">
						<div class="aegis-ui-card-head"><div><h3>${ icon( 'chart-bar' ) } ${ esc( __( 'Last 30 Days', 'aegis-ads' ) ) }</h3><p>${ esc( __( 'Impressions per day across all ads and networks.', 'aegis-ads' ) ) }</p></div><button type="button" class="button aegis-ui-btn" data-action="tab" data-tab="insights">${ esc( __( 'Open Insights', 'aegis-ads' ) ) }</button></div>
						<div class="aegis-ui-card-body">${ chart( d.overview.daily ) }</div>
					</section>
					<section class="aegis-ui-card">
						<div class="aegis-ui-card-head"><div><h3>${ icon( 'yes-alt' ) } ${ esc( __( 'Onboarding', 'aegis-ads' ) ) }</h3><p>${ esc( sprintf( /* translators: 1: steps done, 2: steps in total */ __( '%1$d of %2$d steps done.', 'aegis-ads' ), tracked.filter( ( [ done ] ) => done ).length, tracked.length ) ) }</p></div>${
							config.canManage ? `<button type="button" class="button aegis-ui-btn" data-action="setup">${ esc( __( 'Setup Wizard', 'aegis-ads' ) ) }</button>` : ''
						}</div>
						<div class="aegis-ui-card-body"><ol class="aegis-ui-steps">${ steps
							.map(
								( [ done, title, help, target ], i ) =>
									`<li class="${ done ? 'is-done' : '' }"><span class="aegis-ui-step-dot">${ done ? icon( 'yes' ) : i + 1 }</span><span><strong>${ esc( title ) }</strong><small>${ esc( help ) }</small></span>${ stepButton( target, i ) }</li>`
							)
							.join( '' ) }</ol></div>
					</section>
					<section class="aegis-ui-card">
						<div class="aegis-ui-card-head"><div><h3>${ icon( 'star-filled' ) } ${ esc( __( 'Top Ads', 'aegis-ads' ) ) }</h3><p>${ esc( __( 'By impressions, last 30 days.', 'aegis-ads' ) ) }</p></div></div>
						<div class="aegis-ui-card-body">${
							top.length && top[ 0 ].stats.impressions
								? `<ul class="aegis-ui-list">${ top
										.map( ( a ) => `<li><span>${ esc( a.title ) }</span><em>${ num( a.stats.impressions ) } · ${ pct( a.stats.ctr ) }</em></li>` )
										.join( '' ) }</ul>`
								: `<p class="aegis-ui-muted">${ esc( __( 'No impressions yet. Numbers appear here once ads are live.', 'aegis-ads' ) ) }</p>`
						}</div>
					</section>
					<section class="aegis-ui-card">
						<div class="aegis-ui-card-head"><div><h3>${ icon( 'layout' ) } ${ esc( __( 'Live Placements', 'aegis-ads' ) ) }</h3></div><button type="button" class="button-link" data-action="tab" data-tab="placements">${ esc( __( 'Manage', 'aegis-ads' ) ) }</button></div>
						<div class="aegis-ui-card-body">${
							placementsOn.length
								? `<ul class="aegis-ui-list">${ placementsOn.map( ( pl ) => `<li><span>${ esc( pl.name ) }</span><em>${ esc( refLabel( pl.ad ) ) }</em></li>` ).join( '' ) }</ul>`
								: `<p class="aegis-ui-muted">${ esc( __( 'No placement is on yet.', 'aegis-ads' ) ) }</p>`
						}</div>
					</section>
					<section class="aegis-ui-card">
						<div class="aegis-ui-card-head"><div><h3>${ icon( 'networking' ) } ${ esc( __( 'Networks', 'aegis-ads' ) ) }</h3></div><button type="button" class="button-link" data-action="tab" data-tab="networks">${ esc( __( 'Manage', 'aegis-ads' ) ) }</button></div>
						<div class="aegis-ui-card-body">${
							networksOn.length
								? `<ul class="aegis-ui-list">${ networksOn.map( ( n ) => `<li><span>${ esc( n.label ) }</span><span class="aegis-ui-pill aegis-ui-pill--ok">${ esc( __( 'On', 'aegis-ads' ) ) }</span></li>` ).join( '' ) }</ul>`
								: `<p class="aegis-ui-muted">${ esc( __( 'No network connected. Your own ads work without one.', 'aegis-ads' ) ) }</p>`
						}</div>
					</section>
					<section class="aegis-ui-card">
						<div class="aegis-ui-card-head"><div><h3>${ icon( 'media-document' ) } ${ esc( __( 'Media Kit', 'aegis-ads' ) ) }</h3><p>${ esc( __( 'An "Advertise with us" page. Add the Ad Packages block where the rate card should list packages for sale.', 'aegis-ads' ) ) }</p></div></div>
						<div class="aegis-ui-card-body">${
							kit.id
								? `<p>${ kit.status === 'publish' ? `<span class="aegis-ui-pill aegis-ui-pill--ok">${ esc( __( 'Published', 'aegis-ads' ) ) }</span>` : `<span class="aegis-ui-pill aegis-ui-pill--warn">${ esc( __( 'Draft', 'aegis-ads' ) ) }</span> ${ esc( __( 'Review the page, then publish it.', 'aegis-ads' ) ) }` }</p>
									<p class="aegis-ui-inline"><a class="button aegis-ui-btn" href="${ esc( kit.edit_url ) }">${ icon( 'edit' ) } ${ esc( kit.status === 'publish' ? __( 'Edit Page', 'aegis-ads' ) : __( 'Review Draft Page', 'aegis-ads' ) ) }</a>${ kit.status === 'publish' ? ` <a class="button aegis-ui-btn" href="${ esc( kit.view_url ) }" target="_blank" rel="noopener">${ icon( 'external' ) } ${ esc( __( 'View', 'aegis-ads' ) ) }</a>` : '' }</p>`
								: `<button type="button" class="button button-primary aegis-ui-btn" data-action="media-kit">${ icon( 'plus-alt2' ) } ${ esc( __( 'Create Media Kit Page', 'aegis-ads' ) ) }</button>`
						}</div>
					</section>
					${
						config.pro
							? ''
							: `<section class="aegis-ui-card aegis-ui-card--wide"><div class="aegis-ui-card-head"><div><h3>${ icon( 'star-filled' ) } ${ esc( __( 'More with Aegis Pro', 'aegis-ads' ) ) }${ proBadge() }</h3><p>${ esc(
									__( 'Ad refresh, rotation and A/B tests, schedules, country targeting and frequency caps, click-fraud protection, ad-block recovery, Prebid.js and Amazon header bidding, full Insights with exports and email reports, and shareable advertiser reports.', 'aegis-ads' )
							  ) }</p></div><a class="button aegis-ui-btn" href="${ esc( config.licenseUrl ) }">${ esc( __( 'Get Aegis Pro', 'aegis-ads' ) ) }</a></div><div class="aegis-ui-card-body"></div></section>`
					}
				</div>`;
		}

		function adsView() {
			const all = scopedAds();

			if ( ! all.length ) {
				if ( ! state.data.ads.length ) {
					return `<div class="aegis-ui-empty"><div class="aegis-ui-icon">${ icon( 'megaphone' ) }</div><h2>${ esc( __( 'Create Your First Ad', 'aegis-ads' ) ) }</h2><p>${ esc(
						config.canManage ? __( 'Import sample ads, import a backup, or pick an ad type in the panel on the right.', 'aegis-ads' ) : __( 'Pick an ad type in the panel on the right.', 'aegis-ads' )
					) }</p>${ startChoices() }</div>`;
				}

				return `<div class="aegis-ui-empty"><div class="aegis-ui-icon">${ icon( 'megaphone' ) }</div><h2>${ esc( sprintf( /* translators: %s: advertiser or campaign name */ __( 'No ads for %s', 'aegis-ads' ), scopeLabel() ) ) }</h2><p>${ esc(
					__( 'Create one in the panel on the right. It is assigned to the advertiser or campaign selected above.', 'aegis-ads' )
				) }</p></div>`;
			}

			const filters = [
				[ 'all', __( 'All', 'aegis-ads' ) ],
				[ 'publish', __( 'Active', 'aegis-ads' ) ],
				[ 'draft', __( 'Paused', 'aegis-ads' ) ],
				...config.adTypes.map( ( t ) => [ t.key, t.label ] ),
			];
			const q = state.query.toLowerCase();
			const list = all.filter( ( a ) => {
				const f = state.adFilter;
				const matches = f === 'all' || ( f === 'publish' ? a.status === 'publish' : f === 'draft' ? a.status !== 'publish' : a.type === f );
				return matches && ( ! q || a.title.toLowerCase().includes( q ) );
			} );
			const active = all.filter( ( a ) => a.status === 'publish' ).length;
			const impressions = all.reduce( ( s, a ) => s + a.stats.impressions, 0 );
			const clicks = all.reduce( ( s, a ) => s + a.stats.clicks, 0 );

			return `
				${ ui.head( { icon: 'megaphone', title: __( 'Ads', 'aegis-ads' ), desc: __( 'Your own ads and network units. Numbers are for the last 30 days.', 'aegis-ads' ) } ) }
				${ ui.stats( [
					{ label: __( 'Ads', 'aegis-ads' ), value: num( all.length ) },
					{ label: __( 'Active', 'aegis-ads' ), value: num( active ) },
					{ label: __( 'Impressions', 'aegis-ads' ), value: num( impressions ) },
					{ label: __( 'Click-through Rate', 'aegis-ads' ), value: pct( impressions ? ( clicks / impressions ) * 100 : 0, 1 ) },
				] ) }
				<div class="aegis-ui-filters">
					${ filters.map( ( [ key, label ] ) => `<button type="button" class="aegis-ui-filter${ state.adFilter === key ? ' is-active' : '' }" data-action="ad-filter" data-filter="${ esc( key ) }">${ esc( label ) }</button>` ).join( '' ) }
					<input type="search" class="aegis-ui-input" data-action="search" value="${ esc( state.query ) }" placeholder="${ esc( __( 'Search Ads', 'aegis-ads' ) ) }" aria-label="${ esc( __( 'Search Ads', 'aegis-ads' ) ) }">
				</div>
				<div class="aegis-ui-card aad-group-box"><ul class="aad-rows">${ list.length ? list.map( adRow ).join( '' ) : `<li class="aad-empty-row">${ esc( __( 'No ads match.', 'aegis-ads' ) ) }</li>` }</ul></div>`;
		}

		function adRow( a ) {
			const type = typeOf( a.type );
			const selected = state.selected && state.selected.kind === 'ad' && state.selected.id === a.id;
			const adv = a.advertiser ? findAdvertiser( a.advertiser ) : null;
			const sub = [ a.type === 'network' && network( a.network ) ? network( a.network ).label : type.label, sizeLabel( a.size ), adv ? adv.name : '' ].filter( Boolean ).join( ' · ' );

			return `<li class="aad-row${ selected ? ' is-selected' : '' }">
				<button type="button" class="aad-row-main" data-action="select" data-kind="ad" data-id="${ a.id }">
					<span class="aad-thumb">${ a.thumb ? `<img src="${ esc( a.thumb ) }" alt="">` : icon( type.icon ) }</span>
					<span class="aad-row-text"><strong>${ esc( a.title || __( '(no title)', 'aegis-ads' ) ) }</strong><small>${ esc( sub ) }</small></span>
				</button>
				<span class="aad-row-meta"><span><b>${ num( a.stats.impressions ) }</b> ${ esc( __( 'impr.', 'aegis-ads' ) ) }</span><span><b>${ pct( a.stats.ctr ) }</b> ${ esc( __( 'CTR', 'aegis-ads' ) ) }</span></span>
				<span class="aegis-ui-pill ${ a.status === 'publish' ? 'aegis-ui-pill--ok' : 'aegis-ui-pill--warn' }">${ esc( a.status === 'publish' ? __( 'Active', 'aegis-ads' ) : __( 'Paused', 'aegis-ads' ) ) }</span>
				${ state.dirty.ads.has( a.id ) ? `<span class="aegis-ui-pill aegis-ui-pill--info">${ esc( __( 'Edited', 'aegis-ads' ) ) }</span>` : '' }
				<span class="aad-row-actions">
					${ a.type === 'block' ? `<a class="aegis-ui-icon-btn" href="${ esc( a.edit_url ) }" title="${ esc( __( 'Edit in Editor', 'aegis-ads' ) ) }">${ icon( 'edit' ) }</a>` : '' }
					<button type="button" class="aegis-ui-icon-btn" data-action="duplicate-ad" data-id="${ a.id }" title="${ esc( __( 'Duplicate', 'aegis-ads' ) ) }">${ icon( 'admin-page' ) }</button>
					<button type="button" class="aegis-ui-icon-btn" data-action="delete-ad" data-id="${ a.id }" title="${ esc( __( 'Move to Trash', 'aegis-ads' ) ) }">${ icon( 'trash' ) }</button>
				</span>
			</li>`;
		}

		function adSettings( a ) {
			const type = typeOf( a.type );
			const unitNetworks = state.data.networks.filter( ( n ) => n.kind === 'units' );
			const net = network( a.network );
			const campaigns = state.data.campaigns.filter( ( c ) => ! a.advertiser || ! c.advertiser || c.advertiser === Number( a.advertiser ) );
			let body = '';

			if ( a.type === 'image' ) {
				body += `<div class="aegis-ui-field"><span>${ esc( __( 'Image', 'aegis-ads' ) ) }</span><div class="aad-image-pick">${ a.image_url ? `<img src="${ esc( a.thumb || a.image_url ) }" alt="">` : '' }<span class="aegis-ui-inline"><button type="button" class="button aegis-ui-btn" data-action="pick-image">${ icon( 'format-image' ) } ${ esc( a.image_url ? __( 'Replace Image', 'aegis-ads' ) : __( 'Choose Image', 'aegis-ads' ) ) }</button></span></div></div>`;
				body += field( __( 'Alt Text', 'aegis-ads' ), input( 'alt', a.alt ), __( 'Describe the ad for screen readers, e.g. "Spring sale: 20% off at Example Store".', 'aegis-ads' ) );
			}

			if ( a.type === 'text' ) {
				body += field( __( 'Headline', 'aegis-ads' ), input( 'headline', a.headline ) );
				body += field( __( 'Text', 'aegis-ads' ), textarea( 'body', a.body, 'rows="3"' ) );
				body += field( __( 'Button Text', 'aegis-ads' ), input( 'cta', a.cta, `placeholder="${ esc( __( 'Learn more', 'aegis-ads' ) ) }"` ) );
			}

			if ( a.type === 'image' || a.type === 'text' ) {
				body += field( __( 'Link', 'aegis-ads' ), input( 'url', a.url, 'type="url" placeholder="https://"' ), __( 'Amazon links get your Associates tag when the Affiliate network is on.', 'aegis-ads' ) );
				body += check( 'new_tab', a.new_tab, __( 'Open in a New Tab', 'aegis-ads' ) );
				body += check( 'sponsored', a.sponsored, __( 'Mark the link as sponsored (rel="sponsored")', 'aegis-ads' ) );
				body += check( 'nofollow', a.nofollow, __( 'Add Nofollow (Rel="nofollow")', 'aegis-ads' ) );
				body += check( 'cloak', a.cloak, __( 'Hide the Destination', 'aegis-ads' ) );
				body += `<p class="aegis-ui-muted">${ esc( __( 'A hidden destination links to this site, which then sends the visitor on. The click is counted here.', 'aegis-ads' ) ) }</p>`;
				body += '<div style="height:12px"></div>';
			}

			if ( a.type === 'html' || a.type === 'block' ) {
				body += check( 'link_all', a.link_all, __( 'Make the Whole Ad a Link', 'aegis-ads' ) );
				body += field( __( 'Link', 'aegis-ads' ), input( 'url', a.url, 'type="url" placeholder="https://"' ), __( 'Leave empty to use the first link in the ad. Opens in a new tab and is marked as sponsored, as set below.', 'aegis-ads' ) );
				body += check( 'new_tab', a.new_tab, __( 'Open in a New Tab', 'aegis-ads' ) );
				body += check( 'sponsored', a.sponsored, __( 'Mark the link as sponsored (rel="sponsored")', 'aegis-ads' ) );
			}

			if ( a.type === 'html' ) {
				body += field( __( 'Ad Code', 'aegis-ads' ), textarea( 'html', a.html, 'class="aegis-ui-input aad-code" spellcheck="false"' ), __( 'HTML and scripts from an ad server, affiliate program, or sponsor. It runs as is on your site.', 'aegis-ads' ) );
			}

			if ( a.type === 'php' ) {
				body += config.phpAllowed
					? field( __( 'PHP', 'aegis-ads' ), textarea( 'php', a.php, 'class="aegis-ui-input aad-code" spellcheck="false" rows="8"' ), __( 'Prints the ad. Start the code with <?php, or it shows on the page as text. It runs on the site, and only an administrator can change it.', 'aegis-ads' ) )
					: `<div class="aegis-ui-notice aegis-ui-notice--warn">${ icon( 'warning' ) }<p>${ esc( __( 'PHP ads need Aegis Pro. Only an administrator can save them, and only when file editing is allowed on the site.', 'aegis-ads' ) ) }</p></div>`;
			}

			if ( a.type === 'block' ) {
				body += `<div class="aad-preview" data-preview="${ a.id }"><span class="spinner is-active" style="float:none"></span></div>`;
				body += `<p><a class="button button-primary aegis-ui-btn" href="${ esc( a.edit_url ) }">${ icon( 'edit' ) } ${ esc( __( 'Design in the Block Editor', 'aegis-ads' ) ) }</a></p>`;
				body += `<p class="aegis-ui-muted">${ esc( __( 'Use any blocks, or start from the "Ads: Block Ads" patterns. Links inside the ad count as clicks.', 'aegis-ads' ) ) }</p><div style="height:12px"></div>`;
			}

			if ( a.type === 'network' ) {
				body += field(
					__( 'Network', 'aegis-ads' ),
					selectBox( 'network', a.network, [ { value: '', label: __( '— Choose a Network —', 'aegis-ads' ) }, ...unitNetworks.map( ( n ) => ( { value: n.key, label: n.label + ( n.active ? '' : ' — ' + __( 'off', 'aegis-ads' ) ) } ) ) ], 'data-rerender="1"' )
				);

				if ( net && ! net.active ) {
					body += `<div class="aegis-ui-notice aegis-ui-notice--warn">${ icon( 'warning' ) }<p>${ esc( __( 'This network is off. Turn it on and set it up in Networks, or the unit will not show.', 'aegis-ads' ) ) } <button type="button" class="button-link" data-action="tab" data-tab="networks">${ esc( __( 'Open Networks', 'aegis-ads' ) ) }</button></p></div>`;
				}

				if ( net ) {
					Object.entries( net.unit ).forEach( ( [ key, def ] ) => {
						const value = ( a.unit || {} )[ key ] || '';
						const control =
							def.type === 'select'
								? selectBox( 'unit.' + key, value, Object.entries( def.options ).map( ( [ v, l ] ) => ( { value: v, label: l } ) ) )
								: input( 'unit.' + key, value, `placeholder="${ esc( def.placeholder || '' ) }"${ def.type === 'number' ? ' type="number" min="1"' : '' }` );
						body += field( def.label, control, def.help || '' );
					} );
				}

				if ( a.network === 'gam' ) {
					body += field( __( 'Key Values', 'aegis-ads' ), textarea( 'gam_keys', a.gam_keys, 'class="aegis-ui-input aad-code" rows="3" spellcheck="false"' ), __( 'One key=value per line, sent to this Google Ad Manager slot besides the refresh key.', 'aegis-ads' ) );
				}
			}

			body += field( __( 'Size', 'aegis-ads' ), selectBox( 'size', a.size, config.sizes ), a.type === 'network' ? __( 'Reserves space before the network fills the slot.', 'aegis-ads' ) : '' );

			body += `<details class="aad-fieldset">
				<summary>${ esc( __( 'Custom Code', 'aegis-ads' ) ) }</summary>
				${ field( __( 'CSS', 'aegis-ads' ), textarea( 'css', a.css, 'class="aegis-ui-input aad-code" rows="4" spellcheck="false"' ), __( 'Printed with this ad. Use .aegis-ad to target it.', 'aegis-ads' ) ) }
				${ config.unfiltered
					? field( __( 'JavaScript', 'aegis-ads' ), textarea( 'js', a.js, 'class="aegis-ui-input aad-code" rows="4" spellcheck="false"' ), __( 'Runs with this ad. Only someone who can publish unfiltered HTML can change it.', 'aegis-ads' ) )
					: `<p class="aegis-ui-muted">${ esc( __( 'JavaScript on an ad can be saved by a user who can publish unfiltered HTML.', 'aegis-ads' ) ) }</p>` }
			</details>`;

			const advertisers = [ { value: '0', label: __( 'None (House Ad)', 'aegis-ads' ) }, ...state.data.advertisers.map( ( x ) => ( { value: x.id, label: x.name } ) ) ];
			const campaignOptions = [ { value: '0', label: __( 'No Campaign', 'aegis-ads' ) }, ...campaigns.map( ( c ) => ( { value: c.id, label: c.name } ) ) ];

			const schedule = `
				<details class="aad-fieldset"${ a.start || a.end ? ' open' : '' }>
					<summary>${ esc( __( 'Schedule', 'aegis-ads' ) ) }</summary>
					<div class="aad-field-row">
						${ field( __( 'Start', 'aegis-ads' ), input( 'start', a.start, 'type="datetime-local"' ) ) }
						${ field( __( 'End', 'aegis-ads' ), input( 'end', a.end, 'type="datetime-local"' ) ) }
					</div>
				</details>`;

			const delivery = `
				<details class="aad-fieldset${ config.pro ? '' : ' is-locked' }"${ Number( a.cap_session ) || Number( a.cap_day ) || a.countries ? ' open' : '' }>
					<summary>${ esc( __( 'Delivery', 'aegis-ads' ) ) }${ proBadge() }</summary>
					${ proLock( __( 'Places, visitor rules, frequency caps, and delivery limits come with Aegis Pro.', 'aegis-ads' ) ) }
					<div class="aad-field-row">
						${ field( __( 'Max per Visit', 'aegis-ads' ), input( 'cap_session', a.cap_session || '', 'type="number" min="0" placeholder="∞"' ) ) }
						${ field( __( 'Max per Day', 'aegis-ads' ), input( 'cap_day', a.cap_day || '', 'type="number" min="0" placeholder="∞"' ) ) }
					</div>
					${ field(
						__( 'Countries', 'aegis-ads' ),
						`<div class="aad-field-row">${ selectBox( 'country_mode', a.country_mode, [
							{ value: 'include', label: __( 'Only in', 'aegis-ads' ) },
							{ value: 'exclude', label: __( 'Everywhere except', 'aegis-ads' ) },
						] ) }${ input( 'countries', a.countries, 'placeholder="US, CA, GB"' ) }</div>`,
						__( 'Two-letter codes. Needs a country header from your host or CDN, such as Cloudflare.', 'aegis-ads' )
					) }
					${ field(
						__( 'Cities', 'aegis-ads' ),
						`<div class="aad-field-row">${ selectBox( 'city_mode', a.city_mode, [
							{ value: 'include', label: __( 'Only in', 'aegis-ads' ) },
							{ value: 'exclude', label: __( 'Everywhere except', 'aegis-ads' ) },
						] ) }${ input( 'cities', a.cities, 'placeholder="Austin, Denver"' ) }</div>`,
						__( 'City names from a CDN header such as Cloudflare. An unknown city misses an Only in list.', 'aegis-ads' )
					) }
					${ field(
						__( 'Regions', 'aegis-ads' ),
						`<div class="aad-field-row">${ selectBox( 'region_mode', a.region_mode, [
							{ value: 'include', label: __( 'Only in', 'aegis-ads' ) },
							{ value: 'exclude', label: __( 'Everywhere except', 'aegis-ads' ) },
						] ) }${ input( 'regions', a.regions, 'placeholder="TX, CA"' ) }</div>`
					) }
					<div class="aad-field-row">
						${ field( __( 'Within', 'aegis-ads' ), input( 'radius_km', a.radius_km || '', 'type="number" min="0" placeholder="km"' ), __( 'Kilometres of a point. Needs the visitor\'s coordinates from the CDN.', 'aegis-ads' ) ) }
						${ field( __( 'Latitude', 'aegis-ads' ), input( 'radius_lat', a.radius_lat, 'placeholder="30.27"' ) ) }
						${ field( __( 'Longitude', 'aegis-ads' ), input( 'radius_lng', a.radius_lng, 'placeholder="-97.74"' ) ) }
					</div>
					${ field(
						__( 'Browser Language', 'aegis-ads' ),
						`<div class="aad-field-row">${ selectBox( 'language_mode', a.language_mode, [
							{ value: 'include', label: __( 'Only', 'aegis-ads' ) },
							{ value: 'exclude', label: __( 'Not', 'aegis-ads' ) },
						] ) }${ input( 'languages', a.languages, 'placeholder="en, es"' ) }</div>`
					) }
					${ field(
						__( 'User Agent Contains', 'aegis-ads' ),
						`<div class="aad-field-row">${ selectBox( 'user_agent_mode', a.user_agent_mode, [
							{ value: 'include', label: __( 'Must Contain', 'aegis-ads' ) },
							{ value: 'exclude', label: __( 'Must Not Contain', 'aegis-ads' ) },
						] ) }${ input( 'user_agent', a.user_agent, 'placeholder="Mobile"' ) }</div>`
					) }
					${ field( __( 'Visitor', 'aegis-ads' ), selectBox( 'visitor', a.visitor, [
						{ value: '', label: __( 'Anyone', 'aegis-ads' ) },
						{ value: 'new', label: __( 'First Visit', 'aegis-ads' ) },
						{ value: 'returning', label: __( 'Has been here before', 'aegis-ads' ) },
					] ) ) }
					<div class="aad-field-row">
						${ field( __( 'Page Views at Least', 'aegis-ads' ), input( 'pageviews_min', a.pageviews_min || '', 'type="number" min="0"' ) ) }
						${ field( __( 'Page Views at Most', 'aegis-ads' ), input( 'pageviews_max', a.pageviews_max || '', 'type="number" min="0"' ) ) }
					</div>
					<div class="aad-field-row">
						${ field( __( 'Stop After This Many Views', 'aegis-ads' ), input( 'seen_max', a.seen_max || '', 'type="number" min="0"' ), __( 'In this browser, across visits.', 'aegis-ads' ) ) }
						${ field( __( 'Stop After This Many Clicks', 'aegis-ads' ), input( 'clicked_max', a.clicked_max || '', 'type="number" min="0"' ) ) }
					</div>
					<div class="aad-field-row">
						${ field( __( 'Impression Limit', 'aegis-ads' ), input( 'limit_impressions', a.limit_impressions || '', 'type="number" min="0"' ), __( 'Stops the ad after this many impressions in Insights.', 'aegis-ads' ) ) }
						${ field( __( 'Click Limit', 'aegis-ads' ), input( 'limit_clicks', a.limit_clicks || '', 'type="number" min="0"' ) ) }
					</div>
					${ field( __( 'Pacing', 'aegis-ads' ), check( 'pace', a.pace, __( 'Spread the impression limit from the start date to the end date', 'aegis-ads' ) ) ) }
				</details>`;

			const fallbackAds = [
				{ value: '0', label: __( 'None', 'aegis-ads' ) },
				...state.data.ads.filter( ( x ) => x.id !== a.id ).map( ( x ) => ( { value: String( x.id ), label: x.title || __( '(no name)', 'aegis-ads' ) } ) ),
			];

			return `
				<div class="aegis-ui-item-head">${ icon( type.icon ) }<strong>${ esc( type.label ) } ${ esc( __( 'ad', 'aegis-ads' ) ) }</strong>${ switchControl( 'data-action="ad-status"', a.status === 'publish', __( 'Active', 'aegis-ads' ) ) }</div>
				${ field( __( 'Name', 'aegis-ads' ), input( 'title', a.title ) ) }
				${ body }
				${ field( __( 'Advertiser', 'aegis-ads' ), selectBox( 'advertiser', a.advertiser, advertisers, 'data-rerender="1"' ) ) }
				${ field( __( 'Campaign', 'aegis-ads' ), selectBox( 'campaign', a.campaign, campaignOptions ) ) }
				${ schedule }
				${ delivery }
				${ field(
					__( 'Fallback', 'aegis-ads' ),
					selectBox( 'fallback', String( a.fallback || 0 ), fallbackAds ),
					__( 'Shown when this ad is paused, expired, outside its campaign, blocked by country, over a frequency cap, or already on the page. A held-back fallback uses its own fallback.', 'aegis-ads' )
				) }
				${ field(
					__( 'Once per Page', 'aegis-ads' ),
					check( 'once', a.once, __( 'Only the First Spot', 'aegis-ads' ) ),
					__( 'The first placement, cell, or slide on a page shows it. Any later spot on that page shows the fallback, or nothing.', 'aegis-ads' )
				) }
				${ field( __( 'Notes', 'aegis-ads' ), textarea( 'notes', a.notes, 'rows="2"' ), __( 'Only visible to you.', 'aegis-ads' ) ) }
				<div class="aegis-ui-field"><span>${ esc( __( 'Place It Anywhere', 'aegis-ads' ) ) }</span><span class="aad-code-line"><code>[aegis_ad id="${ a.id }"]</code><button type="button" class="aegis-ui-icon-btn" data-action="copy" data-text='[aegis_ad id="${ a.id }"]' title="${ esc( __( 'Copy', 'aegis-ads' ) ) }">${ icon( 'clipboard' ) }</button></span><small>${ esc( __( 'Or use an Ad Slot block, a placement, aegis_ads_ad() in a theme file or Aegis Code Snippet, or an Aegis Hook.', 'aegis-ads' ) ) }</small></div>
				<div class="aegis-ui-item-actions">
					<button type="button" class="button aegis-ui-btn" data-action="duplicate-ad" data-id="${ a.id }">${ icon( 'admin-page' ) } ${ esc( __( 'Duplicate', 'aegis-ads' ) ) }</button>
					<button type="button" class="button aegis-ui-btn aegis-ui-btn--danger" data-action="delete-ad" data-id="${ a.id }">${ icon( 'trash' ) } ${ esc( __( 'Move to Trash', 'aegis-ads' ) ) }</button>
				</div>`;
		}

		async function loadPreview( ad ) {
			const box = root.querySelector( `[data-preview="${ ad.id }"]` );

			if ( ! box ) {
				return;
			}

			try {
				const result = await api( '/ads/' + ad.id + '/preview' );
				box.innerHTML = result.html || `<p class="aegis-ui-muted">${ esc( __( 'This block ad is empty. Design it in the block editor.', 'aegis-ads' ) ) }</p>`;
			} catch ( e ) {
				box.textContent = '';
			}
		}

		async function createAd( type, extra = {} ) {
			setBusy( true );

			try {
				const settings = {};

				if ( state.scope.type === 'advertiser' ) {
					settings.advertiser = state.scope.id;
				}

				if ( state.scope.type === 'campaign' ) {
					const campaign = findCampaign( state.scope.id );
					settings.campaign = state.scope.id;

					if ( campaign && campaign.advertiser ) {
						settings.advertiser = campaign.advertiser;
					}
				}

				const ad = await api( '/ads', { method: 'POST', data: { type, ...extra, settings } } );
				state.data.ads.unshift( ad );
				state.adFilter = 'all';
				select( 'ad', ad.id );
				toast( __( 'Ad created as paused. Fill it in, then switch it on and save.', 'aegis-ads' ) );
			} catch ( error ) {
				fail( error );
			} finally {
				setBusy( false );
			}
		}

		let patternsRequest = null;

		async function createFromPattern( name ) {
			patternsRequest = patternsRequest || apiFetch( { path: '/wp/v2/block-patterns/patterns' } );

			try {
				const pattern = ( await patternsRequest ).find( ( p ) => p.name === name );
				await createAd( 'block', { title: pattern ? pattern.title : '', content: pattern ? pattern.content : '' } );
			} catch ( error ) {
				fail( error );
			}
		}

		function hookLabel( hook ) {
			for ( const group of state.data.hooks ) {
				const found = group.options.find( ( o ) => o.value === hook );
				if ( found ) {
					return found.label;
				}
			}
			return hook;
		}

		function describePlacement( p ) {
			switch ( p.type ) {
				case 'hook':
					return hookLabel( p.hook );
				case 'content': {
					const map = {
						before: __( 'Before the Article', 'aegis-ads' ),
						after: __( 'After the Article', 'aegis-ads' ),
						/* translators: %d: paragraph number */
						after_paragraph: sprintf( __( 'After paragraph %d', 'aegis-ads' ), p.paragraph ),
						/* translators: 1: paragraphs, 2: maximum */
						every: sprintf( __( 'Every %1$d paragraphs, up to %2$d times', 'aegis-ads' ), p.every, p.max ),
						middle: __( 'In the middle of the article', 'aegis-ads' ),
						/* translators: %d: heading number */
						before_heading: sprintf( __( 'Before heading %d', 'aegis-ads' ), p.paragraph ),
						/* translators: %d: image number */
						after_image: sprintf( __( 'After image %d', 'aegis-ads' ), p.paragraph ),
					};
					return map[ p.position ] || '';
				}
				case 'excerpt':
					return p.position === 'before'
						? sprintf( __( 'Before every %1$d excerpts, up to %2$d times', 'aegis-ads' ), p.every, p.max )
						: sprintf( __( 'After every %1$d excerpts, up to %2$d times', 'aegis-ads' ), p.every, p.max );
				case 'selector': {
					const where = { before: __( 'Before', 'aegis-ads' ), after: __( 'After', 'aegis-ads' ), prepend: __( 'Inside, at the start of', 'aegis-ads' ), append: __( 'Inside, at the end of', 'aegis-ads' ) };
					return p.selector ? `${ where[ p.position ] || where.after } ${ p.selector }` : __( 'No Selector Yet', 'aegis-ads' );
				}
				case 'archive':
					/* translators: 1: posts, 2: maximum */
					return sprintf( __( 'Every %1$d posts, up to %2$d times', 'aegis-ads' ), p.every, p.max );
				case 'slider':
					/* translators: 1: location, 2: seconds */
					return sprintf( __( '%1$s · every %2$d seconds', 'aegis-ads' ), hookLabel( p.hook ), p.delay );
				case 'grid':
					return hookLabel( p.hook );
				case 'parallax':
					return p.position === 'before'
						? __( 'Before the Article', 'aegis-ads' )
						: p.position === 'after'
							? __( 'After the Article', 'aegis-ads' )
							: p.position === 'middle'
								? __( 'In the middle of the article', 'aegis-ads' )
								: sprintf( __( 'After paragraph %d', 'aegis-ads' ), p.paragraph );
				case 'skin':
					return __( 'Page Wallpaper on Wide Screens', 'aegis-ads' );
				case 'popup':
				case 'slidein':
					/* translators: %d: seconds */
					return config.pro && p.trigger === 'scroll' ? sprintf( __( 'After %d%% scroll', 'aegis-ads' ), p.scroll ) : config.pro && p.trigger === 'exit' ? __( 'When Leaving the Page', 'aegis-ads' ) : sprintf( __( 'After %d seconds', 'aegis-ads' ), p.delay );
				default:
					return placementType( p.type ).description;
			}
		}

		function placementsView() {
			const groups = [
				[ 'page', __( 'On the Page', 'aegis-ads' ) ],
				[ 'overlay', __( 'Overlays', 'aegis-ads' ) ],
				[ 'other', __( 'Feeds', 'aegis-ads' ) ],
			];
			const on = state.data.placements.filter( ( p ) => p.enabled === '1' && p.ad ).length;

			return `
				${ ui.head( { icon: 'layout', title: __( 'Placements', 'aegis-ads' ), desc: __( 'Where ads show, and for whom. Choose an ad or a group, then switch the placement on.', 'aegis-ads' ) } ) }
				${ ui.stats( [
					{ label: __( 'Placements', 'aegis-ads' ), value: num( state.data.placements.length ) },
					{ label: __( 'Live', 'aegis-ads' ), value: num( on ) },
				] ) }
				${ groups
					.map( ( [ key, label ] ) => {
						const list = state.data.placements.filter( ( p ) => placementType( p.type ).group === key );
						return list.length
							? `<section class="aegis-ui-card aad-group-box"><div class="aad-group-head"><h3>${ esc( label ) } <small>${ num( list.length ) }</small></h3></div><ul class="aad-rows">${ list.map( placementRow ).join( '' ) }</ul></section>`
							: '';
					} )
					.join( '' ) }`;
		}

		function placementRow( p ) {
			const type = placementType( p.type );
			const selected = state.selected && state.selected.kind === 'placement' && state.selected.id === p.id;
			const live = p.enabled === '1' && p.ad;

			return `<li class="aad-row${ selected ? ' is-selected' : '' }">
				${ switchControl( `data-action="placement-toggle" data-id="${ esc( p.id ) }"`, p.enabled === '1', __( 'On', 'aegis-ads' ) ) }
				<button type="button" class="aad-row-main" data-action="select" data-kind="placement" data-id="${ esc( p.id ) }">
					<span class="aad-thumb">${ icon( type.icon ) }</span>
					<span class="aad-row-text"><strong>${ esc( p.name || type.label ) }</strong><small>${ esc( describePlacement( p ) ) }</small></span>
				</button>
				<span class="aad-row-meta">${ p.ad ? esc( refLabel( p.ad ) ) : `<em>${ esc( __( 'No Ad Chosen', 'aegis-ads' ) ) }</em>` }</span>
				<span class="aegis-ui-pill ${ live ? 'aegis-ui-pill--ok' : '' }">${ esc( live ? __( 'Live', 'aegis-ads' ) : p.enabled === '1' ? __( 'Needs an Ad', 'aegis-ads' ) : __( 'Off', 'aegis-ads' ) ) }</span>
			</li>`;
		}

		function placementSettings( p ) {
			const t = p.targeting;
			let where = '';

			switch ( p.type ) {
				case 'hook':
					where += field( __( 'Location', 'aegis-ads' ), selectBox( 'hook', p.hook, state.data.hooks.map( ( g ) => ( { group: g.label, options: g.options } ) ) ), __( 'Locations come from the Aegis theme and the Aegis plugin, the same ones Aegis Hooks uses.', 'aegis-ads' ) );
					break;
				case 'content':
					where += field(
						__( 'Position', 'aegis-ads' ),
						selectBox(
							'position',
							p.position,
							[
								[ 'after_paragraph', __( 'After a Paragraph', 'aegis-ads' ) ],
								[ 'every', __( 'Every Few Paragraphs', 'aegis-ads' ) ],
								[ 'middle', __( 'In the Middle', 'aegis-ads' ) ],
								[ 'before_heading', __( 'Before a Heading', 'aegis-ads' ) ],
								[ 'after_image', __( 'After an Image', 'aegis-ads' ) ],
								[ 'before', __( 'Before the Content', 'aegis-ads' ) ],
								[ 'after', __( 'After the Content', 'aegis-ads' ) ],
							].map( ( [ value, label ] ) => ( { value, label } ) ),
							'data-rerender="1"'
						)
					);

					if ( [ 'after_paragraph', 'before_heading', 'after_image' ].includes( p.position ) ) {
						where += field( p.position === 'after_paragraph' ? __( 'Paragraph Number', 'aegis-ads' ) : p.position === 'before_heading' ? __( 'Heading Number', 'aegis-ads' ) : __( 'Image Number', 'aegis-ads' ), input( 'paragraph', p.paragraph, 'type="number" min="1"' ) );
					}

					if ( p.position === 'after_paragraph' ) {
						where += field( __( 'Random Paragraph', 'aegis-ads' ), check( 'random', p.random, __( 'Pick a different paragraph each time', 'aegis-ads' ) ), __( 'The paragraph number is ignored.', 'aegis-ads' ) );
					}

					if ( p.position === 'every' ) {
						where += `<div class="aad-field-row">${ field( __( 'Every', 'aegis-ads' ), input( 'every', p.every, 'type="number" min="1"' ) ) }${ field( __( 'At Most', 'aegis-ads' ), input( 'max', p.max, 'type="number" min="1"' ) ) }</div>`;
					}

					if ( [ 'after_paragraph', 'every', 'middle' ].includes( p.position ) ) {
						where += field(
							__( 'Keep Clear Of', 'aegis-ads' ),
							selectBox(
								'clearance',
								p.clearance || 'off',
								[
									{ value: 'off', label: __( 'Nothing', 'aegis-ads' ) },
									{ value: 'headings', label: __( 'Headings (Not Just Before One)', 'aegis-ads' ) },
									{ value: 'images', label: __( 'Images (Not Next to One)', 'aegis-ads' ) },
									{ value: 'both', label: __( 'Headings and Images', 'aegis-ads' ) },
								]
							),
							__( 'When the chosen paragraph is next to one, the ad moves to the nearest paragraph that is not.', 'aegis-ads' )
						);
					}

					if ( ! [ 'before', 'after' ].includes( p.position ) ) {
						where += field( __( 'Only in articles with at least', 'aegis-ads' ), input( 'min_paragraphs', p.min_paragraphs, 'type="number" min="0"' ), __( 'paragraphs. Short posts stay ad-free.', 'aegis-ads' ) );
						where += field( __( 'And at Least', 'aegis-ads' ), input( 'min_words', p.min_words || '', 'type="number" min="0"' ), __( 'words. Zero means any length.', 'aegis-ads' ) );
					}
					break;
				case 'archive':
					where += `<div class="aad-field-row">${ field( __( 'After Every', 'aegis-ads' ), input( 'every', p.every, 'type="number" min="1"' ), __( 'posts', 'aegis-ads' ) ) }${ field( __( 'At Most', 'aegis-ads' ), input( 'max', p.max, 'type="number" min="1"' ) ) }</div>`;
					where += field(
						__( 'Query Loops', 'aegis-ads' ),
						selectBox( 'loops', p.loops, [
							{ value: 'main', label: __( 'Main loop only (blog, archives, search)', 'aegis-ads' ) },
							{ value: 'all', label: __( 'Every Query Loop outside single posts', 'aegis-ads' ) },
						] )
					);
					break;
				case 'popup':
				case 'slidein':
					where += field(
						__( 'Open', 'aegis-ads' ),
						selectBox(
							'trigger',
							config.pro ? p.trigger : 'delay',
							[
								{ value: 'delay', label: __( 'After a Delay', 'aegis-ads' ) },
								{ value: 'scroll', label: __( 'After Scrolling (Pro)', 'aegis-ads' ) },
								{ value: 'exit', label: __( 'When Leaving the Page (Pro)', 'aegis-ads' ) },
							],
							'data-rerender="1"' + ( config.pro ? '' : ' disabled' )
						)
					);
					where += config.pro && p.trigger === 'scroll' ? field( __( 'Scrolled', 'aegis-ads' ), input( 'scroll', p.scroll, 'type="number" min="1" max="100"' ), __( 'Percent of the page.', 'aegis-ads' ) ) : '';
					where += ! config.pro || p.trigger === 'delay' ? field( __( 'Delay', 'aegis-ads' ), input( 'delay', p.delay, 'type="number" min="0"' ), __( 'Seconds after the page loads.', 'aegis-ads' ) ) : '';
					where += p.type === 'slidein' ? field( __( 'Corner', 'aegis-ads' ), segmented( 'corner', p.corner, [ [ 'left', __( 'Bottom Left', 'aegis-ads' ) ], [ 'right', __( 'Bottom Right', 'aegis-ads' ) ] ] ) ) : '';
				// Falls through: overlays share the frequency setting.
				case 'sticky':
					where += field(
						__( 'Show', 'aegis-ads' ),
						selectBox( 'frequency', p.frequency, [
							{ value: 'session', label: __( 'Once per visit after it is closed', 'aegis-ads' ) },
							{ value: 'day', label: __( 'Once per day after it is closed', 'aegis-ads' ) },
							{ value: 'always', label: __( 'On Every Page', 'aegis-ads' ) },
						] )
					);
					break;
				case 'selector':
					where += field( __( 'CSS Selector', 'aegis-ads' ), input( 'selector', p.selector, 'placeholder=".entry-content h2" maxlength="200" autocomplete="off" spellcheck="false"' ), __( 'The element the ad goes next to, such as .entry-content h2 or #comments. Letters, numbers and . # > + ~ * , : [ ] = " \' ( ) only.', 'aegis-ads' ) );
					where += field(
						__( 'Position', 'aegis-ads' ),
						selectBox(
							'position',
							[ 'before', 'after', 'prepend', 'append' ].includes( p.position ) ? p.position : 'after',
							[
								{ value: 'before', label: __( 'Before the Element', 'aegis-ads' ) },
								{ value: 'after', label: __( 'After the Element', 'aegis-ads' ) },
								{ value: 'prepend', label: __( 'Inside, at the start', 'aegis-ads' ) },
								{ value: 'append', label: __( 'Inside, at the end', 'aegis-ads' ) },
							]
						)
					);
					where += field( __( 'Which Match', 'aegis-ads' ), input( 'occurrence', p.occurrence, 'type="number" min="1" max="50"' ), __( '1 is the first element that matches, 2 the second.', 'aegis-ads' ) );
					break;
				case 'excerpt':
					where += field(
						__( 'Position', 'aegis-ads' ),
						selectBox(
							'position',
							p.position === 'before' ? 'before' : 'after',
							[
								{ value: 'before', label: __( 'Before the Excerpt', 'aegis-ads' ) },
								{ value: 'after', label: __( 'After the Excerpt', 'aegis-ads' ) },
							]
						)
					);
					where += `<div class="aad-field-row">${ field( __( 'Every', 'aegis-ads' ), input( 'every', p.every, 'type="number" min="1"' ) ) }${ field( __( 'At Most', 'aegis-ads' ), input( 'max', p.max, 'type="number" min="1"' ) ) }</div>`;
					break;
				case 'rss':
					where += field(
						__( 'Position', 'aegis-ads' ),
						selectBox(
							'position',
							[ 'before', 'after', 'after_paragraph' ].includes( p.position ) ? p.position : 'after',
							[
								{ value: 'before', label: __( 'Before the Item Text', 'aegis-ads' ) },
								{ value: 'after_paragraph', label: __( 'After a Paragraph', 'aegis-ads' ) },
								{ value: 'after', label: __( 'After the Item Text', 'aegis-ads' ) },
							],
							'data-rerender="1"'
						)
					);
					where += p.position === 'after_paragraph' ? field( __( 'Paragraph Number', 'aegis-ads' ), input( 'paragraph', p.paragraph, 'type="number" min="1"' ) ) : '';
					break;
				case 'slider':
					where += field( __( 'Location', 'aegis-ads' ), selectBox( 'hook', p.hook, state.data.hooks.map( ( g ) => ( { group: g.label, options: g.options } ) ) ), __( 'Locations come from the Aegis theme and the Aegis plugin, the same ones Aegis Hooks uses.', 'aegis-ads' ) );
					where += field( __( 'Each Slide Stays', 'aegis-ads' ), input( 'delay', p.delay, 'type="number" min="3" max="30"' ), __( 'Seconds. A group shows every ad as a slide. One ad stays on its own.', 'aegis-ads' ) );
					break;
				case 'grid':
					where += field( __( 'Location', 'aegis-ads' ), selectBox( 'hook', p.hook, state.data.hooks.map( ( g ) => ( { group: g.label, options: g.options } ) ) ), __( 'Locations come from the Aegis theme and the Aegis plugin, the same ones Aegis Hooks uses.', 'aegis-ads' ) );
					where += field( __( 'Columns', 'aegis-ads' ), segmented( 'columns', p.columns || 3, [ [ '2', __( '2', 'aegis-ads' ) ], [ '3', __( '3', 'aegis-ads' ) ], [ '4', __( '4', 'aegis-ads' ) ] ] ), __( 'A group fills one cell per ad. On screens under 782 pixels the ads stack.', 'aegis-ads' ) );
					break;
				case 'parallax':
					where += field(
						__( 'Position', 'aegis-ads' ),
						selectBox(
							'position',
							[ 'after_paragraph', 'middle', 'before', 'after' ].includes( p.position ) ? p.position : 'after_paragraph',
							[
								{ value: 'after_paragraph', label: __( 'After a Paragraph', 'aegis-ads' ) },
								{ value: 'middle', label: __( 'In the Middle', 'aegis-ads' ) },
								{ value: 'before', label: __( 'Before the Content', 'aegis-ads' ) },
								{ value: 'after', label: __( 'After the Content', 'aegis-ads' ) },
							],
							'data-rerender="1"'
						)
					);
					where += p.position === 'after_paragraph' ? field( __( 'Paragraph Number', 'aegis-ads' ), input( 'paragraph', p.paragraph, 'type="number" min="1"' ) ) + field( __( 'Random Paragraph', 'aegis-ads' ), check( 'random', p.random, __( 'Pick a different paragraph each time', 'aegis-ads' ) ) ) : '';
					where += `<div class="aad-field-row">${ field( __( 'Height', 'aegis-ads' ), input( 'height', p.height || 420, 'type="number" min="160" max="800"' ), __( 'Pixels.', 'aegis-ads' ) ) }${ field( __( 'Movement', 'aegis-ads' ), input( 'speed', p.speed || 40, 'type="number" min="10" max="80"' ), __( '10 stays nearly still. 80 moves the most.', 'aegis-ads' ) ) }</div>`;
					if ( ! [ 'before', 'after' ].includes( p.position ) ) {
						where += field( __( 'Only in articles with at least', 'aegis-ads' ), input( 'min_paragraphs', p.min_paragraphs, 'type="number" min="0"' ), __( 'paragraphs. Short posts stay ad-free.', 'aegis-ads' ) );
						where += field( __( 'And at Least', 'aegis-ads' ), input( 'min_words', p.min_words || '', 'type="number" min="0"' ), __( 'words. Zero means any length.', 'aegis-ads' ) );
					}
					break;
				case 'skin':
					where += field(
						__( 'Show', 'aegis-ads' ),
						selectBox( 'frequency', p.frequency, [
							{ value: 'session', label: __( 'Once per visit after it is closed', 'aegis-ads' ) },
							{ value: 'day', label: __( 'Once per day after it is closed', 'aegis-ads' ) },
							{ value: 'always', label: __( 'On Every Page', 'aegis-ads' ) },
						] ),
						__( 'Image ads only. The wallpaper shows on screens at least 1280 pixels wide, in the space around the content column.', 'aegis-ads' )
					);
					break;
			}

			const pageTypes = [
				[ 'front', __( 'Front Page', 'aegis-ads' ) ],
				[ 'home', __( 'Blog Page', 'aegis-ads' ) ],
				[ 'singular', __( 'Single Posts & Pages', 'aegis-ads' ) ],
				[ 'archive', __( 'Archives', 'aegis-ads' ) ],
				[ 'search', __( 'Search Results', 'aegis-ads' ) ],
				[ '404', __( 'Not Found', 'aegis-ads' ) ],
			].map( ( [ value, label ] ) => ( { value, label } ) );
			const terms = state.data.terms.map( ( x ) => ( { value: x.id, label: x.name + ( x.taxonomy === 'post_tag' ? ' (#)' : '' ) } ) );
			const termIds = ( s ) => String( s || '' ).split( ',' ).filter( Boolean );

			return `
				<div class="aegis-ui-item-head">${ icon( placementType( p.type ).icon ) }<strong>${ esc( placementType( p.type ).label ) }</strong>${ switchControl( `data-action="placement-toggle" data-id="${ esc( p.id ) }"`, p.enabled === '1', __( 'On', 'aegis-ads' ) ) }</div>
				${ field( __( 'Name', 'aegis-ads' ), input( 'name', p.name ) ) }
				${ field( __( 'Ad', 'aegis-ads' ), selectBox( 'ad', p.ad, adOptions( __( '— Choose an Ad —', 'aegis-ads' ) ), 'data-rerender="1"' ), {
					rss: __( 'Image, text, and block ads only.', 'aegis-ads' ),
					slider: __( 'A group shows every ad as a slide. One ad stays on screen.', 'aegis-ads' ),
					grid: __( 'A group shows every ad at once. One ad fills a single cell.', 'aegis-ads' ),
					parallax: __( 'A wide image works best.', 'aegis-ads' ),
					skin: __( 'Image ads only. The first image in a group is the wallpaper.', 'aegis-ads' ),
				}[ p.type ] || '' ) }
				${ where }
				${ [ 'hook', 'content', 'archive', 'slider', 'grid', 'parallax', 'selector' ].includes( p.type ) ? field( __( 'Alignment', 'aegis-ads' ), segmented( 'align', p.align, [ [ 'left', __( 'Left', 'aegis-ads' ) ], [ 'center', __( 'Center', 'aegis-ads' ) ], [ 'right', __( 'Right', 'aegis-ads' ) ], [ 'wide', __( 'Wide', 'aegis-ads' ) ] ] ) ) : '' }
				${ [ 'hook', 'content', 'parallax', 'slider', 'grid', 'archive', 'selector' ].includes( p.type ) ? field( __( 'Margin', 'aegis-ads' ), input( 'margin', p.margin, 'placeholder="24px 0"' ), __( 'Space around the ad, as a CSS margin.', 'aegis-ads' ) ) : '' }
				${ [ 'hook', 'content', 'parallax' ].includes( p.type ) ? `<p><a class="button aegis-ui-btn" href="${ esc( config.placeUrl + ( config.placeUrl.includes( '?' ) ? '&' : '?' ) + 'aegis_place=' + p.id ) }" target="_blank" rel="noopener">${ icon( 'location' ) } ${ esc( __( 'Place on the Page', 'aegis-ads' ) ) }</a></p><p class="aegis-ui-muted">${ esc( p.type === 'parallax' ? __( 'Save first. Then click a paragraph, heading, or image.', 'aegis-ads' ) : __( 'Save first. Then click a paragraph, heading, image, or a theme location.', 'aegis-ads' ) ) }</p>` : '' }
				${ p.type === 'skin' ? '' : field(
					__( 'Label', 'aegis-ads' ),
					selectBox(
						'label',
						p.label,
						[
							{ value: 'default', label: __( 'Site Default', 'aegis-ads' ) },
							{ value: 'hide', label: __( 'Hide', 'aegis-ads' ) },
							{ value: 'custom', label: __( 'Custom Text', 'aegis-ads' ) },
						],
						'data-rerender="1"'
					)
				) }
				${ p.type !== 'skin' && p.label === 'custom' ? field( __( 'Label Text', 'aegis-ads' ), input( 'label_text', p.label_text ) ) : '' }
				<details class="aad-fieldset"${ t.page_types.length || t.post_types.length || t.terms || t.exclude_terms || t.devices.length || t.users !== 'all' ? ' open' : '' }>
					<summary>${ esc( __( 'Targeting', 'aegis-ads' ) ) }</summary>
					<div class="aegis-ui-field"><span>${ esc( __( 'Pages', 'aegis-ads' ) ) }</span>${ checkList( 'targeting.page_types', t.page_types, pageTypes ) }<small>${ esc( __( 'None ticked: everywhere.', 'aegis-ads' ) ) }</small></div>
					<div class="aegis-ui-field"><span>${ esc( __( 'Post Types', 'aegis-ads' ) ) }</span>${ checkList( 'targeting.post_types', t.post_types, state.data.postTypes ) }<small>${ esc( __( 'On single pages. None ticked: all.', 'aegis-ads' ) ) }</small></div>
					<div class="aegis-ui-field"><span>${ esc( __( 'Only in Categories or Tags', 'aegis-ads' ) ) }</span>${ checkList( 'targeting.terms', termIds( t.terms ), terms ) }</div>
					<div class="aegis-ui-field"><span>${ esc( __( 'Never in Categories or Tags', 'aegis-ads' ) ) }</span>${ checkList( 'targeting.exclude_terms', termIds( t.exclude_terms ), terms ) }</div>
					${ field( __( 'Never on Posts', 'aegis-ads' ), input( 'targeting.exclude_posts', t.exclude_posts, 'placeholder="12, 345"' ), __( 'Comma-separated post IDs.', 'aegis-ads' ) ) }
					<div class="aegis-ui-field"><span>${ esc( __( 'Devices', 'aegis-ads' ) ) }</span>${ checkList(
						'targeting.devices',
						t.devices,
						[
							[ 'desktop', __( 'Desktop', 'aegis-ads' ) ],
							[ 'tablet', __( 'Tablet', 'aegis-ads' ) ],
							[ 'mobile', __( 'Mobile', 'aegis-ads' ) ],
						].map( ( [ value, label ] ) => ( { value, label } ) )
					) }<small>${ esc( __( 'None ticked: all devices. Decided by screen width, so it works with page caching.', 'aegis-ads' ) ) }</small></div>
					${ field(
						__( 'Visitors', 'aegis-ads' ),
						selectBox( 'targeting.users', t.users, [
							{ value: 'all', label: __( 'Everyone', 'aegis-ads' ) },
							{ value: 'logged-out', label: __( 'Logged-out Visitors', 'aegis-ads' ) },
							{ value: 'logged-in', label: __( 'Logged-in Users', 'aegis-ads' ) },
						] )
					) }
					${ field( __( 'Site Language', 'aegis-ads' ), input( 'targeting.languages', t.languages, 'placeholder="en, es"' ), __( 'WPML or Polylang codes. Empty shows the placement in every language.', 'aegis-ads' ) ) }
					${ state.data.membership ? field( __( 'Membership', 'aegis-ads' ), selectBox( 'targeting.membership', t.membership, [
						{ value: '', label: __( 'Everyone', 'aegis-ads' ) },
						{ value: 'member', label: __( 'Active Members', 'aegis-ads' ) },
						{ value: 'guest', label: __( 'Not a Member', 'aegis-ads' ) },
					] ), __( 'WooCommerce Memberships, Paid Memberships Pro, or MemberPress.', 'aegis-ads' ) ) : '' }
					${ field( __( 'Ad Manager Keys', 'aegis-ads' ), textarea( 'targeting.gam_keys', t.gam_keys, 'class="aegis-ui-input aad-code" rows="3" spellcheck="false"' ), __( 'key=value, one per line, added to Google Ad Manager slots in this placement.', 'aegis-ads' ) ) }
				</details>
				<details class="aad-fieldset${ config.pro ? '' : ' is-locked' }"${ t.preset || t.countries ? ' open' : '' }>
					<summary>${ esc( __( 'Advanced Targeting', 'aegis-ads' ) ) }${ proBadge() }</summary>
					${ proLock( __( 'Aegis Visibility Presets and country targeting come with Aegis Pro.', 'aegis-ads' ) ) }
					${ field(
						__( 'Visibility Preset', 'aegis-ads' ),
						selectBox( 'targeting.preset', t.preset, [ { value: '', label: __( 'None', 'aegis-ads' ) }, ...state.data.presets.map( ( x ) => ( { value: x.id, label: x.name } ) ) ] ),
						__( 'Reuse any Aegis condition set: schedules, referrers, cookies, user meta, and more.', 'aegis-ads' )
					) }
					<p><a href="${ esc( config.presetsUrl ) }">${ esc( __( 'Manage Visibility Presets', 'aegis-ads' ) ) }</a></p>
					${ field(
						__( 'Countries', 'aegis-ads' ),
						`<div class="aad-field-row">${ selectBox( 'targeting.country_mode', t.country_mode, [
							{ value: 'include', label: __( 'Only in', 'aegis-ads' ) },
							{ value: 'exclude', label: __( 'Everywhere except', 'aegis-ads' ) },
						] ) }${ input( 'targeting.countries', t.countries, 'placeholder="US, CA"' ) }</div>`
					) }
				</details>
				<div class="aegis-ui-item-actions">
					<button type="button" class="button aegis-ui-btn" data-action="duplicate-placement" data-id="${ esc( p.id ) }">${ icon( 'admin-page' ) } ${ esc( __( 'Duplicate', 'aegis-ads' ) ) }</button>
					<button type="button" class="button aegis-ui-btn aegis-ui-btn--danger" data-action="delete-placement" data-id="${ esc( p.id ) }">${ icon( 'trash' ) } ${ esc( __( 'Delete', 'aegis-ads' ) ) }</button>
				</div>`;
		}

		function addPlacement( type ) {
			const base = state.data.placements.find( ( p ) => p.type === type ) || state.data.placements[ 0 ];
			const placement = JSON.parse( JSON.stringify( base || {} ) );

			Object.assign( placement, {
				id: 'pl_' + Math.random().toString( 36 ).slice( 2, 10 ),
				/* translators: %s: placement type */
				name: sprintf( __( 'New %s placement', 'aegis-ads' ), placementType( type ).label.toLowerCase() ),
				type,
				enabled: '0',
				ad: '',
			} );

			if ( ! base || base.type !== type ) {
				placement.targeting = { page_types: [], post_types: [], terms: '', exclude_terms: '', exclude_posts: '', devices: [], users: 'all', preset: '', countries: '', country_mode: 'include' };
			}

			state.data.placements.push( placement );
			markDirty( 'placement' );
			select( 'placement', placement.id );
		}

		function packagesView() {
			if ( ! config.pro ) {
				return `<div class="aegis-ui-empty"><div class="aegis-ui-icon">${ icon( 'cart' ) }</div><h2>${ esc( __( 'Sell Ad Packages', 'aegis-ads' ) ) }${ proBadge() }</h2><p>${ esc(
					__( 'List placements for sale, take payment in WooCommerce, and approve each creative before it runs.', 'aegis-ads' )
				) }</p><a class="button button-primary aegis-ui-btn" href="${ esc( config.licenseUrl ) }">${ esc( __( 'Get Aegis Pro', 'aegis-ads' ) ) }</a></div>`;
			}

			const packages = state.data.packages || [];
			const bookings = state.data.bookings || [];
			const placements = state.data.placements || [];
			const sizes = state.data.adSizes || {};
			const store = !! state.data.store;
			const editing = state.packageEdit;
			const blank = {
				id: '',
				name: '',
				placement: placements[ 0 ] ? placements[ 0 ].id : '',
				mode: 'exclusive',
				price: '0.00',
				duration: 30,
				goal_type: 'none',
				goal: 0,
				size: '',
				max_ads: 4,
				summary: '',
				enabled: '1',
			};
			const current = editing === 'new' ? blank : packages.find( ( p ) => p.id === editing ) || null;

			const placementOptions = placements
				.map( ( p ) => `<option value="${ esc( p.id ) }"${ current && current.placement === p.id ? ' selected' : '' }>${ esc( p.name || p.id ) }</option>` )
				.join( '' );
			const sizeOptions = Object.entries( sizes )
				.map( ( [ value, label ] ) => `<option value="${ esc( value ) }"${ current && current.size === value ? ' selected' : '' }>${ esc( label ) }</option>` )
				.join( '' );

			const form = current
				? `<form class="aad-package-form">
					<h3>${ esc( current.id ? __( 'Edit Package', 'aegis-ads' ) : __( 'New Package', 'aegis-ads' ) ) }</h3>
					<input type="hidden" name="id" value="${ esc( current.id ) }">
					${ field( __( 'Name', 'aegis-ads' ), `<input class="aegis-ui-input" name="name" required value="${ esc( current.name ) }">` ) }
					${ field( __( 'Placement', 'aegis-ads' ), `<select class="aegis-ui-input" name="placement" required>${ placementOptions }</select>`, __( 'The slot this package sells.', 'aegis-ads' ) ) }
					${ field(
						__( 'Sale', 'aegis-ads' ),
						`<select class="aegis-ui-input" name="mode"><option value="exclusive"${ current.mode !== 'shared' ? ' selected' : '' }>${ esc( __( 'Exclusive — one advertiser at a time', 'aegis-ads' ) ) }</option><option value="shared"${ current.mode === 'shared' ? ' selected' : '' }>${ esc( __( 'Shared — rotate with other ads', 'aegis-ads' ) ) }</option></select>`
					) }
					<div class="aad-field-row">
						${ field( __( 'Price', 'aegis-ads' ), `<input class="aegis-ui-input" name="price" type="number" min="0" step="0.01" value="${ esc( current.price ) }">`, state.data.currency || __( 'Your store currency.', 'aegis-ads' ) ) }
						${ field( __( 'Days', 'aegis-ads' ), `<input class="aegis-ui-input" name="duration" type="number" min="1" max="366" value="${ esc( current.duration ) }">`, __( 'The flight length. The buyer picks the start date.', 'aegis-ads' ) ) }
					</div>
					<div class="aad-field-row">
						${ field(
							__( 'Goal', 'aegis-ads' ),
							`<select class="aegis-ui-input" name="goal_type"><option value="none"${ current.goal_type === 'none' ? ' selected' : '' }>${ esc( __( 'No Goal', 'aegis-ads' ) ) }</option><option value="impressions"${ current.goal_type === 'impressions' ? ' selected' : '' }>${ esc( __( 'Impressions', 'aegis-ads' ) ) }</option><option value="clicks"${ current.goal_type === 'clicks' ? ' selected' : '' }>${ esc( __( 'Clicks', 'aegis-ads' ) ) }</option></select>`,
							__( 'Shown on the campaign as progress. Delivery stops on the end date, not when the goal is reached.', 'aegis-ads' )
						) }
						${ field( __( 'Goal Amount', 'aegis-ads' ), `<input class="aegis-ui-input" name="goal" type="number" min="0" value="${ esc( current.goal || 0 ) }">` ) }
					</div>
					<div class="aad-field-row">
						${ field( __( 'Creative Size', 'aegis-ads' ), `<select class="aegis-ui-input" name="size">${ sizeOptions }</select>`, __( 'Buyers must upload an image of exactly this size. Any size allows any image.', 'aegis-ads' ) ) }
						${ field( __( 'Seats', 'aegis-ads' ), `<input class="aegis-ui-input" name="max_ads" type="number" min="1" max="20" value="${ esc( current.max_ads || 4 ) }">`, __( 'Shared packages only. Includes ads already in the rotation.', 'aegis-ads' ) ) }
					</div>
					${ field( __( 'Summary', 'aegis-ads' ), `<textarea class="aegis-ui-input" name="summary" rows="3">${ esc( current.summary || '' ) }</textarea>`, __( 'Shown on the rate card.', 'aegis-ads' ) ) }
					<label class="aegis-ui-check"><input type="checkbox" name="enabled"${ current.enabled === '1' ? ' checked' : '' }> ${ esc( __( 'For Sale', 'aegis-ads' ) ) }</label>
					<p class="aegis-ui-item-actions"><button type="submit" class="button button-primary aegis-ui-btn">${ esc( __( 'Save Package', 'aegis-ads' ) ) }</button> <button type="button" class="button aegis-ui-btn" data-action="package-cancel">${ esc( __( 'Cancel', 'aegis-ads' ) ) }</button></p>
				</form>`
				: '';

			const cards = packages.length
				? packages
						.map( ( p ) => {
							const place = placements.find( ( row ) => row.id === p.placement );
							return `<section class="aegis-ui-card aad-group-box"><div class="aad-group-head"><span class="aegis-ui-icon aegis-ui-icon--sm">${ icon( 'cart' ) }</span><h3>${ esc( p.name ) } <small>${ esc( p.mode === 'shared' ? __( 'Shared', 'aegis-ads' ) : __( 'Exclusive', 'aegis-ads' ) ) } · ${ esc( p.price ) } ${ esc( state.data.currency || '' ) }</small></h3>
								<button type="button" class="button aegis-ui-btn" data-action="package-edit" data-id="${ esc( p.id ) }">${ icon( 'admin-generic' ) } ${ esc( __( 'Edit', 'aegis-ads' ) ) }</button>
								<button type="button" class="button aegis-ui-btn aegis-ui-btn--danger" data-action="package-delete" data-id="${ esc( p.id ) }">${ icon( 'trash' ) } ${ esc( __( 'Delete', 'aegis-ads' ) ) }</button>
							</div><ul class="aad-rows"><li class="aad-row"><span class="aad-row-text"><strong>${ esc( place ? place.name || place.id : p.placement ) }</strong><small>${ esc( sprintf( /* translators: %d: days */ __( '%d days', 'aegis-ads' ), Number( p.duration ) || 0 ) ) } · ${ p.enabled === '1' ? esc( __( 'For Sale', 'aegis-ads' ) ) : esc( __( 'Hidden', 'aegis-ads' ) ) }</small></span></li></ul></section>`;
						} )
						.join( '' )
				: `<div class="aegis-ui-empty"><div class="aegis-ui-icon">${ icon( 'cart' ) }</div><h2>${ esc( __( 'No Packages Yet', 'aegis-ads' ) ) }</h2><p>${ esc( __( 'A package sells one placement for a number of days. Checkout happens in WooCommerce.', 'aegis-ads' ) ) }</p></div>`;

			const rows = bookings.length
				? bookings
						.slice()
						.reverse()
						.map( ( b ) => {
							const actions =
								b.status === 'pending'
									? `<button type="button" class="button button-primary aegis-ui-btn" data-action="booking-approve" data-id="${ esc( b.id ) }">${ esc( __( 'Approve', 'aegis-ads' ) ) }</button> <button type="button" class="button aegis-ui-btn" data-action="booking-reject" data-id="${ esc( b.id ) }">${ esc( __( 'Reject', 'aegis-ads' ) ) }</button>`
									: '';
							const order = b.order_url ? ` <a href="${ esc( b.order_url ) }">${ esc( sprintf( /* translators: %d: order number */ __( 'Order #%d', 'aegis-ads' ), Number( b.order_id ) || 0 ) ) }</a>` : '';

							return `<li class="aad-row"><span class="aad-row-text" style="flex:1"><strong>${ esc( b.package_name || b.package ) }</strong><small>${ esc( b.customer || '' ) } · ${ esc( b.start || '' ) } – ${ esc( b.end || '' ) }</small></span><span class="aad-row-meta"><span class="aegis-ui-pill">${ esc( b.status_label || b.status ) }</span>${ order }${ actions }</span></li>`;
						} )
						.join( '' )
				: `<li class="aad-empty-row">${ esc( __( 'No bookings yet. They appear here after a customer pays.', 'aegis-ads' ) ) }</li>`;

			return `<div class="aad-wide">
				${ store ? '' : `<div class="aegis-ui-notice">${ icon( 'info' ) }<p>${ esc( __( 'WooCommerce is not active. You can prepare packages, and products are created the next time you save one after WooCommerce is on.', 'aegis-ads' ) ) }</p></div>` }
				<p class="aegis-ui-item-actions"><button type="button" class="button button-primary aegis-ui-btn" data-action="package-edit">${ icon( 'plus-alt2' ) } ${ esc( __( 'Add Package', 'aegis-ads' ) ) }</button></p>
				${ form }
				${ cards }
				<h3 style="margin-top:24px">${ esc( __( 'Bookings', 'aegis-ads' ) ) }</h3>
				<ul class="aad-rows">${ rows }</ul>
			</div>`;
		}

		async function savePackage( form ) {
			if ( ! form.reportValidity() ) {
				return;
			}

			const data = Object.fromEntries( new FormData( form ).entries() );
			data.enabled = form.querySelector( '[name="enabled"]' ).checked ? '1' : '0';
			const packages = ( state.data.packages || [] ).slice();
			const index = data.id ? packages.findIndex( ( p ) => p.id === data.id ) : -1;

			if ( index >= 0 ) {
				packages[ index ] = { ...packages[ index ], ...data };
			} else {
				packages.push( data );
			}

			setBusy( true );

			try {
				state.data.packages = await api( '/packages', { method: 'POST', data: { packages } } );
				state.packageEdit = null;
				toast( __( 'Package saved.', 'aegis-ads' ) );
				render();
			} catch ( error ) {
				fail( error );
			} finally {
				setBusy( false );
			}
		}

		async function deletePackage( id ) {
			if ( ! window.confirm( __( 'Delete this package? Its WooCommerce product is drafted and can no longer be bought.', 'aegis-ads' ) ) ) {
				return;
			}

			const packages = ( state.data.packages || [] ).filter( ( p ) => p.id !== id );
			setBusy( true );

			try {
				state.data.packages = await api( '/packages', { method: 'POST', data: { packages } } );
				state.packageEdit = null;
				toast( __( 'Package deleted.', 'aegis-ads' ) );
				render();
			} catch ( error ) {
				fail( error );
			} finally {
				setBusy( false );
			}
		}

		async function decideBooking( action, id ) {
			setBusy( true );

			try {
				const result = await api( '/bookings/' + id + '/' + ( action === 'booking-approve' ? 'approve' : 'reject' ), { method: 'POST' } );
				// An older Aegis Pro answers with the bookings alone.
				state.data = Array.isArray( result ) ? await api( '/state' ) : result;
				toast( action === 'booking-approve' ? __( 'Ad approved.', 'aegis-ads' ) : __( 'Ad rejected.', 'aegis-ads' ) );
				render();
			} catch ( error ) {
				fail( error );
			} finally {
				setBusy( false );
			}
		}

		const modeLabels = () => ( {
			weighted: __( 'Weighted Rotation', 'aegis-ads' ),
			ordered: __( 'Rotate in Order', 'aegis-ads' ),
			ab: __( 'A/B Test', 'aegis-ads' ),
		} );

		function groupsView() {
			if ( ! config.pro ) {
				return `<div class="aegis-ui-empty"><div class="aegis-ui-icon">${ icon( 'randomize' ) }</div><h2>${ esc( __( 'Rotation and A/B Tests', 'aegis-ads' ) ) }${ proBadge() }</h2><p>${ esc(
					__( 'Group ads to rotate them by weight or in order, or run an A/B test that switches to the ad with the best click-through rate once each variant has enough impressions.', 'aegis-ads' )
				) }</p><a class="button button-primary aegis-ui-btn" href="${ esc( config.licenseUrl ) }">${ esc( __( 'Get Aegis Pro', 'aegis-ads' ) ) }</a></div>`;
			}

			const groups = scopedGroups( state.data.groups );

			if ( ! state.data.groups.length ) {
				return `<div class="aegis-ui-empty"><div class="aegis-ui-icon">${ icon( 'randomize' ) }</div><h2>${ esc( __( 'Create a Group', 'aegis-ads' ) ) }</h2><p>${ esc( __( 'Choose a rotation or an A/B test in the panel on the right, then add ads to it. Use the group in any placement or Ad Slot block.', 'aegis-ads' ) ) }</p></div>`;
			}

			if ( ! groups.length ) {
				return `<div class="aegis-ui-empty"><div class="aegis-ui-icon">${ icon( 'randomize' ) }</div><h2>${ esc( sprintf( /* translators: %s: advertiser or campaign name */ __( 'No groups for %s', 'aegis-ads' ), scopeLabel() ) ) }</h2><p>${ esc(
					__( 'Groups appear here when they include an ad from this advertiser or campaign.', 'aegis-ads' )
				) }</p></div>`;
			}

			return groups
				.map( ( g ) => {
					const selected = state.selected && state.selected.kind === 'group' && state.selected.id === g.id;
					const rows = g.ads
						.map( ( item ) => {
							const ad = findAd( item.id );
							const s = item.stats || { impressions: 0, clicks: 0, ctr: 0 };
							const winner = g.mode === 'ab' && g.winner === item.id;
							return `<li class="aad-row"><span class="aad-row-text" style="flex:1"><strong>${ esc( ad ? ad.title : '#' + item.id ) }${ winner ? ` <span class="aegis-ui-pill aegis-ui-pill--ok">${ esc( __( 'Winner', 'aegis-ads' ) ) }</span>` : '' }</strong><small>${
								g.mode === 'weighted' ? esc( sprintf( /* translators: %d: weight */ __( 'Weight %d', 'aegis-ads' ), item.weight ) ) : ''
							}</small></span><span class="aad-row-meta"><span><b>${ num( s.impressions ) }</b> ${ esc( __( 'impr.', 'aegis-ads' ) ) }</span><span><b>${ pct( s.ctr ) }</b> ${ esc( __( 'CTR', 'aegis-ads' ) ) }</span></span></li>`;
						} )
						.join( '' );

					return `<section class="aegis-ui-card aad-group-box"${ selected ? ' style="border-color:var(--aegis-accent)"' : '' }>
						<div class="aad-group-head"><span class="aegis-ui-icon aegis-ui-icon--sm">${ icon( g.mode === 'ab' ? 'chart-pie' : 'randomize' ) }</span><h3>${ esc( g.name || __( '(no name)', 'aegis-ads' ) ) } <small>${ esc( modeLabels()[ g.mode ] ) }</small></h3>
						<button type="button" class="button aegis-ui-btn" data-action="select" data-kind="group" data-id="${ esc( g.id ) }">${ icon( 'admin-generic' ) } ${ esc( __( 'Settings', 'aegis-ads' ) ) }</button></div>
						<ul class="aad-rows">${ rows || `<li class="aad-empty-row">${ esc( __( 'No ads in this group yet.', 'aegis-ads' ) ) }</li>` }</ul>
					</section>`;
				} )
				.join( '' );
		}

		function groupSettings( g ) {
			const options = state.data.ads.filter( ( a ) => ! g.ads.some( ( x ) => x.id === a.id ) ).map( ( a ) => ( { value: a.id, label: a.title } ) );

			return `
				<div class="aegis-ui-item-head">${ icon( 'randomize' ) }<strong>${ esc( __( 'Group', 'aegis-ads' ) ) }</strong></div>
				${ field( __( 'Name', 'aegis-ads' ), input( 'name', g.name ) ) }
				<div class="aegis-ui-field"><span>${ esc( __( 'Mode', 'aegis-ads' ) ) }</span>${ segmented( 'mode', g.mode, Object.entries( modeLabels() ) ) }<small>${ esc(
					g.mode === 'ab'
						? __( 'Each visitor keeps seeing one variant. The test ends on its own when every variant reaches the minimum impressions: the best click-through rate wins.', 'aegis-ads' )
						: g.mode === 'ordered'
						? __( 'Each visitor sees the ads one after another, page by page.', 'aegis-ads' )
						: __( 'Each page view picks an ad at random, weighted by the numbers below.', 'aegis-ads' )
				) }</small></div>
				<div class="aegis-ui-field"><span>${ esc( __( 'Ads', 'aegis-ads' ) ) }</span>
					${ g.ads
						.map(
							( item, i ) => `<div class="aad-variant"><span>${ esc( findAd( item.id ) ? findAd( item.id ).title : '#' + item.id ) }</span>${
								g.mode === 'weighted' ? `<input class="aegis-ui-input" type="number" min="1" max="100" data-bind="ads.${ i }.weight" value="${ esc( item.weight ) }" aria-label="${ esc( __( 'Weight', 'aegis-ads' ) ) }">` : '<span></span>'
							}<button type="button" class="aegis-ui-icon-btn" data-action="group-remove" data-index="${ i }" title="${ esc( __( 'Remove', 'aegis-ads' ) ) }">${ icon( 'no-alt' ) }</button></div>`
						)
						.join( '' ) }
					${ options.length ? `<select class="aegis-ui-input" data-action="group-add"><option value="">${ esc( __( '+ Add an ad…', 'aegis-ads' ) ) }</option>${ options.map( ( o ) => `<option value="${ o.value }">${ esc( o.label ) }</option>` ).join( '' ) }</select>` : '' }
				</div>
				${
					g.mode === 'ab'
						? field( __( 'Minimum Impressions per Variant', 'aegis-ads' ), input( 'min_impressions', g.min_impressions, 'type="number" min="100" step="100"' ) ) +
						  field(
								__( 'Winner', 'aegis-ads' ),
								selectBox( 'winner', g.winner || 0, [ { value: 0, label: __( 'Still Testing', 'aegis-ads' ) }, ...g.ads.map( ( x ) => ( { value: x.id, label: findAd( x.id ) ? findAd( x.id ).title : '#' + x.id } ) ) ] ),
								__( 'Pick a winner yourself to end the test early, or set back to "Still testing".', 'aegis-ads' )
						  )
						: ''
				}
				<div class="aegis-ui-field"><span>${ esc( __( 'Use It', 'aegis-ads' ) ) }</span><span class="aad-code-line"><code>[aegis_ad group="${ esc( g.id ) }"]</code><button type="button" class="aegis-ui-icon-btn" data-action="copy" data-text='[aegis_ad group="${ esc( g.id ) }"]'>${ icon( 'clipboard' ) }</button></span><small>${ esc( __( 'Or choose the group in a placement or an Ad Slot block.', 'aegis-ads' ) ) }</small></div>
				<div class="aegis-ui-item-actions"><button type="button" class="button aegis-ui-btn aegis-ui-btn--danger" data-action="delete-group" data-id="${ esc( g.id ) }">${ icon( 'trash' ) } ${ esc( __( 'Delete Group', 'aegis-ads' ) ) }</button></div>`;
		}

		function networksView() {
			const kinds = [
				[ 'units', __( 'Ad Networks', 'aegis-ads' ), __( 'Create a "Network unit" ad for each of their ad units, then place it.', 'aegis-ads' ) ],
				[ 'managed', __( 'Managed Networks', 'aegis-ads' ), __( 'They place and optimize ads themselves. Use one managed network at a time.', 'aegis-ads' ) ],
				[ 'own', __( 'Affiliate & Sponsors', 'aegis-ads' ), '' ],
				[ 'bidding', __( 'Header Bidding', 'aegis-ads' ), __( 'Extra demand for your Google Ad Manager slots.', 'aegis-ads' ) ],
			];

			return kinds
				.map( ( [ kind, title, help ] ) => {
					const list = state.data.networks.filter( ( n ) => n.kind === kind );

					if ( ! list.length ) {
						return '';
					}

					return `<h3 class="aegis-ui-section-title">${ esc( title ) }${ kind === 'bidding' ? proBadge() : '' }</h3>${ help ? `<p class="aegis-ui-muted" style="margin:-4px 0 10px">${ esc( help ) }</p>` : '' }
						${ list
							.map( ( n ) => {
								const locked = n.pro && ! config.pro;
								// Prebid loads a script address on every page, so only administrators may set it.
								const off = locked || ( n.key === 'prebid' && ! config.canAdminister );
								const enabled = n.values.enabled === '1';
								const needs = n.requires && ! network( n.requires ).active;
								let status = '';

								if ( enabled && n.active ) {
									status = `<span class="aegis-ui-pill aegis-ui-pill--ok">${ esc( __( 'Connected', 'aegis-ads' ) ) }</span>`;
								} else if ( enabled ) {
									status = `<span class="aegis-ui-pill aegis-ui-pill--warn">${ esc( needs ? __( 'Needs Google Ad Manager', 'aegis-ads' ) : __( 'Needs Aegis Pro', 'aegis-ads' ) ) }</span>`;
								}

								return `<section class="aegis-ui-card"><div class="aad-network">
									${ switchControl( `data-action="network-toggle" data-key="${ esc( n.key ) }"${ off ? ' disabled' : '' }`, enabled, n.label ) }
									<div class="aad-network-text"><h3>${ esc( n.label ) } ${ status }${ n.pro ? proBadge() : '' }</h3><p>${ esc( n.description ) }</p></div>
									<button type="button" class="button aegis-ui-btn" data-action="network-configure" data-key="${ esc( n.key ) }"${ off ? ' disabled' : '' }>${ icon( 'admin-generic' ) } ${ esc( __( 'Configure', 'aegis-ads' ) ) }</button>
								</div></section>`;
							} )
							.join( '' ) }`;
				} )
				.join( '' );
		}

		function startChoices() {
			// Sample ads and imports are for ad managers.
			if ( ! config.canManage ) {
				return '';
			}

			return `<div class="aad-choices">
				<button type="button" class="aad-choice" data-action="sample"><span class="aad-choice-icon">${ icon( 'welcome-learn-more' ) }</span><span><strong>${ esc( __( 'Import Sample Ads', 'aegis-ads' ) ) }</strong><span>${ esc( __( 'Image, text, block, and HTML ads, an advertiser, a campaign, and placements. Nothing here needs an ad network.', 'aegis-ads' ) ) }</span></span></button>
				<button type="button" class="aad-choice" data-action="import"><span class="aad-choice-icon">${ icon( 'upload' ) }</span><span><strong>${ esc( __( 'Import a File', 'aegis-ads' ) ) }</strong><span>${ esc( __( 'A .json backup of ads, placements, advertisers, campaigns, and groups from another site.', 'aegis-ads' ) ) }</span></span></button>
				${ state.data.adInserter ? `<button type="button" class="aad-choice" data-action="ad-inserter"><span class="aad-choice-icon">${ icon( 'database' ) }</span><span><strong>${ esc( __( 'Import from Ad Inserter', 'aegis-ads' ) ) }</strong><span>${ esc( __( 'Reads the settings Ad Inserter saved on this site. No file needed.', 'aegis-ads' ) ) }</span></span></button>` : '' }
			</div>`;
		}

		function keepEdits() {
			return ! isDirty() || window.confirm( __( 'You have unsaved changes. Continuing reloads the Ads Manager and discards them.', 'aegis-ads' ) );
		}

		function formatBytes( size ) {
			if ( size < 1024 ) {
				return sprintf( __( '%s B', 'aegis-ads' ), size );
			}

			if ( size < 1024 * 1024 ) {
				return sprintf( __( '%s KB', 'aegis-ads' ), Math.max( 1, Math.round( size / 1024 ) ) );
			}

			return sprintf( __( '%s MB', 'aegis-ads' ), ( size / ( 1024 * 1024 ) ).toFixed( 1 ) );
		}

		async function downloadPackage() {
			setBusy( true );

			try {
				const data = await api( '/package' );
				const link = document.createElement( 'a' );
				link.href = URL.createObjectURL( new Blob( [ JSON.stringify( data, null, '\t' ) ], { type: 'application/json' } ) );
				link.download = 'aegis-ads.json';
				link.click();
				URL.revokeObjectURL( link.href );
			} catch ( error ) {
				fail( error );
			} finally {
				setBusy( false );
			}
		}

		function openReset() {
			let dialog = root.querySelector( '.aad-reset' );

			if ( ! dialog ) {
				dialog = document.createElement( 'dialog' );
				dialog.className = 'aad-dialog aegis-ui-dialog aad-reset';
				root.appendChild( dialog );
			}

			const d = state.data;
			const intro = sprintf(
				__( 'This removes %1$s, %2$s, %3$s, every placement and group, and the Insights numbers, then returns to the start screen.', 'aegis-ads' ),
				sprintf( _n( '%d ad', '%d ads', d.ads.length, 'aegis-ads' ), d.ads.length ),
				sprintf( _n( '%d advertiser', '%d advertisers', d.advertisers.length, 'aegis-ads' ), d.advertisers.length ),
				sprintf( _n( '%d campaign', '%d campaigns', d.campaigns.length, 'aegis-ads' ), d.campaigns.length )
			);

			dialog.innerHTML = `<div class="aad-dialog-form aegis-ui-dialog-frame">
				<div class="aad-dialog-head aegis-ui-dialog-head"><h2>${ icon( 'warning' ) } ${ esc( __( 'Reset Ads', 'aegis-ads' ) ) }</h2><button type="button" class="aegis-ui-icon-btn aad-reset-x" aria-label="${ esc( __( 'Close', 'aegis-ads' ) ) }">${ icon( 'no-alt' ) }</button></div>
				<div class="aad-dialog-body aegis-ui-dialog-body">
				<p>${ esc( intro ) }</p>
				<ul class="aad-reset-list">
					<li>${ icon( 'yes' ) } ${ esc( __( 'Settings, network connections, ads.txt, and the media kit page stay. The starter placements come back, turned off.', 'aegis-ads' ) ) }</li>
					<li>${ icon( 'download' ) } <button type="button" class="aad-reset-export">${ esc( __( 'Download a Backup First', 'aegis-ads' ) ) }</button></li>
				</ul>
				<label class="aegis-ui-check"><input type="checkbox" class="aad-reset-permanent"> <span>${ esc( __( 'Delete ads permanently (otherwise they go to the Trash and can be restored)', 'aegis-ads' ) ) }</span></label>
				<label class="aegis-ui-field"><span>${ esc( __( 'Type RESET to Confirm', 'aegis-ads' ) ) }</span>
					<input type="text" class="aegis-ui-input aad-reset-confirm" autocomplete="off" spellcheck="false" placeholder="RESET"></label>
				<p class="aad-reset-error" role="alert" hidden></p>
				</div>
				<div class="aad-dialog-foot aegis-ui-dialog-foot">
					<button type="button" class="button aad-reset-x">${ esc( __( 'Cancel', 'aegis-ads' ) ) }</button>
					<button type="button" class="button aegis-ui-btn aegis-ui-btn--danger aad-reset-run" disabled>${ icon( 'trash' ) } ${ esc( __( 'Reset Ads', 'aegis-ads' ) ) }</button>
				</div>
			</div>`;

			const input = dialog.querySelector( '.aad-reset-confirm' );
			const run = dialog.querySelector( '.aad-reset-run' );
			let busy = false;

			input.addEventListener( 'input', () => {
				run.disabled = input.value.trim() !== 'RESET';
			} );
			dialog.querySelector( '.aad-reset-export' ).addEventListener( 'click', () => downloadPackage() );
			dialog.querySelectorAll( '.aad-reset-x' ).forEach( ( b ) => b.addEventListener( 'click', () => ! busy && dialog.close() ) );
			dialog.oncancel = ( e ) => busy && e.preventDefault();

			run.addEventListener( 'click', async () => {
				busy = true;
				run.disabled = true;
				run.lastChild.textContent = ' ' + __( 'Resetting…', 'aegis-ads' );

				try {
					const result = await api( '/reset', {
						method: 'POST',
						data: { confirm: 'RESET', permanent: dialog.querySelector( '.aad-reset-permanent' ).checked },
					} );
					busy = false;
					dialog.close();
					state.data = await api( '/state' );
					state.dirty = { ads: new Set(), placements: false, groups: false, advertisers: new Set(), campaigns: new Set() };
					state.selected = null;
					state.tab = 'overview';

					if ( state.data.insights ) {
						state.insights.data = state.data.insights;
					}

					syncUrl();
					render();
					toast(
						sprintf(
							__( 'Ads reset: %1$s, %2$s, and %3$s removed.', 'aegis-ads' ),
							sprintf( _n( '%d ad', '%d ads', result.ads || 0, 'aegis-ads' ), result.ads || 0 ),
							sprintf( _n( '%d advertiser', '%d advertisers', result.advertisers || 0, 'aegis-ads' ), result.advertisers || 0 ),
							sprintf( _n( '%d campaign', '%d campaigns', result.campaigns || 0, 'aegis-ads' ), result.campaigns || 0 )
						)
					);
				} catch ( error ) {
					busy = false;
					run.disabled = false;
					run.lastChild.textContent = ' ' + __( 'Reset Ads', 'aegis-ads' );
					const box = dialog.querySelector( '.aad-reset-error' );
					box.hidden = false;
					box.textContent = error.message || __( 'Something went wrong. Check your connection and try again.', 'aegis-ads' );
				}
			} );

			dialog.showModal();
			input.focus();
		}

		// Onboarding is a panel at the top of Overview, so it can be left and picked up again at the same step.
		function newSetupView() {
			const setup = state.data.setup;
			// A re-run starts from the saved consent mode, and does not offer to import the samples by default.
			const keep = setup.done === '1' || setup.consent !== 'off';

			return { step: 0, profile: setup.profile || 'network', consent: keep ? setup.consent : setup.suggest.mode, first: ( state.data.ads || [] ).length ? 'own' : 'sample', adsTxt: setup.lines.length > 0, busy: false };
		}

		function openSetup() {
			state.onboarding = state.onboarding || newSetupView();
			state.tab = 'overview';
			state.selected = null;
			state.panel = 'add';
			syncUrl();
			render();

			const panel = root.querySelector( '[data-onboarding]' );

			if ( panel ) {
				panel.scrollIntoView( { block: 'nearest' } );
				panel.focus( { preventScroll: true } );
			}
		}

		function drawSetup() {
			const panel = root.querySelector( '[data-onboarding]' );
			const view = state.onboarding;

			if ( ! panel || ! view ) {
				return;
			}

			const setup = state.data.setup;
			const f = setup.found;
			const names = [
				[ __( 'Found', 'aegis-ads' ), __( 'What is already on your site', 'aegis-ads' ) ],
				[ __( 'Earn', 'aegis-ads' ), __( 'Networks, direct sales, or both', 'aegis-ads' ) ],
				[ __( 'Consent', 'aegis-ads' ), __( 'When network ads may load', 'aegis-ads' ) ],
				[ __( 'First Ad', 'aegis-ads' ), __( 'Start with a sample or your own', 'aegis-ads' ) ],
			];
			const label = { complianz: 'Complianz', 'cookie-law-info': 'CookieYes', cookiebot: 'Cookiebot', 'real-cookie-banner': 'Real Cookie Banner', 'wp-consent-api': 'WP Consent API', woocommerce: 'WooCommerce', 'paid-memberships-pro': 'Paid Memberships Pro', memberpress: 'MemberPress', 'restrict-content': 'Restrict Content', 'ultimate-member': 'Ultimate Member', 'advanced-ads': 'Advanced Ads', 'ad-inserter': 'Ad Inserter', 'quick-adsense-reloaded': 'WP QUADS', 'wp-quads': 'WP QUADS', 'complianz-gdpr': 'Complianz' };
			const names_of = ( list ) => ( list || [] ).map( ( item ) => label[ item.plugin ] || item.plugin ).join( ', ' );

			function row( text, value ) {
				return `<div class="aad-setup-row"><span>${ esc( text ) }</span><span class="aegis-ui-pill ${ value ? 'aegis-ui-pill--ok' : '' }">${ esc( value || __( 'Not Found', 'aegis-ads' ) ) }</span></div>`;
			}

			function options( key, list ) {
				const questions = { profile: __( 'How do you want to earn?', 'aegis-ads' ), consent: __( 'Consent', 'aegis-ads' ), first: __( 'Your First Ad', 'aegis-ads' ) };

				return `<div role="radiogroup" aria-label="${ esc( questions[ key ] || '' ) }">${ list.map( ( [ value, title, hint ] ) => `<label class="aad-setup-opt ${ view[ key ] === value ? 'is-on' : '' }"><input type="radio" name="${ key }" value="${ esc( value ) }" ${ view[ key ] === value ? 'checked' : '' }><span><strong>${ esc( title ) }</strong><small>${ esc( hint ) }</small></span></label>` ).join( '' ) }</div>`;
			}

			let html = '';

			if ( view.step === 0 ) {
				html = `<p><strong>${ esc( __( 'What we found on your site', 'aegis-ads' ) ) }</strong></p>
					${ row( __( 'Google AdSense Publisher ID', 'aegis-ads' ), f.adsense ) }
					${ row( 'WooCommerce', names_of( f.shop ) ) }
					${ row( __( 'Membership Plugin', 'aegis-ads' ), names_of( f.membership ) ) }
					${ row( __( 'Consent Tool', 'aegis-ads' ), names_of( f.consent ) ) }
					${ row( __( 'Other Ads Plugin', 'aegis-ads' ), names_of( f.ads ) ) }
					${ f.ads.length ? `<p class="aegis-ui-muted">${ esc( __( 'You can bring its ads over later with Tools, Import.', 'aegis-ads' ) ) }</p>` : '' }`;
			} else if ( view.step === 1 ) {
				html = `<p><strong>${ esc( __( 'How do you want to earn?', 'aegis-ads' ) ) }</strong></p>${ options( 'profile', [
					[ 'network', __( 'Network Ads', 'aegis-ads' ), __( 'AdSense, Ad Manager, Mediavine and others.', 'aegis-ads' ) ],
					[ 'direct', __( 'Direct Sales', 'aegis-ads' ), __( 'Sell ad space to advertisers with packages and reports.', 'aegis-ads' ) ],
					[ 'both', __( 'Both', 'aegis-ads' ), __( 'Direct ads first, a network behind them.', 'aegis-ads' ) ],
				] ) }`;
			} else if ( view.step === 2 ) {
				html = `<p><strong>${ esc( __( 'Consent', 'aegis-ads' ) ) }</strong></p>${ f.consent.length ? `<p class="aegis-ui-muted">${ esc( sprintf( __( 'Found %s.', 'aegis-ads' ), names_of( f.consent ) ) ) }</p>` : '' }${ options( 'consent', [
					[ 'wait', __( 'Wait for Consent', 'aegis-ads' ), __( 'Network ads load only after the visitor agrees.', 'aegis-ads' ) ],
					[ 'npa', __( 'Non-personalized First', 'aegis-ads' ), __( 'Load basic ads, then personalize after consent.', 'aegis-ads' ) ],
					[ 'off', __( 'Not Needed', 'aegis-ads' ), __( 'For sites with no visitors who need consent.', 'aegis-ads' ) ],
				] ) }`;
			} else {
				html = `<p><strong>${ esc( __( 'Your First Ad', 'aegis-ads' ) ) }</strong></p>${ options( 'first', [
					[ 'sample', __( 'Try a Sample Ad', 'aegis-ads' ), __( 'Imports the sample ads, so you can see how each type looks.', 'aegis-ads' ) ],
					[ 'own', __( 'Create My Own', 'aegis-ads' ), __( 'Open the ads list.', 'aegis-ads' ) ],
					[ 'import', __( 'Import from Another Plugin', 'aegis-ads' ), __( 'Advanced Ads, Ad Inserter, WP QUADS, WP AdCenter, or a backup.', 'aegis-ads' ) ],
				] ) }
				${ setup.lines.length ? `<label class="aad-setup-row"><span>${ esc( __( 'Publish ads.txt with the lines your networks need', 'aegis-ads' ) ) }</span><input type="checkbox" data-adstxt ${ view.adsTxt ? 'checked' : '' }></label>` : '' }`;
			}

			const steps = `<ol class="aad-setup-steps">${ names.map( ( [ name, help ], i ) => `<li class="${ i === view.step ? 'is-current' : i < view.step ? 'is-done' : '' }"${ i === view.step ? ' aria-current="step"' : '' }><span class="aegis-ui-step-dot">${ i < view.step ? icon( 'yes' ) : i + 1 }</span><span><strong>${ esc( name ) }</strong><small>${ esc( help ) }</small></span></li>` ).join( '' ) }</ol>`;
			const off = view.busy ? ' disabled' : '';

			panel.innerHTML = `<div class="aegis-ui-card-head"><div><h3>${ icon( 'welcome-learn-more' ) } ${ esc( __( 'Set Up Aegis Ads', 'aegis-ads' ) ) }</h3><p>${ esc( sprintf( /* translators: 1: current step, 2: steps in total */ __( 'Step %1$d of %2$d. You can run this again from Tools.', 'aegis-ads' ), view.step + 1, names.length ) ) }</p></div><button type="button" class="aegis-ui-icon-btn" data-setup-skip aria-label="${ esc( __( 'Skip Setup', 'aegis-ads' ) ) }">${ icon( 'no-alt' ) }</button></div>
				<div class="aegis-ui-card-body aad-setup">${ steps }<div class="aad-setup-body">${ html }
					<div class="aad-setup-foot"><button type="button" class="button aegis-ui-btn" data-setup-skip${ off }>${ esc( __( 'Skip Setup', 'aegis-ads' ) ) }</button>${ view.step > 0 ? `<button type="button" class="button aegis-ui-btn" data-setup-back${ off }>${ esc( __( 'Back', 'aegis-ads' ) ) }</button>` : '' }<button type="button" class="button button-primary aegis-ui-btn" data-setup-next${ off }>${ esc( view.step < 3 ? __( 'Next', 'aegis-ads' ) : __( 'Finish Setup', 'aegis-ads' ) ) }</button></div>
				</div></div>`;

			panel.querySelectorAll( 'input[type="radio"]' ).forEach( ( input ) => input.addEventListener( 'change', () => {
				view[ input.name ] = input.value;
				drawSetup();
				panel.querySelector( `input[name="${ input.name }"]:checked` )?.focus();
			} ) );
			panel.querySelector( '[data-adstxt]' )?.addEventListener( 'change', ( event ) => {
				view.adsTxt = event.target.checked;
			} );
			panel.querySelectorAll( '[data-setup-skip]' ).forEach( ( button ) => button.addEventListener( 'click', skipSetup ) );
			panel.querySelector( '[data-setup-back]' )?.addEventListener( 'click', () => stepSetup( -1 ) );
			panel.querySelector( '[data-setup-next]' ).addEventListener( 'click', () => ( view.step < 3 ? stepSetup( 1 ) : finishSetup() ) );
		}

		function stepSetup( by ) {
			state.onboarding.step += by;
			drawSetup();
			root.querySelector( '[data-setup-next]' )?.focus();
		}

		async function skipSetup() {
			const view = state.onboarding;

			if ( ! view || view.busy ) {
				return;
			}

			view.busy = true;

			try {
				await api( '/setup', { method: 'POST', data: { skip: '1' } } );
				state.data.setup.done = '1';
			} catch ( error ) {
				toast( error.message || __( 'Something went wrong.', 'aegis-ads' ), 'error' );
			}

			state.onboarding = null;
			renderCanvas();
		}

		async function finishSetup() {
			const view = state.onboarding;

			if ( view.busy ) {
				return;
			}

			view.busy = true;
			drawSetup();

			try {
				await api( '/setup', { method: 'POST', data: { profile: view.profile, consent: view.consent, first: view.first, ads_txt: view.adsTxt ? '1' : '0' } } );
				state.data = await api( '/state' );
				state.selected = null;
				state.onboarding = null;

				// The Settings tab is drawn once by PHP. Without this, saving it would put the old values back.
				[ [ 'consent', state.data.setup.consent ], [ 'consent_cmp', state.data.setup.consentCmp ] ].forEach( ( [ key, value ] ) => {
					document.querySelectorAll( `[data-aad="${ key }"]` ).forEach( ( field ) => {
						field.value = value;
					} );
				} );
				toast( __( 'Setup finished.', 'aegis-ads' ) );

				if ( view.first === 'import' ) {
					openImport();
				} else if ( view.profile === 'direct' ) {
					state.tab = 'packages';
				} else {
					state.tab = 'ads';
				}

				render();
			} catch ( error ) {
				view.busy = false;
				toast( error.message || __( 'Something went wrong.', 'aegis-ads' ), 'error' );
				drawSetup();
			}
		}

		/** A dialog appended to the body sits outside the app, so it carries the appearance itself. */
		function themeDialog( dialog ) {
			dialog.classList.add( 'aegis-app-tokens' );
			dialog.classList.toggle( 'is-dark', root.classList.contains( 'is-dark' ) );
		}

		function openImport( preset ) {
			const view = { file: null, busy: false, xhr: null, applied: false, openAds: false };
			const dialog = document.createElement( 'dialog' );
			dialog.className = 'aad-dialog aegis-ui-dialog';
			themeDialog( dialog );
			dialog.innerHTML = `<form class="aad-dialog-form aegis-ui-dialog-frame" method="dialog">
				<div class="aad-dialog-head aegis-ui-dialog-head"><h2>${ esc( __( 'Import', 'aegis-ads' ) ) }</h2><button type="button" class="aegis-ui-icon-btn" data-close aria-label="${ esc( __( 'Close', 'aegis-ads' ) ) }">${ icon( 'no-alt' ) }</button></div>
				<div class="aad-dialog-body aegis-ui-dialog-body"></div>
				<div class="aad-dialog-foot aegis-ui-dialog-foot"></div>
			</form>`;

			const body = () => dialog.querySelector( '.aad-dialog-body' );
			const foot = () => dialog.querySelector( '.aad-dialog-foot' );

			function lock( busy ) {
				view.busy = busy;
				dialog.querySelector( '[data-close]' ).disabled = busy;
			}

			function choose() {
				lock( false );
				const file = view.file;
				body().innerHTML = `<p class="aegis-ui-muted">${ esc( __( 'Bring ads in from a backup, or add the sample set shipped with the plugin. Importing the same file again updates those ads.', 'aegis-ads' ) ) }</p>
					<label class="aad-drop aegis-ui-drop"><input type="file" accept="application/json,.json,text/xml,.xml,text/plain,.txt"><span class="dashicons dashicons-upload" aria-hidden="true"></span><strong>${ esc( __( 'Choose a backup, or a file from Advanced Ads, Ad Inserter, WP QUADS, or WP AdCenter', 'aegis-ads' ) ) }</strong><span>${ esc( __( 'Or drop it here.', 'aegis-ads' ) ) }</span></label>
					${ file ? `<div class="aad-file aegis-ui-file"><span class="dashicons dashicons-media-default" aria-hidden="true"></span><span class="aegis-ui-file-text"><strong>${ esc( file.name ) }</strong><small>${ esc( formatBytes( file.size ) ) }</small></span><button type="button" class="aegis-ui-icon-btn" data-clear aria-label="${ esc( __( 'Remove File', 'aegis-ads' ) ) }">${ icon( 'no-alt' ) }</button></div>` : '' }
					${ startChoices() }`;
				foot().innerHTML = `<button type="button" class="button aegis-ui-btn aegis-ui-dialog-foot-start" data-export>${ icon( 'download' ) } ${ esc( __( 'Download Backup', 'aegis-ads' ) ) }</button><button type="button" class="button" data-close>${ esc( __( 'Cancel', 'aegis-ads' ) ) }</button><button type="button" class="button button-primary" data-go ${ file ? '' : 'disabled' }>${ esc( __( 'Import', 'aegis-ads' ) ) }</button>`;
				foot().querySelector( '[data-export]' ).addEventListener( 'click', downloadPackage );
				foot().querySelector( '[data-close]' ).addEventListener( 'click', () => dialog.close() );
				foot().querySelector( '[data-go]' ).addEventListener( 'click', begin );
				body().querySelector( '[data-clear]' )?.addEventListener( 'click', () => {
					view.file = null;
					choose();
				} );
				body().querySelector( '[data-action="sample"]' ).addEventListener( 'click', pickSample );
				body().querySelector( '[data-action="import"]' ).addEventListener( 'click', () => body().querySelector( 'input[type="file"]' ).click() );
				body().querySelector( '[data-action="ad-inserter"]' )?.addEventListener( 'click', () => {
					if ( ! view.busy && keepEdits() ) {
						view.file = null;
						upload( { format: 'ad-inserter-site' } );
					}
				} );

				const drop = body().querySelector( '.aad-drop' );
				const input = drop.querySelector( 'input' );
				input.addEventListener( 'change', () => takeFile( input.files[ 0 ] ) );
				drop.addEventListener( 'dragover', ( event ) => {
					event.preventDefault();
					drop.classList.add( 'is-dragging' );
				} );
				drop.addEventListener( 'dragleave', () => drop.classList.remove( 'is-dragging' ) );
				drop.addEventListener( 'drop', ( event ) => {
					event.preventDefault();
					drop.classList.remove( 'is-dragging' );
					takeFile( event.dataTransfer.files[ 0 ] );
				} );
			}

			function takeFile( file ) {
				if ( ! file || view.busy ) {
					return;
				}

				if ( file.size > 8 * 1024 * 1024 ) {
					toast( __( 'That file is larger than 8 MB. From WP AdCenter, export only its ads, not all content.', 'aegis-ads' ), 'error' );
					return;
				}

				view.file = file;
				choose();
			}

			async function pickSample() {
				if ( view.busy ) {
					return;
				}

				if ( ! config.sampleUrl ) {
					toast( __( 'The sample file is missing from the plugin.', 'aegis-ads' ), 'error' );
					return;
				}

				lock( true );
				body().innerHTML = `<p class="aegis-ui-muted">${ esc( __( 'Loading the sample file…', 'aegis-ads' ) ) }</p>`;
				foot().innerHTML = '';

				try {
					const response = await fetch( config.sampleUrl, { credentials: 'same-origin' } );

					if ( ! response.ok ) {
						throw new Error( __( 'The sample file could not be loaded.', 'aegis-ads' ) );
					}

					const blob = await response.blob();
					view.file = new File( [ blob ], 'aegis-ads-sample.json', { type: 'application/json' } );
					choose();
				} catch ( error ) {
					showFail( error.message || __( 'The sample file could not be loaded.', 'aegis-ads' ) );
				}
			}

			function showProgress() {
				lock( true );
				body().innerHTML = `<ol class="aad-import-steps">
						<li data-step="upload" class="is-current"><span class="aad-import-dot">1</span>${ esc( __( 'Upload', 'aegis-ads' ) ) }</li>
						<li data-step="import"><span class="aad-import-dot">2</span>${ esc( __( 'Import', 'aegis-ads' ) ) }</li>
					</ol>
					<div class="aad-meter aegis-ui-progress" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0"><i></i></div>
					<p class="aad-meter-text"></p>`;
				foot().innerHTML = `<button type="button" class="button" disabled>${ esc( __( 'Cancel', 'aegis-ads' ) ) }</button>`;
			}

			function setProgress( phase, loaded, total ) {
				const meter = body().querySelector( '.aad-meter' );
				const text = body().querySelector( '.aad-meter-text' );
				const steps = body().querySelectorAll( '.aad-import-steps li' );

				if ( ! meter || ! text ) {
					return;
				}

				if ( phase === 'import' ) {
					steps[ 0 ].className = 'is-done';
					steps[ 0 ].querySelector( '.aad-import-dot' ).innerHTML = '<span class="dashicons dashicons-yes" aria-hidden="true"></span>';
					steps[ 1 ].className = 'is-current';
					meter.classList.add( 'is-indeterminate' );
					meter.removeAttribute( 'aria-valuenow' );
					text.textContent = __( 'Importing… The server is saving ads, placements, and groups.', 'aegis-ads' );
					return;
				}

				const percent = total ? Math.min( 100, Math.round( ( loaded / total ) * 100 ) ) : 0;
				meter.classList.remove( 'is-indeterminate' );
				meter.setAttribute( 'aria-valuenow', String( percent ) );
				meter.querySelector( 'i' ).style.width = percent + '%';
				text.textContent = total
					? sprintf( __( 'Uploading… %1$s of %2$s (%3$d%%)', 'aegis-ads' ), formatBytes( loaded ), formatBytes( total ), percent )
					: __( 'Uploading…', 'aegis-ads' );
			}

			function showDone( result ) {
				lock( false );
				const stats = [
					[ result.ads_created || 0, __( 'New Ads', 'aegis-ads' ) ],
					[ result.ads_updated || 0, __( 'Updated Ads', 'aegis-ads' ) ],
					[ result.placements || 0, __( 'Placements', 'aegis-ads' ) ],
					[ result.groups || 0, __( 'Groups', 'aegis-ads' ) ],
				];
				body().innerHTML = `<div class="aad-done"><span class="aad-done-check"><span class="dashicons dashicons-yes" aria-hidden="true"></span></span><div><strong>${ esc( __( 'Import Finished', 'aegis-ads' ) ) }</strong><p class="aegis-ui-muted">${ esc( sprintf(
					__( '%1$s and %2$s are in this file.', 'aegis-ads' ),
					sprintf( _n( '%d advertiser', '%d advertisers', result.advertisers || 0, 'aegis-ads' ), result.advertisers || 0 ),
					sprintf( _n( '%d campaign', '%d campaigns', result.campaigns || 0, 'aegis-ads' ), result.campaigns || 0 )
				) ) }</p></div></div>
					<ul class="aad-done-stats aegis-ui-stats">${ stats.map( ( row ) => `<li class="aegis-ui-stat"><strong class="aegis-ui-stat-value">${ esc( String( row[ 0 ] ) ) }</strong><span class="aegis-ui-stat-label">${ esc( row[ 1 ] ) }</span></li>` ).join( '' ) }</ul>
					${ Array.isArray( result.notes ) && result.notes.length ? `<p><strong>${ esc( __( 'Not brought over, or changed:', 'aegis-ads' ) ) }</strong></p><ul class="aad-problems">${ result.notes.map( ( note ) => `<li>${ esc( note ) }</li>` ).join( '' ) }</ul>` : '' }`;
				foot().innerHTML = `<button type="button" class="button button-primary" data-view>${ esc( __( 'View Ads', 'aegis-ads' ) ) }</button>`;
				foot().querySelector( '[data-view]' ).addEventListener( 'click', () => {
					view.openAds = true;
					state.tab = 'ads';
					dialog.close();
				} );
			}

			function showFail( message ) {
				lock( false );
				view.xhr = null;
				body().innerHTML = `<p>${ esc( message ) }</p>`;
				foot().innerHTML = `<button type="button" class="button" data-close>${ esc( __( 'Close', 'aegis-ads' ) ) }</button><button type="button" class="button button-primary" data-retry>${ esc( __( 'Try Again', 'aegis-ads' ) ) }</button>`;
				foot().querySelector( '[data-close]' ).addEventListener( 'click', () => dialog.close() );
				foot().querySelector( '[data-retry]' ).addEventListener( 'click', choose );
			}

			// The page's REST nonce goes stale on a long-open tab. Ask WordPress for a fresh one.
			async function refreshNonce() {
				try {
					const response = await fetch( ( window.ajaxurl || '' ) + '?action=rest-nonce', { credentials: 'same-origin' } );
					const fresh = ( await response.text() ).trim();

					if ( response.ok && /^[a-f0-9]{6,20}$/i.test( fresh ) ) {
						config.restNonce = fresh;

						if ( apiFetch.nonceMiddleware ) {
							apiFetch.nonceMiddleware.nonce = fresh;
						}

						return true;
					}
				} catch ( error ) {
					return false;
				}

				return false;
			}

			function upload( payload, retried = false ) {
				showProgress();
				setProgress( 'upload', 0, view.file ? view.file.size : 0 );

				const xhr = new XMLHttpRequest();
				view.xhr = xhr;
				xhr.open( 'POST', String( config.restUrl || '' ).replace( /\/?$/, '/' ) + 'package' );
				xhr.setRequestHeader( 'Content-Type', 'application/json' );
				xhr.setRequestHeader( 'X-WP-Nonce', ( apiFetch.nonceMiddleware && apiFetch.nonceMiddleware.nonce ) || config.restNonce || ( window.wpApiSettings && window.wpApiSettings.nonce ) || '' );
				xhr.upload.addEventListener( 'progress', ( event ) => {
					if ( event.lengthComputable ) {
						setProgress( 'upload', event.loaded, event.total );
					}
				} );
				xhr.upload.addEventListener( 'load', () => setProgress( 'import' ) );
				xhr.addEventListener( 'load', async () => {
					view.xhr = null;
					let result = null;

					try {
						result = JSON.parse( xhr.responseText );
					} catch ( error ) {
						result = null;
					}

					if ( xhr.status === 403 && result && result.code === 'rest_cookie_invalid_nonce' && ! retried && await refreshNonce() ) {
						upload( payload, true );
						return;
					}

					if ( xhr.status < 200 || xhr.status >= 300 || ! result || result.code ) {
						showFail( ( result && result.message ) || __( 'Import failed.', 'aegis-ads' ) );
						return;
					}

					try {
						state.data = await api( '/state' );
						state.dirty = { ads: new Set(), placements: false, groups: false, advertisers: new Set(), campaigns: new Set() };
						state.selected = null;
						if ( state.data.insights ) {
							state.insights.data = state.data.insights;
						}
						view.applied = true;
						showDone( result );
					} catch ( error ) {
						view.applied = true;
						showFail( error.message || __( 'Import failed.', 'aegis-ads' ) );
					}
				} );
				xhr.addEventListener( 'error', () => showFail( __( 'Import failed. The server did not finish the upload.', 'aegis-ads' ) ) );
				xhr.addEventListener( 'abort', () => {
					view.xhr = null;

					if ( dialog.isConnected && dialog.open ) {
						choose();
					}
				} );
				xhr.send( JSON.stringify( payload ) );
			}

			async function begin() {
				if ( ! view.file || view.busy || ( ! view.confirmedReplace && ! keepEdits() ) ) {
					return;
				}

				let payload;
				const text = await view.file.text();

				// An Advanced Ads export is XML. The server converts it.
				if ( text.trimStart().startsWith( '<' ) ) {
					// WP AdCenter has no export of its own: a WordPress export file holds its ads.
					if ( text.includes( 'wpadcenter-ads' ) && text.includes( '<rss' ) ) {
						view.confirmedReplace = false;
						upload( { format: 'wp-adcenter-xml', xml: text } );
						return;
					}

					if ( ! text.includes( '<advads-export' ) ) {
						toast( __( 'That file is not an Advanced Ads or WP AdCenter export.', 'aegis-ads' ), 'error' );
						return;
					}

					view.confirmedReplace = false;
					upload( { format: 'advanced-ads-xml', xml: text } );
					return;
				}

				// Ad Inserter's saved settings text. The server converts it.
				if ( text.trimStart().startsWith( ':AI:' ) || /^a:\d+:\{/.test( text.trimStart() ) ) {
					view.confirmedReplace = false;
					upload( { format: 'ad-inserter-text', text } );
					return;
				}

				try {
					payload = JSON.parse( text );
				} catch ( error ) {
					toast( __( 'That file is not JSON.', 'aegis-ads' ), 'error' );
					return;
				}

				// WP QUADS settings (JSON with a list of ads that have an ad type). The server converts them.
				if ( payload && ! payload.format && payload.ads && typeof payload.ads === 'object' && Object.values( payload.ads ).some( ( ad ) => ad && ad.ad_type ) ) {
					view.confirmedReplace = false;
					upload( { format: 'wp-quads-json', text } );
					return;
				}

				if ( ! payload || payload.format !== 'aegis-ads' || Number( payload.version ) !== 1 ) {
					toast( __( 'That file is not an Aegis Ads package.', 'aegis-ads' ), 'error' );
					return;
				}

				// The sample and some backups reassign placements that already show an ad. Say so first.
				const replaced = payload.placement_mode === 'assign' ? ( state.data.placements || [] ).filter( ( placement ) => placement.ad ).length : 0;

				if ( replaced > 0 && ! view.confirmedReplace ) {
					body().innerHTML = `<p><strong>${ esc( __( 'This import changes your placements.', 'aegis-ads' ) ) }</strong></p><p class="aegis-ui-muted">${ esc( sprintf( _n( '%d placement already shows an ad. The import will show the ads from this file there instead, and it publishes its ads.', '%d placements already show ads. The import will show the ads from this file there instead, and it publishes its ads.', replaced, 'aegis-ads' ), replaced ) ) }</p><p class="aegis-ui-muted">${ esc( __( 'Download a backup first if you may want the current setup back.', 'aegis-ads' ) ) }</p>`;
					foot().innerHTML = `<button type="button" class="button" data-back>${ esc( __( 'Back', 'aegis-ads' ) ) }</button><button type="button" class="button button-primary" data-continue>${ esc( __( 'Import Anyway', 'aegis-ads' ) ) }</button>`;
					foot().querySelector( '[data-back]' ).addEventListener( 'click', choose );
					foot().querySelector( '[data-continue]' ).addEventListener( 'click', () => {
						view.confirmedReplace = true;
						begin();
					} );
					return;
				}

				view.confirmedReplace = false;
				upload( payload );
			}

			dialog.addEventListener( 'cancel', ( event ) => {
				if ( view.busy ) {
					event.preventDefault();
				}
			} );
			dialog.querySelector( 'form' ).addEventListener( 'submit', ( event ) => {
				event.preventDefault();
				begin();
			} );
			dialog.querySelector( '[data-close]' ).addEventListener( 'click', () => {
				if ( ! view.busy ) {
					dialog.close();
				}
			} );
			dialog.addEventListener( 'close', () => {
				if ( view.xhr ) {
					view.xhr.abort();
				}

				if ( view.applied ) {
					render();
				}

				dialog.remove();
			} );

			document.body.appendChild( dialog );
			dialog.showModal();

			if ( preset === 'sample' ) {
				pickSample();
			} else {
				choose();
			}
		}

		function openNetwork( key ) {
			const n = network( key );
			const dialog = document.createElement( 'dialog' );
			dialog.className = 'aad-dialog aegis-ui-dialog';
			themeDialog( dialog );

			const fields = Object.entries( n.fields )
				.map( ( [ name, def ] ) => {
					const value = n.values[ name ] ?? '';
					let control;

					if ( def.type === 'toggle' ) {
						return `<label class="aegis-ui-check"><input type="checkbox" name="${ esc( name ) }"${ value === '1' ? ' checked' : '' }> ${ esc( def.label ) }</label>${ def.help ? `<small class="aegis-ui-muted" style="margin:0 0 10px 24px;display:block">${ esc( def.help ) }</small>` : '' }`;
					}

					if ( def.type === 'select' ) {
						control = `<select class="aegis-ui-input" name="${ esc( name ) }">${ Object.entries( def.options )
							.map( ( [ v, l ] ) => `<option value="${ esc( v ) }"${ v === value ? ' selected' : '' }>${ esc( l ) }</option>` )
							.join( '' ) }</select>`;
					} else if ( def.type === 'textarea' ) {
						control = `<textarea class="aegis-ui-input aad-code" name="${ esc( name ) }" rows="6" placeholder="${ esc( def.placeholder || '' ) }">${ esc( value ) }</textarea>`;
					} else {
						control = `<input class="aegis-ui-input" name="${ esc( name ) }" value="${ esc( value ) }" placeholder="${ esc( def.placeholder || '' ) }"${ def.type === 'number' ? ' type="number" min="0"' : '' }>`;
					}

					return field( def.label, control, def.help || '' );
				} )
				.join( '' );

			const google = state.data.google || {};
			const importer = key === 'adsense' || key === 'gam'
				? `<details class="aad-fieldset" open><summary>${ esc( __( 'Import Units', 'aegis-ads' ) ) }</summary>
					<p class="aegis-ui-muted">${ esc( __( 'Paste one unit per line, or connect Google and leave this empty to import the account. AdSense wants the slot id. Ad Manager wants the unit path. New ads are paused.', 'aegis-ads' ) ) }</p>
					${ config.canManage ? `${ field( __( 'Google Client ID', 'aegis-ads' ), `<input class="aegis-ui-input" name="google_client_id" value="${ esc( google.client_id || '' ) }">` ) }${ field( __( 'Google Client Secret', 'aegis-ads' ), `<input class="aegis-ui-input" name="google_client_secret" type="password" placeholder="${ esc( google.has_secret ? '••••' : '' ) }">`, __( 'The redirect URI in Google Cloud is this Advertising screen with &aegis_google=callback.', 'aegis-ads' ) ) }<p><button type="button" class="button" data-google-connect>${ esc( google.connected ? __( 'Reconnect Google', 'aegis-ads' ) : __( 'Connect Google', 'aegis-ads' ) ) }</button></p>` : '' }
					${ field( __( 'Units', 'aegis-ads' ), `<textarea class="aegis-ui-input aad-code" name="import_units" rows="4" spellcheck="false"></textarea>` ) }
					<p><button type="button" class="button" data-import-units>${ esc( __( 'Import', 'aegis-ads' ) ) }</button></p>
				</details>`
				: '';

			dialog.innerHTML = `<form class="aad-dialog-form aegis-ui-dialog-frame" method="dialog">
				<div class="aad-dialog-head aegis-ui-dialog-head"><h2>${ esc( sprintf( /* translators: %s: network */ __( '%s Setup', 'aegis-ads' ), n.label ) ) }</h2><button type="button" class="aegis-ui-icon-btn" data-close aria-label="${ esc( __( 'Close', 'aegis-ads' ) ) }">${ icon( 'no-alt' ) }</button></div>
				<div class="aad-dialog-body aegis-ui-dialog-body">
				<p class="aegis-ui-muted">${ esc( n.description ) }</p>
				<label class="aegis-ui-check" style="margin:12px 0"><input type="checkbox" name="enabled"${ n.values.enabled === '1' ? ' checked' : '' }> <strong>${ esc( __( 'Use This Network', 'aegis-ads' ) ) }</strong></label>
				${ fields }
				${ importer }
				</div>
				<div class="aad-dialog-foot aegis-ui-dialog-foot">${ n.help ? `<a class="aegis-ui-dialog-foot-start" href="${ esc( n.help ) }" target="_blank" rel="noopener">${ esc( __( 'Where do I find these?', 'aegis-ads' ) ) }</a>` : '' }<button type="button" class="button" data-close>${ esc( __( 'Cancel', 'aegis-ads' ) ) }</button><button type="submit" class="button button-primary">${ esc( __( 'Save', 'aegis-ads' ) ) }</button></div>
			</form>`;

			document.body.appendChild( dialog );
			dialog.addEventListener( 'close', () => dialog.remove() );
			dialog.querySelectorAll( '[data-close]' ).forEach( ( b ) => b.addEventListener( 'click', () => dialog.close() ) );
			const connect = dialog.querySelector( '[data-google-connect]' );
			if ( connect ) {
				connect.addEventListener( 'click', async () => {
					const saved = await api( '/google', {
						method: 'POST',
						data: {
							client_id: dialog.querySelector( '[name="google_client_id"]' ).value,
							client_secret: dialog.querySelector( '[name="google_client_secret"]' ).value,
						},
					} ).catch( fail );
					if ( saved && saved.authUrl ) {
						state.data.google = saved;
						window.location.href = saved.authUrl;
					}
				} );
			}
			const importerButton = dialog.querySelector( '[data-import-units]' );
			if ( importerButton ) {
				importerButton.addEventListener( 'click', async () => {
					setBusy( true );
					try {
						const result = await api( '/networks/import', {
							method: 'POST',
							data: { network: key, units: dialog.querySelector( '[name="import_units"]' ).value },
						} );
						const fresh = await api( '/state' );
						state.data.ads = fresh.ads;
						toast( sprintf( /* translators: 1: created, 2: skipped */ __( 'Imported %1$d. Skipped %2$d that were already here.', 'aegis-ads' ), result.created, result.skipped ) );
						dialog.close();
						render();
					} catch ( error ) {
						fail( error );
					} finally {
						setBusy( false );
					}
				} );
			}
			dialog.querySelector( 'form' ).addEventListener( 'submit', async ( e ) => {
				e.preventDefault();
				const data = {};
				new FormData( e.target ).forEach( ( v, k ) => ( data[ k ] = v ) );
				e.target.querySelectorAll( 'input[type="checkbox"]' ).forEach( ( c ) => ( data[ c.name ] = c.checked ? '1' : '0' ) );
				await saveNetwork( key, data );
				dialog.close();
			} );
			dialog.showModal();
		}

		async function saveNetwork( key, data ) {
			setBusy( true );

			try {
				const result = await api( '/networks/' + key, { method: 'POST', data } );
				state.data.networks = result.networks;
				state.data.adsTxt = result.adsTxt;
				toast( __( 'Network saved.', 'aegis-ads' ) );
				renderCanvas();
			} catch ( error ) {
				fail( error );
			} finally {
				setBusy( false );
			}
		}

		function campaignRow( c ) {
			const selected = state.selected && state.selected.kind === 'campaign' && state.selected.id === c.id;
			const achieved = c.goal_type === 'clicks' ? c.stats.clicks : c.stats.impressions;
			const progress = c.goal_type !== 'none' && c.goal ? Math.min( 100, Math.round( ( achieved / c.goal ) * 100 ) ) : null;
			const dates = [ c.start, c.end ].filter( Boolean ).join( ' – ' );

			return `<li class="aad-row${ selected ? ' is-selected' : '' }">
				<button type="button" class="aad-row-main" data-action="select" data-kind="campaign" data-id="${ c.id }">
					<span class="aad-thumb">${ icon( 'flag' ) }</span>
					<span class="aad-row-text"><strong>${ esc( c.name ) }</strong><small>${ esc( [ dates || __( 'No End Date', 'aegis-ads' ), sprintf( /* translators: %d: number of ads */ __( '%d ads', 'aegis-ads' ), c.ads.length ) ].join( ' · ' ) ) }</small></span>
				</button>
				${ progress !== null ? `<span style="width:120px" title="${ esc( num( achieved ) + ' / ' + num( c.goal ) ) }"><span class="aegis-ui-progress aegis-ui-progress--labeled"><i style="width:${ progress }%" data-label="${ progress }%"></i></span></span>` : '' }
				<span class="aad-row-meta"><span><b>${ num( c.stats.impressions ) }</b> ${ esc( __( 'impr.', 'aegis-ads' ) ) }</span><span><b>${ num( c.stats.clicks ) }</b> ${ esc( __( 'clicks', 'aegis-ads' ) ) }</span></span>
				<span class="aegis-ui-pill ${ c.running ? 'aegis-ui-pill--ok' : '' }">${ esc( c.running ? __( 'Running', 'aegis-ads' ) : __( 'Not Running', 'aegis-ads' ) ) }</span>
			</li>`;
		}

		function advertisersView() {
			let advertisers = state.data.advertisers;
			let campaigns = state.data.campaigns;

			if ( state.scope.type === 'advertiser' ) {
				advertisers = advertisers.filter( ( advertiser ) => advertiser.id === Number( state.scope.id ) );
				campaigns = campaigns.filter( ( campaign ) => Number( campaign.advertiser ) === Number( state.scope.id ) );
			} else if ( state.scope.type === 'campaign' ) {
				const campaign = findCampaign( state.scope.id );
				campaigns = campaign ? [ campaign ] : [];
				advertisers = campaign && campaign.advertiser ? advertisers.filter( ( advertiser ) => advertiser.id === Number( campaign.advertiser ) ) : [];
			}

			if ( ! advertisers.length && ! campaigns.length ) {
				return `<div class="aegis-ui-empty"><div class="aegis-ui-icon">${ icon( 'businessperson' ) }</div><h2>${ esc( __( 'Add Your First Advertiser', 'aegis-ads' ) ) }</h2><p>${ esc(
					__( 'Advertisers group your direct-sold ads and sponsored posts. Give each one campaigns with dates and impression or click goals, and track them in Insights.', 'aegis-ads' )
				) }</p></div>`;
			}

			const loose = campaigns.filter( ( c ) => ! c.advertiser || ! findAdvertiser( c.advertiser ) );

			return (
				advertisers
					.map( ( a ) => {
						const own = campaigns.filter( ( c ) => c.advertiser === a.id );
						const ads = state.data.ads.filter( ( x ) => Number( x.advertiser ) === a.id ).length;
						const selected = state.selected && state.selected.kind === 'advertiser' && state.selected.id === a.id;

						return `<section class="aegis-ui-card aad-group-box"${ selected ? ' style="border-color:var(--aegis-accent)"' : '' }>
							<div class="aad-group-head">
								<span class="aad-thumb">${ a.logo ? `<img src="${ esc( a.logo ) }" alt="">` : icon( 'businessperson' ) }</span>
								<h3>${ esc( a.name ) } <small>${ esc( sprintf( /* translators: 1: campaigns, 2: ads */ __( '%1$d campaigns · %2$d ads', 'aegis-ads' ), own.length, ads ) ) }</small></h3>
								<button type="button" class="aegis-ui-icon-btn" data-action="new-campaign" data-advertiser="${ a.id }" title="${ esc( __( 'Add Campaign', 'aegis-ads' ) ) }">${ icon( 'plus-alt2' ) }</button>
								<button type="button" class="button aegis-ui-btn" data-action="select" data-kind="advertiser" data-id="${ a.id }">${ icon( 'admin-generic' ) } ${ esc( __( 'Settings', 'aegis-ads' ) ) }</button>
							</div>
							<ul class="aad-rows">${ own.length ? own.map( campaignRow ).join( '' ) : `<li class="aad-empty-row">${ esc( __( 'No campaigns yet.', 'aegis-ads' ) ) }</li>` }</ul>
						</section>`;
					} )
					.join( '' ) +
				( loose.length
					? `<section class="aegis-ui-card aad-group-box"><div class="aad-group-head"><h3>${ esc( __( 'Campaigns Without an Advertiser', 'aegis-ads' ) ) }</h3></div><ul class="aad-rows">${ loose.map( campaignRow ).join( '' ) }</ul></section>`
					: '' )
			);
		}

		function advertiserSettings( a ) {
			return `
				<div class="aegis-ui-item-head">${ icon( 'businessperson' ) }<strong>${ esc( __( 'Advertiser', 'aegis-ads' ) ) }</strong></div>
				${ field( __( 'Name', 'aegis-ads' ), input( 'name', a.name ) ) }
				<div class="aegis-ui-field"><span>${ esc( __( 'Logo', 'aegis-ads' ) ) }</span><div class="aad-image-pick">${ a.logo ? `<img src="${ esc( a.logo ) }" alt="">` : '' }<span><button type="button" class="button aegis-ui-btn" data-action="pick-logo">${ icon( 'format-image' ) } ${ esc( a.logo ? __( 'Replace Logo', 'aegis-ads' ) : __( 'Choose Logo', 'aegis-ads' ) ) }</button></span></div><small>${ esc( __( 'Shown in "Sponsored by" credits and advertiser reports.', 'aegis-ads' ) ) }</small></div>
				${ field( __( 'Website', 'aegis-ads' ), input( 'url', a.url, 'type="url" placeholder="https://"' ) ) }
				${ field( __( 'Contact Email', 'aegis-ads' ), input( 'email', a.email, 'type="email"' ) ) }
				${ field( __( 'WordPress User', 'aegis-ads' ), input( 'user', a.user || 0, 'type="number" min="0"' ), __( 'User ID for the customer who buys packages. A completed order fills this in. Set it here to attach an existing advertiser before they buy.', 'aegis-ads' ) ) }
				${ field( __( 'Notes', 'aegis-ads' ), textarea( 'notes', a.notes, 'rows="3"' ) ) }
				<div class="aegis-ui-item-actions">
					<button type="button" class="button aegis-ui-btn" data-action="new-campaign" data-advertiser="${ a.id }">${ icon( 'flag' ) } ${ esc( __( 'Add Campaign', 'aegis-ads' ) ) }</button>
					<button type="button" class="button aegis-ui-btn aegis-ui-btn--danger" data-action="delete-advertiser" data-id="${ a.id }">${ icon( 'trash' ) } ${ esc( __( 'Delete', 'aegis-ads' ) ) }</button>
				</div>`;
		}

		function campaignSettings( c ) {
			return `
				<div class="aegis-ui-item-head">${ icon( 'flag' ) }<strong>${ esc( __( 'Campaign', 'aegis-ads' ) ) }</strong></div>
				${ field( __( 'Name', 'aegis-ads' ), input( 'name', c.name ) ) }
				${ field( __( 'Advertiser', 'aegis-ads' ), selectBox( 'advertiser', c.advertiser, [ { value: 0, label: __( 'None', 'aegis-ads' ) }, ...state.data.advertisers.map( ( a ) => ( { value: a.id, label: a.name } ) ) ] ) ) }
				<div class="aad-field-row">${ field( __( 'Start', 'aegis-ads' ), input( 'start', c.start, 'type="date"' ) ) }${ field( __( 'End', 'aegis-ads' ), input( 'end', c.end, 'type="date"' ) ) }</div>
				<p class="aegis-ui-muted" style="margin:-8px 0 16px">${ esc( config.pro ? __( 'Ads in this campaign only show between these dates.', 'aegis-ads' ) : __( 'Dates are used in reports. With Aegis Pro, ads also stop showing outside them.', 'aegis-ads' ) ) }</p>
				<div class="aad-field-row">
					${ field(
						__( 'Goal', 'aegis-ads' ),
						selectBox( 'goal_type', c.goal_type, [
							{ value: 'none', label: __( 'No Goal', 'aegis-ads' ) },
							{ value: 'impressions', label: __( 'Impressions', 'aegis-ads' ) },
							{ value: 'clicks', label: __( 'Clicks', 'aegis-ads' ) },
						] )
					) }
					${ field( __( 'Target', 'aegis-ads' ), input( 'goal', c.goal || '', 'type="number" min="0"' ) ) }
				</div>
				${ field( __( 'Budget', 'aegis-ads' ), input( 'budget', c.budget, `placeholder="${ esc( __( 'e.g. $2,000 flat', 'aegis-ads' ) ) }"` ) ) }
				${ field( __( 'Notes', 'aegis-ads' ), textarea( 'notes', c.notes, 'rows="2"' ) ) }
				<div class="aegis-ui-field"><span>${ esc( __( 'Ads in This Campaign', 'aegis-ads' ) ) }</span>${
					c.ads.length ? `<ul class="aegis-ui-list">${ c.ads.map( ( id ) => `<li><span>${ esc( findAd( id ) ? findAd( id ).title : '#' + id ) }</span></li>` ).join( '' ) }</ul>` : `<small>${ esc( __( 'Pick this campaign in an ad\'s settings.', 'aegis-ads' ) ) }</small>`
				}</div>
				<details class="aad-fieldset${ config.pro ? '' : ' is-locked' }"${ c.report_url ? ' open' : '' }>
					<summary>${ esc( __( 'Advertiser Report Link', 'aegis-ads' ) ) }${ proBadge() }</summary>
					${ proLock( __( 'Share a live, read-only report with the advertiser. Comes with Aegis Pro.', 'aegis-ads' ) ) }
					${
						c.report_url
							? `<span class="aad-code-line"><code style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap">${ esc( c.report_url ) }</code><button type="button" class="aegis-ui-icon-btn" data-action="copy" data-text="${ esc( c.report_url ) }">${ icon( 'clipboard' ) }</button></span>
							   <p class="aegis-ui-inline"><a class="button aegis-ui-btn" href="${ esc( c.report_url ) }" target="_blank" rel="noopener">${ icon( 'external' ) } ${ esc( __( 'Open', 'aegis-ads' ) ) }</a> <button type="button" class="button aegis-ui-btn aegis-ui-btn--danger" data-action="report-link" data-id="${ c.id }" data-revoke="1">${ esc( __( 'Revoke', 'aegis-ads' ) ) }</button></p>`
							: `<p class="aegis-ui-muted">${ esc( __( 'Anyone with the link sees this campaign\'s numbers, nothing else. Revoke it at any time.', 'aegis-ads' ) ) }</p><button type="button" class="button aegis-ui-btn" data-action="report-link" data-id="${ c.id }">${ icon( 'admin-links' ) } ${ esc( __( 'Create Link', 'aegis-ads' ) ) }</button>`
					}
				</details>
				<div class="aegis-ui-item-actions"><button type="button" class="button aegis-ui-btn aegis-ui-btn--danger" data-action="delete-campaign" data-id="${ c.id }">${ icon( 'trash' ) } ${ esc( __( 'Delete Campaign', 'aegis-ads' ) ) }</button></div>`;
		}

		function focusName() {
			const nameField = root.querySelector( '.aegis-ui-panel [data-bind="name"]' );

			if ( nameField ) {
				nameField.focus();
				nameField.select();
			}
		}

		async function newAdvertiser( name ) {
			setBusy( true );

			try {
				const adv = await api( '/advertisers', { method: 'POST', data: { name: name || __( 'New Advertiser', 'aegis-ads' ) } } );
				state.data.advertisers.push( adv );
				state.scope = { type: 'advertiser', id: adv.id };
				state.insights.data = null;

				if ( state.tab === 'overview' ) {
					state.tab = 'advertisers';
				}

				syncUrl();
				render();
				select( 'advertiser', adv.id );
				focusName();
			} catch ( error ) {
				fail( error );
			} finally {
				setBusy( false );
			}
		}

		async function newCampaign( advertiser = 0 ) {
			setBusy( true );

			try {
				const campaign = await api( '/campaigns', { method: 'POST', data: { name: __( 'New Campaign', 'aegis-ads' ), advertiser } } );
				campaign.ads = campaign.ads || [];
				campaign.stats = campaign.stats || { impressions: 0, clicks: 0, viewable: 0, ctr: 0 };
				state.data.campaigns.push( campaign );
				state.scope = { type: 'campaign', id: campaign.id };
				state.insights.data = null;
				syncUrl();
				render();
				select( 'campaign', campaign.id );
				focusName();
			} catch ( error ) {
				fail( error );
			} finally {
				setBusy( false );
			}
		}

		function adsTxtView() {
			const a = state.data.adsTxt;
			const s = a.settings;
			const existing = s.content.split( /\r?\n/ ).map( ( l ) => l.trim().toLowerCase() );
			const missing = a.hints.lines.filter( ( h ) => ! existing.includes( h.line.toLowerCase() ) );
			const notices = [];

			if ( ! a.status.root ) {
				notices.push( [ 'err', __( 'WordPress is installed in a subfolder, so it cannot answer /ads.txt at the domain root. Upload an ads.txt file to the root of your domain instead.', 'aegis-ads' ) ] );
			}

			if ( a.status.file ) {
				notices.push( [ 'warn', __( 'An ads.txt file exists in your site\'s root folder. Your web server serves that file, so these settings have no effect until you delete it.', 'aegis-ads' ) ] );
			}

			return `
				${ ui.head( {
					icon: 'media-text',
					titleHtml: `${ esc( __( 'ads.txt manager', 'aegis-ads' ) ) } ${ s.enabled === '1' ? ui.pill( __( 'Published', 'aegis-ads' ), 'ok' ) : '' }`,
					desc: __( 'Authorized Digital Sellers: the list of companies allowed to sell your ad space. Networks pay only for inventory listed here.', 'aegis-ads' ),
					actions: `<a class="button aegis-ui-btn" href="${ esc( a.status.url ) }" target="_blank" rel="noopener">${ icon( 'external' ) } ${ esc( __( 'View ads.txt', 'aegis-ads' ) ) }</a>`,
				} ) }
				${ notices.map( ( [ type, text ] ) => `<div class="aegis-ui-notice aegis-ui-notice--${ type }">${ icon( 'warning' ) }<p>${ esc( text ) }</p></div>` ).join( '' ) }
				<div class="aegis-ui-grid aad-adstxt">
					<section class="aegis-ui-card aegis-ui-card--wide">
						<div class="aegis-ui-card-head"><div><h3>${ switchControl( 'data-adstxt="enabled"', s.enabled === '1', __( 'Serve ads.txt', 'aegis-ads' ) ) } ${ esc( __( 'Serve /ads.txt', 'aegis-ads' ) ) }</h3></div>
							<div class="aegis-ui-segmented" role="group">
								<button type="button" data-action="adstxt-mode" data-value="content" class="${ s.mode === 'content' ? 'is-active' : '' }">${ esc( __( 'Write the Lines', 'aegis-ads' ) ) }</button>
								<button type="button" data-action="adstxt-mode" data-value="redirect" class="${ s.mode === 'redirect' ? 'is-active' : '' }">${ esc( __( 'Redirect to a Network', 'aegis-ads' ) ) }</button>
							</div>
						</div>
						<div class="aegis-ui-card-body">
							${
								s.mode === 'redirect'
									? `${ field( __( 'Redirect To', 'aegis-ads' ), `<input class="aegis-ui-input" data-adstxt="redirect" type="url" value="${ esc( s.redirect ) }" placeholder="https://">`, __( 'Mediavine, Raptive, and Ezoic host and update your ads.txt for you; /ads.txt then redirects there.', 'aegis-ads' ) ) }
									   ${ a.hints.redirect && a.hints.redirect.url !== s.redirect ? `<p><button type="button" class="button aegis-ui-btn" data-action="adstxt-use-redirect">${ icon( 'yes' ) } ${ esc( sprintf( /* translators: %s: network */ __( 'Use the %s address', 'aegis-ads' ), network( a.hints.redirect.network ).label ) ) }</button> <code>${ esc( a.hints.redirect.url ) }</code></p>` : '' }`
									: `<textarea class="aegis-ui-input aad-code" data-adstxt="content" aria-label="${ esc( __( 'ads.txt content', 'aegis-ads' ) ) }" spellcheck="false" placeholder="google.com, pub-0000000000000000, DIRECT, f08c47fec0942fa0">${ esc( s.content ) }</textarea>
									   ${ a.problems.length ? `<ul class="aad-problems">${ a.problems.map( ( p ) => `<li>${ esc( sprintf( /* translators: 1: line number, 2: problem */ __( 'Line %1$d: %2$s', 'aegis-ads' ), p.line, p.message ) ) }</li>` ).join( '' ) }</ul>` : '' }`
							}
							<p class="aegis-ui-inline" style="margin-top:16px"><button type="button" class="button button-primary aegis-ui-btn" data-action="adstxt-save">${ icon( 'saved' ) } ${ esc( __( 'Save ads.txt', 'aegis-ads' ) ) }</button></p>
						</div>
					</section>
					<section class="aegis-ui-card">
						<div class="aegis-ui-card-head"><div><h3>${ esc( __( 'Ownership', 'aegis-ads' ) ) }</h3><p>${ esc( __( 'ads.txt 1.1 lines that say who owns and who manages this site. They are added to the end of the file.', 'aegis-ads' ) ) }</p></div></div>
						<div class="aegis-ui-card-body">
							${ field( __( 'Owner Domain', 'aegis-ads' ), `<input class="aegis-ui-input" data-adstxt="owner_domain" type="text" value="${ esc( s.owner_domain ) }" placeholder="example.com" autocomplete="off" spellcheck="false">`, __( 'The domain of the company that owns this site, from your ads.txt partners. Optional.', 'aegis-ads' ) ) }
							${ field( __( 'Manager Domain', 'aegis-ads' ), `<input class="aegis-ui-input" data-adstxt="manager_domain" type="text" value="${ esc( s.manager_domain ) }" placeholder="agency.example" autocomplete="off" spellcheck="false">`, __( 'The domain of the company that manages your ad space for you. Optional.', 'aegis-ads' ) ) }
							${ field( __( 'Manager Country', 'aegis-ads' ), `<input class="aegis-ui-input" data-adstxt="manager_country" type="text" maxlength="2" value="${ esc( s.manager_country ) }" placeholder="US" autocomplete="off" spellcheck="false">`, __( 'A two-letter country code, if the manager covers one country. Leave empty for every country.', 'aegis-ads' ) ) }
						</div>
					</section>
					<section class="aegis-ui-card">
						<div class="aegis-ui-card-head"><div><h3>${ esc( __( 'Earlier Versions', 'aegis-ads' ) ) }</h3><p>${ esc( __( 'The last ten saved versions. Restoring fills the form; save to publish it.', 'aegis-ads' ) ) }</p></div></div>
						<div class="aegis-ui-card-body">${
							a.history && a.history.length
								? `<ul class="aegis-ui-list">${ a.history.map( ( h, i ) => `<li><span>${ esc( new Date( h.time * 1000 ).toLocaleString() ) }</span><button type="button" class="button-link" data-action="adstxt-restore" data-index="${ i }">${ esc( __( 'Restore', 'aegis-ads' ) ) }</button></li>` ).join( '' ) }</ul>`
								: `<p class="aegis-ui-muted">${ esc( __( 'Nothing yet. Each save keeps the version it replaces.', 'aegis-ads' ) ) }</p>`
						}</div>
					</section>
					<section class="aegis-ui-card">
						<div class="aegis-ui-card-head"><div><h3>${ icon( 'lightbulb' ) } ${ esc( __( 'From Your Networks', 'aegis-ads' ) ) }</h3><p>${ esc( __( 'Lines your connected networks need. Your network may ask for more (resellers); paste those too.', 'aegis-ads' ) ) }</p></div></div>
						<div class="aegis-ui-card-body">${
							missing.length
								? `<ul class="aegis-ui-list">${ missing.map( ( h ) => `<li><span><code>${ esc( h.line ) }</code></span><button type="button" class="button-link" data-action="adstxt-add" data-line="${ esc( h.line ) }">${ esc( __( 'Add', 'aegis-ads' ) ) }</button></li>` ).join( '' ) }</ul>`
								: `<p class="aegis-ui-muted">${ esc( a.hints.lines.length ? __( 'Every suggested line is in your ads.txt.', 'aegis-ads' ) : __( 'Add publisher IDs in Networks to get suggestions.', 'aegis-ads' ) ) }</p>`
						}</div>
					</section>
					<section class="aegis-ui-card">
						<div class="aegis-ui-card-head"><div><h3>${ switchControl( 'data-adstxt="app_enabled"', s.app_enabled === '1', __( 'Serve app-ads.txt', 'aegis-ads' ) ) } ${ esc( __( 'app-ads.txt', 'aegis-ads' ) ) }</h3><p>${ esc( __( 'For mobile apps that list this site as their developer website.', 'aegis-ads' ) ) }</p></div></div>
						<div class="aegis-ui-card-body"><textarea class="aegis-ui-input aad-code" data-adstxt="app_content" aria-label="${ esc( __( 'app-ads.txt', 'aegis-ads' ) ) }" spellcheck="false" style="min-height:120px">${ esc( s.app_content ) }</textarea></div>
					</section>
				</div>`;
		}

		function readAdsTxt() {
			const s = state.data.adsTxt.settings;
			root.querySelectorAll( '[data-adstxt]' ).forEach( ( el ) => {
				s[ el.dataset.adstxt ] = el.type === 'checkbox' ? ( el.checked ? '1' : '0' ) : el.value;
			} );
			return s;
		}

		async function saveAdsTxt() {
			setBusy( true );

			try {
				state.data.adsTxt = await api( '/adstxt', { method: 'POST', data: readAdsTxt() } );
				toast( __( 'ads.txt saved.', 'aegis-ads' ) );
				renderCanvas();
			} catch ( error ) {
				fail( error );
			} finally {
				setBusy( false );
			}
		}

		function insightsView() {
			const i = state.insights;
			const ranges = [
				[ 7, __( '7 Days', 'aegis-ads' ) ],
				[ 30, __( '30 Days', 'aegis-ads' ) ],
				[ 90, __( '90 Days', 'aegis-ads' ) ],
				[ 365, __( '12 Months', 'aegis-ads' ) ],
			];

			return `
				<div class="aegis-ui-filters">
					${ config.pro && window.aegisChart ? '<div class="aad-period"></div>' : `<div class="aegis-ui-segmented" role="group" aria-label="${ esc( __( 'Date Range', 'aegis-ads' ) ) }">${ ranges
						.map( ( [ d, label ] ) => `<button type="button" data-action="insights-days" data-value="${ d }" class="${ i.days === d ? 'is-active' : '' }"${ ! config.pro && d !== 30 ? ' disabled' : '' }>${ esc( label ) }</button>` )
						.join( '' ) }</div>` }
					<div class="aegis-ui-segmented" role="group" aria-label="${ esc( __( 'Breakdown', 'aegis-ads' ) ) }">${ Object.entries( config.breakdowns )
						.map( ( [ key, label ] ) => `<button type="button" data-action="insights-by" data-value="${ key }" class="${ i.by === key ? 'is-active' : '' }"${ ! config.pro && key !== 'ad' ? ' disabled' : '' }>${ esc( label ) }</button>` )
						.join( '' ) }</div>
					${ config.pro ? `<a class="button aegis-ui-btn" data-action="insights-export" href="#">${ icon( 'download' ) } ${ esc( __( 'Export CSV', 'aegis-ads' ) ) }</a>` : proBadge() }
				</div>
				${ config.pro ? '' : `<div class="aegis-ui-notice">${ icon( 'info' ) }<p>${ esc( __( 'The last 30 days by ad. Aegis Pro adds date ranges, breakdowns by placement, device, advertiser, and campaign, CSV export, email reports, and GA4 forwarding.', 'aegis-ads' ) ) } <a href="${ esc( config.licenseUrl ) }">${ esc( __( 'Get Aegis Pro', 'aegis-ads' ) ) }</a></p></div>` }
				<div class="aad-insights-body">${ insightsMarkup( insightsReady() ? i.data : null ) }</div>`;
		}

		function insightsReady() {
			const i = state.insights;
			return !! ( i.data && ( i.data.range || '' ) === rangeKey() && i.data.by === i.by && Number( i.data.days ) === Number( i.days ) && ( i.data.scope || 'all:0' ) === scopeKey() );
		}

		// The dates asked for, or none for the recent-days presets.
		function rangeKey() {
			const i = state.insights;
			return i.from ? `&from=${ i.from }&to=${ i.to }` : '';
		}

		function insightsMarkup( report ) {
			const r = report || {
				from: '',
				to: '',
				by: state.insights.by,
				daily: [],
				rows: [],
				blocked: 0,
				totals: { impressions: 0, viewable: 0, clicks: 0, ctr: 0 },
				previous: { impressions: 0, viewable: 0, clicks: 0, ctr: 0 },
			};
			const t = r.totals;
			const p = r.previous;
			const viewability = t.impressions ? ( t.viewable / t.impressions ) * 100 : 0;
			const title = r.from ? sprintf( /* translators: 1: start date, 2: end date */ __( 'Impressions, %1$s to %2$s', 'aegis-ads' ), r.from, r.to ) : __( 'Impressions', 'aegis-ads' );

			return `
				${ ui.stats( [
					{ label: __( 'Impressions', 'aegis-ads' ), value: num( t.impressions ), metaHtml: ui.trend( t.impressions, p.impressions ) },
					/* translators: %s: percent */
					{ label: __( 'Viewable', 'aegis-ads' ), value: num( t.viewable ), meta: sprintf( __( '%s viewability', 'aegis-ads' ), pct( viewability, 1 ) ) },
					{ label: __( 'Clicks', 'aegis-ads' ), value: num( t.clicks ), metaHtml: ui.trend( t.clicks, p.clicks ) },
					{ label: __( 'Click-through Rate', 'aegis-ads' ), value: pct( t.ctr ) },
					...( config.pro && r.blocked ? [ { label: __( 'Ad-blocked Page Views', 'aegis-ads' ), value: num( r.blocked ) } ] : [] ),
				] ) }
				<section class="aegis-ui-card"><div class="aegis-ui-card-head"><div><h3>${ esc( title ) }</h3></div></div><div class="aegis-ui-card-body">${ lineChart( r.daily ) }</div></section>
				<section class="aegis-ui-card"><div class="aegis-ui-card-body">
					<table class="aegis-ui-table">
						<thead><tr><th>${ esc( config.breakdowns[ r.by ] || '' ) }</th><th>${ esc( __( 'Impressions', 'aegis-ads' ) ) }</th><th>${ esc( __( 'Viewability', 'aegis-ads' ) ) }</th><th>${ esc( __( 'Clicks', 'aegis-ads' ) ) }</th><th>${ esc( __( 'CTR', 'aegis-ads' ) ) }</th></tr></thead>
						<tbody>${
							r.rows.length
								? r.rows.map( ( row ) => `<tr><td>${ esc( row.label ) }</td><td>${ num( row.impressions ) }</td><td>${ pct( row.viewability, 1 ) }</td><td>${ num( row.clicks ) }</td><td>${ pct( row.ctr ) }</td></tr>` ).join( '' )
								: `<tr><td colspan="5" class="aegis-ui-muted">${ esc( __( 'Nothing recorded in this period yet.', 'aegis-ads' ) ) }</td></tr>`
						}</tbody>
					</table>
					<p class="aegis-ui-muted" style="margin-top:12px">${ esc( __( 'Clicks on network ads happen inside the network\'s frame and are not counted here; see them in the network\'s reports.', 'aegis-ads' ) ) }</p>
				</div></section>`;
		}

		async function loadInsights() {
			const i = state.insights;

			if ( insightsReady() ) {
				return;
			}

			const box = () => root.querySelector( '.aad-insights-body' );

			try {
				const range = rangeKey();
				let path = `/insights?days=${ i.days }&by=${ i.by }${ range }`;

				if ( state.scope.type === 'advertiser' ) {
					path += '&advertiser=' + state.scope.id;
				}

				if ( state.scope.type === 'campaign' ) {
					path += '&campaign=' + state.scope.id;
				}

				const report = await api( path );
				report.days = i.days;
				report.range = range;
				report.scope = scopeKey();
				i.data = report;
			} catch ( error ) {
				if ( box() ) {
					box().innerHTML = `<p class="aegis-ui-muted">${ esc( ( error && error.message ) || '' ) }</p>`;
				}
				return;
			}

			if ( ! box() || state.tab !== 'insights' ) {
				return;
			}

			box().innerHTML = insightsMarkup( i.data );
			mountCharts();
		}

		function palette() {
			const hint = ( text ) => `<p class="aegis-ui-hint">${ icon( 'info-outline' ) }<span>${ esc( text ) }</span></p>`;
			const item = ( action, ic, label, data = '', disabled = false ) => `<button type="button" class="aegis-ui-palette-item" data-action="${ action }" ${ data }${ disabled ? ' disabled' : '' }>${ icon( ic ) }<span>${ esc( label ) }</span></button>`;

			if ( state.tab === 'ads' ) {
				const creatives = [
					[ 'aegis-ads/creative-native-card', __( 'Sponsored Card', 'aegis-ads' ) ],
					[ 'aegis-ads/creative-sponsor-banner', __( 'Presented by Banner', 'aegis-ads' ) ],
					[ 'aegis-ads/creative-split-promo', __( 'Split promo', 'aegis-ads' ) ],
					[ 'aegis-ads/creative-house-newsletter', __( 'Newsletter house ad', 'aegis-ads' ) ],
					[ 'aegis-ads/creative-house-advertise', __( 'Advertise with us house ad', 'aegis-ads' ) ],
				];

				return `${ hint( __( 'Click an ad type to create a paused ad, then fill it in here.', 'aegis-ads' ) ) }
					<p class="aegis-ui-palette-title">${ esc( __( 'Ad Types', 'aegis-ads' ) ) }</p>
					<div class="aegis-ui-palette">${ config.adTypes.filter( canWrite ).map( ( t ) => item( 'new-ad', t.icon, t.label, `data-type="${ esc( t.key ) }" title="${ esc( t.description ) }"` ) ).join( '' ) }</div>
					<p class="aegis-ui-palette-title">${ esc( __( 'Block Ads from Patterns', 'aegis-ads' ) ) }</p>
					<div class="aegis-ui-palette aegis-ui-palette--list">${ creatives.map( ( [ name, label ] ) => item( 'new-ad-pattern', 'block-default', label, `data-pattern="${ esc( name ) }"` ) ).join( '' ) }</div>`;
			}

			if ( state.tab === 'placements' ) {
				return `${ hint( __( 'Add another placement of any type, for example a second in-article ad or a different ad for one category.', 'aegis-ads' ) ) }
					<div class="aegis-ui-palette">${ config.placementTypes.map( ( t ) => item( 'new-placement', t.icon, t.label, `data-type="${ esc( t.key ) }" title="${ esc( t.description ) }"` ) ).join( '' ) }</div>
					${ hint( __( 'To place an ad inside a template or a single post, use the Ad Slot block or the "Ads: Ad Slots" patterns. Aegis Hooks can show any pattern at a location too.', 'aegis-ads' ) ) }
					<p><a href="${ esc( config.hooksUrl ) }">${ esc( __( 'Open Aegis Hooks', 'aegis-ads' ) ) }</a></p>`;
			}

			if ( state.tab === 'groups' ) {
				return `${ hint( __( 'A group rotates several ads in one place.', 'aegis-ads' ) ) }
					<div class="aegis-ui-palette">${ Object.entries( modeLabels() ).map( ( [ mode, label ] ) => item( 'new-group', mode === 'ab' ? 'chart-pie' : 'randomize', label, `data-mode="${ mode }"` ) ).join( '' ) }</div>`;
			}

			if ( state.tab === 'advertisers' ) {
				return `${ hint( __( 'Add advertisers, then campaigns with dates and goals. Assign ads to campaigns in each ad\'s settings, and sponsors to posts in the editor.', 'aegis-ads' ) ) }
					<div class="aegis-ui-palette">${ item( 'new-advertiser', 'businessperson', __( 'Advertiser', 'aegis-ads' ) ) }${ item( 'new-campaign', 'flag', __( 'Campaign', 'aegis-ads' ) ) }</div>`;
			}

			return '';
		}

		function itemSettings( item ) {
			switch ( item.kind ) {
				case 'ad':
					return adSettings( item.obj );
				case 'placement':
					return placementSettings( item.obj );
				case 'group':
					return groupSettings( item.obj );
				case 'advertiser':
					return advertiserSettings( item.obj );
				case 'campaign':
					return campaignSettings( item.obj );
			}

			return '';
		}

		function pickImage( onPick ) {
			if ( ! window.wp || ! window.wp.media ) {
				return;
			}

			const frame = window.wp.media( { title: __( 'Choose an Image', 'aegis-ads' ), library: { type: 'image' }, multiple: false } );
			frame.on( 'select', () => onPick( frame.state().get( 'selection' ).first().toJSON() ) );
			frame.open();
		}

		// Delegated, so re-renders need no rebinding.
		function bound( el ) {
			const item = selectedItem();

			if ( ! item || ! el.closest( '.aegis-ui-panel' ) ) {
				return null;
			}

			return item;
		}

		function afterEdit( item, el ) {
			markDirty( item.kind, item.obj.id );

			if ( el.dataset.rerender ) {
				renderSidebar();
			}

			refreshCanvas();
		}

		root.addEventListener(
			'input',
			( e ) => {
				const el = e.target;

				if ( el.dataset.action === 'search' ) {
					state.query = el.value;
					refreshCanvas();
					return;
				}

				if ( el.dataset.action === 'scope-search' ) {
					renderScopeList( el.value );
					return;
				}

				if ( ! el.dataset.bind || el.tagName === 'SELECT' || el.type === 'checkbox' ) {
					return;
				}

				const item = bound( el );

				if ( item ) {
					setPath( item.obj, el.dataset.bind, el.value );
					afterEdit( item, el );
				}
			},
			{ signal }
		);

		root.addEventListener(
			'change',
			( e ) => {
				const el = e.target;

				if ( el.dataset.action === 'group-add' && el.value ) {
					const item = selectedItem();
					item.obj.ads.push( { id: Number( el.value ), weight: 1 } );
					afterEdit( item, { dataset: { rerender: '1' } } );
					return;
				}

				if ( el.dataset.action === 'ad-status' ) {
					const item = selectedItem();
					item.obj.status = el.checked ? 'publish' : 'draft';
					afterEdit( item, el );
					return;
				}

				if ( el.dataset.action === 'placement-toggle' ) {
					const p = findPlacement( el.dataset.id );
					p.enabled = el.checked ? '1' : '0';
					markDirty( 'placement' );
					renderCanvas();
					if ( state.selected && state.selected.id === p.id ) {
						renderSidebar();
					}
					return;
				}

				if ( el.dataset.action === 'network-toggle' ) {
					const n = network( el.dataset.key );
					saveNetwork( n.key, { ...n.values, enabled: el.checked ? '1' : '0' } );
					return;
				}

				if ( el.dataset.bindList ) {
					const item = bound( el );
					const path = el.dataset.bindList;
					const values = Array.from( root.querySelectorAll( `[data-bind-list="${ path }"]:checked` ) ).map( ( c ) => c.value );
					// Term lists are stored as comma-separated IDs.
					setPath( item.obj, path, /terms$/.test( path ) ? values.join( ',' ) : values );
					afterEdit( item, el );
					return;
				}

				if ( el.dataset.bind ) {
					const item = bound( el );

					if ( ! item ) {
						return;
					}

					let value = el.value;

					if ( el.dataset.kind === 'bool' ) {
						value = el.checked ? '1' : '0';
					} else if ( [ 'advertiser', 'campaign', 'winner', 'user', 'fallback' ].includes( el.dataset.bind ) ) {
						value = Number( value );
					}

					setPath( item.obj, el.dataset.bind, value );
					afterEdit( item, el );
				}
			},
			{ signal }
		);

		const closeScope = () => {
			const menu = root.querySelector( '.aad-scope-menu' );
			const toggle = root.querySelector( '.aad-scope-toggle' );

			if ( menu ) {
				menu.hidden = true;
			}

			if ( toggle ) {
				toggle.setAttribute( 'aria-expanded', 'false' );
			}
		};

		document.addEventListener(
			'click',
			( e ) => {
				if ( ! e.target.closest( '.aad-scope-picker' ) ) {
					closeScope();
				}
			},
			{ signal }
		);

		document.addEventListener(
			'keydown',
			( e ) => {
				if ( e.key === 'Escape' ) {
					const toggle = root.querySelector( '.aad-scope-toggle' );
					const wasOpen = toggle && toggle.getAttribute( 'aria-expanded' ) === 'true';

					closeScope();

					// Keyboard users land back on the button that opened the list.
					if ( wasOpen ) {
						toggle.focus();
					}
				}
			},
			{ signal }
		);

		root.addEventListener(
			'submit',
			( e ) => {
				const form = e.target.closest( '.aad-scope-new' );

				if ( ! form ) {
					return;
				}

				e.preventDefault();
				const name = form.querySelector( 'input' ).value.trim();

				if ( name ) {
					newAdvertiser( name );
				}
			},
			{ signal }
		);

		root.addEventListener(
			'submit',
			( e ) => {
				const form = e.target.closest( '.aad-package-form' );

				if ( ! form ) {
					return;
				}

				e.preventDefault();
				savePackage( form );
			},
			{ signal }
		);

		root.addEventListener(
			'click',
			async ( e ) => {
				const el = e.target.closest( '[data-action]' );

				if ( ! el || el.tagName === 'INPUT' || el.tagName === 'SELECT' ) {
					return;
				}

				const action = el.dataset.action;

				switch ( action ) {
					case 'shell-theme':
						toggleAppearance( 'is-dark', 'aegisAdsDark' );
						render();
						break;

					case 'shell-nav':
						toggleAppearance( 'is-nav-closed', 'aegisAdsNavClosed' );
						render();
						break;

					case 'tab':
						state.tab = el.dataset.tab;
						state.section = el.dataset.section || state.section;
						state.selected = null;
						state.panel = 'add';
						syncUrl();
						render();
						break;

					case 'package-edit':
						state.packageEdit = el.dataset.id || 'new';
						renderCanvas();
						break;

					case 'package-cancel':
						state.packageEdit = null;
						renderCanvas();
						break;

					case 'package-delete':
						deletePackage( el.dataset.id );
						break;

					case 'booking-approve':
					case 'booking-reject':
						decideBooking( action, el.dataset.id );
						break;

					case 'panel':
						state.panel = el.dataset.panel;
						renderSidebar();
						break;

					case 'save':
						save();
						break;

					case 'scope-toggle': {
						const menu = el.parentElement.querySelector( '.aad-scope-menu' );
						const open = menu.hidden;
						menu.hidden = ! open;
						el.setAttribute( 'aria-expanded', String( open ) );

						if ( open ) {
							menu.querySelector( '.aad-scope-search' ).focus();
						}
						break;
					}

					case 'scope':
						applyScope( el.dataset.type, el.dataset.id );
						break;

					case 'scope-new': {
						const menu = root.querySelector( '.aad-scope-menu' );
						menu.classList.add( 'is-creating' );
						el.hidden = true;
						menu.querySelector( '.aad-scope-new input' ).focus();
						break;
					}

					case 'export':
						downloadPackage();
						break;

					case 'reset':
						openReset();
						break;

					case 'select':
						select( el.dataset.kind, [ 'ad', 'advertiser', 'campaign' ].includes( el.dataset.kind ) ? Number( el.dataset.id ) : el.dataset.id );
						break;

					case 'segment': {
						const item = bound( el );
						if ( item ) {
							setPath( item.obj, el.dataset.bind, el.dataset.value );
							afterEdit( item, { dataset: { rerender: '1' } } );
						}
						break;
					}

					case 'ad-filter':
						state.adFilter = el.dataset.filter;
						renderCanvas();
						break;

					case 'new-ad':
						createAd( el.dataset.type );
						break;

					case 'new-ad-pattern':
						createFromPattern( el.dataset.pattern );
						break;

					case 'duplicate-ad':
						try {
							const copy = await api( '/ads/' + el.dataset.id + '/duplicate', { method: 'POST' } );
							state.data.ads.unshift( copy );
							select( 'ad', copy.id );
							toast( __( 'Ad duplicated as paused.', 'aegis-ads' ) );
						} catch ( error ) {
							fail( error );
						}
						break;

					case 'delete-ad':
						if ( window.confirm( __( 'Move this ad to the Trash? Placements that show it are switched off.', 'aegis-ads' ) ) ) {
							try {
								const result = await api( '/ads/' + el.dataset.id, { method: 'DELETE' } );
								state.data.ads = state.data.ads.filter( ( a ) => a.id !== Number( el.dataset.id ) );
								state.data.placements = result.placements;
								state.dirty.ads.delete( Number( el.dataset.id ) );
								state.selected = null;
								render();
							} catch ( error ) {
								fail( error );
							}
						}
						break;

					case 'pick-image':
						pickImage( ( att ) => {
							const item = selectedItem();
							Object.assign( item.obj, { image_id: att.id, image_url: att.url, thumb: ( att.sizes && att.sizes.medium && att.sizes.medium.url ) || att.url } );
							if ( ! item.obj.alt && att.alt ) {
								item.obj.alt = att.alt;
							}
							if ( ! item.obj.size && att.width && att.height ) {
								item.obj.size = att.width + 'x' + att.height;
							}
							afterEdit( item, { dataset: { rerender: '1' } } );
						} );
						break;

					case 'pick-logo':
						pickImage( ( att ) => {
							const item = selectedItem();
							Object.assign( item.obj, { logo_id: att.id, logo: ( att.sizes && att.sizes.medium && att.sizes.medium.url ) || att.url } );
							afterEdit( item, { dataset: { rerender: '1' } } );
						} );
						break;

					case 'copy':
						try {
							await navigator.clipboard.writeText( el.dataset.text );
							toast( __( 'Copied.', 'aegis-ads' ) );
						} catch ( error ) {
							window.prompt( __( 'Copy:', 'aegis-ads' ), el.dataset.text );
						}
						break;

					case 'new-placement':
						addPlacement( el.dataset.type );
						break;

					case 'duplicate-placement': {
						const copy = JSON.parse( JSON.stringify( findPlacement( el.dataset.id ) ) );
						copy.id = 'pl_' + Math.random().toString( 36 ).slice( 2, 10 );
						/* translators: %s: placement name */
						copy.name = sprintf( __( '%s (copy)', 'aegis-ads' ), copy.name );
						copy.enabled = '0';
						state.data.placements.push( copy );
						markDirty( 'placement' );
						select( 'placement', copy.id );
						break;
					}

					case 'delete-placement':
						if ( window.confirm( __( 'Delete this placement? Click Save to apply.', 'aegis-ads' ) ) ) {
							state.data.placements = state.data.placements.filter( ( p ) => p.id !== el.dataset.id );
							markDirty( 'placement' );
							state.selected = null;
							render();
						}
						break;

					case 'new-group': {
						const group = { id: 'g_' + Math.random().toString( 36 ).slice( 2, 10 ), name: modeLabels()[ el.dataset.mode ], mode: el.dataset.mode, ads: [], min_impressions: 1000, winner: 0 };
						state.data.groups.push( group );
						markDirty( 'group' );
						select( 'group', group.id );
						break;
					}

					case 'group-remove': {
						const item = selectedItem();
						item.obj.ads.splice( Number( el.dataset.index ), 1 );
						afterEdit( item, { dataset: { rerender: '1' } } );
						break;
					}

					case 'delete-group':
						if ( window.confirm( __( 'Delete this group? Placements using it stop showing ads. Click Save to apply.', 'aegis-ads' ) ) ) {
							state.data.groups = state.data.groups.filter( ( g ) => g.id !== el.dataset.id );
							state.data.placements.forEach( ( p ) => {
								if ( p.ad === 'group:' + el.dataset.id ) {
									p.ad = '';
									state.dirty.placements = true;
								}
							} );
							markDirty( 'group' );
							state.selected = null;
							render();
						}
						break;

					case 'network-configure':
						openNetwork( el.dataset.key );
						break;

					case 'new-advertiser':
						newAdvertiser();
						break;

					case 'new-campaign':
						newCampaign( Number( el.dataset.advertiser || 0 ) );
						break;

					case 'delete-advertiser':
						if ( window.confirm( __( 'Delete this advertiser? Its campaigns and ads are kept, without an advertiser.', 'aegis-ads' ) ) ) {
							try {
								await api( '/advertisers/' + el.dataset.id, { method: 'DELETE' } );
							} catch ( error ) {
								fail( error );
								break;
							}

							state.data.advertisers = state.data.advertisers.filter( ( a ) => a.id !== Number( el.dataset.id ) );

							if ( state.scope.type === 'advertiser' && state.scope.id === Number( el.dataset.id ) ) {
								state.scope = { type: 'all', id: 0 };
							}

							state.selected = null;
							render();
						}
						break;

					case 'delete-campaign':
						if ( window.confirm( __( 'Delete this campaign? Its ads are kept.', 'aegis-ads' ) ) ) {
							try {
								await api( '/campaigns/' + el.dataset.id, { method: 'DELETE' } );
							} catch ( error ) {
								fail( error );
								break;
							}

							state.data.campaigns = state.data.campaigns.filter( ( c ) => c.id !== Number( el.dataset.id ) );

							if ( state.scope.type === 'campaign' && state.scope.id === Number( el.dataset.id ) ) {
								state.scope = { type: 'all', id: 0 };
							}

							state.selected = null;
							render();
						}
						break;

					case 'report-link':
						try {
							const result = await api( '/campaigns/' + el.dataset.id + '/report-link', { method: 'POST', data: { revoke: !! el.dataset.revoke } } );
							findCampaign( el.dataset.id ).report_url = result.url;
							renderSidebar();
						} catch ( error ) {
							fail( error );
						}
						break;

					case 'adstxt-mode':
						readAdsTxt();
						state.data.adsTxt.settings.mode = el.dataset.value;
						renderCanvas();
						break;

					case 'adstxt-add': {
						const s = readAdsTxt();
						s.content = ( s.content.trim() ? s.content.trim() + '\n' : '' ) + el.dataset.line + '\n';
						renderCanvas();
						break;
					}

					case 'adstxt-restore': {
						readAdsTxt();
						const old = state.data.adsTxt.history[ Number( el.dataset.index ) ];

						if ( old ) {
							Object.assign( state.data.adsTxt.settings, old.settings );
							toast( __( 'Version loaded. Save to publish it.', 'aegis-ads' ) );
							renderCanvas();
						}
						break;
					}

					case 'adstxt-use-redirect':
						readAdsTxt();
						state.data.adsTxt.settings.redirect = state.data.adsTxt.hints.redirect.url;
						renderCanvas();
						break;

					case 'adstxt-save':
						saveAdsTxt();
						break;

					case 'import':
						openImport();
						break;

					case 'sample':
						openImport( 'sample' );
						break;

					case 'setup':
						openSetup();
						break;

					case 'media-kit':
						try {
							state.data.mediaKit = await api( '/media-kit', { method: 'POST' } );
							toast( __( 'Media kit page created as a draft.', 'aegis-ads' ) );
							renderCanvas();
						} catch ( error ) {
							fail( error );
						}
						break;

					case 'insights-days':
						state.insights.days = Number( el.dataset.value );
						state.insights.from = '';
						renderCanvas();
						break;

					case 'insights-by':
						state.insights.by = el.dataset.value;
						renderCanvas();
						break;

					case 'insights-export': {
						e.preventDefault();
						const r = state.insights.data;
						if ( r ) {
							let href = `${ config.exportUrl }&by=${ encodeURIComponent( r.by ) }&from=${ r.from }&to=${ r.to }`;

							if ( state.scope.type === 'advertiser' ) {
								href += '&advertiser=' + state.scope.id;
							}

							if ( state.scope.type === 'campaign' ) {
								href += '&campaign=' + state.scope.id;
							}

							window.location.href = href;
						}
						break;
					}
				}
			},
			{ signal }
		);

		window.addEventListener(
			'beforeunload',
			( e ) => {
				if ( isDirty() && document.body.contains( root ) ) {
					e.preventDefault();
					e.returnValue = '';
				}
			},
			{ signal }
		);

		boot();
	}

} )( window.wp && window.wp.apiFetch, window.wp && window.wp.i18n, window.aegisAdsApp, window.aegisUI );

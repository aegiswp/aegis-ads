/**
 * Highlight insert points and save the one a manager clicks.
 */
( function () {
	const cfg = window.aegisAdsPlace || {};
	const bar = document.createElement( 'div' );
	bar.setAttribute( 'style', 'position:fixed;z-index:99999;left:16px;right:16px;bottom:16px;padding:12px 16px;background:#1d2327;color:#fff;border-radius:8px;font:14px/1.4 sans-serif;display:flex;gap:12px;align-items:center;flex-wrap:wrap' );

	const note = document.createElement( 'span' );
	note.textContent = cfg.found ? cfg.name + ' — ' + cfg.hint : cfg.missing;
	bar.appendChild( note );

	function save( body ) {
		note.textContent = '…';
		fetch( cfg.rest, {
			method: 'POST',
			headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': cfg.nonce },
			body: JSON.stringify( Object.assign( { id: cfg.id }, body ) ),
		} )
			.then( ( response ) => response.json().then( ( data ) => ( { ok: response.ok, data: data } ) ) )
			.then( ( result ) => {
				note.textContent = result.ok ? cfg.saved : ( result.data && result.data.message ) || cfg.missing;
			} )
			.catch( () => {
				note.textContent = cfg.missing;
			} );
	}

	/*
	 * The elements the server counts, in order. Same rule as Engine::top_level() and
	 * Engine::content_elements() (PHP), which documents it: direct children of the post content,
	 * or of one wrapper when the content is a single div, section, article or main without a
	 * paragraph at its top level. Ads this plugin already placed are not content.
	 */
	function contentElements() {
		let root = document.querySelector( '.wp-block-post-content, .entry-content' );

		if ( ! root ) {
			return [];
		}

		const children = ( node ) => Array.from( node.children ).filter( ( el ) => ! el.matches( '.aegis-ad, .aegis-parallax' ) );
		let items = children( root );

		for ( let depth = 0; depth < 3; depth++ ) {
			const hasText = items.some( ( el ) => el.tagName === 'P' );

			if ( hasText || items.length !== 1 || ! [ 'DIV', 'SECTION', 'ARTICLE', 'MAIN' ].includes( items[ 0 ].tagName ) ) {
				break;
			}

			root = items[ 0 ];
			items = children( root );
		}

		return items;
	}

	function kindOf( element ) {
		const tag = element.tagName.toLowerCase();

		if ( tag === 'p' ) {
			return 'p';
		}

		if ( /^h[2-4]$/.test( tag ) ) {
			return 'h';
		}

		return tag === 'figure' || tag === 'img' ? 'img' : '';
	}

	if ( cfg.found && cfg.hooks ) {
		Object.keys( cfg.hooks ).forEach( ( hook ) => {
			const button = document.createElement( 'button' );
			button.type = 'button';
			button.textContent = cfg.hooks[ hook ];
			button.setAttribute( 'style', 'background:#fff;color:#1d2327;border:0;border-radius:4px;padding:6px 10px;cursor:pointer' );
			button.addEventListener( 'click', () => save( { type: 'hook', hook: hook } ) );
			bar.appendChild( button );
		} );
	}

	document.addEventListener( 'click', ( event ) => {
		if ( ! cfg.found || bar.contains( event.target ) ) {
			return;
		}

		const hit = event.target.closest( 'p, h2, h3, h4, figure, img' );
		if ( ! hit ) {
			return;
		}

		event.preventDefault();
		event.stopPropagation();

		const items = contentElements();
		const node = items.find( ( el ) => el === hit || el.contains( hit ) );
		const kind = node ? kindOf( node ) : '';

		if ( ! kind ) {
			note.textContent = cfg.outside || cfg.hint;
			return;
		}

		const index = items.filter( ( el ) => kindOf( el ) === kind ).indexOf( node ) + 1;

		node.style.outline = '2px solid #2271b1';
		save( {
			type: 'content',
			position: kind === 'p' ? 'after_paragraph' : kind === 'h' ? 'before_heading' : 'after_image',
			paragraph: index,
		} );
	} );

	document.body.appendChild( bar );
} )();

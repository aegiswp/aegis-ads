/**
 * Aegis Ads — Ad Slot and Sponsored By blocks.
 *
 * Attributes and supports come from each block.json; both blocks render on the server,
 * so save() returns nothing and ad markup can change without validation errors.
 *
 * @package Aegis\Ads
 */
( function ( wp ) {
	'use strict';

	if ( ! wp || ! wp.blocks ) {
		return;
	}

	const { registerBlockType } = wp.blocks;
	const { createElement: el, Fragment, useState, useEffect } = wp.element;
	const { __, sprintf } = wp.i18n;
	const { useBlockProps, InspectorControls } = wp.blockEditor;
	const { PanelBody, SelectControl, TextControl, ToggleControl, CheckboxControl, ExternalLink, Disabled, Spinner, BaseControl } = wp.components;
	const ServerSideRender = wp.serverSideRender;
	const { useSelect } = wp.data;
	const settings = window.aegisAdsBlocks || {};

	// One request is shared by every Ad Slot block. A failed request is not kept, and editor.js
	// fires this event after it creates an ad so the list is fetched again.
	const ADS_CHANGED = 'aegis-ads:ads-changed';
	let adsRequest = null;

	function loadAds() {
		if ( ! adsRequest ) {
			const request = wp.apiFetch( { path: '/aegis-ads/v1/ads' } );

			adsRequest = request;
			request.catch( () => {
				if ( adsRequest === request ) {
					adsRequest = null;
				}
			} );
		}

		return adsRequest;
	}

	window.addEventListener( ADS_CHANGED, () => {
		adsRequest = null;
	} );

	function useAds() {
		const [ data, setData ] = useState( null );

		useEffect( () => {
			let live = true;
			const load = () => {
				loadAds().then(
					( result ) => live && setData( result ),
					() => live && setData( { ads: [], groups: [] } )
				);
			};

			load();
			window.addEventListener( ADS_CHANGED, load );

			return () => {
				live = false;
				window.removeEventListener( ADS_CHANGED, load );
			};
		}, [] );

		return data;
	}

	const typeLabels = {
		image: __( 'Image', 'aegis-ads' ),
		text: __( 'Text', 'aegis-ads' ),
		block: __( 'Block', 'aegis-ads' ),
		html: __( 'HTML', 'aegis-ads' ),
		network: __( 'Network', 'aegis-ads' ),
		php: __( 'PHP', 'aegis-ads' ),
	};

	function sizeLabel( size ) {
		return size ? size.replace( 'x', '×' ) : '';
	}

	function placeholder( size, text ) {
		const dims = /^(\d+)x(\d+)$/.exec( size || '' );
		const style = dims ? { '--aegis-ad-w': dims[ 1 ] + 'px', '--aegis-ad-h': dims[ 2 ] + 'px' } : {};

		return el( 'div', { className: 'aegis-ad-placeholder', style }, el( 'span', null, text + ( dims ? ' · ' + sizeLabel( size ) : '' ) ) );
	}

	registerBlockType( 'aegis-ads/ad', {
		edit( { attributes, setAttributes } ) {
			const { ad, size, label, labelText, devices } = attributes;
			const data = useAds();
			const blockProps = useBlockProps( { className: 'aegis-ad-slot' } );
			const options = [ { value: '', label: __( '— Empty slot (placeholder) —', 'aegis-ads' ) } ];

			( data ? data.ads : [] ).forEach( ( a ) => {
				const bits = [ typeLabels[ a.type ] || a.type ];
				if ( a.size ) {
					bits.push( sizeLabel( a.size ) );
				}
				if ( a.status !== 'publish' ) {
					bits.push( __( 'paused', 'aegis-ads' ) );
				}
				options.push( { value: 'ad:' + a.id, label: a.title + ' (' + bits.join( ', ' ) + ')' } );
			} );

			( data ? data.groups : [] ).forEach( ( g ) => {
				/* translators: %s: group name */
				options.push( { value: 'group:' + g.id, label: sprintf( __( 'Group: %s', 'aegis-ads' ), g.title ) } );
			} );

			const selected = data && ad.startsWith( 'ad:' ) ? data.ads.find( ( a ) => 'ad:' + a.id === ad ) : null;
			const toggleDevice = ( key, on ) => {
				const all = devices.length ? devices : [ 'desktop', 'tablet', 'mobile' ];
				const next = on ? Array.from( new Set( [ ...all, key ] ) ) : all.filter( ( d ) => d !== key );
				setAttributes( { devices: next.length === 3 ? [] : next } );
			};
			const shows = ( key ) => ! devices.length || devices.includes( key );

			let preview;

			if ( ! data ) {
				preview = el( Spinner );
			} else if ( ! ad ) {
				preview = placeholder( size, __( 'Ad slot', 'aegis-ads' ) );
			} else if ( ad.startsWith( 'group:' ) ) {
				const group = data.groups.find( ( g ) => 'group:' + g.id === ad );
				/* translators: %s: group name */
				preview = placeholder( size, group ? sprintf( __( 'Rotates: %s', 'aegis-ads' ), group.title ) : __( 'Ad group', 'aegis-ads' ) );
			} else {
				preview = el( Disabled, null, el( ServerSideRender, { block: 'aegis-ads/ad', attributes: { ad, size } } ) );
			}

			return el(
				Fragment,
				null,
				el(
					InspectorControls,
					null,
					el(
						PanelBody,
						{ title: __( 'Ad', 'aegis-ads' ) },
						el( SelectControl, {
							label: __( 'Show', 'aegis-ads' ),
							value: ad,
							options,
							onChange: ( value ) => setAttributes( { ad: value } ),
							help: ad ? '' : __( 'Without an ad, only site managers see this slot as a placeholder; visitors see nothing.', 'aegis-ads' ),
							__nextHasNoMarginBottom: true,
						} ),
						selected && selected.status !== 'publish' ? el( 'p', { className: 'components-base-control__help' }, __( 'This ad is paused. Activate it in Aegis → Advertising to show it.', 'aegis-ads' ) ) : null,
						el( SelectControl, {
							label: __( 'Slot size', 'aegis-ads' ),
							value: size,
							options: settings.sizes || [],
							onChange: ( value ) => setAttributes( { size: value } ),
							help: __( 'Used for the placeholder and to reserve space.', 'aegis-ads' ),
							__nextHasNoMarginBottom: true,
						} ),
						settings.canManage ? el( 'p', null, el( ExternalLink, { href: settings.adsUrl }, __( 'Manage ads', 'aegis-ads' ) ) ) : null
					),
					el(
						PanelBody,
						{ title: __( 'Devices', 'aegis-ads' ), initialOpen: false },
						el( CheckboxControl, { label: __( 'Desktop', 'aegis-ads' ), checked: shows( 'desktop' ), onChange: ( v ) => toggleDevice( 'desktop', v ) } ),
						el( CheckboxControl, { label: __( 'Tablet', 'aegis-ads' ), checked: shows( 'tablet' ), onChange: ( v ) => toggleDevice( 'tablet', v ) } ),
						el( CheckboxControl, { label: __( 'Mobile', 'aegis-ads' ), checked: shows( 'mobile' ), onChange: ( v ) => toggleDevice( 'mobile', v ) } )
					),
					el(
						PanelBody,
						{ title: __( 'Label', 'aegis-ads' ), initialOpen: false },
						el( SelectControl, {
							label: __( 'Ad label', 'aegis-ads' ),
							value: label,
							options: [
								{ value: 'default', label: __( 'Site default', 'aegis-ads' ) },
								{ value: 'hide', label: __( 'Hide', 'aegis-ads' ) },
								{ value: 'custom', label: __( 'Custom text', 'aegis-ads' ) },
							],
							onChange: ( value ) => setAttributes( { label: value } ),
							__nextHasNoMarginBottom: true,
						} ),
						label === 'custom'
							? el( TextControl, { label: __( 'Label text', 'aegis-ads' ), value: labelText, onChange: ( value ) => setAttributes( { labelText: value } ), __nextHasNoMarginBottom: true } )
							: null
					)
				),
				el( 'div', blockProps, preview )
			);
		},
		save: () => null,
	} );

	registerBlockType( 'aegis-ads/sponsor', {
		edit( { attributes, setAttributes, context } ) {
			const blockProps = useBlockProps();
			const currentId = useSelect( ( select ) => select( 'core/editor' ) && select( 'core/editor' ).getCurrentPostId(), [] );
			const postId = context.postId || currentId;

			return el(
				Fragment,
				null,
				el(
					InspectorControls,
					null,
					el(
						PanelBody,
						{ title: __( 'Sponsor', 'aegis-ads' ) },
						el( ToggleControl, { label: __( 'Show logo', 'aegis-ads' ), checked: attributes.showLogo, onChange: ( value ) => setAttributes( { showLogo: value } ), __nextHasNoMarginBottom: true } ),
						el( TextControl, {
							label: __( 'Label', 'aegis-ads' ),
							value: attributes.label,
							placeholder: settings.sponsoredLabel || __( 'Sponsored', 'aegis-ads' ),
							help: __( 'Leave empty to use the label from Aegis → Advertising → Settings.', 'aegis-ads' ),
							onChange: ( value ) => setAttributes( { label: value } ),
							__nextHasNoMarginBottom: true,
						} ),
						el( BaseControl, { help: __( 'Choose the sponsor in the Advertising panel of the post settings. Posts without a sponsor show nothing.', 'aegis-ads' ), __nextHasNoMarginBottom: true } )
					)
				),
				el(
					'div',
					blockProps,
					el( Disabled, null, el( ServerSideRender, { block: 'aegis-ads/sponsor', attributes: { showLogo: attributes.showLogo, label: attributes.label }, urlQueryArgs: postId ? { post_id: postId } : {} } ) )
				)
			);
		},
		save: () => null,
	} );
} )( window.wp );

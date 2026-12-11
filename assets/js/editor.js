/**
 * Aegis Ads — block editor integration.
 *
 * - Posts and pages: an "Advertising" panel to hide ads and mark the post as sponsored.
 * - Block ads: an "Ad settings" panel (size, advertiser) while designing the ad.
 * - Any editor: "Create ad from blocks" in the block options menu.
 *
 * @package Aegis\Ads
 */
( function ( wp ) {
	'use strict';

	if ( ! wp || ! wp.plugins ) {
		return;
	}

	const { registerPlugin } = wp.plugins;
	const { createElement: el, Fragment, useState, useEffect } = wp.element;
	const { __ } = wp.i18n;
	const { useSelect, useDispatch } = wp.data;
	const { BaseControl, PanelRow, ToggleControl, SelectControl, TextControl, TextareaControl, CheckboxControl, ExternalLink, Modal, Button, MenuItem, Notice } = wp.components;
	const PluginDocumentSettingPanel = ( wp.editor && wp.editor.PluginDocumentSettingPanel ) || ( wp.editPost && wp.editPost.PluginDocumentSettingPanel );
	const { BlockSettingsMenuControls } = wp.blockEditor;
	const settings = window.aegisAdsEditor || {};

	// One request is shared by the panels. A failed request is not kept, so the next panel tries again.
	let sponsorsRequest = null;

	function useSponsors() {
		const [ list, setList ] = useState( null );

		useEffect( () => {
			let live = true;

			// Only ad managers pick sponsors, so only they ask for the list.
			if ( ! ( window.aegisAdsEditor && window.aegisAdsEditor.canManage ) ) {
				setList( [] );
				return undefined;
			}

			if ( ! sponsorsRequest ) {
				const request = wp.apiFetch( { path: '/aegis-ads/v1/sponsors' } );

				sponsorsRequest = request;
				request.catch( () => {
					if ( sponsorsRequest === request ) {
						sponsorsRequest = null;
					}
				} );
			}

			sponsorsRequest.then(
				( result ) => live && setList( result ),
				() => live && setList( [] )
			);

			return () => {
				live = false;
			};
		}, [] );

		return list;
	}

	function useMeta() {
		const meta = useSelect( ( select ) => select( 'core/editor' ).getEditedPostAttribute( 'meta' ) || {}, [] );
		const { editPost } = useDispatch( 'core/editor' );

		return [ meta, ( changes ) => editPost( { meta: changes } ) ];
	}

	function AdsPanel() {
		const [ meta, setMeta ] = useMeta();
		const sponsors = useSponsors();
		const post = useSelect( ( select ) => {
			const editor = select( 'core/editor' );

			if ( ! editor ) {
				return { type: '', categories: [], tags: [] };
			}

			return {
				type: editor.getCurrentPostType() || '',
				categories: editor.getEditedPostAttribute( 'categories' ) || [],
				tags: editor.getEditedPostAttribute( 'tags' ) || [],
			};
		}, [] );

		if ( ! ( '_aegis_ads_suppress' in meta ) ) {
			return null;
		}

		const options = [ { value: '0', label: __( 'Not sponsored', 'aegis-ads' ) } ].concat( ( sponsors || [] ).map( ( s ) => ( { value: String( s.id ), label: s.name } ) ) );
		const hidden = Array.isArray( meta._aegis_ads_suppress_placements ) ? meta._aegis_ads_suppress_placements : [];
		const placements = settings.placements || [];
		const overlaps = ( selected, blocked ) => ( selected || [] ).some( ( id ) => ( blocked || [] ).map( Number ).includes( Number( id ) ) );
		const blockedByRules = ( settings.suppressPostTypes || [] ).includes( post.type ) || overlaps( post.categories, settings.suppressCategories ) || overlaps( post.tags, settings.suppressTags );
		const blockedBySponsor = Number( meta._aegis_ads_sponsor ) > 0 && !! settings.suppressSponsored;
		const togglePlacement = ( id, on ) => {
			const next = on ? hidden.concat( [ id ] ) : hidden.filter( ( item ) => item !== id );
			setMeta( { _aegis_ads_suppress_placements: next } );
		};

		return el(
			PluginDocumentSettingPanel,
			{ name: 'aegis-ads-ads', title: __( 'Advertising', 'aegis-ads' ), className: 'aegis-ads-panel' },
			el(
				'div',
				{ className: 'aegis-ads-panel__stack' },
				el( ToggleControl, {
					label: __( 'Hide ads on this post', 'aegis-ads' ),
					help: __( 'Turns off every ad on this post, including Ad Slot blocks in the content.', 'aegis-ads' ),
					checked: !! meta._aegis_ads_suppress,
					onChange: ( value ) => setMeta( { _aegis_ads_suppress: value } ),
					__nextHasNoMarginBottom: true,
				} ),
				blockedByRules
					? el( Notice, { status: 'info', isDismissible: false }, __( 'Ads are already off on this post because of Settings → Suppression.', 'aegis-ads' ) )
					: null,
				! blockedByRules && blockedBySponsor
					? el( Notice, { status: 'info', isDismissible: false }, __( 'Other ads are already off on this post because it has a sponsor.', 'aegis-ads' ) )
					: null,
				! meta._aegis_ads_suppress && placements.length
					? el(
						BaseControl,
						{
							label: __( 'Hide these placements', 'aegis-ads' ),
							help: __( 'Ad Slot blocks in the content stay until Hide ads on this post is on.', 'aegis-ads' ),
							className: 'aegis-ads-placements',
							__nextHasNoMarginBottom: true,
						},
						el(
							'div',
							{ className: 'aegis-ads-placements__list' },
							placements.map( ( placement ) =>
								el( ToggleControl, {
									key: placement.id,
									label: placement.name,
									checked: hidden.includes( placement.id ),
									onChange: ( on ) => togglePlacement( placement.id, on ),
									__nextHasNoMarginBottom: true,
								} )
							)
						)
					)
					: null,
				settings.canManage
					? el( SelectControl, {
						label: __( 'Sponsored by', 'aegis-ads' ),
						value: String( meta._aegis_ads_sponsor || 0 ),
						options,
						disabled: sponsors === null,
						onChange: ( value ) => setMeta( { _aegis_ads_sponsor: Number( value ) } ),
						help: __( 'Shows a "Sponsored by" credit and, depending on your settings, keeps other ads off the post.', 'aegis-ads' ),
						__nextHasNoMarginBottom: true,
					} )
					: ( Number( meta._aegis_ads_sponsor ) > 0
						? el( 'p', { className: 'components-base-control__help' }, __( 'This post is sponsored. Only an Ads Manager can change that.', 'aegis-ads' ) )
						: null ),
				settings.canManage && sponsors && ! sponsors.length
					? el( PanelRow, null, el( ExternalLink, { href: settings.advertisersUrl }, __( 'Add an advertiser', 'aegis-ads' ) ) )
					: null
			)
		);
	}

	function AdSettingsPanel() {
		const [ meta, setMeta ] = useMeta();
		const sponsors = useSponsors();
		const raw = meta[ settings.meta ];
		let data = {};

		try {
			data = raw ? JSON.parse( raw ) : {};
		} catch ( e ) {
			data = {};
		}

		const update = ( changes ) => setMeta( { [ settings.meta ]: JSON.stringify( Object.assign( {}, data, { type: 'block' }, changes ) ) } );

		// Ads created from Posts → Add New (not the Ads Manager) start as block ads.
		useEffect( () => {
			if ( ! raw ) {
				update( {} );
			}
		}, [] );

		return el(
			PluginDocumentSettingPanel,
			{ name: 'aegis-ads-ad', title: __( 'Ad settings', 'aegis-ads' ), className: 'aegis-ads-panel' },
			el( Notice, { status: 'info', isDismissible: false }, __( 'Design this block ad here. Publishing makes it active; placements, groups, and Ad Slot blocks decide where it shows.', 'aegis-ads' ) ),
			el( 'div', { style: { height: 12 } } ),
			el( SelectControl, {
				label: __( 'Size', 'aegis-ads' ),
				value: data.size || '',
				options: settings.sizes || [],
				onChange: ( value ) => update( { size: value } ),
				__nextHasNoMarginBottom: true,
			} ),
			el( 'div', { style: { height: 12 } } ),
			el( SelectControl, {
				label: __( 'Advertiser', 'aegis-ads' ),
				value: String( data.advertiser || 0 ),
				options: [ { value: '0', label: __( 'None (house ad)', 'aegis-ads' ) } ].concat( ( sponsors || [] ).map( ( s ) => ( { value: String( s.id ), label: s.name } ) ) ),
				onChange: ( value ) => update( { advertiser: Number( value ) } ),
				__nextHasNoMarginBottom: true,
			} ),
			el( 'div', { style: { height: 12 } } ),
			el( TextareaControl, {
				label: __( 'Notes', 'aegis-ads' ),
				value: data.notes || '',
				onChange: ( value ) => update( { notes: value } ),
				help: __( 'Only visible to you.', 'aegis-ads' ),
				__nextHasNoMarginBottom: true,
			} ),
			el( PanelRow, null, el( ExternalLink, { href: settings.adsUrl }, __( 'Open the Ads Manager', 'aegis-ads' ) ) )
		);
	}

	function CreateAdModal( { clientIds, onClose } ) {
		const [ title, setTitle ] = useState( '' );
		const [ replace, setReplace ] = useState( true );
		const [ activate, setActivate ] = useState( false );
		const [ busy, setBusy ] = useState( false );
		const [ error, setError ] = useState( '' );
		const blocks = useSelect( ( select ) => select( 'core/block-editor' ).getBlocksByClientId( clientIds ), [ clientIds ] );
		const { replaceBlocks } = useDispatch( 'core/block-editor' );
		const { createSuccessNotice } = useDispatch( 'core/notices' );

		const create = () => {
			setBusy( true );
			setError( '' );

			wp.apiFetch( {
				path: '/aegis-ads/v1/ads/from-blocks',
				method: 'POST',
				data: { title, content: wp.blocks.serialize( blocks ), activate },
			} )
				.then( ( result ) => {
					window.dispatchEvent( new window.CustomEvent( 'aegis-ads:ads-changed' ) );

					if ( replace ) {
						replaceBlocks( clientIds, wp.blocks.createBlock( 'aegis-ads/ad', { ad: 'ad:' + result.id } ) );
					}

					createSuccessNotice( activate ? __( 'Block ad created and active.', 'aegis-ads' ) : __( 'Block ad created. Activate it in the Ads Manager.', 'aegis-ads' ), {
						type: 'snackbar',
						actions: [ { label: __( 'Edit ad', 'aegis-ads' ), url: result.edit_url } ],
					} );
					onClose();
				} )
				.catch( ( e ) => {
					setError( ( e && e.message ) || __( 'Could not create the ad.', 'aegis-ads' ) );
					setBusy( false );
				} );
		};

		return el(
			Modal,
			{ title: __( 'Create ad from blocks', 'aegis-ads' ), onRequestClose: onClose, size: 'medium' },
			el( 'p', null, __( 'Save the selected blocks as a block ad. You can then rotate it, schedule it, place it anywhere, and see its numbers in Insights.', 'aegis-ads' ) ),
			error ? el( Notice, { status: 'error', isDismissible: false }, error ) : null,
			el( TextControl, { label: __( 'Ad name', 'aegis-ads' ), value: title, onChange: setTitle, placeholder: __( 'e.g. Spring sale sidebar card', 'aegis-ads' ), __nextHasNoMarginBottom: true } ),
			el( 'div', { style: { height: 12 } } ),
			el( CheckboxControl, { label: __( 'Replace the blocks with an Ad Slot showing the new ad', 'aegis-ads' ), checked: replace, onChange: setReplace } ),
			el( CheckboxControl, { label: __( 'Activate the ad now', 'aegis-ads' ), checked: activate, onChange: setActivate } ),
			el(
				'div',
				{ style: { display: 'flex', justifyContent: 'flex-end', gap: 8, marginTop: 16 } },
				el( Button, { variant: 'tertiary', onClick: onClose }, __( 'Cancel', 'aegis-ads' ) ),
				el( Button, { variant: 'primary', onClick: create, isBusy: busy, disabled: busy }, __( 'Create ad', 'aegis-ads' ) )
			)
		);
	}

	function CreateAdMenu() {
		const [ open, setOpen ] = useState( null );

		return el(
			Fragment,
			null,
			el( BlockSettingsMenuControls, null, ( { selectedClientIds, onClose } ) =>
				el(
					MenuItem,
					{
						icon: 'megaphone',
						onClick: () => {
							setOpen( selectedClientIds );
							onClose();
						},
					},
					__( 'Create ad from blocks', 'aegis-ads' )
				)
			),
			open ? el( CreateAdModal, { clientIds: open, onClose: () => setOpen( null ) } ) : null
		);
	}

	if ( settings.isAd ) {
		registerPlugin( 'aegis-ads-ad-settings', { render: AdSettingsPanel } );
	} else {
		registerPlugin( 'aegis-ads-ads', { render: AdsPanel } );

		if ( settings.canManage && BlockSettingsMenuControls ) {
			registerPlugin( 'aegis-ads-create-ad', { render: CreateAdMenu } );
		}
	}
} )( window.wp );

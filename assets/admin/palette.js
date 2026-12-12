/* Command Palette entries that open an Ads Manager tab. */
( function ( wp ) {
	const config = window.aegisAdsPalette;

	if ( ! config || ! wp.commands || ! wp.commands.store ) {
		return;
	}

	const { __, sprintf } = wp.i18n;
	const tabs = [
		[ 'overview', __( 'Overview', 'aegis-ads' ) ],
		[ 'ads', __( 'Ads', 'aegis-ads' ) ],
		[ 'placements', __( 'Placements', 'aegis-ads' ) ],
		[ 'groups', __( 'Groups', 'aegis-ads' ) ],
		[ 'networks', __( 'Networks', 'aegis-ads' ) ],
		[ 'advertisers', __( 'Advertisers', 'aegis-ads' ) ],
		[ 'packages', __( 'Packages', 'aegis-ads' ) ],
		[ 'insights', __( 'Insights', 'aegis-ads' ) ],
		[ 'adstxt', __( 'ads.txt', 'aegis-ads' ) ],
		[ 'settings', __( 'Settings', 'aegis-ads' ) ],
	];

	wp.domReady( () => {
		const { registerCommand } = wp.data.dispatch( wp.commands.store );

		tabs.forEach( ( [ tab, label ] ) => {
			registerCommand( {
				name: 'aegis-ads/' + tab,
				/* translators: %s: Ads Manager section. */
				label: sprintf( __( 'Aegis Ads: %s', 'aegis-ads' ), label ),
				callback: ( { close } ) => {
					close();
					window.location.href = config.url + '&tab=' + tab;
				},
			} );
		} );
	} );
} )( window.wp );

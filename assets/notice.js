/* Remembers that the "Connect Beepo" notice was dismissed, so it stays away. */
document.addEventListener( 'click', function ( e ) {
	if ( ! e.target.closest( '.beepo-connect-notice .notice-dismiss' ) ) {
		return;
	}
	var body = new URLSearchParams( { action: 'beepo_dismiss', _wpnonce: window.beepoNotice.nonce } );
	fetch( window.ajaxurl, { method: 'POST', body: body, credentials: 'same-origin' } );
} );

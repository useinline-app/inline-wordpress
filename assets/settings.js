// Asks before a waiting room is disconnected.
document.querySelectorAll( '.inline-wr [data-open]' ).forEach( ( button ) => {
	const dialog = document.getElementById( button.dataset.open );
	button.addEventListener( 'click', () => dialog.showModal() );
	dialog.querySelector( '[data-close]' ).addEventListener( 'click', () => dialog.close() );
} );

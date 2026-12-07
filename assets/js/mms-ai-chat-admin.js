( function () {
	'use strict';

	var config = window.mmsAiAdmin;
	var button = document.querySelector( '[data-mms-ai-test]' );
	var status = document.querySelector( '[data-mms-ai-test-status]' );

	if ( ! config || ! button || ! status ) {
		return;
	}

	var strings = config.strings || {};

	function setStatus( message, state ) {
		status.textContent = message || '';
		status.classList.remove( 'is-success', 'is-error' );
		if ( state ) {
			status.classList.add( state );
		}
	}

	button.addEventListener( 'click', function () {
		button.disabled = true;
		setStatus( strings.testing || 'Testing Groq connection…', '' );

		var body = new URLSearchParams();
		body.append( 'action', 'mms_test_ai_chat' );
		body.append( 'nonce', config.nonce );

		fetch( config.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: {
				Accept: 'application/json',
				'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'
			},
			body: body.toString()
		} ).then( function ( response ) {
			return response.json().catch( function () {
				return {};
			} ).then( function ( payload ) {
				return { status: response.status, payload: payload };
			} );
		} ).then( function ( result ) {
			if ( result.payload && result.payload.success && result.payload.data && result.payload.data.message ) {
				setStatus( result.payload.data.message, 'is-success' );
				return;
			}

			var data = result.payload && result.payload.data ? result.payload.data : {};
			setStatus( data.message || strings.failure || 'Connection test failed.', 'is-error' );
		} ).catch( function () {
			setStatus( strings.failure || 'Connection test failed.', 'is-error' );
		} ).finally( function () {
			button.disabled = false;
		} );
	} );
}() );
